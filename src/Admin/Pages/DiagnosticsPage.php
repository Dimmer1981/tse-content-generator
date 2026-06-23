<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Admin\Pages;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Infra\ActionScheduler\ActionSchedulerGuard;
use TSE\ContentGenerator\Infra\Mistral\MistralClient;
use TSE\ContentGenerator\Domain\Tasks\TaskStatus;
use TSE\ContentGenerator\Infra\ActionScheduler\Scheduler;

final class DiagnosticsPage
{
    public const PAGE_SLUG = 'tse-cg-diagnostics';

    private ActionSchedulerGuard $asGuard;
    private MistralClient $mistral;
    private \wpdb $db;

    public function __construct(
        ?ActionSchedulerGuard $asGuard = null,
        ?MistralClient $mistral = null,
        ?\wpdb $db = null
    ) {
        $this->asGuard = $asGuard instanceof ActionSchedulerGuard ? $asGuard : new ActionSchedulerGuard();
        $this->mistral = $mistral instanceof MistralClient ? $mistral : new MistralClient();

        global $wpdb;
        $this->db = $db instanceof \wpdb ? $db : $wpdb;
    }

    public function register(): void
    {
        add_action('admin_post_tse_force_create_tasks', function() {
            (new DiagnosticsPage())->handleForceCreateTasks();
        });

        add_action('admin_post_tse_run_orchestrator', function() {
            (new DiagnosticsPage())->handleRunOrchestrator();
        });

        add_action('admin_post_tse_cleanup_old_tasks', function() {
            (new DiagnosticsPage())->handleCleanupOldTasks();
        });

        add_action('admin_post_tse_pipeline_recovery', function() {
            (new DiagnosticsPage())->handlePipelineRecovery();
        });

        add_action('admin_post_tse_toggle_global_pause', function() {
            (new DiagnosticsPage())->handleToggleGlobalPause();
        });

        add_action('admin_post_tse_emergency_reset', function() {
            (new DiagnosticsPage())->handleEmergencyReset();
        });

        add_action('admin_post_tse_schedule_drafts', function() {
            (new DiagnosticsPage())->handleScheduleDrafts();
        });

        // AJAX handlers for diagnostic tools
        add_action('wp_ajax_tse_test_mistral_connection', [$this, 'handleTestMistralConnection']);
        add_action('wp_ajax_tse_run_first_task', [$this, 'handleRunFirstTask']);
        add_action('wp_ajax_tse_restore_planned_tasks', [$this, 'handleRestorePlannedTasks']);
    }

    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions.');
        }

        $system = $this->collectSystemStatus();
        $queue = $this->collectQueueStats();
        $errors = $this->collectRecentErrors(5);

        echo '<div class="wrap">';
        echo '<h1>TSE Генератор — Диагностика</h1>';

        if (isset($_GET['tse_message'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(urldecode($_GET['tse_message'])) . '</p></div>';
        }

        // Section 1: Статус системы
        echo '<h2>Статус системы</h2>';
        echo '<table class="widefat fixed striped">';
        echo '<tbody>';
        echo $this->rowStatus('Action Scheduler', $system['as_ok'], $system['as_message']);
        echo $this->rowStatus('Mistral API', $system['mistral_ok'], $system['mistral_message']);
        echo $this->rowStatus('Database Version', $system['db_ok'], $system['db_message']);
        echo '</tbody>';
        echo '</table>';

        // Section 2: Action Scheduler (merged queue stats + per-hook table)
        echo '<h2 style="margin-top:20px;">Action Scheduler</h2>';
        echo '<p>Общая статистика очереди задач и детализация по хукам пайплайна.</p>';

        echo '<table class="widefat fixed striped">';
        echo '<thead><tr><th>Метрика</th><th>Значение</th></tr></thead>';
        echo '<tbody>';
        echo '<tr><td>Ожидающие</td><td>' . esc_html((string) $queue['pending']) . '</td></tr>';
        echo '<tr><td>В работе</td><td>' . esc_html((string) $queue['in_progress']) . '</td></tr>';
        echo '<tr><td>Ошибки</td><td>' . esc_html((string) $queue['failed']) . '</td></tr>';
        echo '<tr><td>Примечание</td><td>' . esc_html($queue['note']) . '</td></tr>';
        echo '</tbody>';
        echo '</table>';

        $hooks = [
            'tse_cg_step_outline' => 'Outline Generation',
            'tse_cg_step_chunking' => 'Content Chunking',
            'tse_cg_step_assemble' => 'Content Assembly',
            'tse_cg_step_image' => 'Image Generation',
            'tse_cg_step_similarity' => 'Similarity Check',
            'tse_cg_step_publish' => 'Post Publishing'
        ];

        echo '<table class="wp-list-table widefat fixed striped" style="margin-top:15px;">';
        echo '<thead><tr><th>Шаг</th><th>Ожидающие</th><th>Ошибки</th><th>Всего</th></tr></thead>';
        echo '<tbody>';

        foreach ($hooks as $hook => $name) {
            $pending = $this->db->get_var($this->db->prepare(
                "SELECT COUNT(*) FROM {$this->db->prefix}actionscheduler_actions
                 WHERE hook = %s AND status = 'pending'",
                $hook
            ));

            $failed = $this->db->get_var($this->db->prepare(
                "SELECT COUNT(*) FROM {$this->db->prefix}actionscheduler_actions
                 WHERE hook = %s AND status = 'failed'",
                $hook
            ));

            $total = $this->db->get_var($this->db->prepare(
                "SELECT COUNT(*) FROM {$this->db->prefix}actionscheduler_actions
                 WHERE hook = %s",
                $hook
            ));

            echo '<tr>';
            echo '<td><strong>' . esc_html($name) . '</strong></td>';
            echo '<td>' . (int) $pending . '</td>';
            echo '<td>' . (int) $failed . '</td>';
            echo '<td>' . (int) $total . '</td>';
            echo '</tr>';
        }

        echo '</tbody>';
        echo '</table>';

        // Recent Errors
        echo '<h2 style="margin-top:20px;">Последние ошибки</h2>';
        if ($errors === []) {
            echo '<p>Ошибок не найдено.</p>';
        } else {
            echo '<table class="widefat fixed striped">';
            echo '<thead><tr><th>Время</th><th>Компонент</th><th>Действие</th><th>Сообщение</th><th>Задача UUID</th></tr></thead>';
            echo '<tbody>';

            foreach ($errors as $row) {
                echo '<tr>';
                echo '<td>' . esc_html((string) ($row['created_at'] ?? '')) . '</td>';
                echo '<td>' . esc_html((string) ($row['component'] ?? '')) . '</td>';
                echo '<td>' . esc_html((string) ($row['action'] ?? '')) . '</td>';
                echo '<td>' . esc_html((string) ($row['message'] ?? '')) . '</td>';
                echo '<td>' . esc_html((string) ($row['task_uuid'] ?? '')) . '</td>';
                echo '</tr>';
            }

            echo '</tbody>';
            echo '</table>';
        }

        // Section 3: Инструменты диагностики
        echo '<h2 style="margin-top:30px;">Инструменты диагностики</h2>';
        echo '<p>Инструменты для тестирования и отладки работы системы.</p>';

        echo '<div style="display:flex;gap:10px;margin-bottom:15px;flex-wrap:wrap;">';
        echo '<button type="button" id="tse-debug-test-connection" class="button button-secondary">Тест подключения Mistral API</button>';
        echo '<button type="button" id="tse-debug-run-first-task" class="button button-secondary">Запустить первую задачу</button>';
        echo '<button type="button" id="tse-debug-restore-plans" class="button button-secondary">Восстановить запланированные</button>';
        echo '</div>';

        echo '<div id="tse-debug-test-result" style="padding:15px;background:#f9f9f9;border:1px solid #ddd;border-radius:4px;min-height:50px;"></div>';

        // Section 4: Инструменты восстановления
        echo '<h2 style="margin-top:30px;">Инструменты восстановления</h2>';
        echo '<p>Ручные операции восстановления для устранения проблем в пайплайне.</p>';

        echo '<form action="' . esc_url(admin_url('admin-post.php')) . '" method="post">';
        echo '<input type="hidden" name="action" value="tse_pipeline_recovery">';
        wp_nonce_field('tse_pipeline_recovery_nonce');
        submit_button('Восстановить пайплайн', 'secondary', 'submit', false);
        echo '</form>';

        echo '<form action="' . esc_url(admin_url('admin-post.php')) . '" method="post" style="margin-top: 10px;">';
        echo '<input type="hidden" name="action" value="tse_force_create_tasks">';
        wp_nonce_field('tse_force_create_tasks_nonce');
        submit_button('Создать задачи из ключевых слов', 'secondary', 'submit', false);
        echo '</form>';

        echo '<form action="' . esc_url(admin_url('admin-post.php')) . '" method="post" style="margin-top: 10px;">';
        echo '<input type="hidden" name="action" value="tse_run_orchestrator">';
        wp_nonce_field('tse_run_orchestrator_nonce');
        submit_button('Запустить оркестратор', 'primary', 'submit', false);
        echo '</form>';

        echo '<form action="' . esc_url(admin_url('admin-post.php')) . '" method="post" style="margin-top: 10px;">';
        echo '<input type="hidden" name="action" value="tse_cleanup_old_tasks">';
        wp_nonce_field('tse_cleanup_old_tasks_nonce');
        submit_button('Очистить провальные задачи', 'secondary', 'submit', false);
        echo '</form>';

        echo '<form action="' . esc_url(admin_url('admin-post.php')) . '" method="post" style="margin-top: 10px;">';
        echo '<input type="hidden" name="action" value="tse_schedule_drafts">';
        wp_nonce_field('tse_schedule_drafts_nonce');
        submit_button('Запланировать черновики', 'secondary', 'submit', false);
        echo '</form>';

        // Section 5: Экстренное управление
        echo '<h2 style="margin-top:30px;color:#d63638;">Экстренное управление</h2>';
        echo '<p style="color:#d63638;font-weight:bold;">Используйте эти инструменты ТОЛЬКО при экстренных ситуациях или массовых сбоях!</p>';

        // Global Pause Toggle
        $isPaused = get_option('tse_cg_global_pause', 0);
        $pauseStatus = $isPaused ? 'ВОЗОБНОВИТЬ СИСТЕМУ' : 'ПРИОСТАНОВИТЬ СИСТЕМУ';
        $pauseClass = $isPaused ? 'button-primary' : 'button-secondary';
        $pauseStyle = $isPaused ? '' : 'background:#d63638;border-color:#b32d2e;color:#fff;';

        echo '<div style="padding:15px;background:#fef7f7;border:2px solid #d63638;border-radius:6px;margin-bottom:15px;">';
        echo '<h3 style="margin-top:0;color:#d63638;">Глобальная пауза системы</h3>';
        echo '<p>Немедленно приостановить/возобновить ВСЮ генерацию контента. Это остановит запуск новых задач, но позволит завершить текущие.</p>';

        echo '<form action="' . esc_url(admin_url('admin-post.php')) . '" method="post" style="display:inline;">';
        echo '<input type="hidden" name="action" value="tse_toggle_global_pause">';
        echo '<input type="hidden" name="pause_value" value="' . ($isPaused ? '0' : '1') . '">';
        wp_nonce_field('tse_toggle_global_pause_nonce');
        echo '<input type="submit" value="' . esc_attr($pauseStatus) . '" class="button ' . esc_attr($pauseClass) . '" style="' . esc_attr($pauseStyle) . 'font-weight:bold;padding:10px 20px;">';
        echo '</form>';

        echo '<p style="margin:10px 0 0 0;font-size:12px;color:#666;">';
        echo 'Текущий статус: <strong>' . ($isPaused ? 'ПРИОСТАНОВЛЕНА' : 'РАБОТАЕТ') . '</strong>';
        echo '</p>';
        echo '</div>';

        // Emergency Reset
        echo '<div style="padding:15px;background:#fef7f7;border:2px solid #d63638;border-radius:6px;">';
        echo '<h3 style="margin-top:0;color:#d63638;">Экстренный сброс</h3>';
        echo '<p>ОПАСНО: Это отменит ВСЕ ожидающие задачи и сбросит систему. Используйте только в крайнем случае!</p>';

        echo '<form action="' . esc_url(admin_url('admin-post.php')) . '" method="post">';
        echo '<input type="hidden" name="action" value="tse_emergency_reset">';
        wp_nonce_field('tse_emergency_reset_nonce');
        echo '<input type="submit" value="ЭКСТРЕННЫЙ СБРОС - ОТМЕНИТЬ ВСЕ ЗАДАЧИ" class="button" style="background:#b32d2e;border-color:#8b2222;color:#fff;font-weight:bold;padding:10px 20px;" onclick="return confirm(\'ВНИМАНИЕ: Это отменит ВСЕ ожидающие задачи и сбросит систему. Вы абсолютно уверены?\');">';
        echo '</form>';
        echo '</div>';

        echo '</div>';

        // Render diagnostic tools JavaScript
        $this->renderDiagnosticToolsScript();
    }

    /**
     * @return array{as_ok:bool, as_message:string, mistral_ok:bool, mistral_message:string, db_ok:bool, db_message:string}
     */
    private function collectSystemStatus(): array
    {
        $asOk = $this->asGuard->is_active();
        $asMsg = $asOk ? 'OK' : 'Action Scheduler is not active (missing as_enqueue_async_action).';

        // Check dual key setup (tse_cg_mistral_key_1, _2) instead of legacy key
        $key1 = trim((string) get_option('tse_cg_mistral_key_1', ''));
        $key2 = trim((string) get_option('tse_cg_mistral_key_2', ''));
        $legacyKey = trim((string) get_option('tse_cg_mistral_key', ''));

        if ($key1 === '' && $key2 === '' && $legacyKey === '') {
            $mOk = false;
            $mMsg = 'Missing Mistral API key (tse_cg_mistral_key_1/2 or legacy tse_cg_mistral_key).';
        } else {
            $mOk = true;
            $mMsg = 'API key configured - connection should work.';
        }

        $current = (string) get_option('tse_db_version', '');
        $expected = $this->getExpectedDbVersion();

        if ($expected === '') {
            $dbOk = $current !== '';
            $dbMsg = $current !== ''
                ? ('Current: ' . $current . ' (expected version constant not defined)')
                : 'tse_db_version option is missing (expected version constant not defined).';
        } else {
            $dbOk = $current === $expected;
            $dbMsg = 'Current: ' . ($current !== '' ? $current : '(missing)') . ', Expected: ' . $expected;
        }

        return [
            'as_ok' => $asOk,
            'as_message' => $asMsg,
            'mistral_ok' => $mOk,
            'mistral_message' => $mMsg,
            'db_ok' => $dbOk,
            'db_message' => $dbMsg,
        ];
    }

    /**
     * Queue counts via ActionScheduler_Store if available.
     *
     * @return array{pending:int, in_progress:int, failed:int, note:string}
     */
    private function collectQueueStats(): array
    {
        if (!$this->asGuard->is_active()) {
            return [
                'pending' => 0,
                'in_progress' => 0,
                'failed' => 0,
                'note' => 'Action Scheduler inactive.',
            ];
        }

        if (!class_exists('ActionScheduler_Store')) {
            return [
                'pending' => 0,
                'in_progress' => 0,
                'failed' => 0,
                'note' => 'ActionScheduler_Store class not found.',
            ];
        }

        $store = \ActionScheduler_Store::instance();

        $pending = 0;
        $inProgress = 0;
        $failed = 0;

        if (method_exists($store, 'get_status_count')) {
            $pending = (int) $store->get_status_count('pending');
            $inProgress = (int) $store->get_status_count('in-progress');
            $failed = (int) $store->get_status_count('failed');
        }

        return [
            'pending' => $pending,
            'in_progress' => $inProgress,
            'failed' => $failed,
            'note' => 'Counts are global Action Scheduler store totals.',
        ];
    }

    /**
     * @return array<int, array<string,mixed>>
     */
    private function collectRecentErrors(int $limit): array
    {
        $limit = max(1, min(50, $limit));

        $table = $this->db->prefix . TSE_CG_TABLE_LOGS;

        $sql = $this->db->prepare(
            "SELECT created_at, component, event_type as action, message, task_uuid
             FROM {$table}
             WHERE level = %s
             ORDER BY id DESC
             LIMIT %d",
            'error',
            $limit
        );

        $rows = $this->db->get_results($sql, ARRAY_A);
        if (!is_array($rows)) {
            return [];
        }

        return $rows;
    }

    private function rowStatus(string $label, bool $ok, string $message): string
    {
        $badge = $ok
            ? '<span style="display:inline-block;padding:2px 8px;border-radius:12px;background:#e6f6ea;color:#006505;font-weight:700;">OK</span>'
            : '<span style="display:inline-block;padding:2px 8px;border-radius:12px;background:#fcf0f1;color:#8a2424;font-weight:700;">FAIL</span>';

        $html = '<tr>';
        $html .= '<td style="width:220px;"><strong>' . esc_html($label) . '</strong></td>';
        $html .= '<td style="width:90px;">' . $badge . '</td>';
        $html .= '<td>' . esc_html($message) . '</td>';
        $html .= '</tr>';

        return $html;
    }

    /**
     * Expected DB version should be a code constant.
     * If not defined, return empty string (page will still render).
     */
    private function getExpectedDbVersion(): string
    {
        if (defined('TSE_CG_DB_VERSION')) {
            $v = (string) TSE_CG_DB_VERSION;
            return trim($v);
        }

        if (defined('TSE_DB_VERSION')) {
            $v = (string) TSE_DB_VERSION;
            return trim($v);
        }

        return '';
    }

    private function getDiagnosticApiKey(): string
    {
        $key1 = trim((string) get_option('tse_cg_mistral_key_1', ''));
        if ($key1 !== '') {
            return $key1;
        }

        $key2 = trim((string) get_option('tse_cg_mistral_key_2', ''));
        if ($key2 !== '') {
            return $key2;
        }

        $legacyKey = trim((string) get_option('tse_cg_mistral_key', ''));
        return $legacyKey;
    }

    /**
     * @param array<string,mixed> $args
     * @return array{ok:bool, statusCode:int, body:string, error:string}
     */
    private function executeMistralRequest(string $method, string $url, string $apiKey, array $args): array
    {
        $args['headers'] = $args['headers'] ?? [];
        $args['headers']['Authorization'] = 'Bearer ' . $apiKey;
        $args['headers']['Content-Type'] = 'application/json';
        $args['timeout'] = $args['timeout'] ?? 30;

        $response = $method === 'GET' ? wp_remote_get($url, $args) : wp_remote_post($url, $args);

        if (is_wp_error($response)) {
            return [
                'ok' => false,
                'statusCode' => 0,
                'body' => '',
                'error' => $response->get_error_message(),
            ];
        }

        $statusCode = wp_remote_retrieve_response_code($response);
        $body = wp_remote_retrieve_body($response);

        return [
            'ok' => $statusCode >= 200 && $statusCode < 300,
            'statusCode' => $statusCode,
            'body' => $body,
            'error' => '',
        ];
    }

    private function truncateBodySnippet(string $body, int $limit = 300): string
    {
        if (strlen($body) <= $limit) {
            return $body;
        }

        return substr($body, 0, $limit) . '... (truncated)';
    }

    public function handleTestMistralConnection(): void
    {
        check_ajax_referer('tse_debug_tools', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Forbidden']);
            return;
        }

        $apiKey = $this->getDiagnosticApiKey();
        if ($apiKey === '') {
            wp_send_json_error(['message' => 'No Mistral API key configured']);
            return;
        }

        $results = [];

        // Test 1: GET /v1/models
        $modelsResult = $this->executeMistralRequest(
            'GET',
            'https://api.mistral.ai/v1/models',
            $apiKey,
            []
        );

        $results[] = [
            'request' => 'GET /v1/models',
            'ok' => $modelsResult['ok'],
            'statusCode' => $modelsResult['statusCode'],
            'body' => $this->truncateBodySnippet($modelsResult['body']),
            'error' => $modelsResult['error'],
        ];

        // Test 2: POST /v1/chat/completions
        $chatPayload = [
            'model' => 'mistral-small-latest',
            'messages' => [
                ['role' => 'user', 'content' => 'Test connection. Reply OK.']
            ],
            'max_tokens' => 10,
        ];

        $chatResult = $this->executeMistralRequest(
            'POST',
            'https://api.mistral.ai/v1/chat/completions',
            $apiKey,
            ['body' => wp_json_encode($chatPayload)]
        );

        $results[] = [
            'request' => 'POST /v1/chat/completions',
            'ok' => $chatResult['ok'],
            'statusCode' => $chatResult['statusCode'],
            'body' => $this->truncateBodySnippet($chatResult['body']),
            'error' => $chatResult['error'],
        ];

        wp_send_json_success(['results' => $results]);
    }

    public function handleRunFirstTask(): void
    {
        check_ajax_referer('tse_debug_tools', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Forbidden']);
            return;
        }

        $tasksTable = $this->db->prefix . TSE_CG_TABLE_TASKS;
        $task = $this->db->get_row(
            $this->db->prepare(
                "SELECT task_uuid, keyword_text FROM {$tasksTable} WHERE status = %s LIMIT 1",
                TaskStatus::PLANNING
            ),
            ARRAY_A
        );

        if ($task === null) {
            wp_send_json_error(['message' => 'No PLANNING tasks found']);
            return;
        }

        $taskUuid = $task['task_uuid'] ?? '';
        $keyword = $task['keyword_text'] ?? '';

        if ($taskUuid === '') {
            wp_send_json_error(['message' => 'Task UUID is empty']);
            return;
        }

        Scheduler::enqueueStep(Scheduler::HOOK_STEP_OUTLINE, $taskUuid, $keyword);

        wp_send_json_success(['message' => 'First PLANNING task enqueued for outline step', 'task_uuid' => $taskUuid]);
    }

    public function handleRestorePlannedTasks(): void
    {
        check_ajax_referer('tse_debug_tools', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Forbidden']);
            return;
        }

        $tasksTable = $this->db->prefix . TSE_CG_TABLE_TASKS;

        // Count total PLANNING tasks for reporting
        $totalPlanning = (int) $this->db->get_var(
            $this->db->prepare(
                "SELECT COUNT(*) FROM {$tasksTable} WHERE status = %s",
                TaskStatus::PLANNING
            )
        );

        if ($totalPlanning === 0) {
            wp_send_json_error(['message' => 'No PLANNING tasks found']);
            return;
        }

        // Respect max_concurrent: only schedule 1 outline step now,
        // the orchestrator chain will pick up the rest as each task completes.
        // This prevents API rate-limit failures from scheduling all at once.
        // Option: tse_cg_safety_buffer_limit (registered in SettingsPage as "Макс. параллельных задач")
        $maxConcurrent = max(1, absint(get_option('tse_cg_safety_buffer_limit', 1)));

        // Count currently active tasks (not finished, failed, or planning).
        // CRITICAL FIX: Apply stale timeout (45 min) matching OrchestratorService.
        // Without this, stuck tasks permanently block the slot and show
        // "All N concurrent slots are in use" even when nothing is running.
        $staleThreshold = gmdate('Y-m-d H:i:s', time() - (45 * 60));

        $activeCount = (int) $this->db->get_var(
            $this->db->prepare(
                "SELECT COUNT(*) FROM {$tasksTable}
                 WHERE status NOT IN ('finished', 'failed', 'planning')
                 AND updated_at > %s",
                $staleThreshold
            )
        );

        $slotsAvailable = max(0, $maxConcurrent - $activeCount);

        if ($slotsAvailable <= 0) {
            wp_send_json_success([
                'message' => "All {$maxConcurrent} concurrent slots are in use. {$totalPlanning} PLANNING tasks will be picked up automatically as active tasks complete.",
                'restored' => 0,
            ]);
            return;
        }

        // Schedule only as many tasks as we have available slots
        $planningTasks = $this->db->get_results(
            $this->db->prepare(
                "SELECT task_uuid, keyword_text FROM {$tasksTable}
                 WHERE status = %s
                 ORDER BY created_at ASC
                 LIMIT %d",
                TaskStatus::PLANNING,
                $slotsAvailable
            ),
            ARRAY_A
        );

        $restored = 0;
        foreach ($planningTasks as $task) {
            $taskUuid = $task['task_uuid'] ?? '';
            if ($taskUuid === '') {
                continue;
            }

            $keyword = $task['keyword_text'] ?? '';
            Scheduler::enqueueStep(Scheduler::HOOK_STEP_OUTLINE, $taskUuid, $keyword);
            $restored++;
        }

        // Also trigger orchestrator chain so remaining tasks get picked up automatically
        Scheduler::enqueueOrchestratorTick();

        $remaining = $totalPlanning - $restored;
        $message = "Enqueued {$restored} PLANNING tasks to Action Scheduler (max_concurrent={$maxConcurrent}).";
        if ($remaining > 0) {
            $message .= " Remaining {$remaining} tasks will start automatically as each task completes.";
        }

        wp_send_json_success(['message' => $message, 'restored' => $restored]);
    }

    private function renderDiagnosticToolsScript(): void
    {
        $ajaxUrl = admin_url('admin-ajax.php');
        $nonce = wp_create_nonce('tse_debug_tools');

        echo "<script>
        jQuery(document).ready(function($) {
            function escapeHtml(text) {
                var map = {
                    '&': '&amp;',
                    '<': '&lt;',
                    '>': '&gt;',
                    '\"': '&quot;',
                    \"'\": '&#039;'
                };
                return String(text).replace(/[&<>\"']/g, function(m) { return map[m]; });
            }

            function renderRequestResult(result) {
                var html = '<div style=\"margin-bottom:10px;padding:10px;border:1px solid #ccc;border-radius:4px;background:#fff;\">';
                html += '<strong>' + escapeHtml(result.request) + '</strong><br>';
                html += '<span style=\"color:' + (result.ok ? 'green' : 'red') + ';\">Status: ' + result.statusCode + ' ' + (result.ok ? 'OK' : 'FAILED') + '</span><br>';

                if (result.error) {
                    html += '<span style=\"color:red;\">Error: ' + escapeHtml(result.error) + '</span><br>';
                }

                if (result.body) {
                    html += '<details style=\"margin-top:5px;\"><summary>Response body</summary>';
                    html += '<pre style=\"background:#f5f5f5;padding:10px;overflow:auto;max-height:200px;\">' + escapeHtml(result.body) + '</pre>';
                    html += '</details>';
                }

                html += '</div>';
                return html;
            }

            $('#tse-debug-test-connection').on('click', function() {
                var btn = $(this);
                var resultDiv = $('#tse-debug-test-result');

                btn.prop('disabled', true).text('Testing...');
                resultDiv.html('<p>Testing Mistral API connection...</p>');

                $.post('" . esc_js($ajaxUrl) . "', {
                    action: 'tse_test_mistral_connection',
                    nonce: '" . esc_js($nonce) . "'
                }, function(response) {
                    btn.prop('disabled', false).text('Тест подключения Mistral API');

                    if (response.success && response.data.results) {
                        var html = '<h3 style=\"margin-top:0;\">Connection Test Results</h3>';
                        response.data.results.forEach(function(result) {
                            html += renderRequestResult(result);
                        });
                        resultDiv.html(html);
                    } else {
                        resultDiv.html('<div style=\"color:red;\">Error: ' + escapeHtml(response.data.message || 'Unknown error') + '</div>');
                    }
                }).fail(function(xhr) {
                    btn.prop('disabled', false).text('Тест подключения Mistral API');
                    resultDiv.html('<div style=\"color:red;\">AJAX request failed: ' + escapeHtml(xhr.statusText) + '</div>');
                });
            });

            $('#tse-debug-run-first-task').on('click', function() {
                var btn = $(this);
                var resultDiv = $('#tse-debug-test-result');

                btn.prop('disabled', true).text('Running...');
                resultDiv.html('<p>Starting first PLANNING task...</p>');

                $.post('" . esc_js($ajaxUrl) . "', {
                    action: 'tse_run_first_task',
                    nonce: '" . esc_js($nonce) . "'
                }, function(response) {
                    btn.prop('disabled', false).text('Запустить первую задачу');

                    if (response.success) {
                        resultDiv.html('<div style=\"color:green;padding:10px;background:#e6f6ea;border:1px solid #00a32a;border-radius:4px;\">' + escapeHtml(response.data.message) + '<br>Task UUID: ' + escapeHtml(response.data.task_uuid || 'N/A') + '</div>');
                    } else {
                        resultDiv.html('<div style=\"color:red;padding:10px;background:#fcf0f1;border:1px solid #d63638;border-radius:4px;\">Error: ' + escapeHtml(response.data.message || 'Unknown error') + '</div>');
                    }
                }).fail(function(xhr) {
                    btn.prop('disabled', false).text('Запустить первую задачу');
                    resultDiv.html('<div style=\"color:red;\">AJAX request failed: ' + escapeHtml(xhr.statusText) + '</div>');
                });
            });

            $('#tse-debug-restore-plans').on('click', function() {
                var btn = $(this);
                var resultDiv = $('#tse-debug-test-result');

                btn.prop('disabled', true).text('Restoring...');
                resultDiv.html('<p>Restoring PLANNING tasks to Action Scheduler...</p>');

                $.post('" . esc_js($ajaxUrl) . "', {
                    action: 'tse_restore_planned_tasks',
                    nonce: '" . esc_js($nonce) . "'
                }, function(response) {
                    btn.prop('disabled', false).text('Восстановить запланированные');

                    if (response.success) {
                        resultDiv.html('<div style=\"color:green;padding:10px;background:#e6f6ea;border:1px solid #00a32a;border-radius:4px;\">' + escapeHtml(response.data.message) + '<br>Restored: ' + response.data.restored + '</div>');
                    } else {
                        resultDiv.html('<div style=\"color:red;padding:10px;background:#fcf0f1;border:1px solid #d63638;border-radius:4px;\">Error: ' + escapeHtml(response.data.message || 'Unknown error') + '</div>');
                    }
                }).fail(function(xhr) {
                    btn.prop('disabled', false).text('Восстановить запланированные');
                    resultDiv.html('<div style=\"color:red;\">AJAX request failed: ' + escapeHtml(xhr.statusText) + '</div>');
                });
            });
        });
        </script>";
    }

    public function handleForceCreateTasks(): void
    {
        if (!isset($_POST['_wpnonce']) || !wp_verify_nonce($_POST['_wpnonce'], 'tse_force_create_tasks_nonce')) {
            wp_die('Security check failed.');
        }

        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions.');
        }

        $message = $this->forceCreateTasksFromNewKeywords();

        wp_safe_redirect(add_query_arg('tse_message', urlencode($message), wp_get_referer()));
        exit;
    }

    public function handleRunOrchestrator(): void
    {
        if (!isset($_POST['_wpnonce']) || !wp_verify_nonce($_POST['_wpnonce'], 'tse_run_orchestrator_nonce')) {
            wp_die('Security check failed.');
        }

        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions.');
        }

        try {
            // Manual induction mode - create tasks from new keywords AND resume existing tasks
            $taskManager = new \TSE\ContentGenerator\Domain\Tasks\TaskManager($this->db);
            $keywordsTable = $this->db->prefix . TSE_CG_TABLE_KEYWORDS;
            $tasksTable = $this->db->prefix . TSE_CG_TABLE_TASKS;

            // Get up to 5 new keywords
            $newKeywords = $this->db->get_results(
                "SELECT keyword_text, category_hint_id FROM {$keywordsTable} WHERE status = 'new' LIMIT 5",
                ARRAY_A
            );

            // Get up to 5 active tasks to resume (not failed) - FSM-compliant
            $activeTasks = $this->db->get_results(
                "SELECT task_uuid, keyword_text, status, step_current FROM {$tasksTable}
                 WHERE status IN ('planning','chunking','assemble','image','similarity','finished')
                 AND status != 'failed'
                 LIMIT 5",
                ARRAY_A
            );

            // Get up to 5 failed tasks to reset
            $failedTasks = $this->db->get_results(
                "SELECT task_uuid, keyword_text, step_current FROM {$tasksTable} WHERE status = 'failed' LIMIT 5",
                ARRAY_A
            );

            $tasksCreated = 0;
            $tasksResumed = 0;
            $tasksReset = 0;

            // Process new keywords
            if (is_array($newKeywords)) {
                foreach ($newKeywords as $keyword) {
                    $keywordText = $keyword['keyword_text'] ?? '';
                    $categoryId = (int) ($keyword['category_hint_id'] ?? 0);

                    if (!empty($keywordText)) {
                        $taskUuid = $taskManager->createTaskFromKeyword($keywordText, $categoryId);
                        if (!empty($taskUuid)) {
                            // Проверяем статус перед enqueue
                            $task = $taskManager->getTaskByUuid($taskUuid);
                            if ($task && ($task['status'] ?? '') === TaskStatus::PLANNING) {
                                \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::enqueueStep(
                                    \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::HOOK_STEP_OUTLINE,
                                    $taskUuid,
                                    $keywordText
                                );
                                $tasksCreated++;
                            } else {
                                error_log("TSE: Task {$taskUuid} already past planning status, skipping enqueue");
                            }
                        }
                    }
                }
            }

            // Resume active tasks based on FSM status
            if (is_array($activeTasks)) {
                foreach ($activeTasks as $task) {
                    $taskUuid = $task['task_uuid'] ?? '';
                    $status = (string) ($task['status'] ?? '');
                    $stepCurrent = (string) ($task['step_current'] ?? '');

                    if (empty($taskUuid)) {
                        continue;
                    }

                    // Determine resume hook based on FSM status (not step_current)
                    $hook = $this->getResumeHookByStatus($status);

                    if ($hook !== null) {
                        // Дополнительная проверка статуса перед enqueue
                        if (in_array($status, [TaskStatus::PLANNING, TaskStatus::CHUNKING, TaskStatus::ASSEMBLE, TaskStatus::IMAGE, TaskStatus::SIMILARITY], true)) {
                            $keyword = $task['keyword_text'] ?? '';
                            \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::enqueueStep($hook, $taskUuid, $keyword);

                            $this->logManualInduction($taskUuid, $status, $hook, 'MANUAL_INDUCTION_ENQUEUED');
                            $tasksResumed++;
                        } else {
                            error_log("TSE: Task {$taskUuid} has status '{$status}', skipping manual induction");
                        }
                    } else {
                        $this->logManualInduction($taskUuid, $status, null, 'MANUAL_INDUCTION_SKIPPED_UNKNOWN_STATUS');
                    }
                }
            }

            // Reset failed tasks and enqueue outline using same logic
            if (is_array($failedTasks)) {
                foreach ($failedTasks as $task) {
                    $taskUuid = $task['task_uuid'] ?? '';

                    if (!empty($taskUuid)) {
                        // Reset failed task to planning
                        $reset = $taskManager->resetFailedTaskToPlanning($taskUuid, 'Manual induction reset');
                        if ($reset) {
                            $tasksReset++;

                            // After reset, status=planning, so use getResumeHookByStatus
                            $hook = $this->getResumeHookByStatus('planning');

                            if ($hook !== null) {
                                $keyword = $task['keyword_text'] ?? '';
                                \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::enqueueStep($hook, $taskUuid, $keyword);

                                $this->logManualInduction($taskUuid, 'planning', $hook, 'MANUAL_INDUCTION_RESET_AND_ENQUEUED');
                            }
                        }
                    }
                }
            }

            $message = "Manual induction completed. Created {$tasksCreated} new tasks, resumed {$tasksResumed} active tasks, reset {$tasksReset} failed tasks. Check Action Scheduler for pending steps.";
        } catch (\Exception $e) {
            $message = 'Error in manual induction: ' . $e->getMessage();
        }

        wp_safe_redirect(add_query_arg('tse_message', urlencode($message), wp_get_referer()));
        exit;
    }

    /**
     * Get resume hook by FSM status (not "next step", but "current step handler")
     */
    private function getResumeHookByStatus(string $status): ?string
    {
        // Handle empty/null status as planning
        if ($status === '' || $status === '0') {
            $status = 'planning';
        }

        switch ($status) {
            case 'planning':
                return \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::HOOK_STEP_OUTLINE;
            case 'chunking':
                return \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::HOOK_STEP_CHUNKING;
            case 'assemble':
                return \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::HOOK_STEP_ASSEMBLE;
            case 'image':
                return \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::HOOK_STEP_IMAGE;
            case 'similarity':
                return \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::HOOK_STEP_SIMILARITY;
            case 'finished':
                return \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::HOOK_STEP_PUBLISH;
            default:
                // Unknown status - nothing to enqueue
                return null;
        }
    }

    /**
     * Log manual induction actions
     */
    private function logManualInduction(string $taskUuid, string $stepCurrent, ?string $hook, string $event): void
    {
        $logger = new \TSE\ContentGenerator\Infra\Logger();

        $context = [
            'task_uuid' => $taskUuid,
            'step_current' => $stepCurrent
        ];

        if ($hook !== null) {
            $context['hook'] = $hook;
        }

        $message = match ($event) {
            'MANUAL_INDUCTION_ENQUEUED' => "Task resumed and enqueued for next step",
            'MANUAL_INDUCTION_SKIPPED_COMPLETED' => "Task skipped - already completed",
            'MANUAL_INDUCTION_RESET_AND_ENQUEUED' => "Failed task reset and enqueued",
            default => "Manual induction action performed"
        };

        $logger->debug('diagnostics', $event, $message, $context);
    }

    private function forceCreateTasksFromNewKeywords(): string
    {
        $debugMessages = [];
        $keywordsTable = $this->db->prefix . 'tse_keywords';

        $keywords = $this->db->get_results("SELECT id, keyword_text, category_hint_id FROM {$keywordsTable} WHERE status = 'new' ORDER BY id ASC LIMIT 5");

        if (empty($keywords)) {
            $debugMessages[] = 'No new keywords found to process.';
            return implode('<br>', $debugMessages);
        }

        $taskManager = new \TSE\ContentGenerator\Domain\Tasks\TaskManager($this->db);
        $count = 0;

        foreach ($keywords as $kw) {
            $categoryId = !empty($kw->category_hint_id) ? (int) $kw->category_hint_id : 1;

            try {
                $taskUuid = $taskManager->createTask((int) $kw->id, (string) $kw->keyword_text, $categoryId);

                if ($taskUuid) {
                    // Проверяем статус перед enqueue
                    $task = $taskManager->getTaskByUuid($taskUuid);
                    if ($task && ($task['status'] ?? '') === TaskStatus::PLANNING) {
                        \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::enqueueStep(
                            \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::HOOK_STEP_OUTLINE,
                            $taskUuid,
                            (string) $kw->keyword_text
                        );
                        $count++;
                    } else {
                        error_log("TSE: Task {$taskUuid} already past planning status, skipping enqueue in forceCreateTasks");
                    }
                }

            } catch (\Exception $e) {
                $debugMessages[] = 'Exception creating task: ' . $e->getMessage();
                continue;
            }
        }

        $debugMessages[] = "Successfully created {$count} tasks from new keywords.";
        return implode('<br>', $debugMessages);
    }

    public function handleCleanupOldTasks(): void
    {
        check_admin_referer('tse_cleanup_old_tasks_nonce');

        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized access');
        }

        global $wpdb;
        $tasksTable = $wpdb->prefix . 'tse_tasks';

        // Сначала получаем статистику до очистки
        $beforeStats = $wpdb->get_results("
            SELECT status, COUNT(*) as count
            FROM {$tasksTable}
            GROUP BY status
        ", ARRAY_A);

        // Удаляем все failed задачи
        $deletedCount = $wpdb->query("
            DELETE FROM {$tasksTable}
            WHERE status = 'failed'
        ");

        // Получаем статистику после очистки
        $afterStats = $wpdb->get_results("
            SELECT status, COUNT(*) as count
            FROM {$tasksTable}
            GROUP BY status
        ", ARRAY_A);

        // Формируем сообщение
        $message = "Cleanup completed. Deleted {$deletedCount} failed tasks.";

        // Добавляем статистику для информации
        $message .= "<br><br><strong>Before cleanup:</strong><br>";
        foreach ($beforeStats as $stat) {
            $message .= "- {$stat['status']}: {$stat['count']}<br>";
        }

        $message .= "<br><strong>After cleanup:</strong><br>";
        foreach ($afterStats as $stat) {
            $message .= "- {$stat['status']}: {$stat['count']}<br>";
        }

        // Перенаправляем обратно с сообщением
        wp_safe_redirect(add_query_arg('tse_message', urlencode($message), wp_get_referer()));
        exit;
    }

    public function handlePipelineRecovery(): void
    {
        check_admin_referer('tse_pipeline_recovery_nonce');

        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized access');
        }

        try {
            $taskManager = new \TSE\ContentGenerator\Domain\Tasks\TaskManager($this->db);

            // Run proper pipeline recovery based on step_last_completed
            $resumedCount = $taskManager->resumeFailedTasksByLastCompleted(50);

            $message = "Pipeline recovery completed. Resumed {$resumedCount} failed tasks. Check Action Scheduler for pending steps.";
        } catch (\Exception $e) {
            $message = 'Error in pipeline recovery: ' . $e->getMessage();
        }

        wp_safe_redirect(add_query_arg('tse_message', urlencode($message), wp_get_referer()));
        exit;
    }

    public function handleToggleGlobalPause(): void
    {
        check_admin_referer('tse_toggle_global_pause_nonce');

        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized access');
        }

        $pauseValue = (int) ($_POST['pause_value'] ?? 0);
        update_option('tse_cg_global_pause', $pauseValue);

        $status = $pauseValue ? 'PAUSED' : 'RESUMED';
        $message = "Global system status: {$status}. New tasks will " . ($pauseValue ? 'NOT start' : 'start normally');

        wp_safe_redirect(add_query_arg('tse_message', urlencode($message), wp_get_referer()));
        exit;
    }

    public function handleEmergencyReset(): void
    {
        check_admin_referer('tse_emergency_reset_nonce');

        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized access');
        }

        global $wpdb;

        try {
            // Cancel all pending TSE actions
            $cancelled = $wpdb->query(
                "UPDATE {$wpdb->prefix}actionscheduler_actions
                 SET status = 'cancelled'
                 WHERE hook LIKE 'tse_cg_%' AND status = 'pending'"
            );

            // Reset all stuck tasks to planning
            $reset = $wpdb->query(
                "UPDATE {$wpdb->prefix}tse_tasks
                 SET status = 'planning', step_current = 'planning', updated_at = NOW()
                 WHERE status IN ('chunking', 'assemble', 'image', 'similarity')"
            );

            // Clear global pause
            update_option('tse_cg_global_pause', 0);

            $message = "EMERGENCY RESET COMPLETED: Cancelled {$cancelled} actions, reset {$reset} tasks. System is now clean.";
        } catch (\Exception $e) {
            $message = 'Error during emergency reset: ' . $e->getMessage();
        }

        wp_safe_redirect(add_query_arg('tse_message', urlencode($message), wp_get_referer()));
        exit;
    }

    public function handleScheduleDrafts(): void
    {
        check_admin_referer('tse_schedule_drafts_nonce');

        if (!current_user_can('manage_options')) {
            wp_die('Unauthorized access');
        }

        try {
            $logger = new \TSE\ContentGenerator\Infra\Logger();
            $draftScheduler = new \TSE\ContentGenerator\Domain\Publishing\DraftScheduler($logger);

            $result = $draftScheduler->runManually();

            $message = sprintf(
                'Draft scheduling completed. Scheduled: %d, Failed: %d, Total processed: %d',
                $result['scheduled'],
                $result['failed'],
                $result['total']
            );
        } catch (\Exception $e) {
            $message = 'Error scheduling drafts: ' . $e->getMessage();
        }

        wp_safe_redirect(add_query_arg('tse_message', urlencode($message), wp_get_referer()));
        exit;
    }
}
