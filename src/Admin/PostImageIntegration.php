<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Admin;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Domain\Images\ImageInserter;

/**
 * Adds per-post image generation controls to the WordPress post list
 * (row action) and post editor (meta box).
 */
final class PostImageIntegration
{
    public function register(): void
    {
        add_filter('post_row_actions', [$this, 'addPostRowAction'], 10, 2);
        add_action('add_meta_boxes', [$this, 'registerMetaBox']);
        add_action('admin_enqueue_scripts', [$this, 'enqueueAdminAssets']);
        add_action('wp_ajax_tse_generate_post_images_ajax', [$this, 'ajaxGeneratePostImages']);
        add_action('wp_ajax_tse_check_post_image_status', [$this, 'ajaxCheckPostImageStatus']);
    }

    /**
     * Add "Изображения (-N)" row action to each post in the list.
     *
     * @param array<string,string> $actions
     * @return array<string,string>
     */
    public function addPostRowAction(array $actions, \WP_Post $post): array
    {
        if ($post->post_type !== 'post') {
            return $actions;
        }

        if (!current_user_can('manage_options')) {
            return $actions;
        }

        $status = $this->getImageStatus((int) $post->ID);
        $missing = ($status['has_featured'] ? 0 : 1) + $status['needed'];

        if ($missing > 0) {
            $label = sprintf('Изображения (-%d)', $missing);
        } else {
            $label = 'Изображения ✓';
        }

        $nonce = wp_create_nonce('tse_post_images_' . $post->ID);

        $actions['tse_images'] = sprintf(
            '<a href="#" class="tse-generate-images" data-post-id="%d" data-nonce="%s" title="Генерировать изображения для этого поста">%s</a>',
            (int) $post->ID,
            esc_attr($nonce),
            esc_html($label)
        );

        return $actions;
    }

    public function registerMetaBox(): void
    {
        add_meta_box(
            'tse-post-images',
            'TSE Изображения',
            [$this, 'renderMetaBox'],
            'post',
            'side',
            'default'
        );
    }

    public function renderMetaBox(\WP_Post $post): void
    {
        $status = $this->getImageStatus((int) $post->ID);
        $nonce = wp_create_nonce('tse_post_images_' . $post->ID);

        $featuredIcon = $status['has_featured'] ? '&#10003;' : '&#10007;';
        $featuredColor = $status['has_featured'] ? '#00a32a' : '#d63638';
        $featuredLabel = $status['has_featured'] ? 'Есть' : 'Отсутствует';

        $inlineColor = $status['sufficient'] ? '#00a32a' : '#d63638';

        echo '<div id="tse-image-status">';

        // Featured image status
        echo '<p style="margin:4px 0;">';
        echo '<span style="color:' . esc_attr($featuredColor) . ';font-weight:700;">' . $featuredIcon . '</span> ';
        echo 'Featured: <strong>' . esc_html($featuredLabel) . '</strong>';
        echo '</p>';

        // Inline images status
        echo '<p style="margin:4px 0;">';
        echo '<span style="color:' . esc_attr($inlineColor) . ';font-weight:700;">';
        echo esc_html($status['current'] . '/' . $status['optimal']);
        echo '</span> inline изображений';
        if ($status['needed'] > 0) {
            echo ' <em style="color:#d63638;">(нужно ещё ' . esc_html((string) $status['needed']) . ')</em>';
        }
        echo '</p>';

        // Total missing
        $totalMissing = ($status['has_featured'] ? 0 : 1) + $status['needed'];
        if ($totalMissing > 0) {
            echo '<p style="margin:8px 0 4px;padding:6px 10px;background:#fcf0f1;border-left:3px solid #d63638;font-size:12px;">';
            echo 'Не хватает: <strong>' . esc_html((string) $totalMissing) . '</strong> изображений';
            echo '</p>';
        } else {
            echo '<p style="margin:8px 0 4px;padding:6px 10px;background:#edfaef;border-left:3px solid #00a32a;font-size:12px;">';
            echo 'Все изображения на месте (SEO 2026)';
            echo '</p>';
        }

        echo '</div>';

        // Generate button
        echo '<div style="margin-top:12px;">';
        echo '<button type="button" class="button button-primary tse-generate-images-btn" ';
        echo 'data-post-id="' . esc_attr((string) $post->ID) . '" ';
        echo 'data-nonce="' . esc_attr($nonce) . '" ';
        echo 'style="width:100%;">';
        echo 'Генерировать изображения';
        echo '</button>';
        echo '</div>';

        echo '<div id="tse-image-generation-result" style="margin-top:8px;"></div>';
    }

    /**
     * @return array{has_featured:bool, optimal:int, current:int, needed:int, sufficient:bool}
     */
    private function getImageStatus(int $postId): array
    {
        $post = get_post($postId);
        $hasFeatured = has_post_thumbnail($postId);
        $content = $post instanceof \WP_Post ? $post->post_content : '';

        $inserter = new ImageInserter();
        $sufficiency = $inserter->checkImageSufficiency($content);

        return [
            'has_featured' => $hasFeatured,
            'optimal'      => (int) ($sufficiency['optimal'] ?? 0),
            'current'      => (int) ($sufficiency['current'] ?? 0),
            'needed'       => (int) ($sufficiency['needed'] ?? 0),
            'sufficient'   => (bool) ($sufficiency['sufficient'] ?? false),
        ];
    }

