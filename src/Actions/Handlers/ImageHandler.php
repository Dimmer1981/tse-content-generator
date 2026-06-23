<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Actions\Handlers;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Infra\ActionScheduler\Scheduler;
use TSE\ContentGenerator\Infra\Mistral\MistralClient;
use TSE\ContentGenerator\Domain\Tasks\TaskManager;
use TSE\ContentGenerator\Domain\Tasks\TaskStatus;
use TSE\ContentGenerator\Domain\Services\MediaProcessor;
use TSE\ContentGenerator\Domain\Images\ProviderManager;
use TSE\ContentGenerator\Domain\Images\PromptOptimizer;
use TSE\ContentGenerator\Domain\Images\ImageInserter;
use TSE\ContentGenerator\Infra\Logger;

final class ImageHandler
{
    private const MY_STEP = 'image';
    
    private TaskManager $taskManager;
    private MistralClient $mistralClient;
    private MediaProcessor $mediaProcessor;
    private Logger $logger;

    public function __construct(
        TaskManager $taskManager,
        MistralClient $mistralClient,
        MediaProcessor $mediaProcessor,
        Logger $logger
    ) {
        $this->taskManager = $taskManager;
        $this->mistralClient = $mistralClient;
        $this->mediaProcessor = $mediaProcessor;
        $this->logger = $logger;
    }

    /**
     * @param array|string $args
     */
    public function handleImageStep($args): void
    {
        // Handle string argument from Action Scheduler
        if (is_string($args)) {
            $decoded_args = json_decode($args, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded_args)) {
                $args = $decoded_args;
            } else {
                $args = ['task_uuid' => $args];
            }
        }

        if (!is_array($args)) {
            return;
        }

        $taskUuid = (string) ($args['task_uuid'] ?? '');
        if ($taskUuid === '') {
            return;
        }

        $task = $this->taskManager->getTaskByUuid($taskUuid);
        if ($task === null) {
            return;
        }

        // Idempotency Guard - проверяем текущий статус
        if (($task['status'] ?? '') !== TaskStatus::IMAGE) {
            $currentStatus = $task['status'] ?? 'EMPTY';
            $reason = "ImageHandler - Task {$taskUuid} status is '{$currentStatus}', expected '" . TaskStatus::IMAGE . "'";
            
            $this->logger->debug('image', 'IDEMPOTENCY_SKIP', 'Image handler skipped - wrong status', [
                'task_uuid' => $taskUuid,
                'current_status' => $currentStatus,
                'expected_status' => TaskStatus::IMAGE,
                'reason' => $reason
            ]);
            
            $this->taskManager->updateProgress($taskUuid, [
                'status_reason' => $reason . ' - Wrong status, skipping'
            ]);
            return;
        }

        // Дополнительная проверка step_current для двойной защиты
        if (($task['step_current'] ?? '') !== self::MY_STEP) {
            $stepCurrent = $task['step_current'] ?? 'EMPTY';
            $reason = "ImageHandler - Task {$taskUuid} step_current is '{$stepCurrent}', expected '" . self::MY_STEP . "'";
            
            $this->logger->debug('image', 'IDEMPOTENCY_SKIP', 'Image handler skipped - wrong step', [
                'task_uuid' => $taskUuid,
                'step_current' => $stepCurrent,
                'expected_step' => self::MY_STEP,
                'reason' => $reason
            ]);
            
            $this->taskManager->updateProgress($taskUuid, [
                'status_reason' => $reason . ' - Wrong step, skipping'
            ]);
            return;
        }

