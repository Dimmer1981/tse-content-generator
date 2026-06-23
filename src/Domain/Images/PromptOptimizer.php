<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Images;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Infra\Mistral\MistralClient;
use TSE\ContentGenerator\Infra\Logger;

/**
 * Builds image generation prompts following a configurable editorial Image Style Guide.
 *
 * Assembly order:
 * 1. global_image_dna (with camera model)
 * 2. category.visual_profile
 * 3. image_role (hero/inline/compare)
 * 4. article_specific_details
 * 5. editorial_style_anchor
 * 6. global_negative_prompts
 */
final class PromptOptimizer
{
    // ─── Image Roles ──────────────────────────────────────────────────
    public const ROLE_HERO    = 'hero';
    public const ROLE_INLINE  = 'inline';
    public const ROLE_COMPARE = 'compare';

    // ─── Category slugs (WordPress category slugs → internal keys) ───
    private const CAT_LIFEHACKS    = 'lifehacks_and_tips';
    private const CAT_INSTRUCTIONS = 'instructions';
    private const CAT_WATER        = 'water_supply';
    private const CAT_ELECTRICITY  = 'electricity';
    private const CAT_REVIEWS      = 'reviews_and_comparisons';
    private const CAT_SMART_HOME   = 'smart_home';
    private const CAT_DIY          = 'projects_and_diy';

    // ─── Professional Camera Models (deterministic rotation) ─────────
    private const CAMERA_MODELS = [
        'Canon EOS R5',
        'Nikon Z8',
        'Sony A7R V',
        'Fujifilm X-T5',
        'Canon EOS R6 Mark II',
        'Nikon Z6 III',
        'Sony A7 IV',
        'Panasonic Lumix S5 II',
        'Canon EOS R8',
        'Nikon Z5',
        'Sony A6700',
        'Fujifilm X-H2',
    ];

    // ─── Global Image DNA (applied to EVERY image) ──────────────────
    private const GLOBAL_DNA_BASE = 'Photorealistic photograph only. Absolutely no text, no letters, no numbers, no captions, no watermarks, no logos anywhere in the image. '
        . 'Ordinary apartment or house, realistic everyday setting, traces of use are acceptable. '
        . 'Natural daylight or soft indoor lighting, no studio lighting. '
        . 'Standard mass-market tools and materials, no premium or designer elements. '
        . 'Shallow depth of field, natural exposure, soft background defocus. '
        . 'Human hands performing actions, natural silhouettes, realistic body language.';

    // ─── Global Negative Prompts ─────────────────────────────────────
    private const NEGATIVE_PROMPTS = 'Negative prompt: luxury interior, designer showroom, pinterest style, photostock, studio lighting, perfect sterile room, premium lifestyle, influencer style, glossy catalog look, oversaturated colors, plastic glossy finish, overexposed, futuristic sci-fi, stock photo people, posed model emotions, text, letters, numbers, digits, captions, watermark, logo, signature, cartoon, illustration, infographic, rendered, CGI, 3D render, drawing, painting, anime, comic, graphic design, vector art, clipart';

