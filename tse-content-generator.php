<?php

declare(strict_types=1);

/**
 * Plugin Name:       TSE Content Generator
 * Plugin URI:        https://github.com/Dimmer1981/tse-content-generator
 * Description:       Autonomous SEO content generation system built on an idempotent FSM pipeline with Action Scheduler and Mistral AI.
 * Version:           1.5.0
 * Requires at least: 6.2
 * Requires PHP:      8.0
 * Author:            Dmitry Duyunov
 * Author URI:        https://www.linkedin.com/in/dmitry-duyunov
 * License:           MIT
 * License URI:       https://opensource.org/licenses/MIT
 * Text Domain:       tse-content-generator
 */

if (!defined('ABSPATH')) {
    exit;
}

define('TSE_CG_PLUGIN_FILE', __FILE__);
define('TSE_CG_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('TSE_CG_PLUGIN_URL', plugin_dir_url(__FILE__));
define('TSE_CG_PLUGIN_VERSION', '1.5.0');

define('TSE_CG_DB_VERSION', '1.3');

define('TSE_CG_OPTION_DB_VERSION', 'tse_db_version');

define('TSE_CG_TABLE_TASKS', 'tse_tasks');
define('TSE_CG_TABLE_KEYWORDS', 'tse_keywords');
define('TSE_CG_TABLE_LOGS', 'tse_logs');
define('TSE_CG_TABLE_TOPICS', 'tse_topics');
define('TSE_CG_TABLE_AUTO_KEYWORDS', 'tse_auto_keywords');
define('TSE_CG_TABLE_AUTO_BATCHES', 'tse_auto_batches');
define('TSE_CG_TABLE_SERP_CACHE', 'tse_serp_cache');

$autoloadPath = TSE_CG_PLUGIN_DIR . 'vendor/autoload.php';
if (file_exists($autoloadPath)) {
    require_once $autoloadPath;
}

if (!class_exists('TSE\\ContentGenerator\\Plugin')) {
    return;
}

register_activation_hook(__FILE__, static function (): void {
    // Буферизация вывода для предотвращения проблем с headers
    ob_start();
    
    try {
        if (!class_exists('TSE\\ContentGenerator\\Database\\Migrations')) {
            ob_end_clean();
            return;
        }

        \TSE\ContentGenerator\Database\Migrations::activate();
    } catch (Throwable $e) {
        // Логируем ошибку, но не выводим её
        error_log('TSE Activation Error: ' . $e->getMessage());
    }
    
    // Очищаем буфер - не должно быть никакого вывода
    ob_end_clean();
});

add_action('plugins_loaded', static function (): void {
    // Не инициализировать плагин при активации/деактивации
    if (defined('WP_INSTALLING') && WP_INSTALLING) {
        return;
    }
    
    $plugin = new \TSE\ContentGenerator\Plugin();
    $plugin->init();
});

// Load text domain on init hook (WP 6.7 compatible)
add_action('init', static function (): void {
    load_plugin_textdomain('tse-content-generator', false, dirname(plugin_basename(__FILE__)) . '/languages');
});

// =============================================================================
// ВРЕМЕННО ОТКЛЮЧЕНО ДЛЯ ТЕСТА CHUNKING
// =============================================================================
/*
// ПОЛНЫЙ НАБОР ФИЛЬТРОВ ДЛЯ ПРИНУДИТЕЛЬНОГО UTF8MB4
// =============================================================================

// 1. Основные опции БД (самые важные)
add_filter('pre_option_db_charset', function($charset) {
    return 'utf8mb4';
});

add_filter('pre_option_db_collate', function($collate) {
    return 'utf8mb4_unicode_ci';
});

// 2. Принудительная установка для wpdb объекта
add_action('init', function() {
    global $wpdb;
    if (!empty($wpdb)) {
        $wpdb->charset = 'utf8mb4';
        $wpdb->collate = 'utf8mb4_unicode_ci';
        
        // Немедленно применяем к текущему соединению
        if (!headers_sent()) {
            $wpdb->query("SET NAMES 'utf8mb4'");
            $wpdb->query("SET CHARACTER SET 'utf8mb4'");
            $wpdb->query("SET collation_connection = 'utf8mb4_unicode_ci'");
        }
    }
}, 5); // Ранний приоритет

// 3. Фильтры для создания таблиц
add_filter('query', function($query) {
    // Заменяем utf8 на utf8mb4 в SQL запросах
    if (strpos($query, 'DEFAULT CHARSET=utf8') !== false) {
        $query = str_replace('DEFAULT CHARSET=utf8', 'DEFAULT CHARSET=utf8mb4', $query);
    }
    if (strpos($query, 'COLLATE=utf8_general_ci') !== false) {
        $query = str_replace('COLLATE=utf8_general_ci', 'COLLATE=utf8mb4_unicode_ci', $query);
    }
    if (strpos($query, 'COLLATE=utf8_unicode_ci') !== false) {
        $query = str_replace('COLLATE=utf8_unicode_ci', 'COLLATE=utf8mb4_unicode_ci', $query);
    }
    return $query;
});

// 4. Фильтры для wpdb конструктора
add_filter('wp_db_charset_value', function($charset) {
    return 'utf8mb4';
});

add_filter('wp_db_collate_value', function($collate) {
    return 'utf8mb4_unicode_ci';
});

// 5. Фильтры для создания таблиц в WordPress
add_filter('wp_get_db_schema', function($schema) {
    $schema = str_replace('DEFAULT CHARSET=utf8', 'DEFAULT CHARSET=utf8mb4', $schema);
    $schema = str_replace('COLLATE=utf8_general_ci', 'COLLATE=utf8mb4_unicode_ci', $schema);
    $schema = str_replace('COLLATE=utf8_unicode_ci', 'COLLATE=utf8mb4_unicode_ci', $schema);
    return $schema;
});

// 6. Фильтры для dbDelta (используется в миграциях)
add_filter('dbdelta_create_queries', function($queries) {
    foreach ($queries as $key => $query) {
        if (strpos($query, 'DEFAULT CHARSET=utf8') !== false) {
            $queries[$key] = str_replace('DEFAULT CHARSET=utf8', 'DEFAULT CHARSET=utf8mb4', $query);
        }
        if (strpos($query, 'COLLATE=utf8_general_ci') !== false) {
            $queries[$key] = str_replace('COLLATE=utf8_general_ci', 'COLLATE=utf8mb4_unicode_ci', $query);
        }
    }
    return $queries;
});

// 7. Фильтры для mysqli соединения (если используется)
add_filter('mysql_query', function($query) {
    // Дополнительная защита для прямых MySQL запросов
    if (strpos($query, 'SET NAMES') !== false) {
        return "SET NAMES 'utf8mb4'";
    }
    return $query;
});

// 8. Фильтры для charset в HTML
add_filter('blog_charset', function($charset) {
    return 'UTF-8';
});

// 9. Фильтры для HTTP headers
add_filter('wp_headers', function($headers) {
    $headers['Content-Type'] = 'text/html; charset=UTF-8';
    return $headers;
});

// 10. Фильтры для JSON API
add_filter('rest_pre_serve_request', function($served, $result, $request, $server) {
    if ($request->get_method() === 'GET' && isset($result->data)) {
        $server->send_header('Content-Type', 'application/json; charset=UTF-8');
    }
    return $served;
}, 10, 4);

// 11. Фильтры для email (чтобы кириллица не ломалась в письмах)
add_filter('wp_mail_charset', function($charset) {
    return 'UTF-8';
});

// 12. Фильтры для XML-RPC
add_filter('xmlrpc_methods', function($methods) {
    // Убедимся что XML-RPC использует UTF-8
    return $methods;
});

// 13. Фильтры для AJAX запросов
add_filter('ajax_query_attachments_args', function($query) {
    return $query;
});

// 14. Фильтры для WSDL (если используется)
add_filter('soap_wsdl_cache', function($cache) {
    return $cache;
});

// =============================================================================
// ДИАГНОСТИЧЕСКИЙ ЛОГ (можно удалить после проверки)
// =============================================================================
add_action('init', function() {
    if (defined('WP_DEBUG') && WP_DEBUG) {
        error_log('TSE UTF8MB4: Filters applied successfully');
        error_log('TSE UTF8MB4: DB Charset = ' . get_option('db_charset', 'not_set'));
        error_log('TSE UTF8MB4: DB Collate = ' . get_option('db_collate', 'not_set'));
        
        global $wpdb;
        if (!empty($wpdb)) {
            error_log('TSE UTF8MB4: wpdb charset = ' . ($wpdb->charset ?? 'not_set'));
            error_log('TSE UTF8MB4: wpdb collate = ' . ($wpdb->collate ?? 'not_set'));
        }
    }
}, 20);
*/

register_deactivation_hook(__FILE__, [\TSE\ContentGenerator\Plugin::class, 'deactivate']);