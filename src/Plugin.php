<?php

declare(strict_types=1);

namespace TSE\ContentGenerator;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Infra\ActionScheduler\Scheduler;
use TSE\ContentGenerator\Admin\Notices\ActionSchedulerNotice;
use TSE\ContentGenerator\Admin\Pages\DiagnosticsPage;
use TSE\ContentGenerator\Admin\Pages\SettingsPage;
use TSE\ContentGenerator\Admin\Pages\KeywordsPage;
use TSE\ContentGenerator\Admin\Menu;
use TSE\ContentGenerator\Admin\PostImageIntegration;
use TSE\ContentGenerator\Database\Migrations;
use TSE\ContentGenerator\Domain\Tasks\TaskManager;
use TSE\ContentGenerator\Domain\Orchestrator\OrchestratorService;
use TSE\ContentGenerator\Domain\Content\Generator;
use TSE\ContentGenerator\Domain\Content\SimilarityChecker;
use TSE\ContentGenerator\Domain\Content\InternalLinker;
use TSE\ContentGenerator\Domain\Services\MediaProcessor;
use TSE\ContentGenerator\Domain\Content\PromptBuilder;
use TSE\ContentGenerator\Infra\Mistral\MistralClient;
use TSE\ContentGenerator\Actions\Handlers\OutlineHandler;
use TSE\ContentGenerator\Actions\Handlers\ChunkingHandler;
use TSE\ContentGenerator\Actions\Handlers\ImageHandler;
use TSE\ContentGenerator\Actions\Handlers\GenerationHandler;
use TSE\ContentGenerator\Domain\Publishing\DraftScheduler;
use TSE\ContentGenerator\Admin\Pages\ImageGenerationPage;
use TSE\ContentGenerator\Infra\Cron\AutoKeywordsCron;
use TSE\ContentGenerator\Infra\Logger;

/**
 * Ручное подключение файлов с использованием правильных путей.
 * dirname(__DIR__) выводит нас в корень плагина из папки /src/.
 * Временно отключено для исправления проблемы с активацией.
 */
/*
$baseDir = dirname(__DIR__) . '/src/';
require_once $baseDir . 'Domain/Services/MediaProcessor.php';
require_once $baseDir . 'Domain/Content/PromptBuilder.php';
require_once $baseDir . 'Infra/Mistral/MistralClient.php';
require_once $baseDir . 'Actions/Handlers/OutlineHandler.php';
require_once $baseDir . 'Actions/Handlers/ChunkingHandler.php';
require_once $baseDir . 'Actions/Handlers/ImageHandler.php';
require_once $baseDir . 'Actions/Handlers/GenerationHandler.php';

// Проверяем наличие опциональных сервисов перед подключением
if (file_exists($baseDir . 'Domain/Services/AutoPurgeService.php')) {
    require_once $baseDir . 'Domain/Services/AutoPurgeService.php';
}
if (file_exists($baseDir . 'Actions/KeywordExpansionAction.php')) {
    require_once $baseDir . 'Actions/KeywordExpansionAction.php';
}
*/

final class Plugin
{
    private ?DiagnosticsPage $diagnosticsPage = null;
    private ?MistralClient $mistralClient = null;
    private ?PromptBuilder $promptBuilder = null;

    public function init(): void
    {
        // Фаза 2: Базовые сервисы
        add_action('init', function() {
            $this->mistralClient = new MistralClient();
            $this->promptBuilder = new PromptBuilder();
        }, 10);

        // Фаза 3: Schedulers & Handlers (GLOBAL - for ActionScheduler)
        add_action('init', [$this, 'registerSchedulers'], 20);

        // Фаза 4: Админка (на правильном хуке init)
        add_action('init', [$this, 'initAdminInterface'], 30);

        // Фаза 5: Системные процессы
        add_action('admin_init', [$this, 'maybeRunMigrations']);
        add_filter('cron_schedules', [$this, 'registerCronSchedules']);
        add_filter('cron_schedules', [AutoKeywordsCron::class, 'registerSchedules']);
        add_action('tse_cg_orchestrator_tick', [$this, 'runOrchestrator']);

        $this->ensureOrchestratorScheduled();

        // Фаза 6: Draft Scheduler - автоматическое планирование черновиков
        $this->initDraftScheduler();

        // Фаза 7: Auto-Keywords Cron
        $this->initAutoKeywordsCron();
    }

    /**
     * Initialize the Draft Scheduler for automatic post scheduling.
     */
    private function initDraftScheduler(): void
    {
        $logger = new Logger();
        $draftScheduler = new DraftScheduler($logger);
        $draftScheduler->register();
        DraftScheduler::ensureScheduled();
    }

