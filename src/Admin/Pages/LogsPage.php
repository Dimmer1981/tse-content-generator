<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Admin\Pages;

defined('ABSPATH') || exit;

final class LogsPage
{
    public const PAGE_SLUG = 'tse-cg-logs';

    private \wpdb $db;

    public function __construct(?\wpdb $db = null)
    {
        global $wpdb;
        $this->db = $db instanceof \wpdb ? $db : $wpdb;
    }

    public function register(): void
    {
        add_action('admin_post_tse_clear_logs', [$this, 'handleClearLogs']);
        add_action('admin_post_tse_export_logs_csv', [$this, 'handleExportCsv']);
    }

    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions.');
        }

        // Get filter parameters
        $level = isset($_GET['level']) ? sanitize_text_field((string) $_GET['level']) : '';
        $component = isset($_GET['component']) ? sanitize_text_field((string) $_GET['component']) : '';
        $taskUuid = isset($_GET['task_uuid']) ? sanitize_text_field((string) $_GET['task_uuid']) : '';
        $paged = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;
        $perPage = 50;

        $logs = $this->getFilteredLogs($level, $component, $taskUuid, $paged, $perPage);
        $totalLogs = $this->getTotalLogCount($level, $component, $taskUuid);
        $distinctComponents = $this->getDistinctComponents();

        echo '<div class="wrap">';

        // Title with action buttons
        echo '<h1 style="display:flex;align-items:center;gap:12px;flex-wrap:wrap;">';
        echo 'TSE Генератор — Логи';

        // Clear logs button
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:0;">';
        echo '<input type="hidden" name="action" value="tse_clear_logs">';
        wp_nonce_field('tse_clear_logs_nonce');
        echo '<button type="submit" class="button button-secondary" style="background:#dc3232;border-color:#dc3232;color:#fff;" ';
        echo 'onclick="return confirm(\'Удалить все логи? Это действие нельзя отменить.\');">';
        echo 'Очистить логи';
        echo '</button>';
        echo '</form>';

        // Export CSV button
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="margin:0;">';
        echo '<input type="hidden" name="action" value="tse_export_logs_csv">';
        wp_nonce_field('tse_export_logs_nonce');
        echo '<input type="hidden" name="export_level" value="' . esc_attr($level) . '">';
        echo '<input type="hidden" name="export_component" value="' . esc_attr($component) . '">';
        echo '<input type="hidden" name="export_task_uuid" value="' . esc_attr($taskUuid) . '">';
        echo '<button type="submit" class="button button-secondary">';
        echo 'Экспорт CSV';
        echo '</button>';
        echo '</form>';

        echo '</h1>';

        // Success message
        if (isset($_GET['tse_message'])) {
            echo '<div class="notice notice-success is-dismissible"><p>';
            echo esc_html(urldecode((string) $_GET['tse_message']));
            echo '</p></div>';
        }

        // Database error
        if (!empty($this->db->last_error)) {
            echo '<div class="notice notice-error"><p>';
            echo esc_html($this->db->last_error);
            echo '</p></div>';
        }

        // Filter bar
        echo '<div style="background:#fff;border:1px solid #c3c4c7;padding:16px;margin:16px 0;border-radius:4px;">';
        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" style="display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap;">';
        echo '<input type="hidden" name="page" value="tse-cg-logs">';

        // Level filter
        echo '<div style="min-width:150px;">';
        echo '<label style="display:block;margin-bottom:4px;font-weight:600;">Уровень</label>';
        echo '<select name="level" style="width:100%;">';
        echo '<option value="">Все</option>';
        echo '<option value="error"' . selected($level, 'error', false) . '>error</option>';
        echo '<option value="warning"' . selected($level, 'warning', false) . '>warning</option>';
        echo '<option value="info"' . selected($level, 'info', false) . '>info</option>';
        echo '<option value="debug"' . selected($level, 'debug', false) . '>debug</option>';
        echo '</select>';
        echo '</div>';

        // Component filter
        echo '<div style="min-width:150px;">';
        echo '<label style="display:block;margin-bottom:4px;font-weight:600;">Компонент</label>';
        echo '<select name="component" style="width:100%;">';
        echo '<option value="">Все</option>';
        foreach ($distinctComponents as $comp) {
            echo '<option value="' . esc_attr($comp) . '"' . selected($component, $comp, false) . '>';
            echo esc_html($comp);
            echo '</option>';
        }
        echo '</select>';
        echo '</div>';

        // Task UUID filter
        echo '<div style="min-width:250px;flex:1;">';
        echo '<label style="display:block;margin-bottom:4px;font-weight:600;">Задача UUID</label>';
        echo '<input type="text" name="task_uuid" value="' . esc_attr($taskUuid) . '" ';
        echo 'placeholder="Введите UUID задачи" style="width:100%;">';
        echo '</div>';

        // Submit and reset buttons
        echo '<div style="display:flex;gap:8px;">';
        echo '<button type="submit" class="button button-primary">Фильтровать</button>';
        echo '<a href="' . esc_url(admin_url('admin.php?page=tse-cg-logs')) . '" class="button">Сбросить</a>';
        echo '</div>';

        echo '</form>';
        echo '</div>';

        // No logs message
        if ($logs === []) {
            echo '<div class="notice notice-info"><p>Логи не найдены.</p></div>';
            echo '</div>';
            return;
        }

        // Logs table
        echo '<table class="wp-list-table widefat striped">';
        echo '<thead>';
        echo '<tr>';
        echo '<th scope="col" style="width:140px;">Время</th>';
        echo '<th scope="col" style="width:90px;">Уровень</th>';
        echo '<th scope="col" style="width:120px;">Компонент</th>';
        echo '<th scope="col" style="width:150px;">Событие</th>';
        echo '<th scope="col">Сообщение</th>';
        echo '<th scope="col" style="width:100px;">Задача</th>';
        echo '<th scope="col" style="width:120px;">Контекст</th>';
        echo '</tr>';
        echo '</thead>';

        echo '<tbody>';
        foreach ($logs as $log) {
            $createdAt = $log['created_at'] ?? '';
            $logLevel = $log['level'] ?? '';
            $logComponent = $log['component'] ?? '';
            $eventType = $log['event_type'] ?? '';
            $message = $log['message'] ?? '';
            $logTaskUuid = $log['task_uuid'] ?? '';
            $contextJson = $log['context_json'] ?? '';

            $prettyContext = $this->formatJson($contextJson);
            $hasContext = !empty($contextJson) && $contextJson !== 'null';

            $contextId = 'tse-context-' . uniqid();

            // Level badge colors
            $levelColors = [
                'error' => 'background:#fcf0f1;color:#8a2424;',
                'warning' => 'background:#fcf9e8;color:#6e5f10;',
                'info' => 'background:#f0f6fc;color:#135e96;',
                'debug' => 'background:#f0f0f1;color:#50575e;',
            ];
            $levelStyle = $levelColors[$logLevel] ?? 'background:#f0f0f1;color:#50575e;';

            echo '<tr>';

            // Time
            echo '<td>' . esc_html($createdAt !== '' ? date('Y-m-d H:i:s', strtotime($createdAt)) : '—') . '</td>';

            // Level badge
            echo '<td>';
            echo '<span style="display:inline-block;padding:2px 8px;border-radius:3px;font-size:11px;font-weight:600;' . esc_attr($levelStyle) . '">';
            echo esc_html($logLevel !== '' ? $logLevel : '—');
            echo '</span>';
            echo '</td>';

            // Component
            echo '<td>' . esc_html($logComponent !== '' ? $logComponent : '—') . '</td>';

            // Event type
            echo '<td>' . esc_html($eventType !== '' ? $eventType : '—') . '</td>';

            // Message
            echo '<td>' . esc_html($message !== '' ? $message : '—') . '</td>';

            // Task UUID link
            echo '<td>';
            if ($logTaskUuid !== '') {
                $shortUuid = substr($logTaskUuid, 0, 8);
                $taskUrl = add_query_arg([
                    'page' => 'tse-cg-logs',
                    'task_uuid' => $logTaskUuid,
                ], admin_url('admin.php'));
                echo '<a href="' . esc_url($taskUrl) . '" style="font-family:monospace;font-size:12px;">';
                echo esc_html($shortUuid);
                echo '</a>';
            } else {
                echo '<em>—</em>';
            }
            echo '</td>';

            // Context toggle
            echo '<td>';
            if ($hasContext) {
                echo '<a href="#" class="tse-log-toggle" ';
                echo 'data-target="' . esc_attr($contextId) . '" ';
                echo 'aria-controls="' . esc_attr($contextId) . '" ';
                echo 'aria-expanded="false">';
                echo 'Показать контекст';
                echo '</a>';
            } else {
                echo '<em>—</em>';
            }
            echo '</td>';

            echo '</tr>';

            // Context row
            if ($hasContext) {
                echo '<tr id="' . esc_attr($contextId) . '" style="display:none;">';
                echo '<td colspan="7" style="background:#f6f7f7; padding:12px;">';
                echo '<pre style="white-space:pre-wrap; word-break:break-word; font-size:12px; margin:0;">' . esc_html($prettyContext) . '</pre>';
                echo '</td>';
                echo '</tr>';
            }
        }
        echo '</tbody>';
        echo '</table>';

        // Pagination
        $totalPages = ceil($totalLogs / $perPage);
        if ($totalPages > 1) {
            $baseUrl = add_query_arg([
                'page' => 'tse-cg-logs',
                'level' => $level,
                'component' => $component,
                'task_uuid' => $taskUuid,
            ], admin_url('admin.php'));

            $paginationLinks = paginate_links([
                'base' => add_query_arg('paged', '%#%', $baseUrl),
                'format' => '',
                'current' => $paged,
                'total' => $totalPages,
                'prev_text' => '&laquo; Назад',
                'next_text' => 'Вперёд &raquo;',
                'type' => 'plain',
            ]);

            if ($paginationLinks) {
                echo '<div style="margin-top:20px;">';
                echo $paginationLinks;
                echo '</div>';
            }
        }

        $this->renderInlineAssets();
        echo '</div>';
    }

    public function handleClearLogs(): void
    {
        check_admin_referer('tse_clear_logs_nonce');
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }

        $table = $this->db->prefix . 'tse_logs';
        $this->db->query("TRUNCATE TABLE {$table}");

        wp_safe_redirect(add_query_arg('tse_message', urlencode('Логи успешно очищены.'), admin_url('admin.php?page=tse-cg-logs')));
        exit;
    }

    public function handleExportCsv(): void
    {
        check_admin_referer('tse_export_logs_nonce');
        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized');
        }

        $level = sanitize_text_field($_POST['export_level'] ?? '');
        $component = sanitize_text_field($_POST['export_component'] ?? '');
        $taskUuid = sanitize_text_field($_POST['export_task_uuid'] ?? '');

        $logs = $this->getFilteredLogs($level, $component, $taskUuid, 1, 10000);

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename=tse-logs-' . date('Y-m-d-His') . '.csv');

        $output = fopen('php://output', 'w');
        // BOM for Excel UTF-8
        fwrite($output, "\xEF\xBB\xBF");
        fputcsv($output, ['Время', 'Уровень', 'Компонент', 'Событие', 'Сообщение', 'Задача UUID', 'Контекст']);

        foreach ($logs as $log) {
            fputcsv($output, [
                $log['created_at'] ?? '',
                $log['level'] ?? '',
                $log['component'] ?? '',
                $log['event_type'] ?? '',
                $log['message'] ?? '',
                $log['task_uuid'] ?? '',
                $log['context_json'] ?? '',
            ]);
        }

        fclose($output);
        exit;
    }

    private function getFilteredLogs(string $level, string $component, string $taskUuid, int $page, int $perPage): array
    {
        $table = $this->db->prefix . 'tse_logs';
        $where = [];
        $params = [];

        if ($level !== '') {
            $where[] = 'level = %s';
            $params[] = $level;
        }
        if ($component !== '') {
            $where[] = 'component = %s';
            $params[] = $component;
        }
        if ($taskUuid !== '') {
            $where[] = 'task_uuid = %s';
            $params[] = $taskUuid;
        }

        $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

        $offset = ($page - 1) * $perPage;
        $params[] = $perPage;
        $params[] = $offset;

        $sql = "SELECT COALESCE(log_time, created_at) as created_at, level, component, event_type, message, context_json, task_uuid
                FROM {$table}
                {$whereClause}
                ORDER BY COALESCE(log_time, created_at) DESC
                LIMIT %d OFFSET %d";

        if (!empty($params)) {
            $sql = $this->db->prepare($sql, ...$params);
        }

        $logs = $this->db->get_results($sql, ARRAY_A);
        return is_array($logs) ? $logs : [];
    }

    private function getTotalLogCount(string $level, string $component, string $taskUuid): int
    {
        $table = $this->db->prefix . 'tse_logs';
        $where = [];
        $params = [];

        if ($level !== '') {
            $where[] = 'level = %s';
            $params[] = $level;
        }
        if ($component !== '') {
            $where[] = 'component = %s';
            $params[] = $component;
        }
        if ($taskUuid !== '') {
            $where[] = 'task_uuid = %s';
            $params[] = $taskUuid;
        }

        $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';
        $sql = "SELECT COUNT(*) FROM {$table} {$whereClause}";

        if (!empty($params)) {
            $sql = $this->db->prepare($sql, ...$params);
        }

        return (int) $this->db->get_var($sql);
    }

    private function getDistinctComponents(): array
    {
        $table = $this->db->prefix . 'tse_logs';
        $results = $this->db->get_col("SELECT DISTINCT component FROM {$table} WHERE component != '' ORDER BY component ASC");
        return is_array($results) ? $results : [];
    }

    private function formatJson(string $json): string
    {
        $decoded = json_decode($json, true);
        if (json_last_error() === JSON_ERROR_NONE) {
            return json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
        return $json;
    }

    private function renderInlineAssets(): void
    {
        ?>
        <style>
            .tse-log-context {
                display: none;
                margin: 8px 0;
                padding: 12px;
                background: #f6f7f7;
                border: 1px solid #dcdcde;
                border-radius: 4px;
            }

            .tse-log-context pre {
                font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
                font-size: 12px;
                line-height: 1.5;
                white-space: pre-wrap;
                word-break: break-word;
                margin: 0;
                padding: 0;
            }

            .tse-log-context.show {
                display: block;
            }

            .tablenav-pages {
                display: flex;
                align-items: center;
                gap: 8px;
            }

            .tablenav-pages .pagination-links {
                display: flex;
                gap: 4px;
            }

            .tablenav-pages a,
            .tablenav-pages span.current {
                padding: 4px 8px;
                border: 1px solid #c3c4c7;
                background: #fff;
                text-decoration: none;
                border-radius: 2px;
            }

            .tablenav-pages span.current {
                background: #2271b1;
                color: #fff;
                border-color: #2271b1;
            }
        </style>

        <script>
        document.addEventListener('click', function(e) {
            var link = e.target.closest('.tse-log-toggle');
            if (!link) {
                return;
            }

            e.preventDefault();

            var targetId = link.getAttribute('data-target');
            if (!targetId) {
                return;
            }

            var row = document.getElementById(targetId);
            if (!row) {
                return;
            }

            var isExpanded = link.getAttribute('aria-expanded') === 'true';

            if (isExpanded) {
                row.style.display = 'none';
                link.setAttribute('aria-expanded', 'false');
                link.textContent = 'Показать контекст';
            } else {
                row.style.display = 'table-row';
                link.setAttribute('aria-expanded', 'true');
                link.textContent = 'Скрыть контекст';
            }
        });
        </script>
        <?php
    }
}
