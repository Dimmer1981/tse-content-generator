<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Admin\Pages;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Domain\Stats\StatsService;
use TSE\ContentGenerator\Domain\Tasks\TaskStatus;
use wpdb;

final class DashboardPage
{
    private StatsService $stats;
    private wpdb $db;
    private string $tasksTable;

    public function __construct(?StatsService $stats = null, ?wpdb $db = null)
    {
        global $wpdb;
        $this->stats = $stats instanceof StatsService ? $stats : new StatsService();
        $this->db = $db instanceof wpdb ? $db : $wpdb;
        $this->tasksTable = $this->db->prefix . TSE_CG_TABLE_TASKS;
    }

    public function register(): void
    {
        add_action('admin_post_tse_dashboard_retry_task', [$this, 'handleRetryTask']);
        add_action('admin_post_tse_dashboard_toggle_autopilot', [$this, 'handleToggleAutopilot']);
    }

    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Недостаточно прав.');
        }

        $counts = $this->stats->getTaskCounts();
        $stepCounts = $this->stats->getTaskCountsByStep();
        $series = $this->stats->getDailyCompletionSeries(14);
        $draftPool = $this->getDraftPoolStats();

        // Filter and pagination
        $statusFilter = isset($_GET['status_filter']) ? sanitize_text_field($_GET['status_filter']) : '';
        $paged = max(1, absint($_GET['paged'] ?? 1));
        $perPage = 30;
        $recentTasks = $this->getRecentTasks($perPage, $paged, $statusFilter);
        $totalTasks = $this->getTotalTaskCount($statusFilter);
        $totalPages = (int) ceil($totalTasks / $perPage);

        echo '<div class="wrap">';
        echo '<h1>TSE Генератор — Панель управления</h1>';

        // Success/error messages
        if (isset($_GET['tse_message'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(urldecode($_GET['tse_message'])) . '</p></div>';
        }

        // ===== STATUS BAR =====
        $this->renderStatusBar($draftPool);

        // ===== SUMMARY CARDS =====
        echo '<div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:20px;">';
        $this->card('Всего', (string) $counts['total'], '#2271b1');
        $this->card('В планировании', (string) $counts['planned'], '#2271b1');
        $this->card('В работе', (string) $counts['in_progress'], '#dba617');
        $this->card('Завершено', (string) $counts['completed'], '#00a32a');
        $this->card('Ошибки', (string) $counts['failed'], $counts['failed'] > 0 ? '#d63638' : '#646970');
        echo '</div>';

        // ===== QUICK ACTIONS =====
        $this->renderQuickActions();

        // ===== TASK QUEUE =====
        $this->renderTaskQueue($recentTasks, $stepCounts, $statusFilter, $paged, $totalPages, $totalTasks);

        // ===== 14-DAY STATS =====
        echo '<h2 style="margin-top:24px;">Статистика за 14 дней</h2>';
        echo '<table class="widefat fixed striped">';
        echo '<thead><tr><th>Дата</th><th>Завершено</th><th>Ошибки</th></tr></thead>';
        echo '<tbody>';

        if ($series === []) {
            echo '<tr><td colspan="3">Данных пока нет.</td></tr>';
        } else {
            foreach ($series as $row) {
                echo '<tr>';
                echo '<td>' . esc_html($row['date']) . '</td>';
                echo '<td>' . esc_html((string) $row['completed']) . '</td>';
                echo '<td>' . esc_html((string) $row['failed']) . '</td>';
                echo '</tr>';
            }
        }

        echo '</tbody></table>';
        echo '</div>';
    }

    private function renderStatusBar(array $draftPool): void
    {
        $autopilot = absint(get_option('tse_cg_auto_pilot', 0));
        $globalPause = absint(get_option('tse_cg_global_pause', 0));
        $isRunning = $autopilot === 1 && $globalPause === 0;

        $stateColor = $isRunning ? '#00a32a' : '#d63638';
        $stateLabel = $isRunning ? 'Активен' : 'Остановлен';

        echo '<div style="display:flex;align-items:center;gap:20px;flex-wrap:wrap;margin-bottom:20px;padding:16px;background:#fff;border:1px solid #dcdcde;border-radius:8px;">';

        // Left: Status indicator
        echo '<div style="display:flex;align-items:center;gap:8px;">';
        echo '<span style="display:inline-block;width:14px;height:14px;border-radius:50%;background:' . esc_attr($stateColor) . ';"></span>';
        echo '<strong style="font-size:14px;">' . esc_html($stateLabel) . '</strong>';
        if ($globalPause) {
            echo ' <span style="background:#fcf0f1;color:#8a2424;padding:2px 8px;border-radius:10px;font-size:11px;font-weight:600;">Экстренная пауза</span>';
        }
        echo '</div>';

        // Middle: Draft pool
        $percentage = $draftPool['limit'] > 0 ? (int) (($draftPool['current'] / $draftPool['limit']) * 100) : 0;
        $barColor = $percentage >= 90 ? '#d63638' : ($percentage >= 70 ? '#dba617' : '#00a32a');

        echo '<div style="flex:1;min-width:200px;">';
        echo '<div style="font-size:12px;color:#646970;margin-bottom:4px;">Пул черновиков: <strong>' . esc_html((string) $draftPool['current']) . ' / ' . esc_html((string) $draftPool['limit']) . '</strong></div>';
        echo '<div style="width:100%;height:8px;background:#f0f0f1;border-radius:4px;overflow:hidden;">';
        echo '<div style="width:' . esc_attr((string) min(100, $percentage)) . '%;height:100%;background:' . esc_attr($barColor) . ';transition:width 0.3s;"></div>';
        echo '</div>';
        echo '</div>';

        // Right: Autopilot toggle
        echo '<form action="' . esc_url(admin_url('admin-post.php')) . '" method="post" style="margin:0;">';
        echo '<input type="hidden" name="action" value="tse_dashboard_toggle_autopilot">';
        echo '<input type="hidden" name="new_value" value="' . ($autopilot ? '0' : '1') . '">';
        wp_nonce_field('tse_dashboard_toggle_autopilot_nonce');
        if ($autopilot) {
            echo '<button type="submit" class="button" style="background:#00a32a;border-color:#008a20;color:#fff;font-weight:600;">Автопилот: Вкл</button>';
        } else {
            echo '<button type="submit" class="button button-secondary" style="font-weight:600;">Автопилот: Выкл</button>';
        }
        echo '</form>';

        echo '</div>';
    }

    private function renderQuickActions(): void
    {
        echo '<div style="display:flex;gap:8px;flex-wrap:wrap;margin-bottom:20px;">';

        // Run orchestrator
        echo '<form action="' . esc_url(admin_url('admin-post.php')) . '" method="post" style="margin:0;">';
        echo '<input type="hidden" name="action" value="tse_run_orchestrator">';
        wp_nonce_field('tse_run_orchestrator_nonce');
        echo '<button type="submit" class="button button-primary button-small">Запустить оркестратор</button>';
        echo '</form>';

        // Create tasks
        echo '<form action="' . esc_url(admin_url('admin-post.php')) . '" method="post" style="margin:0;">';
        echo '<input type="hidden" name="action" value="tse_force_create_tasks">';
        wp_nonce_field('tse_force_create_tasks_nonce');
        echo '<button type="submit" class="button button-secondary button-small">Создать задачи</button>';
        echo '</form>';

        // Schedule drafts
        echo '<form action="' . esc_url(admin_url('admin-post.php')) . '" method="post" style="margin:0;">';
        echo '<input type="hidden" name="action" value="tse_schedule_drafts">';
        wp_nonce_field('tse_schedule_drafts_nonce');
        echo '<button type="submit" class="button button-secondary button-small">Запланировать черновики</button>';
        echo '</form>';

        echo '</div>';
    }

    /**
     * @param array<int, array<string,mixed>> $tasks
     * @param array<string,int> $stepCounts
     */
    private function renderTaskQueue(array $tasks, array $stepCounts, string $activeFilter, int $paged, int $totalPages, int $totalTasks): void
    {
        echo '<h2 style="margin-bottom:12px;">Очередь задач</h2>';

        // Filter tabs
        $baseUrl = admin_url('admin.php?page=tse-cg');
        $tabs = [
            '' => 'Все (' . $stepCounts['all'] . ')',
            'planning' => 'Планирование (' . $stepCounts['planning'] . ')',
            'content' => 'Контент (' . $stepCounts['content'] . ')',
            'image' => 'Изображения (' . $stepCounts['image'] . ')',
            'done' => 'Завершено (' . $stepCounts['done'] . ')',
            'failed' => 'Ошибки (' . $stepCounts['failed'] . ')',
        ];

        echo '<div style="margin-bottom:12px;border-bottom:1px solid #dcdcde;padding-bottom:8px;">';
        foreach ($tabs as $key => $label) {
            $isActive = $activeFilter === $key;
            $url = $key === '' ? $baseUrl : add_query_arg('status_filter', $key, $baseUrl);
            $style = $isActive
                ? 'font-weight:700;color:#1d2327;text-decoration:none;border-bottom:2px solid #2271b1;padding-bottom:6px;'
                : 'color:#2271b1;text-decoration:none;';
            echo '<a href="' . esc_url($url) . '" style="' . esc_attr($style) . 'margin-right:16px;font-size:13px;">' . esc_html($label) . '</a>';
        }
        echo '</div>';

        // Table
        echo '<table class="widefat fixed striped">';
        echo '<thead><tr>';
        echo '<th style="width:25%;">Ключевое слово</th>';
        echo '<th style="width:12%;">Статус</th>';
        echo '<th style="width:12%;">Этап</th>';
        echo '<th style="width:8%;">Качество</th>';
        echo '<th style="width:18%;">Пост</th>';
        echo '<th style="width:25%;">Действия</th>';
        echo '</tr></thead>';
        echo '<tbody>';

        if (empty($tasks)) {
            echo '<tr><td colspan="6">Задач пока нет.</td></tr>';
        } else {
            foreach ($tasks as $task) {
                $this->renderTaskRow($task);
            }
        }

        echo '</tbody></table>';

        // Pagination
        if ($totalPages > 1) {
            $paginationLinks = paginate_links([
                'base' => add_query_arg('paged', '%#%'),
                'format' => '',
                'current' => $paged,
                'total' => $totalPages,
                'prev_text' => '&laquo;',
                'next_text' => '&raquo;',
            ]);
            if ($paginationLinks) {
                echo '<div class="tablenav bottom"><div class="tablenav-pages">';
                echo '<span class="displaying-num">' . esc_html(sprintf('%d задач', $totalTasks)) . '</span>';
                echo '<span class="pagination-links">' . $paginationLinks . '</span>';
                echo '</div></div>';
            }
        }
    }

    /**
     * @param array<string,mixed> $task
     */
    private function renderTaskRow(array $task): void
    {
        $uuid = (string) ($task['task_uuid'] ?? '');
        $keyword = (string) ($task['keyword_text'] ?? '—');
        $status = (string) ($task['status'] ?? '');
        $stepCurrent = (string) ($task['step_current'] ?? '');
        $statusReason = (string) ($task['status_reason'] ?? '');
        $postId = (int) ($task['post_id'] ?? 0);
        $qualityScore = isset($task['ai_quality_score']) && $task['ai_quality_score'] !== null
            ? (int) $task['ai_quality_score']
            : null;

        echo '<tr>';

        // Keyword
        echo '<td><strong>' . esc_html($keyword) . '</strong></td>';

        // Status with colored dot
        $statusColor = $this->getStatusColor($status);
        $statusLabel = $this->getStatusLabel($status);
        echo '<td>';
        echo '<span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:' . esc_attr($statusColor) . ';margin-right:6px;vertical-align:middle;"></span>';
        echo '<span style="font-size:12px;">' . esc_html($statusLabel) . '</span>';
        echo '</td>';

        // Step with tooltip
        $stepLabel = $stepCurrent !== '' ? $stepCurrent : '—';
        if ($statusReason !== '') {
            echo '<td><span title="' . esc_attr($statusReason) . '" style="cursor:help;border-bottom:1px dotted #646970;font-size:12px;">' . esc_html($stepLabel) . '</span></td>';
        } else {
            echo '<td style="font-size:12px;">' . esc_html($stepLabel) . '</td>';
        }

        // Quality
        $dotHtml = '—';
        if ($qualityScore !== null) {
            $qColor = $qualityScore >= 85 ? '#00a32a' : ($qualityScore >= 60 ? '#dba617' : '#d63638');
            $dotHtml = '<span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:' . esc_attr($qColor) . ';margin-right:4px;" title="' . esc_attr((string) $qualityScore) . '"></span>' . esc_html((string) $qualityScore);
        }
        echo '<td>' . $dotHtml . '</td>';

        // Post link
        $postHtml = '—';
        if ($postId > 0) {
            $editUrl = get_edit_post_link($postId);
            if ($editUrl) {
                $postStatus = get_post_status($postId);
                $postHtml = '<a href="' . esc_url($editUrl) . '">#' . esc_html((string) $postId) . '</a>';
                if ($postStatus) {
                    $postHtml .= ' <span style="color:#646970;font-size:11px;">(' . esc_html($postStatus) . ')</span>';
                }
            }
        }
        echo '<td>' . $postHtml . '</td>';

        // Actions
        echo '<td>';
        $actions = [];
        if ($postId > 0) {
            $editUrl = get_edit_post_link($postId);
            if ($editUrl) {
                $actions[] = '<a href="' . esc_url($editUrl) . '" class="button button-small">Редакт.</a>';
            }
        }
        if ($uuid !== '') {
            $logsUrl = admin_url('admin.php?page=tse-cg-logs&task_uuid=' . urlencode($uuid));
            $actions[] = '<a href="' . esc_url($logsUrl) . '" class="button button-small">Логи</a>';
        }
        if ($status === 'failed' && $uuid !== '') {
            $actions[] = '<form action="' . esc_url(admin_url('admin-post.php')) . '" method="post" style="display:inline;margin:0;">'
                . '<input type="hidden" name="action" value="tse_dashboard_retry_task">'
                . '<input type="hidden" name="task_uuid" value="' . esc_attr($uuid) . '">'
                . wp_nonce_field('tse_dashboard_retry_task_nonce', '_wpnonce', true, false)
                . '<button type="submit" class="button button-small" style="color:#d63638;border-color:#d63638;">Повторить</button>'
                . '</form>';
        }
        echo implode(' ', $actions);
        echo '</td>';

        echo '</tr>';
    }

    private function getStatusColor(string $status): string
    {
        return match ($status) {
            'planning', 'chunking' => '#2271b1',
            'assemble', 'similarity' => '#dba617',
            'image' => '#8c6bcc',
            'finished', 'completed' => '#00a32a',
            'failed' => '#d63638',
            default => '#646970',
        };
    }

    private function getStatusLabel(string $status): string
    {
        return match ($status) {
            'planning' => 'Планирование',
            'chunking' => 'Чанкинг',
            'assemble' => 'Сборка',
            'image' => 'Изображения',
            'similarity' => 'Проверка',
            'finished' => 'Готов',
            'completed' => 'Опубликован',
            'failed' => 'Ошибка',
            default => $status,
        };
    }

    private function card(string $title, string $value, string $accentColor = '#2271b1'): void
    {
        echo '<div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:14px;min-width:140px;flex:1;box-shadow:0 1px 2px rgba(0,0,0,.04);border-top:3px solid ' . esc_attr($accentColor) . ';">';
        echo '<div style="font-size:12px;color:#646970;margin-bottom:4px;">' . esc_html($title) . '</div>';
        echo '<div style="font-size:26px;font-weight:800;line-height:1;">' . esc_html($value) . '</div>';
        echo '</div>';
    }

    /**
     * @return array{current:int, limit:int}
     */
    private function getDraftPoolStats(): array
    {
        $limit = absint(get_option('tse_cg_safety_buffer', 50));

        $current = (int) $this->db->get_var(
            "SELECT COUNT(DISTINCT t.post_id)
             FROM {$this->tasksTable} t
             INNER JOIN {$this->db->posts} p ON t.post_id = p.ID
             WHERE t.post_id IS NOT NULL
               AND t.post_id > 0
               AND p.post_status IN ('draft', 'pending')"
        );

        return ['current' => $current, 'limit' => $limit];
    }

    /**
     * @return array<int, array<string,mixed>>
     */
    private function getRecentTasks(int $perPage, int $page, string $statusFilter): array
    {
        $perPage = max(1, min(100, $perPage));
        $offset = ($page - 1) * $perPage;

        $where = $this->buildStatusFilterWhere($statusFilter);

        $sql = $this->db->prepare(
            "SELECT task_uuid, keyword_text, status, step_current, status_reason, post_id, ai_quality_score, created_at
             FROM {$this->tasksTable}
             {$where}
             ORDER BY created_at DESC
             LIMIT %d OFFSET %d",
            $perPage,
            $offset
        );

        $rows = $this->db->get_results($sql, ARRAY_A);
        return is_array($rows) ? $rows : [];
    }

    private function getTotalTaskCount(string $statusFilter): int
    {
        $where = $this->buildStatusFilterWhere($statusFilter);
        return (int) $this->db->get_var(
            "SELECT COUNT(*) FROM {$this->tasksTable} {$where}"
        );
    }

    private function buildStatusFilterWhere(string $statusFilter): string
    {
        return match ($statusFilter) {
            'planning' => "WHERE status IN ('planning', 'chunking')",
            'content' => "WHERE status IN ('assemble', 'similarity')",
            'image' => "WHERE status = 'image'",
            'done' => "WHERE status IN ('finished', 'completed')",
            'failed' => "WHERE status = 'failed'",
            default => '',
        };
    }

    public function handleRetryTask(): void
    {
        check_admin_referer('tse_dashboard_retry_task_nonce');

        if (!current_user_can('manage_options')) {
            wp_die('Недостаточно прав.');
        }

        $taskUuid = sanitize_text_field($_POST['task_uuid'] ?? '');
        if ($taskUuid === '') {
            wp_safe_redirect(add_query_arg('tse_message', urlencode('UUID задачи не указан.'), wp_get_referer()));
            exit;
        }

        $taskManager = new \TSE\ContentGenerator\Domain\Tasks\TaskManager($this->db);
        $reset = $taskManager->resetFailedTaskToPlanning($taskUuid, 'Ручной повтор из панели управления');

        if ($reset) {
            \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::enqueueStep(
                \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::HOOK_STEP_OUTLINE,
                $taskUuid,
                ''
            );
            $message = 'Задача ' . substr($taskUuid, 0, 8) . '... перезапущена.';
        } else {
            $message = 'Не удалось перезапустить задачу. Возможно, она не в статусе failed.';
        }

        wp_safe_redirect(add_query_arg('tse_message', urlencode($message), wp_get_referer()));
        exit;
    }

    public function handleToggleAutopilot(): void
    {
        check_admin_referer('tse_dashboard_toggle_autopilot_nonce');

        if (!current_user_can('manage_options')) {
            wp_die('Недостаточно прав.');
        }

        $newValue = absint($_POST['new_value'] ?? 0);
        update_option('tse_cg_auto_pilot', $newValue);

        $label = $newValue ? 'включен' : 'выключен';
        wp_safe_redirect(add_query_arg('tse_message', urlencode('Автопилот ' . $label . '.'), wp_get_referer()));
        exit;
    }
}