    // ─── Category Visual Profiles ────────────────────────────────────
    private const CATEGORY_PROFILES = [
        self::CAT_LIFEHACKS => [
            'scene'   => 'everyday domestic scene: kitchen, bathroom, hallway, or storage room',
            'camera'  => 'medium shot',
            'focus'   => 'the result — what became better, faster, or cleaner',
            'objects' => 'kitchen utensils, cleaning supplies, household items',
        ],
        self::CAT_INSTRUCTIONS => [
            'scene'   => 'work process in a real home setting',
            'camera'  => 'close-up',
            'focus'   => 'hands performing the action, connections, details, risk points',
            'objects' => 'tools, fasteners, fittings, components',
        ],
        self::CAT_WATER => [
            'scene'   => 'plumbing node in a real bathroom or kitchen',
            'camera'  => 'close-up',
            'focus'   => 'pipe connections and risk points',
            'objects' => 'pipes, fittings, sealants, wrenches, plumbing tools',
        ],
        self::CAT_ELECTRICITY => [
            'scene'   => 'electrical installation in a real apartment',
            'camera'  => 'close-up',
            'focus'   => 'terminals and wire connections',
            'objects' => 'wires, terminal blocks, sockets, switches, screwdrivers, voltage tester',
        ],
        self::CAT_REVIEWS => [
            'scene'   => 'neutral surface, clean background',
            'camera'  => 'front view, identical scale for all objects',
            'focus'   => 'differences between objects: shape, elements, markings',
            'objects' => 'products being compared side by side, no decoration',
        ],
        self::CAT_SMART_HOME => [
            'scene'   => 'smart device in a real home environment: wall, table, shelf',
            'camera'  => 'three-quarter view',
            'focus'   => 'device placement and connection',
            'objects' => 'smart sockets, sensors, hubs, cables, routers',
        ],
        self::CAT_DIY => [
            'scene'   => 'DIY process and result in a normal apartment',
            'camera'  => 'wide or medium shot',
            'focus'   => 'what can be done at home, repeatable result',
            'objects' => 'common tools, materials, the project itself',
        ],
    ];

    // ─── WordPress category slug → internal key mapping ─────────────
    private const SLUG_MAP = [
        // Russian slugs
        'lajfhaki'           => self::CAT_LIFEHACKS,
        'lajfhaki-i-sovety'  => self::CAT_LIFEHACKS,
        'sovety'             => self::CAT_LIFEHACKS,
        'instrukcii'         => self::CAT_INSTRUCTIONS,
        'remont'             => self::CAT_INSTRUCTIONS,
        'vodosnabzhenie'     => self::CAT_WATER,
        'santehnika'         => self::CAT_WATER,
        'elektrika'          => self::CAT_ELECTRICITY,
        'obzory'             => self::CAT_REVIEWS,
        'sravneniya'         => self::CAT_REVIEWS,
        'obzory-i-sravnenija' => self::CAT_REVIEWS,
        'umnyj-dom'          => self::CAT_SMART_HOME,
        'smart-home'         => self::CAT_SMART_HOME,
        'proekty'            => self::CAT_DIY,
        'svoimi-rukami'      => self::CAT_DIY,
        'diy'                => self::CAT_DIY,
        'interer'            => self::CAT_DIY,
        // English slugs
        'lifehacks'          => self::CAT_LIFEHACKS,
        'tips'               => self::CAT_LIFEHACKS,
        'instructions'       => self::CAT_INSTRUCTIONS,
        'repair'             => self::CAT_INSTRUCTIONS,
        'plumbing'           => self::CAT_WATER,
        'water-supply'       => self::CAT_WATER,
        'electricity'        => self::CAT_ELECTRICITY,
        'electrical'         => self::CAT_ELECTRICITY,
        'reviews'            => self::CAT_REVIEWS,
        'comparisons'        => self::CAT_REVIEWS,
        'projects'           => self::CAT_DIY,
        'interior'           => self::CAT_DIY,
    ];

    // ─── Category name substring → internal key (fallback matching) ─
    private const NAME_KEYWORDS = [
        'лайфхак'      => self::CAT_LIFEHACKS,
        'совет'        => self::CAT_LIFEHACKS,
        'инструкци'    => self::CAT_INSTRUCTIONS,
        'ремонт'       => self::CAT_INSTRUCTIONS,
        'водоснабж'    => self::CAT_WATER,
        'сантехник'    => self::CAT_WATER,
        'электри'      => self::CAT_ELECTRICITY,
        'обзор'        => self::CAT_REVIEWS,
        'сравнени'     => self::CAT_REVIEWS,
        'умный дом'    => self::CAT_SMART_HOME,
        'smart home'   => self::CAT_SMART_HOME,
        'проект'       => self::CAT_DIY,
        'своими рукам' => self::CAT_DIY,
        'интерьер'     => self::CAT_DIY,
        'diy'          => self::CAT_DIY,
    ];

