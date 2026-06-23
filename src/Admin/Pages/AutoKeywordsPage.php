<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Admin\Pages;

defined('ABSPATH') || exit;

use wpdb;
use TSE\ContentGenerator\Features\AutoKeywords\AutoKeywordService;

/**
 * Admin page for Auto-Keywords discovery and management.
 */
final class AutoKeywordsPage
{
    public const PAGE_SLUG = 'tse-auto-keywords';

    private wpdb $db;
    private string $autoTable;
    private ?AutoKeywordService $service = null;

    public function __construct(?wpdb $db = null)
    {
        if ($db instanceof wpdb) {
            $this->db = $db;
        } else {
            global $wpdb;
            $this->db = $wpdb;
        }
        $this->autoTable = $this->db->prefix . TSE_CG_TABLE_AUTO_KEYWORDS;
    }

    /**
     * Lazy-load the service only when needed (not on every admin page load).
     */
    private function getService(): AutoKeywordService
    {
        if ($this->service === null) {
            $this->service = new AutoKeywordService($this->db);
        }
        return $this->service;
    }

    public function register(): void
    {
        add_action('admin_init', [$this, 'handleActions']);
        add_action('wp_ajax_tse_auto_kw_start_batch', [$this, 'ajaxStartBatch']);
        add_action('wp_ajax_tse_auto_kw_progress', [$this, 'ajaxGetProgress']);
        add_action('wp_ajax_tse_auto_kw_save_settings', [$this, 'ajaxSaveSettings']);
        add_action('wp_ajax_tse_auto_kw_stop_batch', [$this, 'ajaxStopBatch']);
        add_action('wp_ajax_tse_auto_kw_stop_all', [$this, 'ajaxStopAll']);
    }

    /**
     * Handle bulk actions (form POST).
     */
    public function handleActions(): void
    {
        if (!isset($_REQUEST['page']) || $_REQUEST['page'] !== self::PAGE_SLUG) {
            return;
        }

        if (!current_user_can('manage_options')) {
            return;
        }

        $action = isset($_REQUEST['tse_bulk_action']) ? sanitize_text_field($_REQUEST['tse_bulk_action']) : '';
        if ($action === '' && isset($_REQUEST['tse_bulk_action2'])) {
            $action = sanitize_text_field($_REQUEST['tse_bulk_action2']);
        }

        if ($action === '') {
            return;
        }

        check_admin_referer('tse_auto_kw_bulk', 'tse_auto_kw_nonce');

        $ids = isset($_REQUEST['auto_kw']) ? array_map('intval', (array) $_REQUEST['auto_kw']) : [];
        if (empty($ids)) {
            return;
        }

        $message = '';

        switch ($action) {
            case 'approve':
                $count = $this->getService()->updateStatus($ids, 'approved');
                $message = sprintf('Одобрено: %d', $count);
                break;

            case 'reject':
                $count = $this->getService()->updateStatus($ids, 'rejected');
                $message = sprintf('Отклонено: %d', $count);
                break;

            case 'transfer':
                $result = $this->getService()->transferToMainKeywords($ids);
                $message = sprintf('Перенесено: %d', $result['transferred']);
                if ($result['duplicates'] > 0) {
                    $message .= sprintf(', дублей: %d', $result['duplicates']);
                }
                break;

            case 'delete':
                $count = $this->getService()->deleteKeywords($ids);
                $message = sprintf('Удалено: %d', $count);
                break;
        }

        if ($message !== '') {
            wp_safe_redirect(add_query_arg([
                'page' => self::PAGE_SLUG,
                'tse_msg' => urlencode($message),
            ], admin_url('admin.php')));
            exit;
        }
    }

    /**
     * AJAX: Start a new batch.
     */
    public function ajaxStartBatch(): void
    {
        check_ajax_referer('tse_auto_kw_action', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions']);
            return;
        }

        $useCategories = !empty($_POST['use_categories']);
        $manualSeeds = isset($_POST['manual_seeds']) ? sanitize_textarea_field($_POST['manual_seeds']) : '';
        $categoryIds = isset($_POST['category_ids']) ? array_map('intval', (array) $_POST['category_ids']) : [];

        $seedLines = array_filter(array_map('trim', explode("\n", $manualSeeds)));

        // startBatch() is lightweight: collects seeds, stores them, schedules first step via AS
        $batchUuid = $this->getService()->startBatch('manual', $categoryIds, $seedLines, $useCategories);

        wp_send_json_success([
            'message' => 'Batch started',
            'batch_uuid' => $batchUuid,
            'async' => function_exists('as_schedule_single_action'),
        ]);
    }

    /**
     * AJAX: Get batch progress.
     */
    public function ajaxGetProgress(): void
    {
        check_ajax_referer('tse_auto_kw_action', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions']);
            return;
        }

        $batchUuid = $this->getService()->getRunningBatchUuid();
        if ($batchUuid === null) {
            wp_send_json_success(['running' => false]);
            return;
        }

        $progress = $this->getService()->getProgress($batchUuid);
        wp_send_json_success([
            'running' => true,
            'batch_uuid' => $batchUuid,
            'progress' => $progress,
        ]);
    }

    /**
     * AJAX: Save settings.
     */
    public function ajaxSaveSettings(): void
    {
        check_ajax_referer('tse_auto_kw_action', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions']);
            return;
        }

        $limitPerCategory = isset($_POST['limit_per_category'])
            ? max(1, min(500, (int) $_POST['limit_per_category']))
            : 50;

        $serpProvider = isset($_POST['serp_provider'])
            ? sanitize_text_field($_POST['serp_provider'])
            : 'disabled';

        $serperKey = isset($_POST['serper_api_key'])
            ? sanitize_text_field($_POST['serper_api_key'])
            : '';

        $serpapiKey = isset($_POST['serpapi_api_key'])
            ? sanitize_text_field($_POST['serpapi_api_key'])
            : '';

        $cronDaily = !empty($_POST['cron_daily']);
        $cronQueueEmpty = !empty($_POST['cron_queue_empty']);

        update_option('tse_cg_auto_kw_limit_per_category', $limitPerCategory);
        update_option('tse_cg_serp_provider', $serpProvider);
        if ($serperKey !== '') {
            update_option('tse_cg_serper_api_key', $serperKey);
        }
        if ($serpapiKey !== '') {
            update_option('tse_cg_serpapi_api_key', $serpapiKey);
        }
        update_option('tse_cg_auto_kw_cron_daily', $cronDaily ? '1' : '0');
        update_option('tse_cg_auto_kw_cron_queue_empty', $cronQueueEmpty ? '1' : '0');

        wp_send_json_success(['message' => 'Settings saved']);
    }

