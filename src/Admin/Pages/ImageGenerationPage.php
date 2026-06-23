<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Admin\Pages;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Domain\Images\QuotaTracker;
use TSE\ContentGenerator\Domain\Images\ProviderManager;
use TSE\ContentGenerator\Domain\Images\ImageInserter;
use TSE\ContentGenerator\Infra\Logger;

/**
 * Admin page for image generation settings.
 */
final class ImageGenerationPage
{
    public const PAGE_SLUG = 'tse-cg-images';

    public function render(): void
    {
        $this->handleActions();

        $quota = new QuotaTracker();
        $stats = $quota->getStats();

        $mistralKeySet = !empty(get_option('tse_cg_mistral_key_1')) || !empty(get_option('tse_cg_mistral_key_2'));
        $cfWorkerSet = !empty(get_option('tse_cf_worker_url'));
        $falKeySet = !empty(get_option('tse_fal_api_key'));
        $bytezKeySet = !empty(get_option('tse_bytez_api_key'));
        $hordeEnabled = (bool) get_option('tse_horde_enabled', false);
        $pexelsKeySet = !empty(get_option('tse_pexels_api_key'));
        $pixabayKeySet = !empty(get_option('tse_pixabay_api_key'));
        $unsplashKeySet = !empty(get_option('tse_unsplash_access_key'));

        $srcDir = dirname(__DIR__, 2);
        $mistralFileExists = file_exists($srcDir . '/Domain/Images/Providers/MistralFluxProvider.php');
        $cloudflareFileExists = file_exists($srcDir . '/Domain/Images/Providers/CloudflareProvider.php');
        $puterFileExists = file_exists($srcDir . '/Domain/Images/Providers/PuterProvider.php');
        $falProxyFileExists = file_exists($srcDir . '/Domain/Images/Providers/FalProxyProvider.php');
        $falFileExists = file_exists($srcDir . '/Domain/Images/Providers/FalAiProvider.php');
        $bytezFileExists = file_exists($srcDir . '/Domain/Images/Providers/BytezProvider.php');
        $hordeFileExists = file_exists($srcDir . '/Domain/Images/Providers/StableHordeProvider.php');
        $pexelsFileExists = file_exists($srcDir . '/Domain/Images/Providers/PexelsProvider.php');
        $pixabayFileExists = file_exists($srcDir . '/Domain/Images/Providers/PixabayProvider.php');
        $unsplashFileExists = file_exists($srcDir . '/Domain/Images/Providers/UnsplashProvider.php');
        ?>
        <div class="wrap">
            <h1>Генерация изображений</h1>

            <p>
                <a href="<?php echo esc_url(admin_url('admin.php?page=tse-cg-image-tests')); ?>" class="button button-secondary">
                    Сравнить все провайдеры
                </a>
            </p>

            <?php $this->renderNotices(); ?>

            <!-- TOOLS AT TOP -->
            <div class="card" style="max-width: 800px; margin-bottom: 20px; background: #f0f6fc;">
                <h2>🔧 Инструменты</h2>

                <div style="display: flex; gap: 15px; flex-wrap: wrap; align-items: flex-start;">
                    <form method="post">
                        <?php wp_nonce_field('tse_scan_posts', 'tse_scan_posts_nonce'); ?>
                        <input type="hidden" name="tse_action" value="scan_posts">
                        <button type="submit" class="button button-secondary button-large">
                            🔍 Сканировать посты без изображений
                        </button>
                    </form>

                    <form method="post" onsubmit="return confirm('Запустить генерацию для всех постов с недостаточным количеством изображений?');">
                        <?php wp_nonce_field('tse_generate_missing', 'tse_generate_missing_nonce'); ?>
                        <input type="hidden" name="tse_action" value="generate_missing">
                        <button type="submit" class="button button-primary button-large">
                            🚀 Сгенерировать недостающие
                        </button>
                    </form>
                </div>

                <!-- CLEANUP SECTION -->
                <div style="margin-top: 20px; padding-top: 15px; border-top: 1px solid #c3c4c7;">
                    <h3 style="color: #d63638; margin-top: 0;">Очистка сгенерированных изображений</h3>
                    <p class="description">
                        Удалит <strong>ВСЕ</strong> сгенерированные плагином изображения из медиабиблиотеки,
                        снимет featured image с постов и вырежет inline-изображения из контента.
                    </p>

                    <form method="post" id="tse-cleanup-form">
                        <?php wp_nonce_field('tse_cleanup_images', 'tse_cleanup_images_nonce'); ?>
                        <input type="hidden" name="tse_action" value="cleanup_images">

                        <div style="display: flex; gap: 10px; align-items: center; flex-wrap: wrap; margin-top: 10px;">
                            <label style="display: flex; align-items: center; gap: 4px;">
                                <input type="checkbox" name="cleanup_media" value="1" checked>
                                Удалить файлы из медиабиблиотеки
                            </label>
                            <label style="display: flex; align-items: center; gap: 4px;">
                                <input type="checkbox" name="cleanup_featured" value="1" checked>
                                Снять featured image
                            </label>
                            <label style="display: flex; align-items: center; gap: 4px;">
                                <input type="checkbox" name="cleanup_inline" value="1" checked>
                                Вырезать inline из контента
                            </label>
                        </div>

                        <div style="margin-top: 10px;">
                            <button type="submit" class="button" style="color: #d63638; border-color: #d63638;"
                                    onclick="return confirm('ВНИМАНИЕ! Это удалит ВСЕ сгенерированные изображения без возможности восстановления.\n\nПродолжить?');">
                                🗑️ Удалить все сгенерированные изображения
                            </button>
                        </div>
                    </form>
                </div>

                <p class="description" style="margin-top: 10px;">
                    Сканирование и генерация здесь — только <strong>featured image</strong>.
                    Inline-изображения генерируются автоматически в FSM-пайплайне (шаг image).
                </p>
            </div>

            <!-- Recent Generations -->
            <?php $this->renderRecentGenerations(); ?>

            <form method="post" action="options.php">
                <?php settings_fields('tse_images'); ?>

                <!-- Provider Status with Toggle Controls -->
                <div class="card" style="max-width: 800px; margin-bottom: 20px;">
                    <h2>Статус провайдеров</h2>
                    <p class="description">Включайте/отключайте провайдеры без удаления API-ключей и настроек.</p>
                    <table class="widefat" style="margin-top: 10px;">
                        <thead>
                            <tr>
                                <th style="width:50px;">Вкл</th>
                                <th>Провайдер</th>
                                <th>Модуль</th>
                                <th>Настроен</th>
                                <th>Использовано</th>
                                <th>Лимит</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr>
                                <td><input type="checkbox" name="tse_image_provider_mistral_enabled" value="1" <?php checked(get_option('tse_image_provider_mistral_enabled', 1)); ?>></td>
                                <td><strong>1. Mistral FLUX Pro</strong></td>
                                <td><?php echo $mistralFileExists ? '<span style="color:green;">OK</span>' : '<span style="color:orange;">!</span>'; ?></td>
                                <td><?php echo $mistralKeySet ? '<span style="color:green;">OK</span>' : '<span style="color:red;">NO</span>'; ?></td>
                                <td><?php echo esc_html((string) ($stats['mistral']['used'] ?? 0)); ?></td>
                                <td>No limit</td>
                            </tr>
                            <tr>
                                <td><input type="checkbox" name="tse_image_provider_cloudflare_enabled" value="1" <?php checked(get_option('tse_image_provider_cloudflare_enabled', 1)); ?>></td>
                                <td><strong>2. Cloudflare AI (FLUX.1 / SDXL)</strong></td>
                                <td><?php echo $cloudflareFileExists ? '<span style="color:green;">OK</span>' : '<span style="color:orange;">!</span>'; ?></td>
                                <td><?php echo $cfWorkerSet ? '<span style="color:green;">OK</span>' : '<span style="color:red;">NO</span>'; ?></td>
                                <td><?php echo esc_html((string) ($stats['cloudflare']['used'] ?? 0)); ?></td>
                                <td>No limit (free)</td>
                            </tr>
                            <tr>
                                <td><input type="checkbox" name="tse_image_provider_puter_enabled" value="1" <?php checked(get_option('tse_image_provider_puter_enabled', 1)); ?>></td>
                                <td><strong>3. Pollinations.ai (via Worker)</strong></td>
                                <td><?php echo $puterFileExists ? '<span style="color:green;">OK</span>' : '<span style="color:orange;">!</span>'; ?></td>
                                <td><?php echo $cfWorkerSet ? '<span style="color:green;">OK</span>' : '<span style="color:red;">NO</span>'; ?></td>
                                <td><?php echo esc_html((string) ($stats['puter']['used'] ?? 0)); ?></td>
                                <td>No limit (free)</td>
                            </tr>
                            <tr>
                                <td><input type="checkbox" name="tse_image_provider_fal_proxy_enabled" value="1" <?php checked(get_option('tse_image_provider_fal_proxy_enabled', 1)); ?>></td>
                                <td><strong>4. fal.ai via Proxy (FLUX Pro)</strong></td>
                                <td><?php echo $falProxyFileExists ? '<span style="color:green;">OK</span>' : '<span style="color:orange;">!</span>'; ?></td>
                                <td><?php echo $cfWorkerSet ? '<span style="color:green;">OK</span>' : '<span style="color:red;">NO</span>'; ?></td>
                                <td><?php echo esc_html((string) ($stats['fal']['used'] ?? 0)); ?></td>
                                <td>No limit ($0.003/img)</td>
                            </tr>
                            <tr>
                                <td><input type="checkbox" name="tse_image_provider_fal_enabled" value="1" <?php checked(get_option('tse_image_provider_fal_enabled', 1)); ?>></td>
                                <td><strong>4b. fal.ai Direct (устаревший)</strong></td>
                                <td><?php echo $falFileExists ? '<span style="color:green;">OK</span>' : '<span style="color:orange;">!</span>'; ?></td>
                                <td><?php echo $falKeySet ? '<span style="color:green;">OK</span>' : '<span style="color:red;">NO</span>'; ?></td>
                                <td><?php echo esc_html((string) ($stats['fal']['used'] ?? 0)); ?></td>
                                <td>No limit ($0.003/img)</td>
                            </tr>
                            <tr>
                                <td><input type="checkbox" name="tse_image_provider_bytez_enabled" value="1" <?php checked(get_option('tse_image_provider_bytez_enabled', 1)); ?>></td>
                                <td><strong>5. Bytez SDXL</strong></td>
                                <td><?php echo $bytezFileExists ? '<span style="color:green;">OK</span>' : '<span style="color:orange;">!</span>'; ?></td>
                                <td><?php echo $bytezKeySet ? '<span style="color:green;">OK</span>' : '<span style="color:red;">NO</span>'; ?></td>
                                <td><?php echo esc_html((string) ($stats['bytez']['used'] ?? 0)); ?></td>
                                <td><?php echo esc_html((string) ($stats['bytez']['limit'] ?? 250)); ?>/month</td>
                            </tr>
                            <tr>
                                <td><input type="checkbox" name="tse_image_provider_horde_enabled" value="1" <?php checked(get_option('tse_image_provider_horde_enabled', 1)); ?>></td>
                                <td><strong>6. Stable Horde</strong></td>
                                <td><?php echo $hordeFileExists ? '<span style="color:green;">OK</span>' : '<span style="color:orange;">!</span>'; ?></td>
                                <td><?php echo $hordeEnabled ? '<span style="color:green;">ON</span>' : '<span style="color:#999;">OFF</span>'; ?></td>
                                <td><?php echo esc_html((string) ($stats['horde']['used'] ?? 0)); ?></td>
                                <td>No limit (slow)</td>
                            </tr>
                            <tr style="background: #f0f6fc;">
                                <td colspan="6" style="padding: 6px 10px; font-weight: 600; color: #2271b1;">Стоковые фото (фолбэк)</td>
                            </tr>
                            <tr>
                                <td><input type="checkbox" name="tse_image_provider_pexels_enabled" value="1" <?php checked(get_option('tse_image_provider_pexels_enabled', 0)); ?>></td>
                                <td><strong>7. Pexels</strong></td>
                                <td><?php echo $pexelsFileExists ? '<span style="color:green;">OK</span>' : '<span style="color:orange;">!</span>'; ?></td>
                                <td><?php echo $pexelsKeySet ? '<span style="color:green;">OK</span>' : '<span style="color:red;">NO</span>'; ?></td>
                                <td><?php echo esc_html((string) ($stats['pexels']['used'] ?? 0)); ?></td>
                                <td>200/hr (free)</td>
                            </tr>
                            <tr>
                                <td><input type="checkbox" name="tse_image_provider_pixabay_enabled" value="1" <?php checked(get_option('tse_image_provider_pixabay_enabled', 0)); ?>></td>
                                <td><strong>8. Pixabay</strong></td>
                                <td><?php echo $pixabayFileExists ? '<span style="color:green;">OK</span>' : '<span style="color:orange;">!</span>'; ?></td>
                                <td><?php echo $pixabayKeySet ? '<span style="color:green;">OK</span>' : '<span style="color:red;">NO</span>'; ?></td>
                                <td><?php echo esc_html((string) ($stats['pixabay']['used'] ?? 0)); ?></td>
                                <td>100/min (free)</td>
                            </tr>
                            <tr>
                                <td><input type="checkbox" name="tse_image_provider_unsplash_enabled" value="1" <?php checked(get_option('tse_image_provider_unsplash_enabled', 0)); ?>></td>
                                <td><strong>9. Unsplash</strong></td>
                                <td><?php echo $unsplashFileExists ? '<span style="color:green;">OK</span>' : '<span style="color:orange;">!</span>'; ?></td>
                                <td><?php echo $unsplashKeySet ? '<span style="color:green;">OK</span>' : '<span style="color:red;">NO</span>'; ?></td>
                                <td><?php echo esc_html((string) ($stats['unsplash']['used'] ?? 0)); ?></td>
                                <td>50/hr (free, attribution)</td>
                            </tr>
                        </tbody>
                    </table>
                </div>

                <!-- Cloudflare Worker Settings (MOST IMPORTANT) -->
                <div class="card" style="max-width: 800px; margin-bottom: 20px; border-left: 4px solid #2271b1;">
                    <h2>Cloudflare Worker</h2>
                    <p class="description">
                        URL воркера включает провайдеры Cloudflare AI, Pollinations.ai и fal.ai proxy.
                        См. <code>README-cloudflare.md</code> для инструкций по развёртыванию.
                    </p>

                    <table class="form-table">
                        <tr>
                            <th><label for="tse_cf_worker_url">URL воркера</label></th>
                            <td>
                                <input type="url" id="tse_cf_worker_url" name="tse_cf_worker_url"
                                       value="<?php echo esc_attr(get_option('tse_cf_worker_url')); ?>"
                                       class="regular-text" placeholder="https://worker.yourname.workers.dev">
                                <p class="description">URL вашего развёрнутого Cloudflare Worker</p>
                            </td>
                        </tr>
                        <tr>
                            <th>Модель Cloudflare AI</th>
                            <td>
                                <?php $cfModel = get_option('tse_cf_model', 'flux'); ?>
                                <label style="margin-right: 20px;">
                                    <input type="radio" name="tse_cf_model" value="flux" <?php checked($cfModel, 'flux'); checked($cfModel, '9b'); ?>>
                                    FLUX.1 Schnell — лучшее качество
                                </label>
                                <label>
                                    <input type="radio" name="tse_cf_model" value="lightning" <?php checked($cfModel, 'lightning'); checked($cfModel, '4b'); ?>>
                                    SDXL Lightning — максимальная скорость
                                </label>
                            </td>
                        </tr>
                    </table>
                </div>

                <!-- Mistral Settings (Priority 1) -->
                <div class="card" style="max-width: 800px; margin-bottom: 20px;">
                    <h2>Приоритет 1: Mistral FLUX 1.1 Pro</h2>
                    <p class="description">
                        API ключи Mistral настраиваются в разделе
                        <a href="<?php echo esc_url(admin_url('admin.php?page=tse-cg-settings')); ?>"><strong>Настройки</strong></a>.
                        <?php if ($mistralKeySet): ?>
                            <span style="color:green;">&#10003; Ключ настроен</span>
                        <?php else: ?>
                            <span style="color:red;">&#10007; Ключ не настроен</span>
                        <?php endif; ?>
                    </p>
                    <table class="form-table">
                        <tr>
                            <th>Тест генерации</th>
                            <td>
                                <button type="button" class="button button-primary" onclick="testProvider('mistral')" <?php echo !$mistralKeySet ? 'disabled' : ''; ?>>
                                    Тест изображения
                                </button>
                                <span id="test_result_mistral" style="margin-left: 10px;"></span>
                            </td>
                        </tr>
                    </table>
                    <p class="description">
                        Использовано: <?php echo esc_html((string) ($stats['mistral']['used'] ?? 0)); ?> изображений
                    </p>
                </div>

                <!-- Cloudflare AI Settings (Priority 2) -->
                <div class="card" style="max-width: 800px; margin-bottom: 20px;">
                    <h2>Приоритет 2: Cloudflare AI (FLUX.1 Schnell / SDXL Lightning)</h2>
                    <p class="description">
                        Использует Cloudflare Workers AI через CF Worker. Есть бесплатный тариф.
                        <?php if (!$cfWorkerSet): ?>
                            <br><span style="color:#d63638;">Сначала укажите URL воркера выше!</span>
                        <?php endif; ?>
                    </p>
                    <table class="form-table">
                        <tr>
                            <th>Тест провайдера</th>
                            <td>
                                <button type="button" class="button" onclick="testProvider('cloudflare', 'flux')" <?php echo !$cfWorkerSet ? 'disabled' : ''; ?>>
                                    🧪 Test FLUX.1 Schnell
                                </button>
                                <button type="button" class="button" onclick="testProvider('cloudflare', 'lightning')" <?php echo !$cfWorkerSet ? 'disabled' : ''; ?>>
                                    🧪 Test SDXL Lightning
                                </button>
                                <span id="test_result_cloudflare" style="margin-left: 10px;"></span>
                            </td>
                        </tr>
                    </table>
                    <p class="description">
                        Использовано: <?php echo esc_html((string) ($stats['cloudflare']['used'] ?? 0)); ?> изображений
                    </p>
                </div>

                <!-- Puter.js Settings (Priority 3) -->
                <div class="card" style="max-width: 800px; margin-bottom: 20px;">
                    <h2>Приоритет 3: Pollinations.ai (через Worker)</h2>
                    <p class="description">
                        Использует Pollinations.ai через CF Worker прокси. Полностью бесплатно, API ключ не нужен.
                        <?php if (!$cfWorkerSet): ?>
                            <br><span style="color:#d63638;">Сначала укажите URL воркера выше!</span>
                        <?php endif; ?>
                    </p>
                    <table class="form-table">
                        <tr>
                            <th>Тест провайдера</th>
                            <td>
                                <button type="button" class="button" onclick="testProvider('puter')" <?php echo !$cfWorkerSet ? 'disabled' : ''; ?>>
                                    🧪 Test Pollinations.ai
                                </button>
                                <span id="test_result_puter" style="margin-left: 10px;"></span>
                            </td>
                        </tr>
                    </table>
                    <p class="description">
                        Использовано: <?php echo esc_html((string) ($stats['puter']['used'] ?? 0)); ?> изображений
                    </p>
                </div>

                <!-- fal.ai via Proxy Settings (Priority 4) -->
                <div class="card" style="max-width: 800px; margin-bottom: 20px;">
                    <h2>Приоритет 4: fal.ai через Proxy (FLUX Pro)</h2>
                    <p class="description">
                        Использует fal.ai через CF Worker прокси. Требуется <code>FAL_API_KEY</code> в секретах Worker.
                        ~$0.003 за изображение.
                        <?php if (!$cfWorkerSet): ?>
                            <br><span style="color:#d63638;">Сначала укажите URL воркера выше!</span>
                        <?php endif; ?>
                    </p>
                    <table class="form-table">
                        <tr>
                            <th>Тест провайдера</th>
                            <td>
                                <button type="button" class="button" onclick="testProvider('fal_proxy')" <?php echo !$cfWorkerSet ? 'disabled' : ''; ?>>
                                    🧪 Test fal.ai Proxy
                                </button>
                                <span id="test_result_fal_proxy" style="margin-left: 10px;"></span>
                            </td>
                        </tr>
                    </table>
                    <p class="description">
                        Использовано: <?php echo esc_html((string) ($stats['fal']['used'] ?? 0)); ?> изображений
                    </p>
                </div>

                <!-- fal.ai Direct Settings (legacy) -->
                <div class="card" style="max-width: 800px; margin-bottom: 20px;">
                    <h2>fal.ai Direct (устаревший)</h2>
                    <p class="description">
                        Прямой доступ к fal.ai — используйте Приоритет 4 (через Proxy) при гео-ограничениях.
                    </p>

                    <table class="form-table">
                        <tr>
                            <th><label for="tse_fal_api_key">API Key</label></th>
                            <td>
                                <input type="password" id="tse_fal_api_key" name="tse_fal_api_key"
                                       value="<?php echo esc_attr(get_option('tse_fal_api_key')); ?>" class="regular-text">
                                <button type="button" class="button" onclick="testFalKey()">Проверить ключ</button>
                                <span id="fal_test_result"></span>
                                <p class="description">
                                    <a href="https://fal.ai/" target="_blank">fal.ai</a> -
                                    FLUX.1 Schnell, $0.003/image
                                </p>
                            </td>
                        </tr>
                    </table>
                </div>

                <!-- Bytez Settings (Priority 5) -->
                <div class="card" style="max-width: 800px; margin-bottom: 20px;">
                    <h2>Приоритет 5: Bytez SDXL</h2>
                    <p class="description">
                        Stable Diffusion XL через Bytez API. Лимит 250 изображений в месяц на бесплатном тарифе.
                    </p>

                    <table class="form-table">
                        <tr>
                            <th><label for="tse_bytez_api_key">API Key</label></th>
                            <td>
                                <input type="password" id="tse_bytez_api_key" name="tse_bytez_api_key"
                                       value="<?php echo esc_attr(get_option('tse_bytez_api_key')); ?>" class="regular-text">
                                <button type="button" class="button" onclick="testBytezKey()">Проверить ключ</button>
                                <span id="bytez_test_result"></span>
                                <p class="description"><a href="https://bytez.com" target="_blank">bytez.com</a></p>
                            </td>
                        </tr>
                        <tr>
                            <th>Тест генерации</th>
                            <td>
                                <button type="button" class="button" onclick="testProvider('bytez')" <?php echo !$bytezKeySet ? 'disabled' : ''; ?>>
                                    🧪 Тест изображения
                                </button>
                                <span id="test_result_bytez" style="margin-left: 10px;"></span>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="tse_bytez_model">Модель</label></th>
                            <td>
                                <?php
                                $currentModel = get_option('tse_bytez_model', 'stabilityai/stable-diffusion-xl-base-1.0');
                                $srcDir2 = dirname(__DIR__, 2);
                                $bytezFile = $srcDir2 . '/Domain/Images/Providers/BytezProvider.php';
                                $models = [];
                                if (file_exists($bytezFile)) {
                                    require_once $bytezFile;
                                    if (defined('TSE\\ContentGenerator\\Domain\\Images\\Providers\\BytezProvider::AVAILABLE_MODELS')) {
                                        $models = \TSE\ContentGenerator\Domain\Images\Providers\BytezProvider::AVAILABLE_MODELS;
                                    }
                                }
                                ?>
                                <select id="tse_bytez_model" name="tse_bytez_model">
                                    <?php foreach ($models as $modelId => $info): ?>
                                        <option value="<?php echo esc_attr($modelId); ?>" <?php selected($currentModel, $modelId); ?>>
                                            <?php echo esc_html($info[0] . ' (' . $info[1] . ', ' . $info[2] . ', Rating: ' . $info[3] . '/10)'); ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                    </table>

                    <?php
                    $bytezUsed = $stats['bytez']['used'];
                    $bytezLimit = $stats['bytez']['limit'] ?? 250;
                    $bytezPercent = $bytezLimit > 0 ? min(100, round(($bytezUsed / $bytezLimit) * 100)) : 0;
                    ?>
                    <div style="background:#e5e5e5;height:20px;border-radius:4px;max-width:300px;margin-top:10px;">
                        <div style="background:<?php echo $bytezPercent > 80 ? '#dc3232' : '#46b450'; ?>;height:100%;width:<?php echo (int) $bytezPercent; ?>%;"></div>
                    </div>
                    <p><?php echo (int) $bytezUsed; ?> / <?php echo (int) $bytezLimit; ?></p>
                </div>

                <!-- Stable Horde Settings (Priority 6) -->
                <div class="card" style="max-width: 800px; margin-bottom: 20px;">
                    <h2>Приоритет 6: Stable Horde (экстренный резерв)</h2>
                    <p class="description">
                        Общественный, бесплатный, но медленный (10с-5мин ожидание). Используйте в крайнем случае.
                    </p>

                    <table class="form-table">
                        <tr>
                            <th>Включить</th>
                            <td>
                                <label>
                                    <input type="checkbox" name="tse_horde_enabled" value="1"
                                           <?php checked(get_option('tse_horde_enabled', false)); ?>>
                                    Использовать AI Horde как fallback (бесплатно, но медленно)
                                </label>
                                <p class="description">
                                    <a href="https://stablehorde.net/" target="_blank">stablehorde.net</a> -
                                    бесплатный, community-powered. Анонимный доступ, ожидание 10с-5мин.
                                </p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="tse_horde_api_key">API Key</label></th>
                            <td>
                                <input type="text" id="tse_horde_api_key" name="tse_horde_api_key"
                                       value="<?php echo esc_attr(get_option('tse_horde_api_key', '0000000000')); ?>" class="regular-text">
                                <p class="description">Оставьте <code>0000000000</code> для анонимного доступа (низкий приоритет)</p>
                            </td>
                        </tr>
                        <tr>
                            <th>Тест генерации</th>
                            <td>
                                <button type="button" class="button" onclick="testProvider('horde')" <?php echo !$hordeEnabled ? 'disabled' : ''; ?>>
                                    🧪 Тест изображения
                                </button>
                                <span id="test_result_horde" style="margin-left: 10px;"></span>
                                <p class="description" style="color: #d63638;">⚠️ Может занять 1-5 минут!</p>
                            </td>
                        </tr>
                    </table>
                </div>

                <!-- Stock Photo Providers (Fallback) -->
                <div class="card" style="max-width: 800px; margin-bottom: 20px; border-left: 4px solid #72aee6;">
                    <h2>Стоковые фото (фолбэк)</h2>
                    <p class="description">
                        Бесплатные фотостоки как последний резерв, когда все AI-генераторы недоступны.
                        Приоритет 10-12: срабатывают только после провала всех AI-провайдеров.
                        API-ключи бесплатные — регистрация на сайте каждого сервиса.
                    </p>

                    <table class="form-table">
                        <tr>
                            <th><label for="tse_pexels_api_key">Pexels API Key</label></th>
                            <td>
                                <input type="text" id="tse_pexels_api_key" name="tse_pexels_api_key"
                                       value="<?php echo esc_attr(get_option('tse_pexels_api_key', '')); ?>"
                                       class="regular-text" placeholder="Ваш API ключ Pexels">
                                <p class="description">
                                    Получить бесплатно: <a href="https://www.pexels.com/api/" target="_blank">pexels.com/api</a>
                                    — 200 запросов/час, атрибуция не требуется
                                </p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="tse_pixabay_api_key">Pixabay API Key</label></th>
                            <td>
                                <input type="text" id="tse_pixabay_api_key" name="tse_pixabay_api_key"
                                       value="<?php echo esc_attr(get_option('tse_pixabay_api_key', '')); ?>"
                                       class="regular-text" placeholder="Ваш API ключ Pixabay">
                                <p class="description">
                                    Получить бесплатно: <a href="https://pixabay.com/api/docs/" target="_blank">pixabay.com/api</a>
                                    — 100 запросов/мин, атрибуция не требуется
                                </p>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="tse_unsplash_access_key">Unsplash Access Key</label></th>
                            <td>
                                <input type="text" id="tse_unsplash_access_key" name="tse_unsplash_access_key"
                                       value="<?php echo esc_attr(get_option('tse_unsplash_access_key', '')); ?>"
                                       class="regular-text" placeholder="Ваш Access Key Unsplash">
                                <p class="description">
                                    Получить бесплатно: <a href="https://unsplash.com/developers" target="_blank">unsplash.com/developers</a>
                                    — 50 запросов/час, требуется атрибуция (ссылка на фотографа)
                                </p>
                            </td>
                        </tr>
                    </table>
                </div>

                <!-- Generation Settings -->
                <div class="card" style="max-width: 800px; margin-bottom: 20px;">
                    <h2>⚙️ Настройки</h2>

                    <table class="form-table">
                        <tr>
                            <th><label for="tse_inline_image_count">Inline изображений</label></th>
                            <td>
                                <input type="number" id="tse_inline_image_count" name="tse_inline_image_count"
                                       value="<?php echo esc_attr((string) get_option('tse_inline_image_count', 2)); ?>"
                                       min="1" max="3" class="small-text">
                                <p class="description">Количество inline-изображений на статью (1-3). Ограничивается числом eligible H2.</p>

                                <div style="background: #f0f6fc; padding: 10px; border-radius: 4px; margin-top: 10px;">
                                    <strong>Справка (SEO 2026):</strong><br>
                                    <small>
                                        Ранее использовалась автоматическая формула:
                                        <code>clamp(round(chars / 2800), 0, 8)</code><br>
                                        Теперь количество задаётся вручную (1-3).<br><br>
                                        <strong>Правила размещения:</strong><br>
                                        • Максимум ≤ количества eligible H2<br>
                                        • Исключаются intro/FAQ/conclusion заголовки<br>
                                        • Дистанция между изображениями ≥ 2000 символов<br>
                                        • Вставка после 1-го абзаца раздела<br>
                                        • Не вставлять рядом с &lt;table&gt; (300 символов до/после)
                                    </small>
                                </div>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="tse_image_delay">Задержка (сек)</label></th>
                            <td>
                                <input type="number" id="tse_image_delay" name="tse_image_delay"
                                       value="<?php echo esc_attr(get_option('tse_image_delay', 2)); ?>"
                                       min="0" max="30" class="small-text">
                                <p class="description">Пауза между генерацией изображений</p>
                            </td>
                        </tr>
                    </table>
                </div>

                <?php submit_button('Сохранить настройки'); ?>
            </form>
        </div>

        <!-- Image Preview Modal -->
        <div id="tse-image-modal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.8); z-index:100000; cursor:pointer;" onclick="this.style.display='none'">
            <img id="tse-modal-image" style="max-width:90%; max-height:90%; position:absolute; top:50%; left:50%; transform:translate(-50%,-50%); border-radius:8px; box-shadow:0 4px 20px rgba(0,0,0,0.5);">
            <span style="position:absolute; top:20px; right:30px; color:#fff; font-size:30px; cursor:pointer;">&times;</span>
        </div>

        <script>
        var tseAjaxNonce = '<?php echo esc_js(wp_create_nonce('tse_ajax_test_provider')); ?>';

        function testProvider(provider, model) {
            var result = document.getElementById('test_result_' + provider);
            result.innerHTML = '<span style="color:blue;">⏳ Генерация... (может занять 10-60 сек)</span>';

            var formData = new FormData();
            formData.append('action', 'tse_test_provider');
            formData.append('nonce', tseAjaxNonce);
            formData.append('provider', provider);
            if (model) {
                formData.append('model', model);
            }

            fetch(ajaxurl, {
                method: 'POST',
                body: formData
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    result.innerHTML = '<span style="color:green;">✓ OK (' + data.data.time + 's)</span> ' +
                        '<a href="' + data.data.url + '" target="_blank">View image</a>';
                } else {
                    result.innerHTML = '<span style="color:red;">✗ ' + (data.data.message || 'Error') + '</span>';
                }
            })
            .catch(e => {
                result.innerHTML = '<span style="color:red;">✗ Error: ' + e.message + '</span>';
            });
        }

