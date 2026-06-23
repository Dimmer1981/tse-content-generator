<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Admin\Pages;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Admin\Tables\KeywordsTable;
use TSE\ContentGenerator\Infra\Mistral\MistralClient;
use TSE\ContentGenerator\Infra\ActionScheduler\Scheduler;
use TSE\ContentGenerator\Actions\KeywordExpansionAction;
use wpdb;

final class KeywordsPage
{
    public const PAGE_SLUG = 'tse-cg-keywords';
    private wpdb $db;
    private string $table;
    private MistralClient $mistralClient;
    private KeywordExpansionAction $expansionAction;

    public function __construct(?wpdb $db = null, ?MistralClient $mistralClient = null, ?KeywordExpansionAction $expansionAction = null)
    {
        global $wpdb;
        $this->db = $db instanceof wpdb ? $db : $wpdb;
        $this->table = $this->db->prefix . TSE_CG_TABLE_KEYWORDS;
        $this->mistralClient = $mistralClient instanceof MistralClient ? $mistralClient : new MistralClient();
        $this->expansionAction = $expansionAction instanceof KeywordExpansionAction ? $expansionAction : new KeywordExpansionAction();
        $this->expansionAction->register();
    }

    public function register(): void
    {
        add_action('admin_enqueue_scripts', [$this, 'enqueueScripts']);
        add_action('admin_init', [$this, 'handleActions']);
        add_action('admin_post_tse_cg_import_keywords', [$this, 'handleImportKeywords']);
        add_action('wp_ajax_tse_cg_ai_expand_keyword', [$this, 'handleAiExpandKeyword']);
        add_action('wp_ajax_tse_cg_check_expansion_result', [$this, 'checkExpansionResult']);
    }

    public function enqueueScripts(string $hook): void
    {
        if (strpos($hook, self::PAGE_SLUG) === false) {
            return;
        }
        wp_enqueue_script('admin-list-table');
    }

    private function getKanbanSearchScript(): string
    {
        return <<<'JS'
jQuery(document).ready(function($) {
    $('.tse-kanban-column').each(function() {
        var $column = $(this);
        var $search = $column.find('.tse-kanban-search');
        var $items = $column.find('.tse-kanban-item');
        
        $search.on('input', function() {
            var query = $(this).val().toLowerCase();
            $items.each(function() {
                var $item = $(this);
                var text = $item.text().toLowerCase();
                $item.toggle(text.indexOf(query) !== -1);
            });
        });
    });
});
JS;
    }