    public function ajaxGeneratePostImages(): void
    {
        $postId = (int) ($_POST['post_id'] ?? 0);

        if (!wp_verify_nonce($_POST['nonce'] ?? '', 'tse_post_images_' . $postId)) {
            wp_send_json_error(['message' => 'Ошибка безопасности']);
            return;
        }

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Недостаточно прав']);
            return;
        }

        if ($postId <= 0) {
            wp_send_json_error(['message' => 'Неверный ID поста']);
            return;
        }

        $post = get_post($postId);
        if (!$post instanceof \WP_Post) {
            wp_send_json_error(['message' => 'Пост не найден']);
            return;
        }

        // Duplicate prevention: 5-minute lock per post
        $lockKey = 'tse_gen_' . $postId;
        if (get_transient($lockKey)) {
            wp_send_json_success([
                'message' => 'Генерация уже запланирована. Подождите завершения.',
                'status'  => 'locked',
            ]);
            return;
        }

        $status = $this->getImageStatus($postId);
        $needFeatured = !$status['has_featured'];
        $needInline = $status['needed'];

        if (!$needFeatured && $needInline <= 0) {
            wp_send_json_success([
                'message' => 'Все изображения уже есть (SEO 2026)',
                'status'  => 'sufficient',
            ]);
            return;
        }

        if (!function_exists('as_enqueue_async_action')) {
            wp_send_json_error(['message' => 'Action Scheduler не активен']);
            return;
        }

        as_enqueue_async_action('tse_generate_post_images', [[
            'post_id'       => $postId,
            'post_title'    => mb_substr($post->post_title, 0, 50),
            'need_featured' => $needFeatured,
            'need_inline'   => $needInline,
        ]], 'tse-cg');

        // Set lock to prevent duplicate enqueue
        set_transient($lockKey, 1, 5 * MINUTE_IN_SECONDS);

        $totalNeeded = ($needFeatured ? 1 : 0) + $needInline;

        wp_send_json_success([
            'message' => sprintf('Запланирована генерация %d изображений', $totalNeeded),
            'status'  => 'scheduled',
            'needed'  => $totalNeeded,
        ]);
    }

    public function ajaxCheckPostImageStatus(): void
    {
        $postId = (int) ($_POST['post_id'] ?? 0);

        if (!wp_verify_nonce($_POST['nonce'] ?? '', 'tse_post_images_' . $postId)) {
            wp_send_json_error(['message' => 'Ошибка безопасности']);
            return;
        }

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Недостаточно прав']);
            return;
        }

        wp_send_json_success($this->getImageStatus($postId));
    }

    public function enqueueAdminAssets(string $hook): void
    {
        if (!in_array($hook, ['edit.php', 'post.php', 'post-new.php'], true)) {
            return;
        }

        $screen = get_current_screen();
        if (!$screen || $screen->post_type !== 'post') {
            return;
        }

        add_action('admin_footer', [$this, 'printInlineScript']);
    }

    public function printInlineScript(): void
    {
        ?>
        <script>
        jQuery(document).ready(function($) {
            // Post list: row action click
            $(document).on('click', '.tse-generate-images', function(e) {
                e.preventDefault();
                var $link = $(this);
                var postId = $link.data('post-id');
                var nonce = $link.data('nonce');
                var originalText = $link.text();

                $link.text('Генерация...').css('pointer-events', 'none');

                $.post(ajaxurl, {
                    action: 'tse_generate_post_images_ajax',
                    post_id: postId,
                    nonce: nonce
                }, function(response) {
                    if (response.success) {
                        $link.text(response.data.message).css('color', '#00a32a');
                    } else {
                        $link.text(response.data.message || 'Ошибка').css('color', '#d63638');
                    }
                    setTimeout(function() {
                        $link.text(originalText).css({'color': '', 'pointer-events': ''});
                    }, 5000);
                }).fail(function() {
                    $link.text('Ошибка соединения').css('color', '#d63638');
                    setTimeout(function() {
                        $link.text(originalText).css({'color': '', 'pointer-events': ''});
                    }, 3000);
                });
            });

            // Post editor: meta box button click
            $(document).on('click', '.tse-generate-images-btn', function(e) {
                e.preventDefault();
                var $btn = $(this);
                var postId = $btn.data('post-id');
                var nonce = $btn.data('nonce');
                var $result = $('#tse-image-generation-result');

                $btn.prop('disabled', true).text('Генерация...');
                $result.html('<span style="color:#2271b1;">Отправка запроса...</span>');

                $.post(ajaxurl, {
                    action: 'tse_generate_post_images_ajax',
                    post_id: postId,
                    nonce: nonce
                }, function(response) {
                    $btn.prop('disabled', false).text('Генерировать изображения');
                    if (response.success) {
                        var color = response.data.status === 'sufficient' ? '#00a32a' : '#2271b1';
                        $result.html('<span style="color:' + color + ';">' + response.data.message + '</span>');
                        if (response.data.status === 'scheduled') {
                            $result.append('<br><small style="color:#666;">Задача в очереди. Обновите страницу через 1-2 мин.</small>');
                        }
                    } else {
                        $result.html('<span style="color:#d63638;">' + (response.data.message || 'Ошибка') + '</span>');
                    }
                }).fail(function() {
                    $btn.prop('disabled', false).text('Генерировать изображения');
                    $result.html('<span style="color:#d63638;">Ошибка соединения с сервером</span>');
                });
            });
        });
        </script>
        <?php
    }
}