        function testFalKey() {
            var key = document.getElementById('tse_fal_api_key').value;
            var result = document.getElementById('fal_test_result');
            if (!key) { result.innerHTML = '<span style="color:red;">Enter key</span>'; return; }
            result.innerHTML = '<span style="color:blue;">Testing...</span>';

            fetch('https://fal.run/fal-ai/flux/schnell', {
                method: 'POST',
                headers: {
                    'Authorization': 'Key ' + key,
                    'Content-Type': 'application/json'
                },
                body: JSON.stringify({prompt: 'test', num_images: 1, image_size: 'square', num_inference_steps: 1})
            }).then(r => {
                if (r.status === 200) result.innerHTML = '<span style="color:green;">OK (key valid)</span>';
                else if (r.status === 401) result.innerHTML = '<span style="color:red;">Invalid key</span>';
                else result.innerHTML = '<span style="color:orange;">HTTP ' + r.status + '</span>';
            }).catch(e => {
                result.innerHTML = '<span style="color:red;">Error: ' + e.message + '</span>';
            });
        }

        function testBytezKey() {
            var key = document.getElementById('tse_bytez_api_key').value;
            var result = document.getElementById('bytez_test_result');
            if (!key) { result.innerHTML = '<span style="color:red;">Введите ключ</span>'; return; }
            result.innerHTML = '<span style="color:blue;">Проверка...</span>';

            if (key.length > 10) {
                result.innerHTML = '<span style="color:green;">✓ Формат OK (проверка при генерации)</span>';
            } else {
                result.innerHTML = '<span style="color:red;">✗ Ключ слишком короткий</span>';
            }
        }