    // ─── Public API ─────────────────────────────────────────────────

    /**
     * Get deterministic camera model for a given image index.
     */
    public static function getCameraForIndex(int $index): string
    {
        return self::CAMERA_MODELS[abs($index) % count(self::CAMERA_MODELS)];
    }

    /**
     * Get Global DNA formatted as system prompt for LLM image prompt generation.
     *
     * @param int $imageIndex Image index for camera rotation
     * @return string System message content
     */
    public function getGlobalDnaSystemPrompt(int $imageIndex = 0): string
    {
        $camera = self::getCameraForIndex($imageIndex);
        return self::GLOBAL_DNA_BASE
            . " Photograph taken with {$camera}."
            . "\n\nYou are an expert image prompt engineer for home improvement photography "
            . "for a practical DIY and home-repair publication."
            . "\nGenerate detailed, photorealistic image descriptions in English."
            . "\nNever include text, letters, numbers, or any written characters in the image."
            . "\nFocus on practical, utilitarian, trustworthy, everyday domestic scenes."
            . "\nEditorial style: practical, utilitarian, trustworthy, relatable."
            . "\n\n" . self::NEGATIVE_PROMPTS;
    }

    /**
     * Build final optimized prompt for image generation.
     *
     * @param string $contentPrompt The content-specific description (from LLM or outline)
     * @param string $role          Image role: 'hero', 'inline', or 'compare'
     * @param int    $categoryId    WordPress category ID (0 = auto-detect from content)
     * @param string $keyword       Main article keyword for extra context
     * @param int    $imageIndex    Image index for camera model rotation (0 = hero)
     * @return string The fully assembled prompt for the image generation model
     */
    public function buildFinalPrompt(
        string $contentPrompt,
        string $role = self::ROLE_HERO,
        int $categoryId = 0,
        string $keyword = '',
        int $imageIndex = 0
    ): string {
        $contentPrompt = trim($contentPrompt);
        if (empty($contentPrompt)) {
            return '';
        }

        $parts = [];

        // ── Layer 1: Global Image DNA with camera model ─────────────
        $camera = self::getCameraForIndex($imageIndex);
        $parts[] = self::GLOBAL_DNA_BASE . " Photograph taken with {$camera}.";

        // ── Layer 2: Category Visual Profile ────────────────────────
        $categoryKey = $this->resolveCategory($categoryId, $contentPrompt, $keyword);
        $categoryBlock = $this->buildCategoryBlock($categoryKey);
        if (!empty($categoryBlock)) {
            $parts[] = $categoryBlock;
        }

        // ── Layer 3: Image Role Template ────────────────────────────
        $parts[] = $this->buildRoleBlock($role, $contentPrompt);

        // ── Layer 4: Article-Specific Details ───────────────────────
        $parts[] = $this->buildSpecificDetails($contentPrompt, $keyword);

        // ── Layer 5: Editorial Style Anchor ─────────────────────────
        $parts[] = 'Editorial style: practical, utilitarian, trustworthy, relatable.';

        // ── Layer 6: Negative Prompts ───────────────────────────────
        $parts[] = self::NEGATIVE_PROMPTS;

        return implode(' ', array_filter($parts));
    }

    /**
     * Build a HERO prompt (article cover image).
     */
    public function buildHeroPrompt(string $imagePrompt, int $categoryId = 0, string $keyword = '', int $imageIndex = 0): string
    {
        return $this->buildFinalPrompt($imagePrompt, self::ROLE_HERO, $categoryId, $keyword, $imageIndex);
    }