    /**
     * AJAX: Stop the current running batch.
     */
    public function ajaxStopBatch(): void
    {
        check_ajax_referer('tse_auto_kw_action', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions']);
            return;
        }

        $batchUuid = isset($_POST['batch_uuid']) ? sanitize_text_field($_POST['batch_uuid']) : '';
        if ($batchUuid === '') {
            // Stop the currently running one
            $batchUuid = $this->getService()->getRunningBatchUuid();
        }

        if ($batchUuid === null || $batchUuid === '') {
            wp_send_json_success(['message' => 'No running batch']);
            return;
        }

        $this->getService()->stopBatch($batchUuid);
        wp_send_json_success(['message' => 'Batch stopped', 'batch_uuid' => $batchUuid]);
    }

    /**
     * AJAX: Stop all running batches.
     */
    public function ajaxStopAll(): void
    {
        check_ajax_referer('tse_auto_kw_action', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions']);
            return;
        }

        $count = $this->getService()->stopAllBatches();
        wp_send_json_success(['message' => sprintf('Stopped %d batches', $count), 'count' => $count]);
    }

    /**
     * Render the admin page.
     */
    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions.');
        }

        // Get filter params
        $statusFilter = isset($_GET['status_filter']) ? sanitize_text_field($_GET['status_filter']) : '';
        $categoryFilter = isset($_GET['category_filter']) ? (int) $_GET['category_filter'] : 0;
        $kgrFilter = isset($_GET['kgr_filter']) ? sanitize_text_field($_GET['kgr_filter']) : '';
        $sourceFilter = isset($_GET['source_filter']) ? sanitize_text_field($_GET['source_filter']) : '';
        $orderby = isset($_GET['orderby']) ? sanitize_text_field($_GET['orderby']) : 'roi_score';
        $order = isset($_GET['order']) && strtolower($_GET['order']) === 'asc' ? 'ASC' : 'DESC';
        $paged = isset($_GET['paged']) ? max(1, (int) $_GET['paged']) : 1;
        $perPage = 50;

        $counts = $this->getService()->getCounts();
        $lastBatch = $this->getService()->getBatches(1);
        $runningUuid = $this->getService()->getRunningBatchUuid();
        $nonce = wp_create_nonce('tse_auto_kw_action');
        $bulkNonce = wp_create_nonce('tse_auto_kw_bulk');

        // Build query
        $where = [];
        $whereArgs = [];

        if ($statusFilter !== '') {
            $where[] = 'ak.status = %s';
            $whereArgs[] = $statusFilter;
        }
        if ($categoryFilter > 0) {
            $where[] = 'ak.category_id = %d';
            $whereArgs[] = $categoryFilter;
        }
        if ($kgrFilter === 'good') {
            $where[] = 'ak.kgr_score < 0.25';
        } elseif ($kgrFilter === 'medium') {
            $where[] = 'ak.kgr_score >= 0.25 AND ak.kgr_score <= 0.5';
        } elseif ($kgrFilter === 'bad') {
            $where[] = 'ak.kgr_score > 0.5';
        }
        if ($sourceFilter !== '') {
            $where[] = 'ak.suggest_source = %s';
            $whereArgs[] = $sourceFilter;
        }

        $whereClause = !empty($where) ? 'WHERE ' . implode(' AND ', $where) : '';

        // Allowed order columns
        $allowedOrderby = ['roi_score', 'difficulty_score', 'kgr_score', 'word_count', 'search_volume', 'allintitle_count', 'created_at'];
        if (!in_array($orderby, $allowedOrderby, true)) {
            $orderby = 'roi_score';
        }

        $offset = ($paged - 1) * $perPage;

        // Count total
        $countSql = "SELECT COUNT(*) FROM {$this->autoTable} ak {$whereClause}";
        if (!empty($whereArgs)) {
            $totalItems = (int) $this->db->get_var($this->db->prepare($countSql, ...$whereArgs));
        } else {
            $totalItems = (int) $this->db->get_var($countSql);
        }
        $totalPages = (int) ceil($totalItems / $perPage);

        // Get items
        $sql = "SELECT ak.*, t.name AS category_name
                FROM {$this->autoTable} ak
                LEFT JOIN {$this->db->terms} t ON ak.category_id = t.term_id
                {$whereClause}
                ORDER BY ak.{$orderby} {$order}
                LIMIT {$perPage} OFFSET {$offset}";

        if (!empty($whereArgs)) {
            $items = $this->db->get_results($this->db->prepare($sql, ...$whereArgs));
        } else {
            $items = $this->db->get_results($sql);
        }
        $items = is_array($items) ? $items : [];

        // Group by category for collapsible display
        $grouped = [];
        foreach ($items as $item) {
            $catName = $item->category_name ?? 'Без категории';
            $grouped[$catName][] = $item;
        }

        // Get categories for filter dropdown
        $categories = get_terms(['taxonomy' => 'category', 'hide_empty' => false, 'orderby' => 'name']);
        if (is_wp_error($categories)) {
            $categories = [];
        }

        // Settings values
        $limitPerCategory = (int) get_option('tse_cg_auto_kw_limit_per_category', 50);
        $serpProvider = (string) get_option('tse_cg_serp_provider', 'disabled');
        $serperKey = (string) get_option('tse_cg_serper_api_key', '');
        $serpapiKey = (string) get_option('tse_cg_serpapi_api_key', '');
        $cronDaily = get_option('tse_cg_auto_kw_cron_daily', '0') === '1';
        $cronQueueEmpty = get_option('tse_cg_auto_kw_cron_queue_empty', '0') === '1';

        // Render page
        echo '<div class="wrap">';
        echo '<h1>Авто-ключи</h1>';

        // Success message
        if (isset($_GET['tse_msg'])) {
            echo '<div class="notice notice-success is-dismissible"><p>' . esc_html(urldecode($_GET['tse_msg'])) . '</p></div>';
        }

        // Control panel
        $this->renderControlPanel($runningUuid, $lastBatch, $counts, $nonce, $serpProvider);

        // Filters
        $this->renderFilters($statusFilter, $categoryFilter, $kgrFilter, $sourceFilter, $categories);

        // Table with bulk actions
        echo '<form method="post" id="tse-auto-kw-form">';
        echo '<input type="hidden" name="page" value="' . esc_attr(self::PAGE_SLUG) . '">';
        echo '<input type="hidden" name="tse_auto_kw_nonce" value="' . esc_attr($bulkNonce) . '">';

        // Bulk actions top
        $this->renderBulkActions('tse_bulk_action');

        // Table
        $this->renderTable($grouped, $orderby, $order);

        // Bulk actions bottom
        $this->renderBulkActions('tse_bulk_action2');

        echo '</form>';

        // Pagination
        $this->renderPagination($paged, $totalPages, $totalItems);

        // Modals
        $this->renderStartBatchModal($categories, $nonce);
        $this->renderSettingsModal($limitPerCategory, $serpProvider, $serperKey, $serpapiKey, $cronDaily, $cronQueueEmpty, $nonce);
        $this->renderBatchHistoryModal($nonce);

        // JS
        $this->renderScript($nonce);

        echo '</div>';
    }

    private function renderControlPanel(?string $runningUuid, array $lastBatch, array $counts, string $nonce, string $serpProvider = 'disabled'): void
    {
        $providerLabels = [
            'disabled' => ['Отключено', '#646970'],
            'serper' => ['Serper.dev', '#00a32a'],
            'serpapi' => ['SerpApi', '#00a32a'],
        ];
        $providerLabel = $providerLabels[$serpProvider][0] ?? 'Отключено';
        $providerColor = $providerLabels[$serpProvider][1] ?? '#646970';

        echo '<div style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:16px;margin-bottom:20px;">';
        $isRunning = $runningUuid !== null;

        echo '<div style="display:flex;gap:10px;align-items:center;margin-bottom:12px;">';
        // All three buttons always in DOM, JS controls visibility
        echo '<button type="button" class="button button-primary" id="tse-akw-start-btn" style="' . ($isRunning ? 'display:none' : '') . '">Начать подбор</button>';
        echo '<button type="button" class="button" style="color:#d63638;border-color:#d63638;' . ($isRunning ? '' : 'display:none') . '" id="tse-akw-stop-btn">Остановить</button>';
        echo '<button type="button" class="button" id="tse-akw-settings-btn">Настройки</button>';
        echo '<button type="button" class="button" id="tse-akw-history-btn">История батчей</button>';
        echo '<span style="margin-left:auto;font-size:12px;padding:3px 10px;border-radius:12px;border:1px solid ' . $providerColor . ';color:' . $providerColor . ';">SERP: <strong>' . esc_html($providerLabel) . '</strong></span>';
        echo '</div>';

        // Status line
        echo '<div style="font-size:13px;color:#646970;">';
        echo '<span id="tse-akw-status-running" style="color:#00a32a;font-weight:600;' . ($isRunning ? '' : 'display:none;') . '">Подбор запущен <span id="tse-akw-progress-text"></span></span>';
        echo '<span id="tse-akw-status-idle" style="' . ($isRunning ? 'display:none;' : '') . '">Ожидание</span>';
        echo ' | ';
        echo 'Всего: <strong>' . esc_html((string) $counts['total']) . '</strong>';
        echo ' | Необработанные: <strong>' . esc_html((string) $counts['pending']) . '</strong>';
        echo ' | Одобренные: <strong>' . esc_html((string) $counts['approved']) . '</strong>';
        echo ' | Отклоненные: <strong>' . esc_html((string) $counts['rejected']) . '</strong>';

        if (!empty($lastBatch)) {
            $batch = $lastBatch[0];
            $statusIcon = $batch->status === 'completed' ? '&#10003;' : ($batch->status === 'failed' ? '&#10007;' : '&#8987;');
            $statusColor = $batch->status === 'completed' ? '#00a32a' : ($batch->status === 'failed' ? '#d63638' : '#dba617');
            echo ' | Последний: <span style="color:' . $statusColor . ';">' . $statusIcon . '</span> ' . esc_html($batch->started_at);
            echo ' (#' . esc_html(substr($batch->batch_uuid, 0, 8)) . ')';
            if ($batch->status === 'failed' && !empty($batch->error_message)) {
                echo ' <span style="color:#d63638;" title="' . esc_attr($batch->error_message) . '">&#9888;</span>';
            }
        }
        echo '</div>';

        // Progress bar (hidden by default)
        echo '<div id="tse-akw-progress-bar" style="display:none;margin-top:10px;">';
        echo '<div style="background:#dcdcde;border-radius:4px;height:24px;overflow:hidden;position:relative;">';
        echo '<div id="tse-akw-progress-fill" style="background:#2271b1;height:100%;width:0%;transition:width 0.3s;border-radius:4px;"></div>';
        echo '<span id="tse-akw-progress-label" style="position:absolute;top:0;left:0;right:0;text-align:center;line-height:24px;font-size:12px;font-weight:600;color:#1d2327;"></span>';
        echo '</div>';
        echo '<div id="tse-akw-progress-stats" style="font-size:12px;color:#646970;margin-top:4px;"></div>';
        echo '</div>';

        echo '</div>';
    }

    private function renderFilters(string $status, int $category, string $kgr, string $source, array $categories): void
    {
        $baseUrl = admin_url('admin.php?page=' . self::PAGE_SLUG);

        echo '<div style="display:flex;gap:10px;margin-bottom:16px;flex-wrap:wrap;">';

        // Status filter
        echo '<select onchange="window.location=this.value">';
        echo '<option value="' . esc_url($baseUrl) . '"' . ($status === '' ? ' selected' : '') . '>Все статусы</option>';
        echo '<option value="' . esc_url(add_query_arg('status_filter', 'pending', $baseUrl)) . '"' . ($status === 'pending' ? ' selected' : '') . '>Необработанные</option>';
        echo '<option value="' . esc_url(add_query_arg('status_filter', 'approved', $baseUrl)) . '"' . ($status === 'approved' ? ' selected' : '') . '>Одобренные</option>';
        echo '<option value="' . esc_url(add_query_arg('status_filter', 'rejected', $baseUrl)) . '"' . ($status === 'rejected' ? ' selected' : '') . '>Отклоненные</option>';
        echo '</select>';

        // Category filter
        echo '<select onchange="window.location=this.value">';
        echo '<option value="' . esc_url($baseUrl) . '">Все категории</option>';
        foreach ($categories as $cat) {
            $url = add_query_arg('category_filter', $cat->term_id, $baseUrl);
            $selected = $category === (int) $cat->term_id ? ' selected' : '';
            echo '<option value="' . esc_url($url) . '"' . $selected . '>' . esc_html($cat->name) . '</option>';
        }
        echo '</select>';

        // KGR filter
        echo '<select onchange="window.location=this.value">';
        echo '<option value="' . esc_url($baseUrl) . '"' . ($kgr === '' ? ' selected' : '') . '>Все KGR</option>';
        echo '<option value="' . esc_url(add_query_arg('kgr_filter', 'good', $baseUrl)) . '"' . ($kgr === 'good' ? ' selected' : '') . '>Отличные (&lt;0.25)</option>';
        echo '<option value="' . esc_url(add_query_arg('kgr_filter', 'medium', $baseUrl)) . '"' . ($kgr === 'medium' ? ' selected' : '') . '>Хорошие (0.25-0.5)</option>';
        echo '<option value="' . esc_url(add_query_arg('kgr_filter', 'bad', $baseUrl)) . '"' . ($kgr === 'bad' ? ' selected' : '') . '>Плохие (&gt;0.5)</option>';
        echo '</select>';

        // Source filter
        echo '<select onchange="window.location=this.value">';
        echo '<option value="' . esc_url($baseUrl) . '"' . ($source === '' ? ' selected' : '') . '>Все источники</option>';
        echo '<option value="' . esc_url(add_query_arg('source_filter', 'google', $baseUrl)) . '"' . ($source === 'google' ? ' selected' : '') . '>Google</option>';
        echo '<option value="' . esc_url(add_query_arg('source_filter', 'yandex', $baseUrl)) . '"' . ($source === 'yandex' ? ' selected' : '') . '>Yandex</option>';
        echo '</select>';

        echo '</div>';
    }

    private function renderBulkActions(string $name): void
    {
        echo '<div style="display:flex;gap:8px;align-items:center;margin-bottom:8px;">';
        echo '<select name="' . esc_attr($name) . '">';
        echo '<option value="">Действия</option>';
        echo '<option value="approve">Одобрить</option>';
        echo '<option value="reject">Отклонить</option>';
        echo '<option value="transfer">Перенести в Новые ключи</option>';
        echo '<option value="delete">Удалить</option>';
        echo '</select>';
        echo '<button type="submit" class="button">Применить</button>';
        echo '</div>';
    }

    /**
     * @param array<string, array<int, object>> $grouped
     */
    private function renderTable(array $grouped, string $orderby, string $order): void
    {
        $baseUrl = admin_url('admin.php?page=' . self::PAGE_SLUG);

        echo '<table class="wp-list-table widefat fixed striped" id="tse-auto-kw-table">';
        echo '<thead><tr>';
        echo '<td class="manage-column column-cb check-column"><input type="checkbox" id="tse-akw-check-all"></td>';
        echo '<th>' . $this->sortableHeader('Ключевое слово', 'keyword_text', $orderby, $order, $baseUrl) . '</th>';
        echo '<th style="width:60px;">' . $this->sortableHeader('Объем', 'search_volume', $orderby, $order, $baseUrl) . '</th>';
        echo '<th style="width:60px;">' . $this->sortableHeader('Allin', 'allintitle_count', $orderby, $order, $baseUrl) . '</th>';
        echo '<th style="width:60px;">' . $this->sortableHeader('KGR', 'kgr_score', $orderby, $order, $baseUrl) . '</th>';
        echo '<th style="width:50px;">' . $this->sortableHeader('Слов', 'word_count', $orderby, $order, $baseUrl) . '</th>';
        echo '<th style="width:60px;">' . $this->sortableHeader('Слож', 'difficulty_score', $orderby, $order, $baseUrl) . '</th>';
        echo '<th style="width:60px;">' . $this->sortableHeader('ROI', 'roi_score', $orderby, $order, $baseUrl) . '</th>';
        echo '</tr></thead>';

        echo '<tbody>';

        if (empty($grouped)) {
            echo '<tr><td colspan="8" style="text-align:center;padding:20px;color:#646970;">Нет данных. Запустите подбор ключевых слов.</td></tr>';
        }

        foreach ($grouped as $categoryName => $items) {
            // Category group header
            echo '<tr class="tse-akw-cat-header" style="background:#f0f0f1;cursor:pointer;" data-cat="' . esc_attr($categoryName) . '">';
            echo '<td colspan="8" style="font-weight:600;padding:8px 10px;">';
            echo '<span class="tse-akw-cat-toggle dashicons dashicons-arrow-down-alt2" style="vertical-align:middle;"></span> ';
            echo esc_html($categoryName) . ' (' . count($items) . ')';
            echo '</td></tr>';

            foreach ($items as $item) {
                $rowClass = '';
                $rowStyle = '';
                if ($item->status === 'approved') {
                    $rowStyle = 'background:#f0f0f0;color:#646970;';
                } elseif ($item->status === 'rejected') {
                    $rowStyle = 'background:#f0f0f0;color:#646970;text-decoration:line-through;';
                }

                echo '<tr class="tse-akw-row" data-cat="' . esc_attr($categoryName) . '" style="' . esc_attr($rowStyle) . '">';
                echo '<th class="check-column"><input type="checkbox" name="auto_kw[]" value="' . esc_attr((string) $item->id) . '"></th>';

                // Keyword cell (2 lines)
                echo '<td>';
                echo '<strong>' . esc_html($item->keyword_text) . '</strong><br>';
                echo '<span style="font-size:11px;color:#646970;">';
                echo 'Seed: ' . esc_html($item->seed_keyword ?? '-');
                echo ' | ' . esc_html(ucfirst($item->suggest_source ?? '-'));
                echo ' | ' . esc_html($item->created_at ?? '');
                echo '</span>';
                echo '</td>';

                // Volume
                echo '<td>' . ($item->search_volume !== null ? esc_html((string) $item->search_volume) : '<span style="color:#ccc;">-</span>') . '</td>';

                // Allintitle
                echo '<td>' . ($item->allintitle_count !== null ? esc_html((string) $item->allintitle_count) : '<span style="color:#ccc;">-</span>') . '</td>';

                // KGR with color
                echo '<td>';
                if ($item->kgr_score !== null) {
                    $kgr = (float) $item->kgr_score;
                    $kgrColor = $kgr < 0.25 ? '#00a32a' : ($kgr <= 0.5 ? '#dba617' : '#d63638');
                    echo '<span style="color:' . $kgrColor . ';font-weight:600;">' . esc_html(number_format($kgr, 2)) . '</span>';
                } else {
                    echo '<span style="color:#ccc;">-</span>';
                }
                echo '</td>';

                // Word count
                echo '<td>' . esc_html((string) $item->word_count) . '</td>';

                // Difficulty with color
                $diff = (int) $item->difficulty_score;
                $diffColor = $diff < 30 ? '#00a32a' : ($diff <= 60 ? '#dba617' : '#d63638');
                echo '<td><span style="color:' . $diffColor . ';font-weight:600;">' . esc_html((string) $diff) . '</span></td>';

                // ROI
                echo '<td>';
                if ($item->roi_score !== null) {
                    echo '<strong>' . esc_html(number_format((float) $item->roi_score, 1)) . '</strong>';
                } else {
                    echo '<span style="color:#ccc;">-</span>';
                }
                echo '</td>';

                echo '</tr>';
            }
        }

        echo '</tbody></table>';
    }

    private function sortableHeader(string $label, string $column, string $currentOrderby, string $currentOrder, string $baseUrl): string
    {
        $newOrder = ($currentOrderby === $column && $currentOrder === 'DESC') ? 'asc' : 'desc';
        $url = add_query_arg(['orderby' => $column, 'order' => $newOrder], $baseUrl);
        $arrow = '';
        if ($currentOrderby === $column) {
            $arrow = $currentOrder === 'ASC' ? ' &uarr;' : ' &darr;';
        }
        return '<a href="' . esc_url($url) . '" style="text-decoration:none;">' . esc_html($label) . $arrow . '</a>';
    }

    private function renderPagination(int $paged, int $totalPages, int $totalItems): void
    {
        if ($totalPages <= 1) {
            return;
        }

        $baseUrl = admin_url('admin.php?page=' . self::PAGE_SLUG);
        echo '<div class="tablenav bottom"><div class="tablenav-pages">';
        echo '<span class="displaying-num">' . sprintf('%d элементов', $totalItems) . '</span>';
        echo '<span class="pagination-links">';

        if ($paged > 1) {
            echo '<a class="prev-page button" href="' . esc_url(add_query_arg('paged', $paged - 1, $baseUrl)) . '">&lsaquo;</a> ';
        }
        echo '<span class="paging-input">' . $paged . ' из ' . $totalPages . '</span>';
        if ($paged < $totalPages) {
            echo ' <a class="next-page button" href="' . esc_url(add_query_arg('paged', $paged + 1, $baseUrl)) . '">&rsaquo;</a>';
        }

        echo '</span></div></div>';
    }

    private function renderStartBatchModal(array $categories, string $nonce): void
    {
        echo '<div id="tse-akw-start-modal" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.5);z-index:100000;">';
        echo '<div style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);background:#fff;padding:24px;border-radius:8px;width:480px;max-width:90%;">';
        echo '<h2 style="margin-top:0;">Начать подбор ключевых слов</h2>';

        echo '<div style="margin-bottom:12px;">';
        echo '<label><input type="checkbox" id="tse-akw-use-cats" checked> Использовать категории как seed</label>';
        echo '</div>';

        echo '<div style="margin-bottom:12px;">';
        echo '<label>Свои seed-фразы (по одной на строку):</label>';
        echo '<textarea id="tse-akw-manual-seeds" rows="4" class="large-text" placeholder="фундамент&#10;крыша"></textarea>';
        echo '</div>';

        echo '<div style="margin-bottom:16px;">';
        echo '<label>Только категории:</label>';
        echo '<select id="tse-akw-cat-select" multiple style="width:100%;min-height:80px;">';
        foreach ($categories as $cat) {
            echo '<option value="' . esc_attr((string) $cat->term_id) . '">' . esc_html($cat->name) . '</option>';
        }
        echo '</select>';
        echo '<p class="description">Оставьте пустым для всех категорий.</p>';
        echo '</div>';

        echo '<div style="display:flex;gap:10px;justify-content:flex-end;">';
        echo '<button type="button" class="button" onclick="document.getElementById(\'tse-akw-start-modal\').style.display=\'none\'">Отмена</button>';
        echo '<button type="button" class="button button-primary" id="tse-akw-run-btn">Запустить</button>';
        echo '</div>';

        echo '</div></div>';
    }

    private function renderSettingsModal(int $limitPerCategory, string $serpProvider, string $serperKey, string $serpapiKey, bool $cronDaily, bool $cronQueueEmpty, string $nonce): void
    {
        $serperMasked = $serperKey !== '' ? substr($serperKey, 0, 6) . str_repeat('*', max(0, strlen($serperKey) - 10)) . substr($serperKey, -4) : '';
        $serpapiMasked = $serpapiKey !== '' ? substr($serpapiKey, 0, 6) . str_repeat('*', max(0, strlen($serpapiKey) - 10)) . substr($serpapiKey, -4) : '';

        echo '<div id="tse-akw-settings-modal" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.5);z-index:100000;">';
        echo '<div style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);background:#fff;padding:24px;border-radius:8px;width:520px;max-width:90%;">';
        echo '<h2 style="margin-top:0;">Настройки авто-ключей</h2>';

        echo '<div style="margin-bottom:12px;">';
        echo '<label>Лимит ключевиков на категорию:</label>';
        echo '<input type="number" id="tse-akw-limit" value="' . esc_attr((string) $limitPerCategory) . '" min="1" max="500" class="small-text">';
        echo '</div>';

        echo '<div style="margin-bottom:12px;">';
        echo '<label><input type="checkbox" id="tse-akw-cron-daily"' . ($cronDaily ? ' checked' : '') . '> Ежедневный запуск (02:00)</label>';
        echo '</div>';

        echo '<div style="margin-bottom:12px;">';
        echo '<label><input type="checkbox" id="tse-akw-cron-queue"' . ($cronQueueEmpty ? ' checked' : '') . '> Запуск при пустой очереди</label>';
        echo '</div>';

        // --- SERP API section ---
        echo '<fieldset style="border:1px solid #dcdcde;border-radius:6px;padding:14px;margin-bottom:16px;">';
        echo '<legend style="font-weight:600;padding:0 6px;">SERP API (allintitle)</legend>';

        echo '<div style="margin-bottom:10px;">';
        echo '<label style="font-weight:500;">Активный провайдер:</label><br>';
        echo '<label style="margin-right:16px;cursor:pointer;"><input type="radio" name="tse-akw-serp-provider" value="disabled"' . ($serpProvider === 'disabled' ? ' checked' : '') . '> Отключено</label>';
        echo '<label style="margin-right:16px;cursor:pointer;"><input type="radio" name="tse-akw-serp-provider" value="serper"' . ($serpProvider === 'serper' ? ' checked' : '') . '> Serper.dev</label>';
        echo '<label style="cursor:pointer;"><input type="radio" name="tse-akw-serp-provider" value="serpapi"' . ($serpProvider === 'serpapi' ? ' checked' : '') . '> SerpApi</label>';
        echo '</div>';

        // Serper.dev key
        echo '<div id="tse-akw-serper-row" class="tse-akw-key-row" style="margin-bottom:8px;padding:10px;border-radius:4px;border:1px solid #dcdcde;transition:all .2s;">';
        echo '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">';
        echo '<label style="font-weight:500;">Serper.dev API Key</label>';
        echo '<span class="tse-akw-key-status" style="font-size:12px;">';
        if ($serperKey !== '') {
            echo '<span style="color:#00a32a;">Сохранен</span>';
        } else {
            echo '<span style="color:#646970;">Не задан</span>';
        }
        echo '</span>';
        echo '</div>';
        echo '<input type="text" id="tse-akw-serper-key" class="regular-text" style="width:100%;font-family:monospace;font-size:13px;" value="' . esc_attr($serperMasked) . '" placeholder="Вставьте ключ Serper.dev" data-saved="' . esc_attr($serperMasked) . '">';
        echo '<p class="description" style="margin:4px 0 0;">2500 запросов/день бесплатно. <a href="https://serper.dev" target="_blank">serper.dev</a></p>';
        echo '</div>';

        // SerpApi key
        echo '<div id="tse-akw-serpapi-row" class="tse-akw-key-row" style="margin-bottom:8px;padding:10px;border-radius:4px;border:1px solid #dcdcde;transition:all .2s;">';
        echo '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:4px;">';
        echo '<label style="font-weight:500;">SerpApi API Key</label>';
        echo '<span class="tse-akw-key-status" style="font-size:12px;">';
        if ($serpapiKey !== '') {
            echo '<span style="color:#00a32a;">Сохранен</span>';
        } else {
            echo '<span style="color:#646970;">Не задан</span>';
        }
        echo '</span>';
        echo '</div>';
        echo '<input type="text" id="tse-akw-serpapi-key" class="regular-text" style="width:100%;font-family:monospace;font-size:13px;" value="' . esc_attr($serpapiMasked) . '" placeholder="Вставьте ключ SerpApi" data-saved="' . esc_attr($serpapiMasked) . '">';
        echo '<p class="description" style="margin:4px 0 0;">100 запросов/месяц бесплатно. <a href="https://serpapi.com" target="_blank">serpapi.com</a></p>';
        echo '</div>';

        echo '</fieldset>';

        echo '<div style="display:flex;gap:10px;justify-content:flex-end;">';
        echo '<button type="button" class="button" onclick="document.getElementById(\'tse-akw-settings-modal\').style.display=\'none\'">Отмена</button>';
        echo '<button type="button" class="button button-primary" id="tse-akw-save-settings-btn">Сохранить</button>';
        echo '</div>';

        echo '</div></div>';
    }

    private function renderBatchHistoryModal(string $nonce): void
    {
        $batches = $this->getService()->getBatches(20);

        echo '<div id="tse-akw-history-modal" style="display:none;position:fixed;top:0;left:0;right:0;bottom:0;background:rgba(0,0,0,0.5);z-index:100000;">';
        echo '<div style="position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);background:#fff;padding:24px;border-radius:8px;width:600px;max-width:90%;max-height:80vh;overflow-y:auto;">';
        echo '<h2 style="margin-top:0;">История батчей</h2>';

        if (empty($batches)) {
            echo '<p style="color:#646970;">Нет запусков.</p>';
        } else {
            foreach ($batches as $batch) {
                $statusIcon = $batch->status === 'completed' ? '&#10003;' : ($batch->status === 'failed' ? '&#10007;' : '&#8987;');
                $statusColor = $batch->status === 'completed' ? '#00a32a' : ($batch->status === 'failed' ? '#d63638' : '#dba617');

                echo '<div style="border:1px solid #dcdcde;border-radius:6px;padding:12px;margin-bottom:10px;">';
                echo '<div style="display:flex;justify-content:space-between;align-items:center;">';
                echo '<strong>Батч #' . esc_html(substr($batch->batch_uuid, 0, 8)) . '</strong>';
                echo '<span style="color:' . $statusColor . ';">' . $statusIcon . ' ' . esc_html(ucfirst($batch->status)) . '</span>';
                echo '</div>';

                echo '<div style="font-size:12px;color:#646970;margin-top:6px;">';
                echo 'Триггер: ' . esc_html($batch->trigger_type);
                echo ' | Начало: ' . esc_html($batch->started_at);
                if ($batch->finished_at) {
                    echo ' | Завершен: ' . esc_html($batch->finished_at);
                }
                echo '<br>';
                echo 'Сгенерировано: ' . esc_html((string) $batch->total_generated);
                echo ' | Одобрено: ' . esc_html((string) $batch->total_approved);
                echo ' | Дубли: ' . esc_html((string) $batch->total_duplicates);

                if ($batch->error_message) {
                    echo '<br><span style="color:#d63638;">Ошибка: ' . esc_html($batch->error_message) . '</span>';
                }
                echo '</div></div>';
            }
        }

        $hasRunning = false;
        foreach ($batches as $b) {
            if ($b->status === 'running') {
                $hasRunning = true;
                break;
            }
        }

        echo '<div style="display:flex;justify-content:space-between;margin-top:12px;">';
        if ($hasRunning) {
            echo '<button type="button" class="button" style="color:#d63638;border-color:#d63638;" id="tse-akw-stop-all-btn">Остановить все</button>';
        } else {
            echo '<span></span>';
        }
        echo '<button type="button" class="button" onclick="document.getElementById(\'tse-akw-history-modal\').style.display=\'none\'">Закрыть</button>';
        echo '</div>';

        echo '</div></div>';
    }

    private function renderScript(string $nonce): void
    {
        $ajaxUrl = admin_url('admin-ajax.php');

        echo '<script>';
        echo <<<JS
(function($) {
    var nonce = '{$nonce}';
    var ajaxUrl = '{$ajaxUrl}';
    var pollInterval = null;

    // Modal toggles
    $('#tse-akw-start-btn').on('click', function() {
        $('#tse-akw-start-modal').show();
    });
    $('#tse-akw-settings-btn').on('click', function() {
        $('#tse-akw-settings-modal').show();
    });
    $('#tse-akw-history-btn').on('click', function() {
        $('#tse-akw-history-modal').show();
    });

    // Close modals on overlay click
    $('.wrap > div[id$="-modal"]').on('click', function(e) {
        if (e.target === this) $(this).hide();
    });

    // Check all checkbox
    $('#tse-akw-check-all').on('change', function() {
        $('input[name="auto_kw[]"]').prop('checked', this.checked);
    });

    // Category group collapse/expand
    $('.tse-akw-cat-header').on('click', function() {
        var cat = $(this).data('cat');
        var rows = $('tr.tse-akw-row[data-cat="' + cat + '"]');
        rows.toggle();
        var toggle = $(this).find('.tse-akw-cat-toggle');
        if (rows.first().is(':visible')) {
            toggle.removeClass('dashicons-arrow-right-alt2').addClass('dashicons-arrow-down-alt2');
        } else {
            toggle.removeClass('dashicons-arrow-down-alt2').addClass('dashicons-arrow-right-alt2');
        }
    });

    // ---- UI State Machine ----
    // States: 'idle' | 'running' | 'stopping'
    function setUIState(state) {
        var elStart  = $('#tse-akw-start-btn');
        var elStop   = $('#tse-akw-stop-btn');
        var elBar    = $('#tse-akw-progress-bar');
        var elRun    = $('#tse-akw-status-running');
        var elIdle   = $('#tse-akw-status-idle');

        if (state === 'running') {
            elStart.hide();
            elStop.show().prop('disabled', false).text('Остановить');
            elBar.show();
            elRun.show();
            elIdle.hide();
        } else if (state === 'stopping') {
            elStart.hide();
            elStop.show().prop('disabled', true).text('Останавливаю...');
        } else { // idle
            elStart.show().prop('disabled', false);
            elStop.hide();
            elBar.hide();
            elRun.hide();
            elIdle.show();
        }
    }

    // Start batch (from modal)
    $('#tse-akw-run-btn').on('click', function() {
        var btn = $(this);
        btn.prop('disabled', true).text('Запуск...');

        var catIds = $('#tse-akw-cat-select').val() || [];

        $.post(ajaxUrl, {
            action: 'tse_auto_kw_start_batch',
            nonce: nonce,
            use_categories: $('#tse-akw-use-cats').is(':checked') ? 1 : 0,
            manual_seeds: $('#tse-akw-manual-seeds').val(),
            category_ids: catIds
        }, function(response) {
            $('#tse-akw-start-modal').hide();
            btn.prop('disabled', false).text('Запустить');

            if (response.success) {
                setUIState('running');
                startPolling();
            } else {
                alert('Ошибка: ' + (response.data ? response.data.message : 'Неизвестная ошибка'));
            }
        }).fail(function() {
            btn.prop('disabled', false).text('Запустить');
            alert('Ошибка сети');
        });
    });

    // Stop current batch
    $('#tse-akw-stop-btn').on('click', function() {
        if (!confirm('Остановить текущий подбор? Уже найденные ключевики сохранятся.')) return;
        setUIState('stopping');
        $.post(ajaxUrl, {
            action: 'tse_auto_kw_stop_batch',
            nonce: nonce
        }, function() {
            if (pollInterval) clearInterval(pollInterval);
            setUIState('idle');
            // Reload to refresh table data and counters
            setTimeout(function() { location.reload(); }, 500);
        }).fail(function() {
            setUIState('running');
            alert('Ошибка остановки');
        });
    });

    // Stop all batches (from history modal)
    $('#tse-akw-stop-all-btn').on('click', function() {
        var btn = $(this);
        if (!confirm('Остановить ВСЕ запущенные батчи?')) return;
        btn.prop('disabled', true).text('Останавливаю...');
        $.post(ajaxUrl, {
            action: 'tse_auto_kw_stop_all',
            nonce: nonce
        }, function() {
            if (pollInterval) clearInterval(pollInterval);
            setUIState('idle');
            location.reload();
        }).fail(function() {
            btn.prop('disabled', false).text('Остановить все');
            alert('Ошибка');
        });
    });

    // SERP provider radio — highlight active key row
    function updateSerpHighlight() {
        var provider = $('input[name="tse-akw-serp-provider"]:checked').val();
        $('.tse-akw-key-row').css({background: '#fff', borderColor: '#dcdcde', opacity: '0.6'});
        if (provider === 'serper') {
            $('#tse-akw-serper-row').css({background: '#f0f6fc', borderColor: '#2271b1', opacity: '1'});
        } else if (provider === 'serpapi') {
            $('#tse-akw-serpapi-row').css({background: '#f0f6fc', borderColor: '#2271b1', opacity: '1'});
        }
        if (provider === 'disabled') {
            $('.tse-akw-key-row').css({opacity: '0.5'});
        }
    }
    $('input[name="tse-akw-serp-provider"]').on('change', updateSerpHighlight);
    updateSerpHighlight();

    // Clear masked value on focus so user can paste a new key
    $('#tse-akw-serper-key, #tse-akw-serpapi-key').on('focus', function() {
        if (this.value === $(this).data('saved')) {
            this.value = '';
            this.select();
        }
    }).on('blur', function() {
        if (this.value === '') {
            this.value = $(this).data('saved');
        }
    });

    // Save settings
    $('#tse-akw-save-settings-btn').on('click', function() {
        var btn = $(this);
        btn.prop('disabled', true);

        var serperVal = $('#tse-akw-serper-key').val();
        var serpapiVal = $('#tse-akw-serpapi-key').val();
        // Don't send masked values back
        if (serperVal === $('#tse-akw-serper-key').data('saved')) serperVal = '';
        if (serpapiVal === $('#tse-akw-serpapi-key').data('saved')) serpapiVal = '';

        $.post(ajaxUrl, {
            action: 'tse_auto_kw_save_settings',
            nonce: nonce,
            limit_per_category: $('#tse-akw-limit').val(),
            serp_provider: $('input[name="tse-akw-serp-provider"]:checked').val(),
            serper_api_key: serperVal,
            serpapi_api_key: serpapiVal,
            cron_daily: $('#tse-akw-cron-daily').is(':checked') ? 1 : 0,
            cron_queue_empty: $('#tse-akw-cron-queue').is(':checked') ? 1 : 0
        }, function(response) {
            btn.prop('disabled', false);
            $('#tse-akw-settings-modal').hide();
            if (response.success) {
                location.reload();
            }
        }).fail(function() {
            btn.prop('disabled', false);
            alert('Ошибка сохранения');
        });
    });

    // Phase labels in Russian
    var phaseLabels = {
        collecting_seeds: 'Сбор seed-фраз',
        expanding: 'Расширение',
        scoring: 'Оценка',
        saving: 'Сохранение',
        completed: 'Завершено'
    };

    // Progress polling
    function startPolling() {
        setUIState('running');

        pollInterval = setInterval(function() {
            $.post(ajaxUrl, {
                action: 'tse_auto_kw_progress',
                nonce: nonce
            }, function(response) {
                if (!response.success) return;

                if (!response.data.running) {
                    clearInterval(pollInterval);
                    pollInterval = null;
                    $('#tse-akw-progress-fill').css('width', '100%');
                    $('#tse-akw-progress-label').text('Завершено');
                    setUIState('idle');
                    setTimeout(function() { location.reload(); }, 1500);
                    return;
                }

                var p = response.data.progress;
                if (p && p.total > 0) {
                    var pct = Math.round((p.current / p.total) * 100);
                    var phaseName = phaseLabels[p.phase] || p.phase;
                    $('#tse-akw-progress-fill').css('width', pct + '%');
                    $('#tse-akw-progress-label').text(phaseName + ': ' + p.current + '/' + p.total);
                    $('#tse-akw-progress-text').text(phaseName + ' ' + p.current + '/' + p.total);

                    // Show live stats
                    var stats = [];
                    if (p.inserted !== undefined && p.inserted > 0) stats.push('Сохранено: ' + p.inserted);
                    if (p.duplicates !== undefined && p.duplicates > 0) stats.push('Дубли: ' + p.duplicates);
                    $('#tse-akw-progress-stats').text(stats.join(' | '));
                }
            });
        }, 3000);
    }

    // Auto-start polling if batch is running on page load
    $(function() {
        if ($('#tse-akw-stop-btn').is(':visible')) {
            startPolling();
        }
    });
})(jQuery);
JS;
        echo '</script>';
    }
}