        function openImageModal(src) {
            document.getElementById('tse-modal-image').src = src;
            document.getElementById('tse-image-modal').style.display = 'block';
        }
        </script>
        <?php
    }

    /**
     * Render recent image generations with previews.
     */
    private function renderRecentGenerations(): void
    {
        global $wpdb;

        $tableName = $wpdb->prefix . 'tse_logs';

        // Check if table exists
        if ($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $tableName)) !== $tableName) {
            return;
        }

        // Get recent image generation logs (use correct column names)
        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
        $logs = $wpdb->get_results(
            "SELECT COALESCE(log_time, created_at) as created_at, event_type, message, context_json
             FROM {$tableName}
             WHERE event_type = 'IMAGE_GEN_SUCCESS'
             ORDER BY COALESCE(log_time, created_at) DESC
             LIMIT 10"
        );

        if (empty($logs)) {
            return;
        }

        ?>
        <div class="card" style="max-width: 800px; margin-bottom: 20px;">
            <h2>🖼️ Последние генерации</h2>
            <table class="widefat striped" style="margin-top: 10px;">
                <thead>
                    <tr>
                        <th style="width:80px;">Превью</th>
                        <th>Пост</th>
                        <th>Тип</th>
                        <th>Провайдер</th>
                        <th>Дата</th>
                        <th style="width:80px;">Действия</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($logs as $log):
                        $context = json_decode($log->context_json ?? '{}', true) ?: [];
                        $postId = (int) ($context['post_id'] ?? 0);
                        $attachmentId = (int) ($context['attachment_id'] ?? 0);
                        $imageType = $context['type'] ?? 'inline';
                        $provider = $context['provider'] ?? '—';
                        $postTitle = $postId > 0 ? get_the_title($postId) : '—';
                        $imageUrl = $attachmentId > 0 ? wp_get_attachment_image_url($attachmentId, 'thumbnail') : '';
                        $fullImageUrl = $attachmentId > 0 ? wp_get_attachment_url($attachmentId) : '';
                    ?>
                    <tr>
                        <td>
                            <?php if ($imageUrl): ?>
                                <img src="<?php echo esc_url($imageUrl); ?>"
                                     style="width:60px; height:60px; object-fit:cover; border-radius:4px; cursor:pointer;"
                                     onclick="openImageModal('<?php echo esc_url($fullImageUrl); ?>')"
                                     title="Клик для просмотра">
                            <?php else: ?>
                                <span style="color:#999;">—</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($postId > 0): ?>
                                <strong><?php echo esc_html(mb_substr($postTitle, 0, 40)); ?><?php echo mb_strlen($postTitle) > 40 ? '...' : ''; ?></strong><br>
                                <a href="<?php echo get_permalink($postId); ?>" target="_blank" title="Просмотр">👁️</a>
                                <a href="<?php echo get_edit_post_link($postId); ?>" title="Редактировать">✏️</a>
                                <span style="color:#999; font-size:11px;">ID: <?php echo $postId; ?></span>
                            <?php else: ?>
                                <span style="color:#999;">—</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($imageType === 'featured'): ?>
                                <span style="background:#2271b1; color:#fff; padding:2px 6px; border-radius:3px; font-size:11px;">Featured</span>
                            <?php else: ?>
                                <span style="background:#72aee6; color:#fff; padding:2px 6px; border-radius:3px; font-size:11px;">Inline</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo esc_html($provider); ?></td>
                        <td style="font-size:12px; color:#666;">
                            <?php echo esc_html(wp_date('d.m.Y H:i', strtotime($log->created_at))); ?>
                        </td>
                        <td>
                            <?php if ($attachmentId > 0): ?>
                                <form method="post" style="display:inline;" onsubmit="return confirm('Удалить изображение полностью? Файл будет удалён из медиабиблиотеки и вырезан из контента поста.');">
                                    <?php wp_nonce_field('tse_delete_single_image_' . $attachmentId, 'tse_delete_image_nonce'); ?>
                                    <input type="hidden" name="tse_action" value="delete_single_image">
                                    <input type="hidden" name="attachment_id" value="<?php echo (int) $attachmentId; ?>">
                                    <input type="hidden" name="post_id" value="<?php echo (int) $postId; ?>">
                                    <button type="submit" class="button button-small" style="color:#d63638; border-color:#d63638;" title="Удалить полностью">
                                        &times;
                                    </button>
                                </form>
                            <?php else: ?>
                                <span style="color:#999;">—</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }

    private function handleActions(): void
    {
        // Handle provider test requests
        if (isset($_POST['test_provider'])) {
            $provider = sanitize_text_field($_POST['test_provider']);
            $this->handleTestProvider($provider);
            return;
        }

        if (!isset($_POST['tse_action'])) {
            return;
        }

        $action = sanitize_text_field($_POST['tse_action']);

        if ($action === 'scan_posts' && wp_verify_nonce($_POST['tse_scan_posts_nonce'] ?? '', 'tse_scan_posts')) {
            $this->scanPostsWithoutImages();
        } elseif ($action === 'generate_missing' && wp_verify_nonce($_POST['tse_generate_missing_nonce'] ?? '', 'tse_generate_missing')) {
            $this->generateMissingImages();
        } elseif ($action === 'cleanup_images' && wp_verify_nonce($_POST['tse_cleanup_images_nonce'] ?? '', 'tse_cleanup_images')) {
            $this->cleanupImages();
        } elseif ($action === 'delete_single_image') {
            $attachmentId = (int) ($_POST['attachment_id'] ?? 0);
            $postId = (int) ($_POST['post_id'] ?? 0);
            if ($attachmentId > 0 && wp_verify_nonce($_POST['tse_delete_image_nonce'] ?? '', 'tse_delete_single_image_' . $attachmentId)) {
                $this->deleteSingleImage($attachmentId, $postId);
            }
        }
    }

    private function scanPostsWithoutImages(): void
    {
        global $wpdb;

        // Posts without featured image
        $noFeatured = (int) $wpdb->get_var("
            SELECT COUNT(*)
            FROM {$wpdb->posts} p
            LEFT JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_thumbnail_id'
            WHERE p.post_type = 'post' AND p.post_status = 'publish'
            AND (pm.meta_value IS NULL OR pm.meta_value = '')
        ");

        set_transient('tse_images_notice', [
            'type' => 'info',
            'message' => sprintf(
                '<strong>Результаты сканирования:</strong><br>' .
                'Без featured image: %d',
                $noFeatured
            ),
        ], 60);

        set_transient('tse_posts_need_images', $noFeatured, 300);
    }

    private function generateMissingImages(): void
    {
        global $wpdb;

        $posts = $wpdb->get_results("
            SELECT ID, post_title FROM {$wpdb->posts}
            WHERE post_type = 'post' AND post_status = 'publish'
            LIMIT 200
        ");

        $scheduled = 0;

        foreach ($posts as $post) {
            if (has_post_thumbnail($post->ID)) {
                continue;
            }

            if (function_exists('as_enqueue_async_action')) {
                as_enqueue_async_action('tse_generate_post_images', [[
                    'post_id'       => (int) $post->ID,
                    'post_title'    => mb_substr($post->post_title, 0, 50),
                    'post_url'      => get_permalink($post->ID),
                    'edit_url'      => get_edit_post_link($post->ID, 'raw'),
                    'need_featured' => true,
                    'need_inline'   => 0,
                ]], 'tse-cg');
                $scheduled++;
            }

            if ($scheduled >= 50) break; // Batch limit
        }

        if ($scheduled > 0) {
            set_transient('tse_images_notice', [
                'type' => 'success',
                'message' => "Запланирована генерация featured image для {$scheduled} постов",
            ], 60);
        } else {
            set_transient('tse_images_notice', [
                'type' => 'info',
                'message' => 'Все посты имеют featured image',
            ], 60);
        }
    }

    /**
     * Cleanup all plugin-generated images from media library and posts.
     */
    private function cleanupImages(): void
    {
        global $wpdb;

        $cleanMedia = !empty($_POST['cleanup_media']);
        $cleanFeatured = !empty($_POST['cleanup_featured']);
        $cleanInline = !empty($_POST['cleanup_inline']);

        $deletedMedia = 0;
        $clearedFeatured = 0;
        $clearedInline = 0;

        // Find all attachment IDs generated by the plugin (logged as IMAGE_GEN_SUCCESS)
        $tableName = $wpdb->prefix . 'tse_logs';
        $tableExists = $wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s", $tableName)) === $tableName;

        $attachmentIds = [];
        if ($tableExists) {
            // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
            $rows = $wpdb->get_results(
                "SELECT context_json FROM {$tableName} WHERE event_type = 'IMAGE_GEN_SUCCESS'"
            );
            foreach ($rows as $row) {
                $ctx = json_decode($row->context_json ?? '{}', true);
                if (!empty($ctx['attachment_id'])) {
                    $attachmentIds[] = (int) $ctx['attachment_id'];
                }
            }
            $attachmentIds = array_unique($attachmentIds);
        }

        // Step 1: Remove featured images from all posts
        if ($cleanFeatured) {
            $posts = $wpdb->get_results(
                "SELECT p.ID, pm.meta_value as thumbnail_id
                 FROM {$wpdb->posts} p
                 INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id AND pm.meta_key = '_thumbnail_id'
                 WHERE p.post_type = 'post' AND p.post_status IN ('publish', 'draft')
                 AND pm.meta_value != ''"
            );

            foreach ($posts as $post) {
                $thumbId = (int) $post->thumbnail_id;
                // Only remove if it's one of our generated images
                if (empty($attachmentIds) || in_array($thumbId, $attachmentIds, true)) {
                    delete_post_meta((int) $post->ID, '_thumbnail_id');
                    $clearedFeatured++;
                }
            }
        }

        // Step 2: Remove inline images from post content
        if ($cleanInline) {
            $posts = $wpdb->get_results(
                "SELECT ID, post_content FROM {$wpdb->posts}
                 WHERE post_type = 'post' AND post_status IN ('publish', 'draft')
                 AND post_content LIKE '%<figure%wp-block-image%'"
            );

            foreach ($posts as $post) {
                // Remove figure blocks with wp-block-image that contain our generated images
                $content = $post->post_content;
                $newContent = $content;

                if (!empty($attachmentIds)) {
                    // Remove only figures with our attachment IDs
                    foreach ($attachmentIds as $attId) {
                        $newContent = (string) preg_replace(
                            '#<figure[^>]*wp-block-image[^>]*>.*?wp-image-' . $attId . '.*?</figure>\s*#s',
                            '',
                            $newContent
                        );
                    }
                } else {
                    // Fallback: remove all wp-block-image figures with tse-generated class
                    $newContent = (string) preg_replace(
                        '#<figure[^>]*wp-block-image[^>]*tse-generated[^>]*>.*?</figure>\s*#s',
                        '',
                        $newContent
                    );
                }

                if ($newContent !== $content) {
                    wp_update_post(['ID' => (int) $post->ID, 'post_content' => $newContent]);
                    $clearedInline++;
                }
            }
        }

        // Step 3: Delete media files
        if ($cleanMedia && !empty($attachmentIds)) {
            foreach ($attachmentIds as $attId) {
                if (get_post($attId)) {
                    wp_delete_attachment($attId, true);
                    $deletedMedia++;
                }
            }
        }

        $message = sprintf(
            '<strong>Очистка завершена:</strong><br>' .
            'Удалено из медиабиблиотеки: %d<br>' .
            'Снято featured image: %d<br>' .
            'Постов с очищенным inline: %d',
            $deletedMedia,
            $clearedFeatured,
            $clearedInline
        );

        set_transient('tse_images_notice', [
            'type' => 'success',
            'message' => $message,
        ], 60);
    }

    /**
     * Delete a single image: remove from post content, unset featured image, delete attachment.
     */
    private function deleteSingleImage(int $attachmentId, int $postId): void
    {
        if (!current_user_can('edit_posts')) {
            set_transient('tse_images_notice', [
                'type'    => 'error',
                'message' => 'Недостаточно прав для удаления изображений.',
            ], 60);
            return;
        }

        // 1. Remove from post content if post exists
        if ($postId > 0) {
            $post = get_post($postId);
            if ($post && !empty($post->post_content)) {
                $content = $post->post_content;
                $newContent = $content;

                // Remove <figure> blocks containing wp-image-{id}
                $newContent = (string) preg_replace(
                    '#<figure[^>]*>.*?wp-image-' . $attachmentId . '.*?</figure>\s*#s',
                    '',
                    $newContent
                );

                // Remove standalone <img> with wp-image-{id} (not wrapped in figure)
                $newContent = (string) preg_replace(
                    '#<img[^>]*wp-image-' . $attachmentId . '[^>]*>\s*#s',
                    '',
                    $newContent
                );

                if ($newContent !== $content) {
                    wp_update_post([
                        'ID'           => $postId,
                        'post_content' => $newContent,
                    ]);
                }
            }

            // 2. Remove featured image if this attachment is the thumbnail
            $currentThumbnail = (int) get_post_meta($postId, '_thumbnail_id', true);
            if ($currentThumbnail === $attachmentId) {
                delete_post_meta($postId, '_thumbnail_id');
            }
        }

        // 3. Delete attachment (removes file + DB entry)
        $deleted = wp_delete_attachment($attachmentId, true);

        if ($deleted) {
            set_transient('tse_images_notice', [
                'type'    => 'success',
                'message' => sprintf('Изображение #%d удалено полностью.', $attachmentId),
            ], 60);
        } else {
            set_transient('tse_images_notice', [
                'type'    => 'error',
                'message' => sprintf('Не удалось удалить изображение #%d.', $attachmentId),
            ], 60);
        }
    }

    private function renderNotices(): void
    {
        $notice = get_transient('tse_images_notice');
        if ($notice) {
            delete_transient('tse_images_notice');
            printf('<div class="notice notice-%s"><p>%s</p></div>',
                esc_attr($notice['type']),
                wp_kses_post($notice['message'])
            );
        }
    }

    public function register(): void
    {
        add_action('admin_init', [$this, 'registerSettings']);
        add_action('tse_generate_post_images', [$this, 'handleGeneratePostImages']);

        // AJAX handlers for provider testing
        add_action('wp_ajax_tse_test_provider', [$this, 'ajaxTestProvider']);
    }

    /**
     * @param array|int $args Arguments from Action Scheduler
     */
    public function handleGeneratePostImages($args): void
    {
        // Initialize logger FIRST for all debugging
        $srcDir = dirname(__DIR__, 2);
        $loggerFile = $srcDir . '/Infra/Logger.php';
        $logger = null;
        if (file_exists($loggerFile)) {
            require_once $loggerFile;
            $logger = new Logger();
        }

        // Log raw input
        if ($logger) {
            $logger->debug('image_generation', 'HANDLER_START', '═══ handleGeneratePostImages START ═══', [
                'raw_args_type' => gettype($args),
                'raw_args'      => is_array($args) ? $args : (string) $args,
            ]);
        }

        // Handle different argument formats from Action Scheduler
        if (is_int($args)) {
            $args = ['post_id' => $args, 'need_featured' => true, 'need_inline' => 4];
        } elseif (is_string($args)) {
            $decoded = json_decode($args, true);
            if (is_array($decoded)) {
                $args = $decoded;
            } else {
                $args = ['post_id' => (int) $args, 'need_featured' => true, 'need_inline' => 4];
            }
        }

        if (!is_array($args)) {
            if ($logger) {
                $logger->error('image_generation', 'INVALID_ARGS', 'Arguments not array after processing', [
                    'args_type' => gettype($args),
                ]);
            }
            return;
        }

        $postId = (int) ($args['post_id'] ?? 0);
        $needFeatured = (bool) ($args['need_featured'] ?? false);
        $needInline = (int) ($args['need_inline'] ?? 0);

        if ($logger) {
            $logger->info('image_generation', 'PARSED_ARGS', 'Arguments parsed', [
                'post_id'       => $postId,
                'need_featured' => $needFeatured,
                'need_inline'   => $needInline,
            ]);
        }

        if ($postId <= 0) {
            if ($logger) {
                $logger->error('image_generation', 'INVALID_POST_ID', 'Post ID is invalid', ['post_id' => $postId]);
            }
            return;
        }

        $post = get_post($postId);
        if (!$post) {
            if ($logger) {
                $logger->error('image_generation', 'POST_NOT_FOUND', 'Post not found in database', ['post_id' => $postId]);
            }
            return;
        }

        if ($logger) {
            $logger->info('image_generation', 'POST_LOADED', 'Post loaded successfully', [
                'post_id'    => $postId,
                'post_title' => mb_substr($post->post_title, 0, 50),
                'post_type'  => $post->post_type,
                'post_status'=> $post->post_status,
            ]);
        }

        // Check provider status
        $providerManager = new ProviderManager($logger);
        $providerStatus = $providerManager->getProviderStatus();

        if ($logger) {
            $logger->info('image_generation', 'PROVIDER_STATUS', 'Provider configuration', [
                'providers' => $providerStatus,
            ]);
        }

        // Check if any provider is configured and enabled
        $hasConfiguredProvider = false;
        foreach ($providerStatus as $name => $info) {
            if (is_array($info) ? ($info['configured'] && $info['enabled']) : $info) {
                $hasConfiguredProvider = true;
                break;
            }
        }

        if (!$hasConfiguredProvider) {
            if ($logger) {
                $logger->error('image_generation', 'NO_PROVIDERS', 'No image providers configured!', [
                    'providers' => $providerStatus,
                    'hint'      => 'Check API keys in TSE > Images settings',
                ]);
            }
            return;
        }

        // ═══════════════════════════════════════════════════════════════
        // FEATURED IMAGE
        // ═══════════════════════════════════════════════════════════════
        if ($needFeatured) {
            $hasThumbnail = has_post_thumbnail($postId);

            if ($logger) {
                $logger->info('image_generation', 'FEATURED_CHECK', 'Checking featured image', [
                    'need_featured'   => $needFeatured,
                    'has_thumbnail'   => $hasThumbnail,
                    'will_generate'   => !$hasThumbnail,
                ]);
            }

            if (!$hasThumbnail) {
                $prompt = $post->post_title . ', фотореалистичная иллюстрация, высокое качество';

                if ($logger) {
                    $logger->info('image_generation', 'FEATURED_GENERATE_START', 'Starting featured image generation', [
                        'prompt' => $prompt,
                    ]);
                }

                $result = $providerManager->generateImage($prompt);

                if (is_wp_error($result)) {
                    if ($logger) {
                        $logger->error('image_generation', 'FEATURED_GENERATE_FAILED', 'Featured image generation FAILED', [
                            'post_id'       => $postId,
                            'error_code'    => $result->get_error_code(),
                            'error_message' => $result->get_error_message(),
                            'prompt'        => $prompt,
                        ]);
                    }
                } elseif (!isset($result['attachment_id']) || $result['attachment_id'] <= 0) {
                    if ($logger) {
                        $logger->error('image_generation', 'FEATURED_NO_ATTACHMENT', 'No attachment_id in result', [
                            'post_id' => $postId,
                            'result'  => $result,
                        ]);
                    }
                } else {
                    $attachmentId = (int) $result['attachment_id'];

                    // Set as featured image
                    $setResult = set_post_thumbnail($postId, $attachmentId);

                    if ($logger) {
                        $logger->info('image_generation', 'IMAGE_GEN_SUCCESS', 'Featured image generated and set', [
                            'post_id'           => $postId,
                            'post_title'        => $post->post_title,
                            'attachment_id'     => $attachmentId,
                            'type'              => 'featured',
                            'provider'          => $result['provider'] ?? 'unknown',
                            'set_thumbnail_ok'  => $setResult ? 'YES' : 'NO',
                            'verify_thumbnail'  => has_post_thumbnail($postId) ? 'YES' : 'NO',
                        ]);
                    }
                }

                sleep((int) get_option('tse_image_delay', 2));
            }
        } else {
            if ($logger) {
                $logger->debug('image_generation', 'FEATURED_SKIP', 'Featured image not requested', [
                    'need_featured' => $needFeatured,
                ]);
            }
        }

        // ═══════════════════════════════════════════════════════════════
        // INLINE IMAGES
        // ═══════════════════════════════════════════════════════════════
        if ($needInline > 0) {
            $inserterFile = $srcDir . '/Domain/Images/ImageInserter.php';

            if (!file_exists($inserterFile)) {
                if ($logger) {
                    $logger->error('image_generation', 'INSERTER_NOT_FOUND', 'ImageInserter.php not found', [
                        'path' => $inserterFile,
                    ]);
                }
            } else {
                require_once $inserterFile;
                $inserter = new ImageInserter();

                // SEO 2026: Get eligible H2 texts (excluding intro/FAQ/conclusion)
                $h2Texts = $inserter->extractEligibleH2Texts($post->post_content, $needInline);

                if ($logger) {
                    $logger->info('image_generation', 'INLINE_H2_EXTRACTED', 'Eligible H2 headings extracted', [
                        'need_inline'      => $needInline,
                        'h2_found'         => count($h2Texts),
                        'h2_texts'         => array_map(fn($t) => mb_substr($t, 0, 40), $h2Texts),
                    ]);
                }

                $images = [];
                foreach ($h2Texts as $index => $h2) {
                    $prompt = trim($h2) . ', фотореалистичная иллюстрация';

                    if ($logger) {
                        $logger->debug('image_generation', 'INLINE_GENERATE_START', "Generating inline image " . ($index + 1), [
                            'index'  => $index,
                            'h2'     => $h2,
                            'prompt' => $prompt,
                        ]);
                    }

                    $result = $providerManager->generateImage($prompt);

                    if (is_wp_error($result)) {
                        if ($logger) {
                            $logger->error('image_generation', 'INLINE_GENERATE_FAILED', "Inline image {$index} FAILED", [
                                'index'         => $index,
                                'h2'            => $h2,
                                'error_code'    => $result->get_error_code(),
                                'error_message' => $result->get_error_message(),
                            ]);
                        }
                    } elseif (!isset($result['attachment_id']) || $result['attachment_id'] <= 0) {
                        if ($logger) {
                            $logger->error('image_generation', 'INLINE_NO_ATTACHMENT', "Inline image {$index} - no attachment_id", [
                                'index'  => $index,
                                'result' => $result,
                            ]);
                        }
                    } else {
                        $images[] = ['attachment_id' => $result['attachment_id'], 'prompt' => $h2];

                        if ($logger) {
                            $logger->info('image_generation', 'IMAGE_GEN_SUCCESS', "Inline image {$index} generated", [
                                'post_id'       => $postId,
                                'post_title'    => $post->post_title,
                                'attachment_id' => $result['attachment_id'],
                                'type'          => 'inline',
                                'provider'      => $result['provider'] ?? 'unknown',
                                'h2_text'       => mb_substr($h2, 0, 50),
                            ]);
                        }
                    }

                    sleep((int) get_option('tse_image_delay', 2));
                }

                if (!empty($images)) {
                    $contentBefore = strlen($post->post_content);
                    $newContent = $inserter->insertImages($post->post_content, $images, $postId);
                    $contentAfter = strlen($newContent);

                    wp_update_post(['ID' => $postId, 'post_content' => $newContent]);

                    if ($logger) {
                        $logger->info('image_generation', 'INLINE_INSERTED', 'Inline images inserted into content', [
                            'post_id'        => $postId,
                            'images_count'   => count($images),
                            'content_before' => $contentBefore,
                            'content_after'  => $contentAfter,
                        ]);
                    }
                } else {
                    if ($logger) {
                        $logger->warning('image_generation', 'INLINE_NONE_GENERATED', 'No inline images were generated', [
                            'post_id'    => $postId,
                            'need_inline'=> $needInline,
                            'h2_count'   => count($h2Texts),
                        ]);
                    }
                }
            }
        }

        if ($logger) {
            $logger->info('image_generation', 'HANDLER_COMPLETE', '═══ handleGeneratePostImages COMPLETE ═══', [
                'post_id'         => $postId,
                'final_thumbnail' => has_post_thumbnail($postId) ? get_post_thumbnail_id($postId) : 'NONE',
            ]);
        }
    }

    public function registerSettings(): void
    {
        // Cloudflare Worker settings
        register_setting('tse_images', 'tse_cf_worker_url', [
            'type'              => 'string',
            'sanitize_callback' => 'esc_url_raw',
            'default'           => '',
        ]);
        register_setting('tse_images', 'tse_cf_model', [
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'default'           => '9b',
        ]);

        // Mistral keys managed in SettingsPage (tse_cg_settings group)

        // fal.ai direct settings
        register_setting('tse_images', 'tse_fal_api_key', [
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'default'           => '',
        ]);

        // Bytez settings
        register_setting('tse_images', 'tse_bytez_api_key', [
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'default'           => '',
        ]);
        register_setting('tse_images', 'tse_bytez_model', [
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'default'           => 'stabilityai/stable-diffusion-xl-base-1.0',
        ]);

        // Stable Horde settings
        register_setting('tse_images', 'tse_horde_enabled', [
            'type'              => 'integer',
            'sanitize_callback' => 'absint',
            'default'           => 0,
        ]);
        register_setting('tse_images', 'tse_horde_api_key', [
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'default'           => '0000000000',
        ]);

        // Stock photo provider API keys
        register_setting('tse_images', 'tse_pexels_api_key', [
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'default'           => '',
        ]);
        register_setting('tse_images', 'tse_pixabay_api_key', [
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'default'           => '',
        ]);
        register_setting('tse_images', 'tse_unsplash_access_key', [
            'type'              => 'string',
            'sanitize_callback' => 'sanitize_text_field',
            'default'           => '',
        ]);

        // Inline image count (manual, 1-3)
        register_setting('tse_images', 'tse_inline_image_count', [
            'type'              => 'integer',
            'sanitize_callback' => static function ($value) {
                return max(1, min(3, (int) $value));
            },
            'default'           => 2,
        ]);

        // General settings
        register_setting('tse_images', 'tse_image_delay', [
            'type'              => 'integer',
            'sanitize_callback' => 'absint',
            'default'           => 2,
        ]);

        // Provider enable/disable toggles (default: enabled)
        $providerToggleKeys = [
            'tse_image_provider_mistral_enabled',
            'tse_image_provider_cloudflare_enabled',
            'tse_image_provider_puter_enabled',
            'tse_image_provider_fal_proxy_enabled',
            'tse_image_provider_fal_enabled',
            'tse_image_provider_bytez_enabled',
            'tse_image_provider_horde_enabled',
        ];
        foreach ($providerToggleKeys as $toggleKey) {
            register_setting('tse_images', $toggleKey, [
                'type'              => 'integer',
                'sanitize_callback' => 'absint',
                'default'           => 1,
            ]);
        }

        // Stock photo provider toggles (default: disabled — these are last-resort fallbacks)
        $stockToggleKeys = [
            'tse_image_provider_pexels_enabled',
            'tse_image_provider_pixabay_enabled',
            'tse_image_provider_unsplash_enabled',
        ];
        foreach ($stockToggleKeys as $toggleKey) {
            register_setting('tse_images', $toggleKey, [
                'type'              => 'integer',
                'sanitize_callback' => 'absint',
                'default'           => 0,
            ]);
        }
    }

    /**
     * AJAX handler for testing image providers.
     */
    public function ajaxTestProvider(): void
    {
        // Verify nonce
        if (!wp_verify_nonce($_POST['nonce'] ?? '', 'tse_ajax_test_provider')) {
            wp_send_json_error(['message' => 'Security check failed']);
        }

        // Check permissions
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Permission denied']);
        }

        $provider = sanitize_text_field($_POST['provider'] ?? '');
        $model = sanitize_text_field($_POST['model'] ?? '');

        if (empty($provider)) {
            wp_send_json_error(['message' => 'Provider not specified']);
        }

        // Test prompt
        $testPrompt = 'Everyday life in Russia, typical kitchen, family cooking, natural daylight';

        // Load dependencies
        $srcDir = dirname(__DIR__, 2);
        require_once $srcDir . '/Domain/Images/Providers/ImageProviderInterface.php';
        require_once $srcDir . '/Domain/Services/MediaProcessor.php';
        require_once $srcDir . '/Infra/Logger.php';

        $logger = new Logger();
        $providerClass = null;
        $providerFile = null;

        switch ($provider) {
            case 'mistral':
                $providerFile = $srcDir . '/Domain/Images/Providers/MistralFluxProvider.php';
                $providerClass = '\\TSE\\ContentGenerator\\Domain\\Images\\Providers\\MistralFluxProvider';
                require_once $srcDir . '/Infra/Mistral/MistralClient.php';
                break;

            case 'cloudflare':
                $providerFile = $srcDir . '/Domain/Images/Providers/CloudflareProvider.php';
                $providerClass = '\\TSE\\ContentGenerator\\Domain\\Images\\Providers\\CloudflareProvider';
                // Temporarily set model if specified
                if (!empty($model)) {
                    update_option('tse_cf_model', $model);
                }
                break;

            case 'puter':
                $providerFile = $srcDir . '/Domain/Images/Providers/PuterProvider.php';
                $providerClass = '\\TSE\\ContentGenerator\\Domain\\Images\\Providers\\PuterProvider';
                break;

            case 'fal_proxy':
                $providerFile = $srcDir . '/Domain/Images/Providers/FalProxyProvider.php';
                $providerClass = '\\TSE\\ContentGenerator\\Domain\\Images\\Providers\\FalProxyProvider';
                break;

            case 'bytez':
                $providerFile = $srcDir . '/Domain/Images/Providers/BytezProvider.php';
                $providerClass = '\\TSE\\ContentGenerator\\Domain\\Images\\Providers\\BytezProvider';
                break;

            case 'horde':
                $providerFile = $srcDir . '/Domain/Images/Providers/StableHordeProvider.php';
                $providerClass = '\\TSE\\ContentGenerator\\Domain\\Images\\Providers\\StableHordeProvider';
                break;

            default:
                wp_send_json_error(['message' => 'Unknown provider: ' . $provider]);
        }

        if (!file_exists($providerFile)) {
            wp_send_json_error(['message' => 'Provider file not found']);
        }

        require_once $providerFile;

        try {
            $providerInstance = new $providerClass($logger);

            if (!$providerInstance->isConfigured()) {
                wp_send_json_error(['message' => 'Provider not configured. Check settings.']);
            }

            $startTime = microtime(true);
            $result = $providerInstance->generate($testPrompt);
            $elapsed = round(microtime(true) - $startTime, 2);

            if (is_wp_error($result)) {
                wp_send_json_error([
                    'message' => $result->get_error_message(),
                    'time'    => $elapsed,
                ]);
            }

            $attachmentUrl = wp_get_attachment_url($result['attachment_id']);

            wp_send_json_success([
                'message'       => 'Success!',
                'attachment_id' => $result['attachment_id'],
                'url'           => $attachmentUrl,
                'time'          => $elapsed,
            ]);
        } catch (\Throwable $e) {
            wp_send_json_error(['message' => $e->getMessage()]);
        }
    }

    /**
     * Handle test provider request (legacy POST method).
     *
     * @param string $provider Provider name to test
     */
    private function handleTestProvider(string $provider): void
    {
        // Verify nonce
        if (!wp_verify_nonce($_POST['_wpnonce'] ?? '', 'tse_test_' . $provider)) {
            set_transient('tse_images_notice', [
                'type'    => 'error',
                'message' => 'Security check failed.',
            ], 60);
            return;
        }

        // Test prompt
        $testPrompt = 'Everyday life in Russia, typical kitchen, family cooking, natural daylight';

        // Load provider
        $srcDir = dirname(__DIR__, 2);

        // Load dependencies
        require_once $srcDir . '/Domain/Images/Providers/ImageProviderInterface.php';
        require_once $srcDir . '/Domain/Services/MediaProcessor.php';
        require_once $srcDir . '/Infra/Logger.php';

        $providerClass = null;
        $providerFile = null;

        switch ($provider) {
            case 'mistral':
                $providerFile = $srcDir . '/Domain/Images/Providers/MistralFluxProvider.php';
                $providerClass = '\\TSE\\ContentGenerator\\Domain\\Images\\Providers\\MistralFluxProvider';
                require_once $srcDir . '/Infra/Mistral/MistralClient.php';
                break;
            case 'cloudflare':
                $providerFile = $srcDir . '/Domain/Images/Providers/CloudflareProvider.php';
                $providerClass = '\\TSE\\ContentGenerator\\Domain\\Images\\Providers\\CloudflareProvider';
                break;
            case 'puter':
                $providerFile = $srcDir . '/Domain/Images/Providers/PuterProvider.php';
                $providerClass = '\\TSE\\ContentGenerator\\Domain\\Images\\Providers\\PuterProvider';
                break;
            case 'fal_proxy':
                $providerFile = $srcDir . '/Domain/Images/Providers/FalProxyProvider.php';
                $providerClass = '\\TSE\\ContentGenerator\\Domain\\Images\\Providers\\FalProxyProvider';
                break;
            case 'bytez':
                $providerFile = $srcDir . '/Domain/Images/Providers/BytezProvider.php';
                $providerClass = '\\TSE\\ContentGenerator\\Domain\\Images\\Providers\\BytezProvider';
                break;
            default:
                set_transient('tse_images_notice', [
                    'type'    => 'error',
                    'message' => 'Unknown provider: ' . esc_html($provider),
                ], 60);
                return;
        }

        if (!file_exists($providerFile)) {
            set_transient('tse_images_notice', [
                'type'    => 'error',
                'message' => 'Provider file not found: ' . esc_html($providerFile),
            ], 60);
            return;
        }

        require_once $providerFile;

        $logger = new Logger();
        $providerInstance = new $providerClass($logger);

        if (!$providerInstance->isConfigured()) {
            set_transient('tse_images_notice', [
                'type'    => 'error',
                'message' => 'Provider ' . esc_html($provider) . ' is not configured.',
            ], 60);
            return;
        }

        // Generate test image
        $result = $providerInstance->generate($testPrompt);

        if (is_wp_error($result)) {
            set_transient('tse_images_notice', [
                'type'    => 'error',
                'message' => sprintf(
                    'Test failed for %s: %s',
                    esc_html($provider),
                    esc_html($result->get_error_message())
                ),
            ], 60);
            return;
        }

        $attachmentUrl = wp_get_attachment_url($result['attachment_id']);

        set_transient('tse_images_notice', [
            'type'    => 'success',
            'message' => sprintf(
                'Test successful for %s! <a href="%s" target="_blank">View image</a> (Attachment ID: %d)',
                esc_html($provider),
                esc_url($attachmentUrl),
                (int) $result['attachment_id']
            ),
        ], 60);
    }
}
