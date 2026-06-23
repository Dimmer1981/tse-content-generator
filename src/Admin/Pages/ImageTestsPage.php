<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Admin\Pages;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Domain\Images\PromptOptimizer;
use TSE\ContentGenerator\Infra\Logger;

/**
 * Admin page for comparing all image generation providers.
 */
final class ImageTestsPage
{
    public const PAGE_SLUG = 'tse-cg-image-tests';

    /**
     * Test prompts for comparison.
     */
    private const TEST_PROMPTS = [
        'Everyday life in Russia, typical kitchen interior, family cooking dinner together, natural daylight',
        'Russian apartment living room, people relaxing on sofa, watching TV, cozy evening atmosphere',
        'Moscow street scene, people walking with shopping bags, winter day, natural photography',
    ];

    /**
     * Provider mapping: name => [class, file].
     */
    private const PROVIDERS = [
        'mistral'    => ['MistralFluxProvider', '/Domain/Images/Providers/MistralFluxProvider.php'],
        'cloudflare' => ['CloudflareProvider', '/Domain/Images/Providers/CloudflareProvider.php'],
        'puter'      => ['PuterProvider', '/Domain/Images/Providers/PuterProvider.php'],
        'fal_proxy'  => ['FalProxyProvider', '/Domain/Images/Providers/FalProxyProvider.php'],
        'bytez'      => ['BytezProvider', '/Domain/Images/Providers/BytezProvider.php'],
    ];