    private function getImportTabsScript(): string
    {
        $nonce = wp_create_nonce('tse_cg_import_keywords');
        $ajaxUrl = admin_url('admin-ajax.php');
        
        return <<<JS
jQuery(document).ready(function($) {
    // Tab functionality
    $('.tse-tab-nav').on('click', '.tse-tab-button', function() {
        var \$button = $(this);
        var \$nav = \$button.closest('.tse-tab-nav');
        var targetTab = \$button.data('tab');
        
        // Update button states
        \$nav.find('.tse-tab-button').removeClass('active');
        \$button.addClass('active');
        
        // Show/hide tab content
        $('.tse-tab-content').hide();
        $('#' + targetTab).show();
    });
    
    // File upload handling
    $('#tse-import-file').on('change', function() {
        var file = this.files[0];
        if (file) {
            var reader = new FileReader();
            reader.onload = function(e) {
                $('#tse-import-textarea').val(e.target.result);
            };
            reader.readAsText(file);
        }
    });
    
    // AI keyword expansion (asynchronous)
    var expansionPollInterval;
    $('#tse-ai-expand').on('click', function() {
        var \$button = $(this);
        var \$textarea = $('#tse-import-textarea');
        var \$result = $('#tse-ai-result');
        var keyword = \$textarea.val().trim();
        
        if (keyword === '') {
            alert('Please enter a keyword to expand');
            return;
        }
        
        // Generate unique task ID
        var taskId = 'expand_' + Date.now();
        
        \$button.prop('disabled', true).text('Expanding');
        \$result.html('<div class="spinner is-active" style="float:none;margin:0;"></div>');
        
        // Schedule async expansion via AJAX
        $.ajax({
            url: '{$ajaxUrl}',
            type: 'POST',
            data: {
                action: 'tse_cg_ai_expand_keyword',
                keyword: keyword,
                task_id: taskId,
                nonce: '{$nonce}'
            },
            success: function(response) {
                if (response.success) {
                    // Start polling for result
                    startPollingForExpansion(taskId);
                } else {
                    \$button.prop('disabled', false).text('Expand with AI');
                    \$result.html('<span style="color:#d63638;">✗ ' + (response.data.message || 'Expansion failed') + '</span>');
                }
            },
            error: function() {
                \$button.prop('disabled', false).text('Expand with AI');
                \$result.html('<span style="color:#d63638;">✗ Request failed</span>');
            }
        });
    });
    
    function startPollingForExpansion(taskId) {
        var attempts = 0;
        var maxAttempts = 30; // 5 minutes max
        
        expansionPollInterval = setInterval(function() {
            attempts++;
            
            // Check for result in transient
            $.ajax({
                url: '{$ajaxUrl}',
                type: 'POST',
                data: {
                    action: 'tse_cg_check_expansion_result',
                    task_id: taskId,
                    nonce: '{$nonce}'
                },
                success: function(response) {
                    if (response.success && response.data.found) {
                        clearInterval(expansionPollInterval);
                        $('#tse-ai-expand').prop('disabled', false).text('Expand with AI');
                        
                        if (response.data.result.success) {
                            $('#tse-import-textarea').val(response.data.result.expanded);
                            $('#tse-ai-result').html('<span style="color:#00a32a;">✓ Keyword expanded with LSI terms</span>');
                        } else {
                            $('#tse-ai-result').html('<span style="color:#d63638;">✗ ' + response.data.result.error + '</span>');
                        }
                    } else if (attempts >= maxAttempts) {
                        clearInterval(expansionPollInterval);
                        $('#tse-ai-expand').prop('disabled', false).text('Expand with AI');
                        $('#tse-ai-result').html('<span style="color:#d63638;">✗ Expansion timeout</span>');
                    }
                },
                error: function() {
                    if (attempts >= maxAttempts) {
                        clearInterval(expansionPollInterval);
                        $('#tse-ai-expand').prop('disabled', false).text('Expand with AI');
                        $('#tse-ai-result').html('<span style="color:#d63638;">✗ Connection error</span>');
                    }
                }
            });
        }, 10000); // Check every 10 seconds
    }
});
JS;
    }

    /**
     * Get keyword counts by status.
     *
     * @return array{new:int, used:int, auxiliary:int, quarantined:int}
     */
    private function getKeywordCounts(): array
    {
        $rows = $this->db->get_results(
            "SELECT status, COUNT(*) AS cnt FROM {$this->table} GROUP BY status",
            ARRAY_A
        );

        $counts = ['new' => 0, 'used' => 0, 'auxiliary' => 0, 'quarantined' => 0];

        if (is_array($rows)) {
            foreach ($rows as $row) {
                $status = isset($row['status']) ? (string) $row['status'] : '';
                $cnt = isset($row['cnt']) ? (int) $row['cnt'] : 0;
                if (isset($counts[$status])) {
                    $counts[$status] = $cnt;
                }
            }
        }

        return $counts;
    }

