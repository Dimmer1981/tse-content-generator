<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Admin\Tables;

defined('ABSPATH') || exit;

use WP_List_Table;

if (!class_exists('WP_List_Table')) {
    require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';
}

final class KeywordsTable extends WP_List_Table
{
    private string $table;
    private \wpdb $db;

    public function __construct()
    {
        parent::__construct([
            'singular' => 'tse_keyword',
            'plural' => 'tse_keywords',
            'ajax' => false,
        ]);

        global $wpdb;
        $this->db = $wpdb;
        $this->table = $this->db->prefix . TSE_CG_TABLE_KEYWORDS;
    }

    public function get_columns(): array
    {
        return [
            'cb' => '<input type="checkbox" />',
            'keyword' => 'Keyword',
            'status' => 'Status',
            'category' => 'Category',
            'post' => 'Linked Post',
            'attempts' => 'Attempts',
            'created_at' => 'Created',
        ];
    }

    protected function get_sortable_columns(): array
    {
        return [
            'keyword' => ['keyword_norm', false],
            'status' => ['status', false],
            'created_at' => ['created_at', true],
        ];
    }

    public function get_bulk_actions(): array
    {
        return [
            'move_to_new' => 'Move to New',
            'move_to_auxiliary' => 'Move to Auxiliary',
            'reset_attempts' => 'Reset attempts',
            'unquarantine' => 'Unquarantine',
            'delete' => 'Delete',
        ];
    }

    public function column_cb($item) {
        return sprintf(
            '<input type="checkbox" name="keyword[]" value="%d" id="cb-select-%d" />',
            (int)$item['id'],
            (int)$item['id']
        );
    }

    protected function column_keyword($item): string
    {
        $text = isset($item['keyword_text']) ? (string) $item['keyword_text'] : '';
        $norm = isset($item['keyword_norm']) ? (string) $item['keyword_norm'] : '';
        $id = isset($item['id']) ? (int) $item['id'] : 0;

        $actions = [];
        $actions['edit'] = '<a href="' . esc_url(admin_url('admin.php?page=tse-cg-keywords&keyword_id=' . $id)) . '">View</a>';

        $out = '<strong>' . esc_html($text) . '</strong>';
        if ($norm !== '' && $norm !== $text) {
            $out .= '<div style="color:#646970;font-size:12px;">' . esc_html($norm) . '</div>';
        }

        return $out . $this->row_actions($actions);
    }

    protected function column_status($item): string
    {
        $status = isset($item['status']) ? (string) $item['status'] : 'new';

        $color = '#00a32a';
        if ($status === 'locked') {
            $color = '#dba617';
        } elseif ($status === 'quarantined') {
            $color = '#d63638';
        }

        $dot = '<span style="display:inline-block;width:10px;height:10px;border-radius:50%;background:' . esc_attr($color) . ';margin-right:6px;"></span>';

        return $dot . '<span>' . esc_html($status) . '</span>';
    }

    protected function column_category($item): string
    {
        // Use category_hint_id from keywords table
        $categoryId = isset($item['category_hint_id']) ? (int) $item['category_hint_id'] : 0;
        if ($categoryId <= 0) {
            return '—';
        }

        $term = get_term($categoryId, 'category');
        if (!$term || is_wp_error($term)) {
            return (string) $categoryId;
        }

        return esc_html($term->name);
    }

    protected function column_attempts($item): string
    {
        $attempts = isset($item['attempts_failed_duplicate']) ? (int) $item['attempts_failed_duplicate'] : 0;
        if ($attempts === 0) {
            return '—';
        }
        
        $color = $attempts >= 3 ? '#d63638' : '#dba617';
        return '<span style="color:' . esc_attr($color) . ';font-weight:600;">' . esc_html((string) $attempts) . '</span>';
    }

    protected function column_post($item): string
    {
        $postId = isset($item['linked_post_id']) ? (int) $item['linked_post_id'] : 0;
        if ($postId <= 0) {
            return '—';
        }

        $title = get_the_title($postId);
        $url = get_edit_post_link($postId);

        if (!$url) {
            return esc_html((string) $postId);
        }

        $label = $title !== '' ? $title : ('Post #' . $postId);

        return '<a href="' . esc_url($url) . '">' . esc_html($label) . '</a>';
    }

    protected function column_created_at($item): string
    {
        $created = isset($item['created_at']) ? (string) $item['created_at'] : '';
        return $created !== '' ? esc_html($created) : '—';
    }

    public function get_views(): array {
        $status_links = [];
        $current = isset($_GET['status']) ? sanitize_text_field($_GET['status']) : '';

        // All link
        $class = ($current === '') ? 'current' : '';
        $all_url = remove_query_arg('status');
        $status_links['all'] = "<a href='{$all_url}' class='{$class}'>Все</a>";

        // Get counts from the database
        $counts = $this->db->get_results("SELECT status, COUNT(*) as cnt FROM {$this->table} GROUP BY status", ARRAY_A);
        
        $status_labels = [
            'new'         => 'Новые',
            'used'        => 'Использованные',
            'auxiliary'   => 'Вспомогательные',
            'quarantined' => 'Карантин',
            'locked'      => 'В работе'
        ];

        if ($counts) {
            foreach ($counts as $row) {
                $status = $row['status'];
                $label  = $status_labels[$status] ?? ucfirst($status);
                $class  = ($current === $status) ? 'current' : '';
                $url    = add_query_arg('status', $status);
                $status_links[$status] = "<a href='{$url}' class='{$class}'>{$label} <span class='count'>({$row['cnt']})</span></a>";
            }
        }

        return $status_links;
    }

    public function prepare_items(): void
    {
        $perPage = 20;
        $currentPage = $this->get_pagenum();

        $orderby = isset($_GET['orderby']) ? sanitize_key((string) wp_unslash($_GET['orderby'])) : 'created_at';
        $order = isset($_GET['order']) ? strtoupper(sanitize_text_field((string) wp_unslash($_GET['order']))) : 'DESC';

        $allowedOrderby = ['created_at', 'keyword_norm', 'status'];
        if (!in_array($orderby, $allowedOrderby, true)) {
            $orderby = 'created_at';
        }

        if (!in_array($order, ['ASC', 'DESC'], true)) {
            $order = 'DESC';
        }

        $offset = ($currentPage - 1) * $perPage;

        $status_filter = isset($_GET['status']) ? sanitize_text_field($_GET['status']) : '';
        $where_clause = "";
        if (!empty($status_filter)) {
            $where_clause = $this->db->prepare(" WHERE status = %s", $status_filter);
        }

        $total = (int) $this->db->get_var("SELECT COUNT(*) FROM {$this->table} {$where_clause}");

        $sql = $this->db->prepare(
            "SELECT id, keyword_text, keyword_norm, status, category_hint_id, linked_post_id, attempts_failed_duplicate, created_at
             FROM {$this->table} {$where_clause}
             ORDER BY `{$orderby}` {$order}
             LIMIT %d OFFSET %d",
            $perPage,
            $offset
        );

        $items = $this->db->get_results($sql, ARRAY_A);
        $this->items = is_array($items) ? $items : [];

        $this->_column_headers = [ $this->get_columns(), [], $this->get_sortable_columns() ];

        $this->set_pagination_args([
            'total_items' => $total,
            'per_page' => $perPage,
            'total_pages' => (int) ceil($total / $perPage),
        ]);
    }

}