    /**
     * Build an INLINE prompt (step/detail image inside article).
     */
    public function buildInlinePrompt(string $h2Text, int $categoryId = 0, string $keyword = '', int $imageIndex = 0): string
    {
        return $this->buildFinalPrompt($h2Text, self::ROLE_INLINE, $categoryId, $keyword, $imageIndex);
    }

    /**
     * Build a COMPARE prompt (A vs B comparison image).
     */
    public function buildComparePrompt(string $comparisonDesc, int $categoryId = 0, string $keyword = '', int $imageIndex = 0): string
    {
        return $this->buildFinalPrompt($comparisonDesc, self::ROLE_COMPARE, $categoryId, $keyword, $imageIndex);
    }

    /**
     * Generate an image prompt + SEO metadata for an inline image via LLM.
     *
     * Sends the H2 heading + context paragraphs to Mistral with Global DNA as system prompt.
     * Returns a structured array with English image prompt and Russian SEO metadata.
     * Results are cached in Transients to survive retries without re-paying for LLM calls.
     *
     * @param string        $h2Text             The H2 heading text (Russian)
     * @param string        $contextParagraphs  1-2 paragraphs following the H2
     * @param string        $keyword            Main article keyword
     * @param int           $categoryId         WordPress category ID
     * @param int           $imageIndex         Image index (for camera rotation)
     * @param string        $taskUuid           Task UUID (for transient cache key)
     * @param MistralClient $client             Mistral API client
     * @param Logger        $logger             Logger instance
     * @return array{prompt: string, alt: string, title: string, caption: string, description: string, role: string}
     */
    public function generateInlineImagePromptViaLLM(
        string $h2Text,
        string $contextParagraphs,
        string $keyword,
        int $categoryId,
        int $imageIndex,
        string $taskUuid,
        MistralClient $client,
        Logger $logger
    ): array {
        // Default fallback
        $defaultResult = [
            'prompt'      => $h2Text,
            'alt'         => $keyword,
            'title'       => $keyword,
            'caption'     => $h2Text,
            'description' => $keyword,
            'role'        => self::ROLE_INLINE,
        ];

        // 1. Check transient cache
        $cacheKey = 'tse_img_prompt_' . md5($taskUuid . '_' . $imageIndex);
        $cached = get_transient($cacheKey);
        if ($cached !== false && is_array($cached) && !empty($cached['prompt'])) {
            $logger->debug('image', 'LLM_PROMPT_CACHED', 'Using cached inline prompt', [
                'image_index' => $imageIndex,
                'cache_key'   => $cacheKey,
            ], $taskUuid);
            return $cached;
        }

        // 2. Determine role from H2 semantics
        $isComparison = (bool) preg_match('/\bvs\b|сравнен|против|или\s|выбор|различи|отличи/ui', $h2Text);
        $role = $isComparison ? self::ROLE_COMPARE : self::ROLE_INLINE;
        $roleTemplate = $isComparison ? 'COMPARE' : 'INLINE';
        $defaultResult['role'] = $role;

        // 3. Build system message from Global DNA
        $systemPrompt = $this->getGlobalDnaSystemPrompt($imageIndex);

        // 4. Build category context
        $categoryKey = $this->resolveCategory($categoryId, $h2Text, $keyword);
        $categoryBlock = $this->buildCategoryBlock($categoryKey);

        // 5. Build user message
        $userMessage = "Generate an image prompt and SEO metadata for a blog inline image.\n\n"
            . "Article keyword: {$keyword}\n"
            . "Section heading (H2): {$h2Text}\n"
            . "Section text context: " . mb_substr($contextParagraphs, 0, 500) . "\n"
            . "Image template: {$roleTemplate}\n"
            . ($categoryBlock !== '' ? "Category visual profile: {$categoryBlock}\n" : '')
            . "\nRespond ONLY with valid JSON (no markdown, no explanation):\n"
            . "{\n"
            . "  \"prompt\": \"Detailed English image generation prompt: specific camera angle, lighting conditions, action being performed, objects in frame, environment details. Must be photorealistic only.\",\n"
            . "  \"alt\": \"SEO alt text in Russian (keyword-rich, 5-10 words)\",\n"
            . "  \"title\": \"SEO title in Russian (descriptive, 5-10 words)\",\n"
            . "  \"caption\": \"Caption in Russian for figcaption (informative sentence)\",\n"
            . "  \"description\": \"Longer SEO description in Russian (1-2 sentences)\"\n"
            . "}";

        // 6. Call Mistral API
        $messages = [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $userMessage],
        ];