    /**
     * Get keywords grouped by status for Kanban.
     *
     * @return array<string, array<int, array<string,mixed>>>
     */
    private function getKeywordsByStatus(): array
    {
        $rows = $this->db->get_results(
            "SELECT id, keyword_text, keyword_norm, status, linked_post_id, attempts_failed_duplicate, created_at
             FROM {$this->table}
             ORDER BY created_at DESC",
            ARRAY_A
        );

        $grouped = ['new' => [], 'used' => [], 'auxiliary' => [], 'quarantined' => []];

        if (is_array($rows)) {
            foreach ($rows as $row) {
                $status = isset($row['status']) ? (string) $row['status'] : 'new';
                if (isset($grouped[$status])) {
                    $grouped[$status][] = $row;
                }
            }
        }

        return $grouped;
    }

    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions.');
        }

        $counts = $this->getKeywordCounts();
        $grouped = $this->getKeywordsByStatus();
        $postsPerDay = absint(get_option('tse_cg_posts_per_day', 3));
        $estimatedDays = $postsPerDay > 0 ? (int) ceil($counts['new'] / $postsPerDay) : 0;

        echo '<div class="wrap">';
        echo '<h1>Ключевые слова</h1>';

        // Import tabs section
        $this->renderImportTabs();

        // Summary cards
        echo '<div style="display:flex;gap:12px;flex-wrap:wrap;margin-bottom:20px;">';
        $this->renderSummaryCard('Live Queue', (string) $counts['new'], '#2271b1');
        $this->renderSummaryCard('Quarantined', (string) $counts['quarantined'], '#d63638', '?page=' . self::PAGE_SLUG . '&status_filter=quarantined');
        $this->renderSummaryCard('Estimated Days', (string) $estimatedDays, '#00a32a');
        echo '</div>';

        // Kanban overview
        echo '<div style="margin-bottom:30px;">';
        echo '<h2>Kanban Overview</h2>';
        echo '<div style="display:grid;grid-template-columns:repeat(4,1fr);gap:16px;margin-bottom:20px;">';

        $this->renderKanbanColumn('New', 'new', $grouped['new'], '#2271b1');
        $this->renderKanbanColumn('Used', 'used', $grouped['used'], '#00a32a');
        $this->renderKanbanColumn('Auxiliary', 'auxiliary', $grouped['auxiliary'], '#646970');
        $this->renderKanbanColumn('Quarantined', 'quarantined', $grouped['quarantined'], '#d63638');

        echo '</div>';
        echo '</div>';

        // WP_List_Table for bulk actions
        echo '<div class="tse-table-container" style="margin-top:30px;">';
        echo '<h2>Управление ключевыми словами</h2>';
        $table = new KeywordsTable();

        // Display notices from redirects.
        if (isset($_GET['message']) && $_GET['message'] === 'success') {
            add_action('admin_notices', function() {
                echo '<div class="notice notice-success is-dismissible"><p>Действие успешно выполнено.</p></div>';
            });
        }

        $table->prepare_items(); // Prepare data for both views and display
        $table->views();         // Render the filter links (All | New etc.)
        
        echo '<form id="tse-keywords-filter" method="post">';
        // Required for bulk actions and table nav URLs
        echo '<input type="hidden" name="page" value="' . esc_attr($_REQUEST['page']) . '" />';
        // Nonce for bulk actions
        wp_nonce_field('bulk-' . $table->_args['plural']); 
        $table->display();
        echo '</form>';
        echo '</div>';

        echo '</div>';
    }

    private function renderSummaryCard(string $title, string $value, string $color, string $link = ''): void
    {
        $style = 'background:#fff;border:1px solid #dcdcde;border-radius:12px;padding:14px;min-width:180px;box-shadow:0 1px 2px rgba(0,0,0,.04);';
        $titleStyle = 'font-size:13px;color:#646970;margin-bottom:6px;';
        $valueStyle = 'font-size:28px;font-weight:800;line-height:1;color:' . esc_attr($color) . ';';

        echo '<div style="' . esc_attr($style) . '">';
        echo '<div style="' . esc_attr($titleStyle) . '">' . esc_html($title) . '</div>';

        if ($link !== '') {
            echo '<a href="' . esc_url(admin_url('admin.php' . $link)) . '" style="text-decoration:none;">';
        }

        echo '<div style="' . esc_attr($valueStyle) . '">' . esc_html($value) . '</div>';

        if ($link !== '') {
            echo '</a>';
        }

        echo '</div>';
    }

    /**
     * @param array<int, array<string,mixed>> $items
     */
    private function renderKanbanColumn(string $title, string $status, array $items, string $color): void
    {
        echo '<div class="tse-kanban-column" style="background:#fff;border:1px solid #dcdcde;border-radius:8px;padding:12px;">';
        echo '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:12px;border-bottom:1px solid #dcdcde;padding-bottom:8px;">';
        echo '<h3 style="margin:0;font-size:14px;font-weight:600;color:' . esc_attr($color) . ';">' . esc_html($title) . ' (' . count($items) . ')</h3>';
        echo '</div>';

        // Instant search per column
        echo '<input type="text" class="tse-kanban-search" placeholder="Search" style="width:100%;padding:6px;margin-bottom:12px;border:1px solid #dcdcde;border-radius:4px;" />';

        echo '<div style="max-height:400px;overflow-y:auto;">';
        if (empty($items)) {
            echo '<p style="color:#646970;font-size:12px;margin:0;">No items</p>';
        } else {
            foreach (array_slice($items, 0, 20) as $item) {
                $this->renderKanbanItem($item, $status);
            }
            if (count($items) > 20) {
                echo '<p style="color:#646970;font-size:11px;margin:8px 0 0 0;">and ' . (count($items) - 20) . ' more</p>';
            }
        }
        echo '</div>';
        echo '</div>';
    }

    /**
     * @param array<string,mixed> $item
     */
    private function renderKanbanItem(array $item, string $status): void
    {
        $id = isset($item['id']) ? (int) $item['id'] : 0;
        $text = isset($item['keyword_text']) ? (string) $item['keyword_text'] : '';
        $postId = isset($item['linked_post_id']) ? (int) $item['linked_post_id'] : 0;
        $attempts = isset($item['attempts_failed_duplicate']) ? (int) $item['attempts_failed_duplicate'] : 0;

        echo '<div class="tse-kanban-item" style="background:#f6f7f7;border:1px solid #dcdcde;border-radius:4px;padding:8px;margin-bottom:8px;font-size:13px;">';
        echo '<div style="font-weight:500;margin-bottom:4px;">' . esc_html($text) . '</div>';

        if ($status === 'used' && $postId > 0) {
            $editUrl = get_edit_post_link($postId);
            if ($editUrl) {
                echo '<div style="font-size:11px;color:#2271b1;">';
                echo '<a href="' . esc_url($editUrl) . '" target="_blank">View Post #' . esc_html((string) $postId) . '</a>';
                echo '</div>';
            }
        }

        if ($attempts > 0) {
            echo '<div style="font-size:11px;color:#d63638;margin-top:4px;">Attempts: ' . esc_html((string) $attempts) . '</div>';
        }

        echo '</div>';
    }

    /**
     * Render import tabs interface
     */
    private function renderImportTabs(): void
    {
        echo '<div style="margin-bottom:30px;padding:20px;background:#fff;border:1px solid #dcdcde;border-radius:8px;">';
        echo '<h2 style="margin-top:0;">Import Keywords</h2>';
        
        // Tab navigation
        echo '<div class="tse-tab-nav" style="margin-bottom:20px;">';
        echo '<button type="button" class="tse-tab-button active button button-secondary" data-tab="tse-tab-manual">Manual Entry</button>';
        echo '<button type="button" class="tse-tab-button button button-secondary" data-tab="tse-tab-file">File Upload</button>';
        echo '</div>';
        
        // Tab content
        echo '<div id="tse-tab-manual" class="tse-tab-content">';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('tse_cg_import_keywords');
        echo '<input type="hidden" name="action" value="tse_cg_import_keywords">';
        
        echo '<div style="margin-bottom:15px;">';
        echo '<label for="tse-import-textarea" style="display:block;font-weight:600;margin-bottom:8px;">Keywords (one per line or format: MainKeyword;Auxiliary1,Auxiliary2):</label>';
        echo '<textarea id="tse-import-textarea" name="keywords" rows="8" class="large-text" placeholder="Введите ключевые слова&#10;&#10;Пример:&#10;маркетинг&#10;SEO оптимизация;контент,аналитика&#10;веб-разработка"></textarea>';
        echo '</div>';
        
        echo '<div style="display:flex;gap:10px;align-items:center;">';
        echo '<button type="button" id="tse-ai-expand" class="button button-secondary">Expand with AI</button>';
        echo '<span id="tse-ai-result"></span>';
        echo '</div>';
        
        echo '<div style="margin-top:15px;">';
        echo '<button type="submit" class="button button-primary">Import Keywords</button>';
        echo '</div>';
        
        echo '</form>';
        echo '</div>';
        
        echo '<div id="tse-tab-file" class="tse-tab-content" style="display:none;">';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field('tse_cg_import_keywords');
        echo '<input type="hidden" name="action" value="tse_cg_import_keywords">';
        
        echo '<div style="margin-bottom:15px;">';
        echo '<label for="tse-import-file" style="display:block;font-weight:600;margin-bottom:8px;">Upload File (.txt, .csv):</label>';
        echo '<input type="file" id="tse-import-file" accept=".txt,.csv" class="regular-text">';
        echo '<p class="description">Supported formats: .txt, .csv. File content will be loaded into the textarea below.</p>';
        echo '</div>';
        
        echo '<div style="margin-bottom:15px;">';
        echo '<label for="tse-import-textarea-file" style="display:block;font-weight:600;margin-bottom:8px;">File Content (auto-filled):</label>';
        echo '<textarea id="tse-import-textarea-file" name="keywords" rows="8" class="large-text" placeholder="File content will appear here"></textarea>';
        echo '</div>';
        
        echo '<div style="margin-top:15px;">';
        echo '<button type="submit" class="button button-primary">Import Keywords</button>';
        echo '</div>';
        
        echo '</form>';
        echo '</div>';
        
        echo '</div>';
    }

    /**
     * Handle keyword import from admin post
     */
    public function handleImportKeywords(): void
    {
        check_admin_referer('tse_cg_import_keywords');
        
        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions.');
        }
        
        $keywords = isset($_POST['keywords']) ? sanitize_textarea_field($_POST['keywords']) : '';
        
        if (empty($keywords)) {
            wp_redirect(add_query_arg(['import_result' => 'empty'], wp_get_referer()));
            exit;
        }
        
        $result = $this->processKeywordImport($keywords);
        
        $redirectUrl = add_query_arg([
            'import_result' => $result['success'] ? 'success' : 'error',
            'import_count' => $result['imported'],
            'import_errors' => $result['errors'],
        ], wp_get_referer());
        
        wp_redirect($redirectUrl);
        exit;
    }

    /**
     * Handle AI keyword expansion request (schedules async action)
     */
    public function handleAiExpandKeyword(): void
    {
        check_ajax_referer('tse_cg_import_keywords', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions']);
            wp_die();
        }
        
        $keyword = isset($_POST['keyword']) ? sanitize_text_field($_POST['keyword']) : '';
        $taskId = isset($_POST['task_id']) ? sanitize_text_field($_POST['task_id']) : '';
        
        if (empty($keyword) || empty($taskId)) {
            wp_send_json_error(['message' => 'Keyword and task ID are required']);
            wp_die();
        }
        
        // Schedule the async expansion
        if (function_exists('as_schedule_single_action')) {
            as_schedule_single_action(
                time(),
                'tse_cg_async_expand_keyword',
                [$keyword, $taskId],
                'tse_cg_keyword_expansion'
            );
            
            wp_send_json_success(['scheduled' => true, 'task_id' => $taskId]);
            wp_die();
        } else {
            // Fallback to synchronous if Action Scheduler not available
            $this->performSynchronousExpansion($keyword, $taskId);
        }
        
        wp_die();
    }
    
    /**
     * Check for expansion result in transient
     */
    public function checkExpansionResult(): void
    {
        check_ajax_referer('tse_cg_import_keywords', 'nonce');
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions']);
            wp_die();
        }
        
        $taskId = isset($_POST['task_id']) ? sanitize_text_field($_POST['task_id']) : '';
        
        if (empty($taskId)) {
            wp_send_json_error(['message' => 'Task ID is required']);
            wp_die();
        }
        
        $result = get_transient('tse_cg_expansion_result_' . $taskId);
        
        if ($result !== false) {
            // Delete the transient after retrieving
            delete_transient('tse_cg_expansion_result_' . $taskId);
            wp_send_json_success(['found' => true, 'result' => $result]);
        } else {
            wp_send_json_success(['found' => false]);
        }
        
        wp_die();
    }
    
    /**
     * Fallback synchronous expansion (if Action Scheduler not available)
     */
    private function performSynchronousExpansion(string $keyword, string $taskId): void
    {
        // Get system prompt from settings
        $systemPrompt = get_option('tse_cg_system_prompt', $this->getDefaultSystemPrompt());
        
        // Create expansion prompt
        $expansionPrompt = "Given the keyword '{$keyword}', generate 5-7 related LSI (Latent Semantic Indexing) keywords and long-tail variations. Return ONLY the expanded keywords in this format:\n\n{$keyword};lsi1,lsi2,lsi3,lsi4,lsi5\n\nRequirements:\n- LSI terms must be semantically related\n- Include long-tail variations\n- Mix of broad and specific terms\n- No duplicates\n- Russian language if original keyword is Russian\n- English if original keyword is English";
        
        $messages = [
            [
                'role' => 'system',
                'content' => $systemPrompt
            ],
            [
                'role' => 'user', 
                'content' => $expansionPrompt
            ]
        ];
        
        // Call Mistral API
        $response = $this->mistralClient->chat($messages, 800, 0.3);
        
        $result = [
            'task_id' => $taskId,
            'keyword' => $keyword,
            'success' => false,
            'expanded' => '',
            'error' => null,
        ];
        
        if (!$response['ok']) {
            $result['error'] = 'AI expansion failed: ' . ($response['error'] ?? 'Unknown error');
        } else {
            $content = $response['body']['choices'][0]['message']['content'] ?? '';
            
            if (empty($content)) {
                $result['error'] = 'AI returned empty response';
            } else {
                $result['success'] = true;
                $result['expanded'] = $this->parseExpansionResponse($content, $keyword);
            }
        }
        
        // Store result in transient for polling
        set_transient('tse_cg_expansion_result_' . $taskId, $result, 300); // 5 minutes
        
        wp_send_json_success(['scheduled' => true, 'task_id' => $taskId]);
        wp_die();
    }
    
    /**
     * Parse AI expansion response to extract keyword format
     */
    private function parseExpansionResponse(string $response, string $originalKeyword): string
    {
        // Try to extract the format: keyword;lsi1,lsi2,lsi3
        if (preg_match('/' . preg_quote($originalKeyword, '/') . '\s*;\s*([^\n]+)/i', $response, $matches)) {
            return $originalKeyword . ';' . trim($matches[1]);
        }
        
        // Fallback: return original with some common LSI terms
        $lsiTerms = 'инструкции,советы,руководство,обзор,сравнение';
        return $originalKeyword . ';' . $lsiTerms;
    }
    
    /**
     * Get default system prompt as fallback
     */
    private function getDefaultSystemPrompt(): string
    {
        return 'You are a professional SEO Strategist and content creator working in 2026. Your expertise includes advanced SEO optimization, content strategy, and semantic analysis. Generate high-quality LSI keywords that enhance content relevance and search visibility.';
    }

    /**
     * Process keyword import
     */
    private function processKeywordImport(string $keywordsText): array
    {
        $lines = explode("\n", $keywordsText);
        $imported = 0;
        $errors = [];
        
        foreach ($lines as $line) {
            $line = trim($line);
            if (empty($line)) {
                continue;
            }
            
            // Parse format: MainKeyword;Auxiliary1,Auxiliary2
            if (strpos($line, ';') !== false) {
                $parts = explode(';', $line, 2);
                $mainKeyword = trim($parts[0]);
                $auxiliaryKeywords = isset($parts[1]) ? array_map('trim', explode(',', $parts[1])) : [];
                
                // Add main keyword
                if (!empty($mainKeyword)) {
                    $result = $this->addKeyword($mainKeyword, 'new');
                    if ($result['ok']) {
                        $imported++;
                    } else {
                        $errors[] = $result['error'] ?? 'Failed to add: ' . $mainKeyword;
                    }
                }
                
                // Add auxiliary keywords
                foreach ($auxiliaryKeywords as $auxKeyword) {
                    if (!empty($auxKeyword)) {
                        $result = $this->addKeyword($auxKeyword, 'auxiliary');
                        if ($result['ok']) {
                            $imported++;
                        } else {
                            $errors[] = $result['error'] ?? 'Failed to add: ' . $auxKeyword;
                        }
                    }
                }
            } else {
                // Single keyword
                $result = $this->addKeyword($line, 'new');
                if ($result['ok']) {
                    $imported++;
                } else {
                    $errors[] = $result['error'] ?? 'Failed to add: ' . $line;
                }
            }
        }
        
        // Trigger orchestrator to immediately start processing imported keywords
        if ($imported > 0) {
            Scheduler::enqueueOrchestratorTick();
        }

        return [
            'success' => $imported > 0,
            'imported' => $imported,
            'errors' => $errors,
        ];
    }

    /**
     * Add keyword to database
     */
    public function handleActions(): void {
        if (!isset($_REQUEST['page']) || $_REQUEST['page'] !== self::PAGE_SLUG) return;
        
        $table = new KeywordsTable();
        $action = $table->current_action();
        if (!$action) return;

        check_admin_referer('bulk-tse_keywords');

        $ids = isset($_REQUEST['keyword']) ? array_map('intval', $_REQUEST['keyword']) : [];
        if (empty($ids)) return;

        $triggerOrchestrator = false;

        switch ($action) {
            case 'move_to_new':
                $this->updateStatus($ids, 'new');
                $triggerOrchestrator = true;
                break;
            case 'move_to_auxiliary':
                $this->updateStatus($ids, 'auxiliary');
                break;
            case 'reset_attempts':
                $this->db->query("UPDATE {$this->table} SET attempts_failed_duplicate = 0 WHERE id IN (" . implode(',', $ids) . ")");
                break;
            case 'delete':
                $this->db->query("DELETE FROM {$this->table} WHERE id IN (" . implode(',', $ids) . ") AND status NOT IN ('used', 'locked')");
                break;
            case 'unquarantine':
                $this->updateStatus($ids, 'new');
                $triggerOrchestrator = true;
                break;
        }

        // Trigger orchestrator when keywords become available for processing
        if ($triggerOrchestrator) {
            Scheduler::enqueueOrchestratorTick();
        }

        wp_safe_redirect(add_query_arg(['message' => 'success'], wp_get_referer()));
        exit;
    }

    private function updateStatus(array $ids, string $status): void
    {
        if (empty($ids)) {
            return;
        }
        $ids_list = implode(',', $ids);
        $this->db->query(
            $this->db->prepare(
                "UPDATE {$this->table} SET status = %s WHERE id IN ({$ids_list})",
                $status
            )
        );
    }

    private function addKeyword(string $keywordText, string $status = 'new'): array
    {
        global $wpdb;
        
        $keywordNorm = strtolower(trim($keywordText));
        
        // Check if keyword already exists
        $existing = $wpdb->get_var(
            $wpdb->prepare(
                "SELECT id FROM {$this->table} WHERE keyword_norm = %s",
                $keywordNorm
            )
        );
        
        if ($existing) {
            return [
                'ok' => false,
                'error' => 'Keyword already exists: ' . $keywordText,
            ];
        }
        
        $result = $wpdb->insert(
            $this->table,
            [
                'keyword_text' => $keywordText,
                'keyword_norm' => $keywordNorm,
                'status' => $status,
                'created_at' => current_time('mysql'),
                'updated_at' => current_time('mysql'),
            ],
            ['%s', '%s', '%s', '%s', '%s']
        );
        
        if ($result === false) {
            return [
                'ok' => false,
                'error' => 'Database error: ' . $wpdb->last_error,
            ];
        }
        
        return ['ok' => true];
    }
}
