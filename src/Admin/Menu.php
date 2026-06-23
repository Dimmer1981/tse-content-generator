<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Admin;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Admin\Pages\AutoKeywordsPage;
use TSE\ContentGenerator\Admin\Pages\DashboardPage;
use TSE\ContentGenerator\Admin\Pages\DiagnosticsPage;
use TSE\ContentGenerator\Admin\Pages\ImageGenerationPage;
use TSE\ContentGenerator\Admin\Pages\ImageTestsPage;
use TSE\ContentGenerator\Admin\Pages\KeywordsPage;
use TSE\ContentGenerator\Admin\Pages\LogsPage;
use TSE\ContentGenerator\Admin\Pages\SettingsPage;

final class Menu
{
    private DashboardPage $dashboard;
    private SettingsPage $settings;
    private DiagnosticsPage $diagnostics;
    private KeywordsPage $keywords;
    private AutoKeywordsPage $autoKeywords;
    private LogsPage $logs;
    private ImageGenerationPage $images;
    private ImageTestsPage $imageTests;

    public function __construct(
        ?DashboardPage $dashboard = null,
        ?SettingsPage $settings = null,
        ?DiagnosticsPage $diagnostics = null,
        ?KeywordsPage $keywords = null,
        ?AutoKeywordsPage $autoKeywords = null,
        ?LogsPage $logs = null,
        ?ImageGenerationPage $images = null,
        ?ImageTestsPage $imageTests = null
    ) {
        $this->dashboard = $dashboard instanceof DashboardPage ? $dashboard : new DashboardPage();
        $this->settings = $settings instanceof SettingsPage ? $settings : new SettingsPage();
        $this->diagnostics = $diagnostics instanceof DiagnosticsPage ? $diagnostics : new DiagnosticsPage();
        $this->keywords = $keywords instanceof KeywordsPage ? $keywords : new KeywordsPage();
        $this->autoKeywords = $autoKeywords instanceof AutoKeywordsPage ? $autoKeywords : new AutoKeywordsPage();
        $this->logs = $logs instanceof LogsPage ? $logs : new LogsPage();
        $this->images = $images instanceof ImageGenerationPage ? $images : new ImageGenerationPage();
        $this->imageTests = $imageTests instanceof ImageTestsPage ? $imageTests : new ImageTestsPage();
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'addMenu']);

        // Регистрируем хуки страниц (admin_init, ajax и т.д.)
        $this->dashboard->register();
        $this->settings->register();
        $this->keywords->register();
        $this->autoKeywords->register();
        $this->logs->register();
        $this->diagnostics->register();
        $this->images->register();
    }

    public function addMenu(): void
    {
        add_menu_page(
            'TSE Content Generator',
            'TSE Генератор',
            'manage_options',
            'tse-cg',
            [$this->dashboard, 'render'],
            'dashicons-analytics',
            56
        );

        // Dashboard submenu (removes duplicate by using same slug as parent)
        add_submenu_page(
            'tse-cg',
            'Панель управления',
            'Панель управления',
            'manage_options',
            'tse-cg',
            [$this->dashboard, 'render']
        );

        // Keywords submenu (registered only once)
        add_submenu_page(
            'tse-cg',
            'Ключевые слова',
            'Ключевые слова',
            'manage_options',
            KeywordsPage::PAGE_SLUG,
            [$this->keywords, 'render']
        );

        // Auto-Keywords submenu
        add_submenu_page(
            'tse-cg',
            'Авто-ключи',
            'Авто-ключи',
            'manage_options',
            AutoKeywordsPage::PAGE_SLUG,
            [$this->autoKeywords, 'render']
        );

        // Settings submenu
        add_submenu_page(
            'tse-cg',
            'Настройки',
            'Настройки',
            'manage_options',
            SettingsPage::PAGE_SLUG,
            [$this->settings, 'render']
        );

        // Logs submenu
        add_submenu_page(
            'tse-cg',
            'Логи',
            'Логи',
            'manage_options',
            LogsPage::PAGE_SLUG,
            [$this->logs, 'render']
        );

        // Diagnostics submenu
        add_submenu_page(
            'tse-cg',
            'Диагностика',
            'Диагностика',
            'manage_options',
            DiagnosticsPage::PAGE_SLUG,
            [$this->diagnostics, 'render']
        );

        // Images submenu
        add_submenu_page(
            'tse-cg',
            'Изображения',
            'Изображения',
            'manage_options',
            ImageGenerationPage::PAGE_SLUG,
            [$this->images, 'render']
        );

        // Image Tests submenu
        add_submenu_page(
            'tse-cg',
            'Тесты изображений',
            'Тесты изображений',
            'manage_options',
            ImageTestsPage::PAGE_SLUG,
            [$this->imageTests, 'render']
        );
    }
}