        try {
            // ═══════════════════════════════════════════════════════════════
            // STEP 1: VALIDATION - Check prerequisites
            // ═══════════════════════════════════════════════════════════════

            // Extract task data
            $mainKeyword = (string) ($task['keyword_text'] ?? '');
            $imagePrompt = $task['image_prompt'] ?? '';
            $postId = (int) ($task['post_id'] ?? 0);
            $content = $task['content_html'] ?? '';
            $categoryId = (int) ($task['category_id'] ?? 0);

            $this->logger->info('image', 'IMAGE_STEP_START', '═══ IMAGE GENERATION STARTED (v2 Multi-Image + Editorial Style Guide) ═══', [
                'task_uuid'          => $taskUuid,
                'keyword'            => $mainKeyword ?: 'MISSING',
                'has_featured_prompt' => !empty($imagePrompt),
                'content_length'     => strlen($content),
                'category_id'        => $categoryId,
            ], $taskUuid);

            // Initialize new image generation components
            $providerManager = new ProviderManager($this->logger);
            $promptOptimizer = new PromptOptimizer();
            $imageInserter = new ImageInserter();

            // Get settings
            $delaySeconds = (int) get_option('tse_image_delay', 2);

            // SEO 2026: Calculate optimal inline image count based on content length
            $optimalImageCount = $imageInserter->calculateOptimalImageCount($content);

            $featuredImageId = null;
            $inlineImages = [];

            // ═══════════════════════════════════════════════════════════════
            // STEP 2: FEATURED IMAGE (from saved image_prompt in outline)
            // ═══════════════════════════════════════════════════════════════

            // Fallback: if image_prompt is empty, generate from keyword
            if (empty($imagePrompt) && !empty($mainKeyword)) {
                $imagePrompt = $mainKeyword . ' фотореалистичная иллюстрация, профессиональное фото для блога';
                $this->logger->info('image', 'FEATURED_PROMPT_FALLBACK', 'Generated fallback image_prompt from keyword', [
                    'keyword' => $mainKeyword,
                    'prompt'  => $imagePrompt,
                ], $taskUuid);
            }

            if (!empty($imagePrompt)) {
                $this->logger->info('image', 'FEATURED_IMAGE_START', '→ Generating FEATURED (HERO) image with editorial style', [
                    'prompt_preview' => mb_substr($imagePrompt, 0, 100),
                    'category_id'   => $categoryId,
                    'keyword'       => $mainKeyword,
                ], $taskUuid);

                $optimizedPrompt = $promptOptimizer->buildHeroPrompt($imagePrompt, $categoryId, $mainKeyword);

                $this->logger->debug('image', 'HERO_PROMPT_BUILT', 'Assembled HERO prompt', [
                    'prompt_length'  => strlen($optimizedPrompt),
                    'prompt_preview' => mb_substr($optimizedPrompt, 0, 300),
                ], $taskUuid);

                $featuredResult = $providerManager->generateImage($optimizedPrompt);

                if (!is_wp_error($featuredResult) && isset($featuredResult['attachment_id'])) {
                    $featuredImageId = (int) $featuredResult['attachment_id'];

                    // Apply descriptive SEO metadata to featured image
                    $heroAlt = $mainKeyword;
                    $heroTitle = $mainKeyword;
                    $heroCaption = !empty($imagePrompt) ? mb_substr($imagePrompt, 0, 200) : $mainKeyword;
                    $heroDescription = $mainKeyword . ' — ' . $heroCaption;

                    update_post_meta($featuredImageId, '_wp_attachment_image_alt', sanitize_text_field($heroAlt));
                    wp_update_post([
                        'ID'           => $featuredImageId,
                        'post_title'   => sanitize_text_field($heroTitle),
                        'post_excerpt' => sanitize_text_field($heroCaption),
                        'post_content' => sanitize_text_field($heroDescription),
                    ]);

                    $this->logger->info('image', 'FEATURED_IMAGE_SUCCESS', '✓ Featured image generated (SEO metadata applied)', [
                        'attachment_id' => $featuredImageId,
                        'provider'      => $featuredResult['provider'] ?? 'unknown',
                        'seo_alt'       => $heroAlt,
                    ], $taskUuid);

                    // Store attachment ID
                    $this->taskManager->updateProgress($taskUuid, [
                        'image_attachment_id' => $featuredImageId,
                    ]);

                    // Delay before next generation
                    if ($delaySeconds > 0) {
                        sleep($delaySeconds);
                    }
                } else {
                    $errorMsg = is_wp_error($featuredResult) ? $featuredResult->get_error_message() : 'Unknown error';
                    $this->logger->warning('image', 'FEATURED_IMAGE_FAILED', '✗ Featured image generation failed (all providers exhausted with retries)', [
                        'error' => $errorMsg,
                    ], $taskUuid);
                }
            } else {
                $this->logger->warning('image', 'NO_FEATURED_PROMPT', 'No image_prompt and no keyword — cannot generate featured image', [], $taskUuid);
            }

            // ═══════════════════════════════════════════════════════════════
            // STEP 3: INLINE IMAGES (SEO 2026: from eligible H2 headings)
            // Formula: clamp(round(chars/2800), 0, 8), ≤ eligible H2 count
            // Excludes intro/FAQ/conclusion H2s
            // ═══════════════════════════════════════════════════════════════

            if (!empty($content) && $optimalImageCount > 0) {
                // Get eligible H2 texts with context paragraphs for LLM prompt generation
                $h2WithContext = $imageInserter->extractH2WithContext($content, $optimalImageCount);

                $this->logger->info('image', 'INLINE_IMAGES_START', '→ Generating INLINE images (SEO 2026 + LLM prompts)', [
                    'content_length'      => mb_strlen(strip_tags($content), 'UTF-8'),
                    'optimal_count'       => $optimalImageCount,
                    'eligible_h2_count'   => count($h2WithContext),
                ], $taskUuid);

                foreach ($h2WithContext as $index => $h2Data) {
                    $h2Text = $h2Data['text'];
                    $contextText = $h2Data['context'];
                    // Image index: 0 = hero, inline starts from 1
                    $imageIndex = $index + 1;

                    $this->logger->debug('image', 'INLINE_IMAGE_ATTEMPT', "→ Inline image " . ($index + 1) . "/" . count($h2WithContext), [
                        'h2_text'        => $h2Text,
                        'context_length' => mb_strlen($contextText),
                    ], $taskUuid);

                    // Generate prompt + SEO metadata via LLM (with transient caching)
                    $llmResult = $promptOptimizer->generateInlineImagePromptViaLLM(
                        $h2Text,
                        $contextText,
                        $mainKeyword,
                        $categoryId,
                        $imageIndex,
                        $taskUuid,
                        $this->mistralClient,
                        $this->logger
                    );

                    // Build final prompt from LLM-generated content prompt
                    $optimizedPrompt = $promptOptimizer->buildFinalPrompt(
                        $llmResult['prompt'],
                        $llmResult['role'],
                        $categoryId,
                        $mainKeyword,
                        $imageIndex
                    );

                    $this->logger->debug('image', 'INLINE_PROMPT_BUILT', 'Assembled INLINE prompt (LLM-enhanced)', [
                        'role'           => $llmResult['role'],
                        'prompt_length'  => strlen($optimizedPrompt),
                        'prompt_preview' => mb_substr($optimizedPrompt, 0, 300),
                        'seo_alt'        => $llmResult['alt'],
                    ], $taskUuid);

                    $inlineResult = $providerManager->generateImage($optimizedPrompt);

                    if (!is_wp_error($inlineResult) && isset($inlineResult['attachment_id'])) {
                        $attachId = (int) $inlineResult['attachment_id'];

                        // Store with LLM-generated SEO metadata for renderImage()
                        $inlineImages[] = [
                            'attachment_id' => $attachId,
                            'prompt'        => $llmResult['prompt'],
                            'alt'           => $llmResult['alt'],
                            'title'         => $llmResult['title'],
                            'caption'       => $llmResult['caption'],
                            'description'   => $llmResult['description'],
                            'url'           => $inlineResult['url'] ?? '',
                        ];

                        // Apply LLM-generated SEO metadata to attachment in Media Library
                        update_post_meta($attachId, '_wp_attachment_image_alt', sanitize_text_field($llmResult['alt']));
                        wp_update_post([
                            'ID'           => $attachId,
                            'post_title'   => sanitize_text_field($llmResult['title']),
                            'post_excerpt' => sanitize_text_field($llmResult['caption']),
                            'post_content' => sanitize_text_field($llmResult['description']),
                        ]);

                        $this->logger->info('image', 'INLINE_IMAGE_SUCCESS', "✓ Inline image " . ($index + 1) . " generated (LLM SEO applied)", [
                            'attachment_id' => $attachId,
                            'provider'      => $inlineResult['provider'] ?? 'unknown',
                            'seo_alt'       => $llmResult['alt'],
                        ], $taskUuid);
                    } else {
                        $errorMsg = is_wp_error($inlineResult) ? $inlineResult->get_error_message() : 'Unknown error';
                        $this->logger->warning('image', 'INLINE_IMAGE_FAILED', "✗ Inline image " . ($index + 1) . " failed", [
                            'h2_text' => $h2Text,
                            'error'   => $errorMsg,
                        ], $taskUuid);
                    }

                    // Delay between generations
                    if ($delaySeconds > 0 && $index < count($h2WithContext) - 1) {
                        sleep($delaySeconds);
                    }
                }
            }

            // ═══════════════════════════════════════════════════════════════
            // STEP 4: INSERT IMAGES INTO CONTENT
            // ═══════════════════════════════════════════════════════════════

            $updatedContent = $content;

            if (!empty($inlineImages)) {
                $updatedContent = $imageInserter->insertImages($content, $inlineImages, $postId);

                $this->logger->info('image', 'CONTENT_UPDATED', 'Inline images inserted into content', [
                    'images_inserted' => count($inlineImages),
                    'content_length_before' => strlen($content),
                    'content_length_after' => strlen($updatedContent),
                ], $taskUuid);

                // Store updated content
                $this->taskManager->updateProgress($taskUuid, [
                    'content_html' => $updatedContent,
                ]);
            }

            // ═══════════════════════════════════════════════════════════════
            // STEP 5: ATTACH TO POST (if exists)
            // ═══════════════════════════════════════════════════════════════

            if ($postId > 0) {
                // Set featured image
                if ($featuredImageId) {
                    set_post_thumbnail($postId, $featuredImageId);
                    $this->logger->debug('image', 'FEATURED_SET', 'Featured image set on post', [
                        'post_id'       => $postId,
                        'attachment_id' => $featuredImageId,
                    ], $taskUuid);
                }

                // Update post content with inline images
                if ($updatedContent !== $content) {
                    wp_update_post([
                        'ID'           => $postId,
                        'post_content' => $updatedContent,
                    ]);
                    $this->logger->debug('image', 'POST_CONTENT_UPDATED', 'Post content updated with inline images', [
                        'post_id' => $postId,
                    ], $taskUuid);
                }
            }

            // ═══════════════════════════════════════════════════════════════
            // STEP 6: TRANSITION TO SIMILARITY STEP
            // ═══════════════════════════════════════════════════════════════

            // Store featured image attachment ID (image_attachment_id is a real DB column)
            if ($featuredImageId) {
                $this->taskManager->updateProgress($taskUuid, [
                    'image_attachment_id' => $featuredImageId,
                ]);
            }

            $this->taskManager->updateTaskState(
                $taskUuid,
                'image',
                'similarity',
                'similarity',
                []
            );

            $this->taskManager->updateStatus($taskUuid, TaskStatus::SIMILARITY);
            Scheduler::enqueueStep(Scheduler::HOOK_STEP_SIMILARITY, $taskUuid, $mainKeyword);

            $this->logger->info('image', 'IMAGE_STEP_COMPLETE', '═══ IMAGE GENERATION COMPLETED ═══', [
                'task_uuid'           => $taskUuid,
                'featured_image_id'   => $featuredImageId,
                'inline_images_count' => count($inlineImages),
                'total_images'        => ($featuredImageId ? 1 : 0) + count($inlineImages),
            ], $taskUuid);

        } catch (\Throwable $e) {
            $this->logger->error(
                'image_generation',
                'IMAGE_EXCEPTION',
                'Image generation exception — preserving partial results.',
                [
                    'exception'          => $e->getMessage(),
                    'featured_saved'     => isset($featuredImageId) && $featuredImageId > 0,
                    'inline_saved'       => isset($inlineImages) ? count($inlineImages) : 0,
                    'content_updated'    => isset($updatedContent) && isset($content) && $updatedContent !== $content,
                ],
                $taskUuid
            );

            // Save whatever was generated before the exception
            if (isset($featuredImageId) && $featuredImageId > 0) {
                $this->taskManager->updateProgress($taskUuid, [
                    'image_attachment_id' => $featuredImageId,
                ]);
            }

            if (isset($inlineImages) && !empty($inlineImages) && isset($content)) {
                $imageInserterFallback = new ImageInserter();
                $savedContent = $imageInserterFallback->insertImages($content, $inlineImages, 0);
                if ($savedContent !== $content) {
                    $this->taskManager->updateProgress($taskUuid, [
                        'content_html' => $savedContent,
                    ]);
                }
            }

            $this->taskManager->updateProgress($taskUuid, [
                'status_reason' => 'ImageHandler - Exception (partial results preserved): ' . $e->getMessage()
            ]);
            $this->continueToSimilarityStep($taskUuid, 'exception_partial', $mainKeyword ?? '');
        }
    }

    /**
     * Extract image generation prompt from task data
     */
    private function extractImagePrompt(array $task): string
    {
        // Try to get from chunking results first
        if (isset($task['content_data'])) {
            $contentData = json_decode($task['content_data'], true);
            if (is_array($contentData) && isset($contentData['image_generation_prompt'])) {
                return (string) $contentData['image_generation_prompt'];
            }
        }

        // Fallback: generate basic prompt from keyword
        $keyword = (string) ($task['keyword_text'] ?? '');
        if (empty($keyword)) {
            return '';
        }

        return "Professional hero image representing: {$keyword}. Clean, modern design suitable for blog header, no text, high quality photography style.";
    }

    /**
     * Generate image using Mistral Conversations API or fallback to Unsplash.
     *
     * Primary: Mistral Conversations API with ImageGenerationTool.
     * Agent ID is configured in plugin settings (tse_cg_mistral_image_agent_id).
     *
     * Fallback: Unsplash free stock images using keyword (translated to English if needed).
     *
     * NOTE: This is the legacy fallback path. The primary path uses ProviderManager.
     *
     * @param string $prompt The detailed image prompt for Mistral
     * @param string $keyword The main keyword for Unsplash fallback
     * @param string $taskUuid Task UUID for logging context
     * @return string Image URL or empty string on failure
     */
    private function generateImage(string $prompt, string $keyword, string $taskUuid = ''): string
    {
        // ─────────────────────────────────────────────────────────────────
        // METHOD 1: MISTRAL IMAGE AGENT (Primary)
        // ─────────────────────────────────────────────────────────────────

        $imageAgentId = trim((string) get_option('tse_cg_mistral_image_agent_id', ''));

        if (!empty($imageAgentId)) {
            $this->logger->info('image', 'AGENT_ATTEMPT', '→ [1/2] Trying Mistral Image Agent', [
                'agent_id' => $imageAgentId,
                'prompt' => $prompt
            ], $taskUuid);

            $startTime = microtime(true);
            $result = $this->mistralClient->callImageAgent($imageAgentId, $prompt);
            $duration = round((microtime(true) - $startTime) * 1000);

            if ($result['ok'] && !empty($result['image_url'])) {
                $this->logger->info('image', 'AGENT_SUCCESS', '✓ [1/2] Mistral Agent SUCCESS', [
                    'agent_id' => $imageAgentId,
                    'image_url' => $result['image_url'],
                    'duration_ms' => $duration
                ], $taskUuid);
                return $result['image_url'];
            }

            // Agent failed - log detailed error
            $this->logger->error('image', 'AGENT_FAILED', '✗ [1/2] Mistral Agent FAILED', [
                'agent_id' => $imageAgentId,
                'error' => $result['error'] ?? 'Unknown error',
                'http_code' => $result['code'] ?? 0,
                'duration_ms' => $duration,
                'prompt' => $prompt
            ], $taskUuid);
        } else {
            $this->logger->warning('image', 'AGENT_NOT_CONFIGURED', '⚠ [1/2] Image Agent ID not configured in settings', [
                'setting_name' => 'tse_cg_mistral_image_agent_id'
            ], $taskUuid);
        }

        // ─────────────────────────────────────────────────────────────────
        // METHOD 2: UNSPLASH STOCK PHOTOS (Fallback)
        // Uses keyword (not prompt) - translated to English if needed
        // ─────────────────────────────────────────────────────────────────

        $this->logger->info('image', 'UNSPLASH_ATTEMPT', '→ [2/2] Trying Unsplash fallback with keyword', [
            'keyword' => $keyword
        ], $taskUuid);

        $unsplashUrl = $this->fetchUnsplashImage($keyword, $taskUuid);

        if (!empty($unsplashUrl)) {
            $this->logger->info('image', 'UNSPLASH_SUCCESS', '✓ [2/2] Unsplash SUCCESS', [
                'keyword' => $keyword,
                'image_url' => $unsplashUrl
            ], $taskUuid);
            return $unsplashUrl;
        }

        $this->logger->error('image', 'UNSPLASH_FAILED', '✗ [2/2] Unsplash FAILED', [
            'keyword' => $keyword
        ], $taskUuid);

        // ─────────────────────────────────────────────────────────────────
        // ALL METHODS FAILED
        // ─────────────────────────────────────────────────────────────────

        $this->logger->error('image', 'ALL_METHODS_EXHAUSTED', '✗✗ ALL image generation methods FAILED', [
            'agent_configured' => !empty($imageAgentId),
            'agent_id' => $imageAgentId ?: 'NOT SET',
            'prompt' => $prompt,
            'keyword' => $keyword
        ], $taskUuid);

        return '';
    }

    /**
     * Fetch image from Unsplash (free stock photos)
     * Uses keyword translated to English for better search results.
     *
     * @param string $keyword The main keyword (may be in Russian)
     * @param string $taskUuid Task UUID for logging
     * @return string Image URL or empty on failure
     */
    private function fetchUnsplashImage(string $keyword, string $taskUuid = ''): string
    {
        if (empty(trim($keyword))) {
            $this->logger->warning('image', 'UNSPLASH_NO_KEYWORD', 'Empty keyword for Unsplash search', [], $taskUuid);
            return '';
        }

        // Translate Russian keyword to English for Unsplash
        $searchTerms = $this->translateKeywordForUnsplash($keyword);

        $this->logger->debug('image', 'UNSPLASH_SEARCH_TERMS', 'Prepared Unsplash search terms', [
            'original_keyword' => $keyword,
            'search_terms' => $searchTerms,
            'is_translated' => ($searchTerms !== $keyword)
        ], $taskUuid);

        if (empty($searchTerms)) {
            $this->logger->warning('image', 'UNSPLASH_NO_TERMS', 'Could not prepare search terms', [
                'keyword' => $keyword
            ], $taskUuid);
            return '';
        }

        // Unsplash Source API (no key required, returns random image)
        $unsplashUrl = 'https://source.unsplash.com/1200x630/?' . urlencode($searchTerms);

        $this->logger->debug('image', 'UNSPLASH_REQUEST', 'Requesting Unsplash image', [
            'url' => $unsplashUrl
        ], $taskUuid);

        // Make GET request (HEAD doesn't always work with Unsplash)
        $startTime = microtime(true);
        $response = wp_remote_get($unsplashUrl, [
            'timeout' => 20,
            'redirection' => 5,
        ]);
        $duration = round((microtime(true) - $startTime) * 1000);

        if (is_wp_error($response)) {
            $this->logger->error('image', 'UNSPLASH_REQUEST_ERROR', 'Unsplash HTTP request failed', [
                'error_code' => $response->get_error_code(),
                'error_message' => $response->get_error_message(),
                'duration_ms' => $duration
            ], $taskUuid);
            return '';
        }

        $httpCode = wp_remote_retrieve_response_code($response);
        $contentType = wp_remote_retrieve_header($response, 'content-type');

        $this->logger->debug('image', 'UNSPLASH_RESPONSE', 'Unsplash response received', [
            'http_code' => $httpCode,
            'content_type' => $contentType,
            'duration_ms' => $duration
        ], $taskUuid);

        // Check if we got an image
        if ($httpCode !== 200) {
            $this->logger->error('image', 'UNSPLASH_HTTP_ERROR', 'Unsplash returned non-200 status', [
                'http_code' => $httpCode,
                'search_terms' => $searchTerms
            ], $taskUuid);
            return '';
        }

        // Verify it's an image
        if (strpos($contentType, 'image/') === false) {
            $this->logger->error('image', 'UNSPLASH_NOT_IMAGE', 'Unsplash response is not an image', [
                'content_type' => $contentType,
                'search_terms' => $searchTerms
            ], $taskUuid);
            return '';
        }

        // Get final URL after redirects
        $finalUrl = wp_remote_retrieve_header($response, 'x-final-url');
        if (empty($finalUrl)) {
            // Fallback: use original URL (it should work for embedding)
            $finalUrl = $unsplashUrl;
        }

        $this->logger->info('image', 'UNSPLASH_IMAGE_FOUND', 'Unsplash image found', [
            'final_url' => $finalUrl,
            'search_terms' => $searchTerms,
            'duration_ms' => $duration
        ], $taskUuid);

        return $finalUrl;
    }

    /**
     * Translate Russian keyword to English for Unsplash search.
     * Uses common category mappings and transliteration.
     *
     * @param string $keyword Russian or English keyword
     * @return string English search terms for Unsplash
     */
    private function translateKeywordForUnsplash(string $keyword): string
    {
        $keyword = mb_strtolower(trim($keyword), 'UTF-8');

        // Common Russian -> English category mappings for stock photos
        $translations = [
            // Business & Finance
            'бизнес' => 'business office',
            'финансы' => 'finance money',
            'инвестиции' => 'investment finance',
            'маркетинг' => 'marketing business',
            'продажи' => 'sales business',
            'стартап' => 'startup business',

            // Technology
            'технологии' => 'technology',
            'программирование' => 'programming code',
            'разработка' => 'software development',
            'искусственный интеллект' => 'artificial intelligence',
            'нейросеть' => 'neural network ai',
            'компьютер' => 'computer technology',
            'интернет' => 'internet technology',
            'сайт' => 'website design',

            // Health & Lifestyle
            'здоровье' => 'health wellness',
            'медицина' => 'medicine healthcare',
            'фитнес' => 'fitness gym',
            'спорт' => 'sports fitness',
            'питание' => 'nutrition food',
            'диета' => 'healthy diet food',

            // Home & Living
            'дом' => 'home interior',
            'квартира' => 'apartment interior',
            'ремонт' => 'home renovation',
            'дизайн интерьера' => 'interior design',
            'мебель' => 'furniture interior',
            'кухня' => 'kitchen interior',

            // Travel & Nature
            'путешествия' => 'travel adventure',
            'отдых' => 'vacation travel',
            'природа' => 'nature landscape',
            'море' => 'sea ocean beach',
            'горы' => 'mountains landscape',

            // Education
            'образование' => 'education learning',
            'обучение' => 'learning education',
            'курсы' => 'online courses education',
            'университет' => 'university education',

            // Auto
            'автомобиль' => 'car automobile',
            'машина' => 'car vehicle',
            'авто' => 'car automobile',

            // General
            'работа' => 'work office',
            'услуги' => 'services business',
            'магазин' => 'shop retail',
            'покупки' => 'shopping retail',
        ];

        // Check for direct translations
        foreach ($translations as $rus => $eng) {
            if (mb_strpos($keyword, $rus) !== false) {
                return $eng;
            }
        }

        // Check if already English (no Cyrillic)
        if (!preg_match('/[а-яё]/iu', $keyword)) {
            // Already English or no Cyrillic - clean and use
            $cleaned = preg_replace('/[^\w\s-]/u', ' ', $keyword);
            return trim(preg_replace('/\s+/', ' ', $cleaned));
        }

        // Fallback: transliterate Russian to Latin
        $translitMap = [
            'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd',
            'е' => 'e', 'ё' => 'yo', 'ж' => 'zh', 'з' => 'z', 'и' => 'i',
            'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n',
            'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't',
            'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'ts', 'ч' => 'ch',
            'ш' => 'sh', 'щ' => 'sch', 'ъ' => '', 'ы' => 'y', 'ь' => '',
            'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
        ];

        $result = '';
        $chars = preg_split('//u', $keyword, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($chars as $char) {
            $lower = mb_strtolower($char, 'UTF-8');
            if (isset($translitMap[$lower])) {
                $result .= $translitMap[$lower];
            } else {
                $result .= $char;
            }
        }

        return trim($result);
    }


    /**
     * Continue to similarity step regardless of image generation result
     */
    private function continueToSimilarityStep(string $taskUuid, string $reason, string $keyword = ''): void
    {
        $this->logger->info('image_generation', 'CONTINUING_WITHOUT_IMAGE', 'Continuing to similarity step without image', [
            'reason' => $reason,
            'keyword' => $keyword,
            'task_uuid' => $taskUuid
        ], $taskUuid);

        // Update status using State Machine - всегда переходим к similarity
        $this->taskManager->updateTaskState(
            $taskUuid,
            'image',
            'similarity',
            'similarity',
            []
        );

        // Обновление статуса и постановка в очередь следующего шага
        $this->taskManager->updateStatus($taskUuid, TaskStatus::SIMILARITY);
        Scheduler::enqueueStep(Scheduler::HOOK_STEP_SIMILARITY, $taskUuid, $keyword);
    }

    /**
     * Inject image into post content after first H2 or at beginning (idempotent)
     */
    private function injectImageIntoContent(int $postId, int $attachmentId, string $mainKeyword): void
    {
        $post = get_post($postId);
        if (!$post) {
            return;
        }

        $content = $post->post_content;
        if (empty($content)) {
            return;
        }

        // Strict idempotent check: multiple markers to ensure no duplicates
        $imageUrl = wp_get_attachment_url($attachmentId);
        $markers = [
            'wp-image-' . $attachmentId,
            $imageUrl,
            'data-tse-image="1"',
            'tse-generated-image'
        ];
        
        foreach ($markers as $marker) {
            if (strpos($content, $marker) !== false) {
                return; // Image already injected
            }
        }

        // Get image attributes
        $imageSrc = wp_get_attachment_image_src($attachmentId, 'large');
        $imageWidth = $imageSrc[1] ?? 1200;
        $imageHeight = $imageSrc[2] ?? 630;

        // Create responsive image HTML with unique marker
        $imageHtml = sprintf(
            '<figure class="tse-generated-image wp-block-image alignwide size-large" data-tse-image="1">
                <img src="%s" alt="%s" width="%d" height="%d" loading="lazy" decoding="async" class="wp-image-%d" />
                <figcaption>%s</figcaption>
            </figure>',
            esc_url($imageUrl),
            esc_attr($mainKeyword),
            (int) $imageWidth,
            (int) $imageHeight,
            (int) $attachmentId,
            esc_html($mainKeyword)
        );

        // Find position after first H2
        $h2Pattern = '/<h2[^>]*>.*?<\/h2>/i';
        if (preg_match($h2Pattern, $content, $matches, PREG_OFFSET_CAPTURE)) {
            // Insert after first H2
            $position = $matches[0][1] + strlen($matches[0][0]);
            $newContent = substr($content, 0, $position) . "\n\n" . $imageHtml . "\n\n" . substr($content, $position);
        } else {
            // Insert at beginning
            $newContent = $imageHtml . "\n\n" . $content;
        }

        // Update post content only if changed
        if ($newContent !== $content) {
            wp_update_post([
                'ID' => $postId,
                'post_content' => $newContent
            ]);
        }
    }

    /**
     * Attach deferred image after post creation (guaranteed step).
     *
     * SEO 2026: Only sets featured thumbnail. Does NOT inject featured image
     * into content because ImageInserter already placed inline images at
     * optimal positions with correct distance rules.
     */
    public function attachDeferredImage(string $taskUuid, int $postId): void
    {
        $task = $this->taskManager->getTaskByUuid($taskUuid);
        if (!$task) return;

        $imageAttachmentId = (int)($task['image_attachment_id'] ?? 0);

        // Check if post content already has SEO 2026 inline images
        $post = get_post($postId);
        $hasInlineImages = $post instanceof \WP_Post
            && preg_match('/<figure[^>]*class="[^"]*wp-caption[^"]*"/', $post->post_content);

        if ($imageAttachmentId > 0) {
            set_post_thumbnail($postId, $imageAttachmentId);
            $this->logger->info('image_attachment', 'FEATURED_SET', 'Featured image set as thumbnail', [
                'post_id' => $postId,
                'attachment_id' => $imageAttachmentId,
            ], $taskUuid);

            // Only inject into content if NO inline images were placed by SEO 2026 system
            if (!$hasInlineImages) {
                $this->injectImageIntoContent($postId, $imageAttachmentId, $task['keyword_text'] ?? '');
            }
            return;
        }

        // Fallback: full process via ensureImageAttachment (legacy path)
        $this->ensureImageAttachment($taskUuid, $postId, $hasInlineImages);
    }

    private function ensureImageAttachment(string $taskUuid, int $postId, bool $hasInlineImages = false): void
    {
        $task = $this->taskManager->getTaskByUuid($taskUuid);
        if (!$task) return;

        $imageUrl = $task['image_url'] ?? '';
        $mainKeyword = $task['keyword_text'] ?? '';

        if (empty($imageUrl)) return;

        // Upload через MediaProcessor
        $result = $this->mediaProcessor->processGeneratedImage($imageUrl, $mainKeyword);

        if (!$result['success']) {
            $this->logger->error('image_attachment', 'ATTACHMENT_FAILED',
                $result['error'] ?? 'Unknown error', [], $taskUuid);
            return;
        }

        $attachmentId = $result['attachment_id'] ?? 0;
        if ($attachmentId === 0) {
            $this->logger->error('image_attachment', 'NO_ATTACHMENT_ID',
                'MediaProcessor returned no attachment_id', [], $taskUuid);
            return;
        }

        // Set thumbnail
        set_post_thumbnail($postId, $attachmentId);

        // Only inject into content if NO inline images were placed by SEO 2026 system
        if (!$hasInlineImages) {
            $this->injectImageIntoContent($postId, $attachmentId, $mainKeyword);
        }

        // Сохранить attachment_id
        $this->taskManager->updateProgress($taskUuid, [
            'image_attachment_id' => $attachmentId,
        ]);

        $this->logger->info('image_attachment', 'IMAGE_ATTACHED',
            'Image successfully attached',
            ['post_id' => $postId, 'attachment_id' => $attachmentId],
            $taskUuid);
    }
}