        $logger->debug('image', 'LLM_PROMPT_REQUEST', 'Requesting inline image prompt from LLM', [
            'image_index' => $imageIndex,
            'h2_text'     => mb_substr($h2Text, 0, 80),
            'role'        => $role,
        ], $taskUuid);

        $response = $client->chat($messages, 500, 0.3);

        // 7. Parse response
        if (!$response['ok']) {
            $logger->warning('image', 'LLM_PROMPT_FAILED', 'LLM inline prompt generation failed, using fallback', [
                'h2_text' => mb_substr($h2Text, 0, 80),
                'error'   => $response['error'] ?? 'unknown',
            ], $taskUuid);
            return $defaultResult;
        }

        $content = $response['body']['choices'][0]['message']['content'] ?? '';
        $content = trim($content);
        // Strip markdown fences
        $content = preg_replace('/^```(?:json)?\s*/i', '', $content);
        $content = preg_replace('/\s*```\s*$/i', '', $content);

        $parsed = json_decode($content, true);
        if (!is_array($parsed) || empty($parsed['prompt'])) {
            $logger->warning('image', 'LLM_PROMPT_PARSE_FAILED', 'Failed to parse LLM prompt response', [
                'h2_text'     => mb_substr($h2Text, 0, 80),
                'raw_content' => mb_substr($content, 0, 300),
            ], $taskUuid);
            return $defaultResult;
        }

        $result = [
            'prompt'      => sanitize_text_field($parsed['prompt']),
            'alt'         => sanitize_text_field($parsed['alt'] ?? $keyword),
            'title'       => sanitize_text_field($parsed['title'] ?? $keyword),
            'caption'     => sanitize_text_field($parsed['caption'] ?? $h2Text),
            'description' => sanitize_text_field($parsed['description'] ?? $keyword),
            'role'        => $role,
        ];

        $logger->info('image', 'LLM_PROMPT_SUCCESS', 'LLM inline prompt generated', [
            'image_index'    => $imageIndex,
            'prompt_preview' => mb_substr($result['prompt'], 0, 120),
            'alt'            => $result['alt'],
        ], $taskUuid);

        // 8. Cache in transient (6 hours - survives retries)
        set_transient($cacheKey, $result, 6 * HOUR_IN_SECONDS);