    public function render(): void
    {
        $results = null;

        // Handle test run
        if (isset($_POST['run_tests']) && wp_verify_nonce($_POST['_wpnonce'] ?? '', 'tse_run_tests')) {
            $results = $this->runAllTests();
        } else {
            // Load cached results
            $results = $this->loadCachedResults();
        }

        ?>
        <style>
            .tse-test-section { margin-bottom: 50px; border-top: 2px solid #ccc; padding-top: 20px; }
            .tse-images-grid { display: grid; grid-template-columns: repeat(auto-fill, minmax(300px, 1fr)); gap: 20px; margin-top: 15px; }
            .tse-image-card { border: 1px solid #ddd; padding: 15px; background: #fff; border-radius: 4px; }
            .tse-image-card h4 { margin: 0 0 10px 0; }
            .tse-image-card img { max-width: 100%; height: auto; border-radius: 4px; cursor: pointer; }
            .tse-error { padding: 20px; background: #fee; border: 1px solid #fcc; font-size: 12px; border-radius: 4px; }
            .tse-success { color: green; }
            .tse-time { font-size: 12px; color: #666; margin-top: 5px; }
        </style>

        <div class="wrap">
            <h1>Provider Comparison</h1>

            <p>
                <a href="<?php echo esc_url(admin_url('admin.php?page=tse-cg-images')); ?>" class="button button-secondary">
                    Back to Image Settings
                </a>
            </p>

            <div class="card" style="max-width: 800px; margin-bottom: 20px;">
                <h2>Run Full Comparison</h2>
                <p class="description">
                    This will generate test images from all configured providers using 3 different prompts.
                    May take 5-10 minutes to complete.
                </p>

                <form method="post">
                    <?php wp_nonce_field('tse_run_tests'); ?>
                    <button type="submit" name="run_tests" class="button button-primary button-large"
                            onclick="return confirm('This will generate multiple test images and may take 5-10 minutes. Continue?');">
                        Run All Provider Tests
                    </button>
                </form>
            </div>

            <?php if ($results): ?>
                <?php $this->renderResults($results); ?>
            <?php else: ?>
                <div class="card" style="max-width: 800px;">
                    <p>No test results available. Click "Run All Provider Tests" to start.</p>
                </div>
            <?php endif; ?>
        </div>

        <!-- Image Preview Modal -->
        <div id="tse-test-modal" style="display:none; position:fixed; top:0; left:0; width:100%; height:100%; background:rgba(0,0,0,0.8); z-index:100000; cursor:pointer;" onclick="this.style.display='none'">
            <img id="tse-test-modal-image" style="max-width:90%; max-height:90%; position:absolute; top:50%; left:50%; transform:translate(-50%,-50%); border-radius:8px; box-shadow:0 4px 20px rgba(0,0,0,0.5);">
            <span style="position:absolute; top:20px; right:30px; color:#fff; font-size:30px; cursor:pointer;">&times;</span>
        </div>

        <script>
        function openTestModal(src) {
            document.getElementById('tse-test-modal-image').src = src;
            document.getElementById('tse-test-modal').style.display = 'block';
        }
        </script>
        <?php
    }

    /**
     * Run tests for all providers.
     *
     * @return array<int, array<string, array{success: bool, url?: string, attachment_id?: int, error?: string, time: float}>>
     */
    private function runAllTests(): array
    {
        $srcDir = dirname(__DIR__, 2);
        $results = [];

        // Load dependencies
        require_once $srcDir . '/Domain/Images/Providers/ImageProviderInterface.php';
        require_once $srcDir . '/Domain/Services/MediaProcessor.php';
        require_once $srcDir . '/Infra/Logger.php';

        // Load PromptOptimizer if available
        $promptOptimizer = null;
        $optimizerFile = $srcDir . '/Domain/Images/PromptOptimizer.php';
        if (file_exists($optimizerFile)) {
            require_once $optimizerFile;
            $promptOptimizer = new PromptOptimizer();
        }

        $logger = new Logger();

        // Load MistralClient for MistralFluxProvider
        $mistralClientFile = $srcDir . '/Infra/Mistral/MistralClient.php';
        if (file_exists($mistralClientFile)) {
            require_once $mistralClientFile;
        }

        // Initialize providers
        $providers = [];
        foreach (self::PROVIDERS as $name => $info) {
            [$className, $filePath] = $info;
            $fullPath = $srcDir . $filePath;

            if (file_exists($fullPath)) {
                require_once $fullPath;
                $fullClassName = '\\TSE\\ContentGenerator\\Domain\\Images\\Providers\\' . $className;

                if (class_exists($fullClassName, false)) {
                    try {
                        $provider = new $fullClassName($logger);
                        if ($provider->isConfigured()) {
                            $providers[$name] = $provider;
                        }
                    } catch (\Throwable $e) {
                        // Skip provider if instantiation fails
                    }
                }
            }
        }

        if (empty($providers)) {
            return [];
        }

        // Run tests for each prompt
        foreach (self::TEST_PROMPTS as $promptIndex => $basePrompt) {
            $results[$promptIndex] = [];

            foreach ($providers as $providerName => $provider) {
                // Optimize prompt if optimizer available
                $prompt = $basePrompt;
                if ($promptOptimizer) {
                    $prompt = $promptOptimizer->buildHeroPrompt($basePrompt);
                }

                $start = microtime(true);

                try {
                    $result = $provider->generate($prompt);
                    $elapsed = round(microtime(true) - $start, 2);

                    if (is_wp_error($result)) {
                        $results[$promptIndex][$providerName] = [
                            'success' => false,
                            'error'   => $result->get_error_message(),
                            'time'    => $elapsed,
                        ];
                    } elseif (isset($result['attachment_id']) && $result['attachment_id'] > 0) {
                        $results[$promptIndex][$providerName] = [
                            'success'       => true,
                            'attachment_id' => $result['attachment_id'],
                            'url'           => wp_get_attachment_url($result['attachment_id']),
                            'time'          => $elapsed,
                        ];
                    } else {
                        $results[$promptIndex][$providerName] = [
                            'success' => false,
                            'error'   => 'No attachment ID returned',
                            'time'    => $elapsed,
                        ];
                    }
                } catch (\Throwable $e) {
                    $elapsed = round(microtime(true) - $start, 2);
                    $results[$promptIndex][$providerName] = [
                        'success' => false,
                        'error'   => $e->getMessage(),
                        'time'    => $elapsed,
                    ];
                }

                // Pause between requests to avoid rate limiting
                sleep(2);
            }
        }

        // Cache results
        set_transient('tse_test_results', $results, DAY_IN_SECONDS);

        return $results;
    }

    /**
     * Load cached test results.
     *
     * @return array|null
     */
    private function loadCachedResults(): ?array
    {
        $results = get_transient('tse_test_results');
        return is_array($results) ? $results : null;
    }

    /**
     * Render test results.
     *
     * @param array $results Test results array
     */
    private function renderResults(array $results): void
    {
        if (empty($results)) {
            echo '<div class="card"><p>No results to display.</p></div>';
            return;
        }

        foreach ($results as $promptIndex => $providerResults) {
            $prompt = self::TEST_PROMPTS[$promptIndex] ?? 'Unknown prompt';
            ?>
            <div class="tse-test-section">
                <h2>Scenario <?php echo (int) ($promptIndex + 1); ?></h2>
                <p><strong>Prompt:</strong> <?php echo esc_html($prompt); ?></p>

                <div class="tse-images-grid">
                    <?php foreach ($providerResults as $providerName => $result): ?>
                        <div class="tse-image-card">
                            <h4><?php echo esc_html($this->getProviderLabel($providerName)); ?></h4>

                            <?php if ($result['success']): ?>
                                <?php if (!empty($result['url'])): ?>
                                    <img src="<?php echo esc_url($result['url']); ?>"
                                         alt="<?php echo esc_attr($providerName); ?> result"
                                         onclick="openTestModal('<?php echo esc_url($result['url']); ?>')"
                                         title="Click to enlarge">
                                <?php endif; ?>
                                <p class="tse-success">Success</p>
                                <p class="tse-time">
                                    Time: <?php echo esc_html((string) $result['time']); ?>s
                                    <?php if (!empty($result['attachment_id'])): ?>
                                        | ID: <?php echo (int) $result['attachment_id']; ?>
                                    <?php endif; ?>
                                </p>
                            <?php else: ?>
                                <div class="tse-error">
                                    <strong>Error:</strong><br>
                                    <?php echo esc_html($result['error'] ?? 'Unknown error'); ?>
                                </div>
                                <p class="tse-time">Time: <?php echo esc_html((string) $result['time']); ?>s</p>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php
        }
    }

    /**
     * Get human-readable provider label.
     *
     * @param string $name Provider name
     * @return string Provider label
     */
    private function getProviderLabel(string $name): string
    {
        $labels = [
            'mistral'    => 'P1: Mistral FLUX Pro',
            'cloudflare' => 'P2: Cloudflare AI (FLUX.1)',
            'puter'      => 'P3: Pollinations.ai',
            'fal_proxy'  => 'P4: fal.ai (Proxy)',
            'bytez'      => 'P5: Bytez SDXL',
        ];

        return $labels[$name] ?? ucfirst($name);
    }
}