    /**
     * Initialize Auto-Keywords Cron for automatic keyword discovery.
     */
    private function initAutoKeywordsCron(): void
    {
        $cron = new AutoKeywordsCron();
        $cron->register();
        $cron->ensureScheduled();
    }

    public function registerSchedulers(): void
    {
        global $wpdb;
        
        // CRITICAL: Force UTF-8 encoding for ALL database operations
        // Only run if not in admin context that might cause headers issues
        if (!is_admin() || !headers_sent()) {
            $wpdb->query("SET NAMES 'utf8mb4'");
            $wpdb->query("SET CHARACTER SET 'utf8mb4'");
            $wpdb->query("SET collation_connection = 'utf8mb4_unicode_ci'");
        }
        
        $logger = new Logger();
        $taskManager = new TaskManager($wpdb);
        $mediaProcessor = new MediaProcessor($wpdb);
        
        // Dependency Injection согласно ТЗ
        $outlineHandler = new OutlineHandler($taskManager, $this->promptBuilder, $this->mistralClient, $logger);
        $chunkingHandler = new ChunkingHandler($taskManager, $this->promptBuilder, $this->mistralClient, $logger);
        $imageHandler = new ImageHandler($taskManager, $this->mistralClient, $mediaProcessor, $logger);
        $generator = new Generator(null, null, $taskManager, $logger, $imageHandler);
        $similarityChecker = new SimilarityChecker($wpdb, $logger);
        $internalLinker = new InternalLinker($wpdb);
        $generationHandler = new GenerationHandler($taskManager, $generator, $similarityChecker, $internalLinker, $mediaProcessor, $logger, $wpdb);
        $orchestrator = new OrchestratorService($wpdb, $taskManager);

        $scheduler = new Scheduler($generationHandler, $outlineHandler, $chunkingHandler, $imageHandler, $orchestrator);
        $scheduler->registerHooks();

        // CRITICAL: Register image generation hook GLOBALLY (not just in admin)
        // This hook is called by Action Scheduler via WP Cron, not admin context
        $imageGenerationPage = new ImageGenerationPage();
        add_action('tse_generate_post_images', [$imageGenerationPage, 'handleGeneratePostImages']);
    }

    public function initAdminInterface(): void
    {
        if (!is_admin()) return;

        // Menu class handles registration of all admin pages
        (new Menu())->register();
        
        // Register Action Scheduler notice separately
        (new ActionSchedulerNotice())->register();

        // Post list row action + post editor meta box for image generation
        (new PostImageIntegration())->register();

        // Register admin_post handlers that need to be globally available
        $diagnosticsPage = new DiagnosticsPage();
        add_action('admin_post_tse_force_create_tasks', [$diagnosticsPage, 'handleForceCreateTasks']);
        add_action('admin_post_tse_run_orchestrator', [$diagnosticsPage, 'handleRunOrchestrator']);
        add_action('admin_post_tse_cleanup_old_tasks', [$diagnosticsPage, 'handleCleanupOldTasks']);
        add_action('admin_post_tse_force_db_update', [$diagnosticsPage, 'handleForceDbUpdate']);
    }

    public function maybeRunMigrations(): void
    {
        Migrations::maybeUpgrade();
        Migrations::forceCheckColumns();
    }

    public function registerCronSchedules(array $schedules): array
    {
        if (!isset($schedules['tse_cg_15min'])) {
            $schedules['tse_cg_15min'] = [
                'interval' => 900,
                'display'  => 'Every 15 minutes (TSE)',
            ];
        }
        return $schedules;
    }

    public function runOrchestrator(): void
    {
        global $wpdb;

        error_log('TSE: Orchestrator cron tick fired at ' . current_time('mysql'));
        $taskManager = new TaskManager($wpdb);
        (new OrchestratorService($wpdb, $taskManager))->run();
        error_log('TSE: Orchestrator cron tick completed at ' . current_time('mysql'));
    }

    private function ensureOrchestratorScheduled(): void
    {
        if (!wp_next_scheduled('tse_cg_orchestrator_tick')) {
            wp_schedule_event(time() + 300, 'tse_cg_15min', 'tse_cg_orchestrator_tick');
        }
    }

    public static function deactivate(): void
    {
        // Unschedule orchestrator
        $timestamp = wp_next_scheduled('tse_cg_orchestrator_tick');
        if ($timestamp) {
            wp_unschedule_event($timestamp, 'tse_cg_orchestrator_tick');
        }

        // Unschedule draft scheduler
        DraftScheduler::unschedule();

        // Unschedule auto-keywords cron
        AutoKeywordsCron::unschedule();
    }

    public function registerAdminUi(): void {}
}