        return $result;
    }

    // ─── Private Builders ────────────────────────────────────────────

    /**
     * Build the role-specific block of the prompt.
     */
    private function buildRoleBlock(string $role, string $contentPrompt): string
    {
        switch ($role) {
            case self::ROLE_HERO:
                return sprintf(
                    'Composition: medium or wide shot showing the overall context of the task. '
                    . 'The image introduces the topic: %s. '
                    . 'Show the full scene, not zoomed in on details. '
                    . 'Minimal decoration, clear context of the task at hand.',
                    $contentPrompt
                );

            case self::ROLE_INLINE:
                return sprintf(
                    'Composition: close-up shot. '
                    . 'Show a specific action or step: %s. '
                    . 'Hands of a person performing the action with standard tools. '
                    . 'Focus on the work zone and details. '
                    . 'Neutral background, no distracting objects.',
                    $contentPrompt
                );

            case self::ROLE_COMPARE:
                return sprintf(
                    'Composition: neutral front view, A vs B comparison in one frame. '
                    . 'Objects being compared: %s. '
                    . 'Identical scale, identical lighting, neutral background. '
                    . 'Clearly visible differences: shape, elements, markings, construction. '
                    . 'Utilitarian presentation without advertising or glamour.',
                    $contentPrompt
                );

            default:
                return sprintf(
                    'Subject: %s. Clear, informative composition.',
                    $contentPrompt
                );
        }
    }

    /**
     * Build category-specific visual profile block.
     */
    private function buildCategoryBlock(?string $categoryKey): string
    {
        if ($categoryKey === null || !isset(self::CATEGORY_PROFILES[$categoryKey])) {
            return '';
        }

        $profile = self::CATEGORY_PROFILES[$categoryKey];
        $parts = [];

        if (!empty($profile['scene'])) {
            $parts[] = 'Scene: ' . $profile['scene'] . '.';
        }
        if (!empty($profile['camera'])) {
            $parts[] = 'Camera: ' . $profile['camera'] . '.';
        }
        if (!empty($profile['focus'])) {
            $parts[] = 'Focus on: ' . $profile['focus'] . '.';
        }
        if (!empty($profile['objects'])) {
            $parts[] = 'Expected objects in frame: ' . $profile['objects'] . '.';
        }

        return implode(' ', $parts);
    }

    /**
     * Build article-specific details block with concrete objects/location hints.
     */
    private function buildSpecificDetails(string $contentPrompt, string $keyword): string
    {
        $details = [];

        $location = $this->detectLocation($contentPrompt . ' ' . $keyword);
        if (!empty($location)) {
            $details[] = 'Location: ' . $location . '.';
        }

        $objects = $this->detectObjects($contentPrompt);
        if (!empty($objects)) {
            $details[] = 'Key objects in frame: ' . implode(', ', $objects) . '.';
        }

        if (!empty($keyword) && mb_stripos($contentPrompt, $keyword) === false) {
            $details[] = 'Article topic: ' . $keyword . '.';
        }

        return implode(' ', $details);
    }

    /**
     * Resolve WordPress category ID to internal style guide category key.
     */
    private function resolveCategory(int $categoryId, string $contentPrompt, string $keyword): ?string
    {
        if ($categoryId > 0) {
            $term = get_term($categoryId, 'category');
            if ($term && !is_wp_error($term)) {
                $slug = $term->slug ?? '';
                if (isset(self::SLUG_MAP[$slug])) {
                    return self::SLUG_MAP[$slug];
                }

                if (!empty($term->parent)) {
                    $parent = get_term($term->parent, 'category');
                    if ($parent && !is_wp_error($parent)) {
                        $parentSlug = $parent->slug ?? '';
                        if (isset(self::SLUG_MAP[$parentSlug])) {
                            return self::SLUG_MAP[$parentSlug];
                        }
                    }
                }

                $name = mb_strtolower($term->name ?? '', 'UTF-8');
                foreach (self::NAME_KEYWORDS as $substr => $key) {
                    if (mb_stripos($name, $substr) !== false) {
                        return $key;
                    }
                }
            }
        }

        $searchText = mb_strtolower($contentPrompt . ' ' . $keyword, 'UTF-8');
        foreach (self::NAME_KEYWORDS as $substr => $key) {
            if (mb_stripos($searchText, $substr) !== false) {
                return $key;
            }
        }

        return null;
    }

    /**
     * Detect location from prompt text (kitchen, bathroom, etc.).
     */
    private function detectLocation(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');

        $locations = [
            'кухн'       => 'kitchen',
            'ванн'       => 'bathroom',
            'туалет'     => 'bathroom/toilet',
            'санузел'    => 'bathroom',
            'коридор'    => 'hallway',
            'прихож'     => 'entryway',
            'балкон'     => 'balcony',
            'лоджи'      => 'balcony/loggia',
            'спальн'     => 'bedroom',
            'гостин'     => 'living room',
            'детск'      => 'children room',
            'подвал'     => 'basement',
            'чердак'     => 'attic',
            'гараж'      => 'garage',
            'двор'       => 'yard',
            'сад'        => 'garden',
            'крыш'       => 'roof',
            'стен'       => 'wall area',
            'пол'        => 'floor area',
            'потолок'    => 'ceiling area',
            'окн'        => 'window area',
            'дверь'      => 'door area',
            'двери'      => 'door area',
            'подоконник'  => 'windowsill',
            'кладовк'    => 'storage room',
        ];

        foreach ($locations as $keyword => $location) {
            if (mb_strpos($text, $keyword) !== false) {
                return $location;
            }
        }

        return '';
    }

    /**
     * Detect key objects mentioned in the prompt.
     *
     * @return array<int, string>
     */
    private function detectObjects(string $text): array
    {
        $text = mb_strtolower($text, 'UTF-8');
        $found = [];

        $objectMap = [
            'дрель'       => 'drill',
            'шуруповёрт'  => 'screwdriver/drill',
            'шуруповерт'  => 'screwdriver/drill',
            'отвёртк'     => 'screwdriver',
            'отвертк'     => 'screwdriver',
            'молоток'     => 'hammer',
            'пила'        => 'saw',
            'уровень'     => 'spirit level',
            'рулетк'      => 'tape measure',
            'ключ'        => 'wrench',
            'плоскогубц'  => 'pliers',
            'нож'         => 'utility knife',
            'труб'        => 'pipes',
            'кран'        => 'faucet/valve',
            'фитинг'      => 'fittings',
            'сифон'       => 'siphon',
            'уплотнител'  => 'sealant/gasket',
            'герметик'    => 'sealant',
            'прокладк'    => 'gasket',
            'провод'      => 'wires',
            'кабел'       => 'cables',
            'розетк'      => 'electrical socket',
            'выключател'  => 'light switch',
            'автомат'     => 'circuit breaker',
            'щиток'       => 'electrical panel',
            'лампа'       => 'lamp/light bulb',
            'светильник'  => 'light fixture',
            'плитк'       => 'tiles',
            'обои'        => 'wallpaper',
            'краск'       => 'paint',
            'шпаклёвк'    => 'putty/filler',
            'шпаклевк'    => 'putty/filler',
            'грунтовк'    => 'primer',
            'клей'        => 'adhesive/glue',
            'цемент'      => 'cement',
            'гипсокартон' => 'drywall',
            'ламинат'     => 'laminate flooring',
            'линолеум'    => 'linoleum flooring',
            'стиральн'    => 'washing machine',
            'посудомо'    => 'dishwasher',
            'холодильник'  => 'refrigerator',
            'микроволнов'  => 'microwave',
            'плит'        => 'stove/cooktop',
            'бойлер'      => 'water heater',
            'котёл'       => 'boiler',
            'котел'       => 'boiler',
            'кондиционер'  => 'air conditioner',
            'вентиляц'    => 'ventilation system',
            'датчик'      => 'sensor',
            'камер'       => 'camera',
            'умн'         => 'smart device',
            'хаб'         => 'smart hub',
            'контроллер'  => 'controller',
        ];

        foreach ($objectMap as $keyword => $objectName) {
            if (mb_strpos($text, $keyword) !== false) {
                $found[] = $objectName;
            }
        }

        return array_slice(array_unique($found), 0, 6);
    }

    // ─── Legacy API (backward compatibility) ────────────────────────

    /**
     * @deprecated Use buildHeroPrompt() or buildInlinePrompt() instead.
     */
    public function setSystemStyle(string $style): void
    {
        // No-op, style is now defined by the style guide
    }

    /**
     * @deprecated Use buildHeroPrompt() or buildInlinePrompt() instead.
     */
    public function getSystemStyle(): string
    {
        return self::GLOBAL_DNA_BASE;
    }
}
