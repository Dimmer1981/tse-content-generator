<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Admin\Pages;

defined('ABSPATH') || exit;

final class SettingsPage
{
    private const OPTION_GROUP = 'tse_cg_settings';
    public const PAGE_SLUG    = 'tse-cg-settings';

    public function register(): void
    {
        add_action('admin_init', [$this, 'registerSettings']);
    }

    public function registerSettings(): void
    {
        // ==============================
        // API ключи
        // ==============================

        add_settings_section(
            'tse_cg_section_api',
            'API ключи',
            '__return_null',
            self::PAGE_SLUG
        );

        register_setting(
            self::OPTION_GROUP,
            'tse_cg_mistral_key',
            [
                'type' => 'string',
                'sanitize_callback' => [$this, 'sanitizeApiKey'],
                'default' => '',
            ]
        );

        // Dual API keys for load balancing
        register_setting(
            self::OPTION_GROUP,
            'tse_cg_mistral_key_1',
            [
                'type' => 'string',
                'sanitize_callback' => [$this, 'sanitizeApiKey'],
                'default' => '',
            ]
        );

        register_setting(
            self::OPTION_GROUP,
            'tse_cg_mistral_key_2',
            [
                'type' => 'string',
                'sanitize_callback' => [$this, 'sanitizeApiKey'],
                'default' => '',
            ]
        );

        // Handle empty password fields (preserve existing values)
        add_filter('pre_update_option_tse_cg_mistral_key', [$this, 'preserveApiKeyIfEmpty'], 10, 2);
        add_filter('pre_update_option_tse_cg_mistral_key_1', [$this, 'preserveApiKeyIfEmpty'], 10, 2);
        add_filter('pre_update_option_tse_cg_mistral_key_2', [$this, 'preserveApiKeyIfEmpty'], 10, 2);

        register_setting(
            self::OPTION_GROUP,
            'tse_cg_mistral_agent_id',
            [
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'default' => '',
            ]
        );

        register_setting(
            self::OPTION_GROUP,
            'tse_cg_mistral_image_agent_id',
            [
                'type' => 'string',
                'sanitize_callback' => 'sanitize_text_field',
                'default' => '',
            ]
        );

        add_settings_field(
            'tse_cg_mistral_keys',
            'API ключи Mistral (балансировка)',
            [$this, 'renderMistralKeysField'],
            self::PAGE_SLUG,
            'tse_cg_section_api'
        );

        add_settings_field(
            'tse_cg_mistral_agent_id',
            'Agent ID',
            [$this, 'renderAgentIdField'],
            self::PAGE_SLUG,
            'tse_cg_section_api'
        );

        add_settings_field(
            'tse_cg_mistral_image_agent_id',
            'Image Agent ID',
            [$this, 'renderImageAgentIdField'],
            self::PAGE_SLUG,
            'tse_cg_section_api'
        );

        // ==============================
        // Лимиты и безопасность
        // ==============================

        add_settings_section(
            'tse_cg_section_limits',
            'Лимиты и безопасность',
            '__return_null',
            self::PAGE_SLUG
        );

        register_setting(
            self::OPTION_GROUP,
            'tse_cg_safety_buffer',
            [
                'type' => 'integer',
                'sanitize_callback' => 'absint',
                'default' => 50,
            ]
        );

        register_setting(
            self::OPTION_GROUP,
            'tse_cg_safety_buffer_limit',
            [
                'type' => 'integer',
                'sanitize_callback' => 'absint',
                'default' => 5,
            ]
        );

        register_setting(
            self::OPTION_GROUP,
            'tse_cg_max_retries',
            [
                'type' => 'integer',
                'sanitize_callback' => [$this, 'sanitizeMaxRetries'],
                'default' => 3,
            ]
        );

        add_settings_field(
            'tse_cg_safety_buffer',
            'Буфер черновиков (макс.)',
            [$this, 'renderSafetyBufferField'],
            self::PAGE_SLUG,
            'tse_cg_section_limits'
        );

        add_settings_field(
            'tse_cg_safety_buffer_limit',
            'Макс. параллельных задач',
            [$this, 'renderSafetyBufferLimitField'],
            self::PAGE_SLUG,
            'tse_cg_section_limits'
        );

        add_settings_field(
            'tse_cg_max_retries',
            'Макс. попыток повтора',
            [$this, 'renderMaxRetriesField'],
            self::PAGE_SLUG,
            'tse_cg_section_limits'
        );

        // ==============================
        // Настройки оркестратора
        // ==============================

        add_settings_section(
            'tse_cg_section_orchestrator',
            'Настройки оркестратора',
            '__return_null',
            self::PAGE_SLUG
        );

        register_setting(
            self::OPTION_GROUP,
            'tse_cg_auto_pilot',
            [
                'type' => 'integer',
                'sanitize_callback' => 'absint',
                'default' => 0,
            ]
        );

        register_setting(
            self::OPTION_GROUP,
            'tse_cg_posts_per_day',
            [
                'type' => 'integer',
                'sanitize_callback' => [$this, 'sanitizePostsPerDay'],
                'default' => 3,
            ]
        );

        add_settings_field(
            'tse_cg_auto_pilot',
            'Включить автопилот',
            [$this, 'renderAutoPilotField'],
            self::PAGE_SLUG,
            'tse_cg_section_orchestrator'
        );

        add_settings_field(
            'tse_cg_posts_per_day',
            'Постов в день',
            [$this, 'renderPostsPerDayField'],
            self::PAGE_SLUG,
            'tse_cg_section_orchestrator'
        );

        // ==============================
        // Редактор AI промптов
        // ==============================

        add_settings_section(
            'tse_cg_section_prompts',
            'Редактор AI промптов',
            '__return_null',
            self::PAGE_SLUG
        );

        register_setting(
            self::OPTION_GROUP,
            'tse_cg_system_prompt',
            [
                'type' => 'string',
                'sanitize_callback' => [$this, 'sanitizePrompt'],
                'default' => $this->getDefaultSystemPrompt(),
            ]
        );

        register_setting(
            self::OPTION_GROUP,
            'tse_cg_generation_prompt_step1',
            [
                'type' => 'string',
                'sanitize_callback' => [$this, 'sanitizePrompt'],
                'default' => $this->getDefaultGenerationPromptStep1(),
            ]
        );

        register_setting(
            self::OPTION_GROUP,
            'tse_cg_generation_prompt_step2',
            [
                'type' => 'string',
                'sanitize_callback' => [$this, 'sanitizePrompt'],
                'default' => $this->getDefaultGenerationPromptStep2(),
            ]
        );

        register_setting(
            self::OPTION_GROUP,
            'tse_cg_image_agent_prompt',
            [
                'type' => 'string',
                'sanitize_callback' => [$this, 'sanitizePrompt'],
                'default' => $this->getDefaultImageAgentPrompt(),
            ]
        );

        add_settings_field(
            'tse_cg_system_prompt',
            'Системный промпт',
            [$this, 'renderSystemPromptField'],
            self::PAGE_SLUG,
            'tse_cg_section_prompts'
        );

        add_settings_field(
            'tse_cg_generation_prompt_step1',
            'Промпт генерации - Шаг 1',
            [$this, 'renderGenerationPromptStep1Field'],
            self::PAGE_SLUG,
            'tse_cg_section_prompts'
        );

        add_settings_field(
            'tse_cg_generation_prompt_step2',
            'Промпт генерации - Шаг 2',
            [$this, 'renderGenerationPromptStep2Field'],
            self::PAGE_SLUG,
            'tse_cg_section_prompts'
        );

        add_settings_field(
            'tse_cg_image_agent_prompt',
            'Промпт генерации изображений',
            [$this, 'renderImageAgentPromptField'],
            self::PAGE_SLUG,
            'tse_cg_section_prompts'
        );
    }

    public function sanitizeApiKey($value): string
    {
        return sanitize_text_field((string) $value);
    }

    public function preserveApiKeyIfEmpty($newValue, $oldValue): string
    {
        if (trim((string) $newValue) === '') {
            return (string) $oldValue;
        }
        return (string) $newValue;
    }

    public function sanitizeMaxRetries($value): int
    {
        $value = absint($value);
        if ($value > 10) {
            return 10;
        }
        return max(1, $value);
    }

    public function sanitizePostsPerDay($value): int
    {
        $value = absint($value);
        if ($value > 100) {
            return 100;
        }
        return $value;
    }

    public function renderMistralKeysField(): void
    {
        $key1 = get_option('tse_cg_mistral_key_1', '');
        $key2 = get_option('tse_cg_mistral_key_2', '');

        echo '<div style="margin-bottom:10px;">';
        echo '<label style="display:block;font-weight:600;margin-bottom:4px;">API Key 1:</label>';
        echo '<input type="password" name="tse_cg_mistral_key_1" value="' . esc_attr($key1) . '" class="regular-text" placeholder="Введите первый API ключ Mistral" autocomplete="off" />';
        if ($key1 !== '') {
            echo '<p class="description">Текущий ключ: ...' . esc_html(substr($key1, -4)) . ' (оставьте пустым, чтобы сохранить текущий)</p>';
        }
        echo '</div>';

        echo '<div style="margin-bottom:10px;">';
        echo '<label style="display:block;font-weight:600;margin-bottom:4px;">API Key 2:</label>';
        echo '<input type="password" name="tse_cg_mistral_key_2" value="' . esc_attr($key2) . '" class="regular-text" placeholder="Введите второй API ключ Mistral" autocomplete="off" />';
        if ($key2 !== '') {
            echo '<p class="description">Текущий ключ: ...' . esc_html(substr($key2, -4)) . ' (оставьте пустым, чтобы сохранить текущий)</p>';
        }
        echo '</div>';

        echo '<p class="description">Два ключа для балансировки нагрузки 50/50 и автоматического переключения. Если один ключ выходит из строя, система автоматически использует второй.</p>';
    }

    public function renderAgentIdField(): void
    {
        $value = get_option('tse_cg_mistral_agent_id', '');
        echo '<input type="text" name="tse_cg_mistral_agent_id" value="' . esc_attr($value) . '" class="regular-text" placeholder="Введите Agent ID" />';
        echo '<p class="description">Agent ID Mistral по умолчанию (для генерации текста и как запасной для изображений)</p>';
    }

    public function renderImageAgentIdField(): void
    {
        $value = get_option('tse_cg_mistral_image_agent_id', '');
        echo '<input type="text" name="tse_cg_mistral_image_agent_id" value="' . esc_attr($value) . '" class="regular-text" placeholder="Введите Image Agent ID" />';
        echo '<p class="description">Опционально: отдельный Agent ID для генерации изображений. Если пусто, используется основной Agent ID.</p>';
    }

    public function renderSafetyBufferField(): void
    {
        $value = absint(get_option('tse_cg_safety_buffer', 50));
        echo '<input type="number" min="1" max="500" name="tse_cg_safety_buffer" value="' .
            esc_attr((string)$value) . '" class="small-text" />';
        echo '<p class="description">Максимальное количество черновиков/ожидающих постов перед приостановкой генерации</p>';
    }

    public function renderSafetyBufferLimitField(): void
    {
        $value = absint(get_option('tse_cg_safety_buffer_limit', 5));
        echo '<input type="number" min="1" max="50" name="tse_cg_safety_buffer_limit" value="' .
            esc_attr((string)$value) . '" class="small-text" />';
        echo '<p class="description">Максимум одновременных задач для контроля нагрузки и предотвращения rate-limit API</p>';
    }

    public function renderMaxRetriesField(): void
    {
        $value = absint(get_option('tse_cg_max_retries', 3));
        echo '<input type="number" min="1" max="10" name="tse_cg_max_retries" value="' .
            esc_attr((string)$value) . '" class="small-text" />';
        echo '<p class="description">Максимум повторных попыток при временных ошибках</p>';
    }

    public function renderAutoPilotField(): void
    {
        $value = absint(get_option('tse_cg_auto_pilot', 0));
        echo '<input type="checkbox" name="tse_cg_auto_pilot" value="1" ' .
            checked(1, $value, false) . ' />';
        echo '<p class="description">Включить непрерывную автоматическую генерацию контента</p>';
    }

    public function renderPostsPerDayField(): void
    {
        $value = absint(get_option('tse_cg_posts_per_day', 3));
        echo '<input type="number" min="1" max="100" name="tse_cg_posts_per_day" value="' .
            esc_attr((string)$value) . '" class="small-text" />';
        echo '<p class="description">Количество постов для генерации в день при включенном автопилоте</p>';
    }

    public function sanitizePrompt($value): string
    {
        return wp_kses_post((string) $value);
    }

    public function renderSystemPromptField(): void
    {
        $value = get_option('tse_cg_system_prompt', $this->getDefaultSystemPrompt());
        echo '<textarea name="tse_cg_system_prompt" rows="8" class="large-text" placeholder="Введите системный промпт">' . esc_textarea($value) . '</textarea>';
        echo '<p class="description">Системный промпт SEO-стратега. Определяет персону и подход AI. Адаптируется под домен статьи.</p>';
    }

    public function renderGenerationPromptStep1Field(): void
    {
        $value = get_option('tse_cg_generation_prompt_step1', $this->getDefaultGenerationPromptStep1());
        echo '<textarea name="tse_cg_generation_prompt_step1" rows="10" class="large-text" placeholder="Введите промпт Шага 1">' . esc_textarea($value) . '</textarea>';
        echo '<p class="description">Промпт Шага 1: категоризация, тон, мета-теги и генерация outline. Ожидает JSON-ответ.<br>';
        echo '<strong>Доступные плейсхолдеры:</strong> <code>{keyword}</code>, <code>{language}</code>, <code>{categories}</code> (автозаполняется списком категорий WP)</p>';
    }

    public function renderGenerationPromptStep2Field(): void
    {
        $value = get_option('tse_cg_generation_prompt_step2', $this->getDefaultGenerationPromptStep2());
        echo '<textarea name="tse_cg_generation_prompt_step2" rows="10" class="large-text" placeholder="Введите промпт Шага 2">' . esc_textarea($value) . '</textarea>';
        echo '<p class="description">Промпт Шага 2: экспертная генерация контента, FAQ и JSON-LD схема. Использует outline из Шага 1.</p>';
    }

    public function renderImageAgentPromptField(): void
    {
        $value = get_option('tse_cg_image_agent_prompt', $this->getDefaultImageAgentPrompt());
        echo '<textarea name="tse_cg_image_agent_prompt" rows="6" class="large-text" placeholder="Введите промпт для изображений">' . esc_textarea($value) . '</textarea>';
        echo '<p class="description">Глобальные стилевые ограничения для Mistral Image Toolchain с автоматической генерацией английских промптов.</p>';
    }

    private function getDefaultSystemPrompt(): string
    {
        return 'You are a professional SEO Strategist and content creator working in 2026. Your expertise includes:

- Advanced SEO optimization with focus on user intent and search engine guidelines
- Content strategy that balances readability with SEO best practices
- Understanding of current search engine algorithms and ranking factors
- Expertise in creating content that satisfies both users and search engines
- Knowledge of semantic SEO, entity recognition, and topic clustering

Your approach:
1. Always prioritize user value and readability
2. Incorporate SEO elements naturally without keyword stuffing
3. Create comprehensive, authoritative content that demonstrates expertise
4. Use current SEO best practices and avoid outdated techniques
5. Consider the specific domain and target audience when optimizing content

Adapt your tone and approach based on the article\'s domain and target audience while maintaining professional standards.';
    }

    private function getDefaultGenerationPromptStep1(): string
    {
        return 'Analyze the keyword "{keyword}" and provide a JSON response with the following structure:

{
  "category_id": <best matching WP category ID from: {categories}>,
  "tone": "<recommended tone: professional|casual|expert|educational>",
  "meta_title": "<SEO optimized title, 50-60 characters>",
  "meta_description": "<compelling meta description, 150-160 characters>",
  "outline": [
    {"h2": "<section heading>", "key_points": ["point1", "point2"]},
    ...
  ],
  "image_prompt": "<English prompt for featured image generation>"
}

Language: {language}
Requirements:
- 6-8 H2 sections for comprehensive coverage
- Each section should have 2-3 key points
- Meta title must include the main keyword naturally
- Outline should cover the topic comprehensively with unique angles';
    }

    private function getDefaultGenerationPromptStep2(): string
    {
        return 'Generate expert-level content based on the provided outline. Requirements:
- Write in {language}
- Professional, authoritative tone
- 1500-2500 words total
- Include FAQ section with 5-7 questions
- Add JSON-LD FAQ schema markup
- Natural keyword integration without stuffing
- Use HTML formatting (h2, h3, p, ul, ol, blockquote)
- Include statistics and data points where relevant
- Add external link suggestions in [LINK: url | anchor text] format';
    }

    private function getDefaultImageAgentPrompt(): string
    {
        return 'Image Generation Style Guide:

Visual Style:
- Modern, clean photography style
- Professional lighting and composition
- Relevant to the article topic
- No text, watermarks, or logos on images

Content Guidelines:
- Relevant to the article topic and keyword
- Visually appealing and engaging
- Support the content without being distracting
- Include text overlays only when necessary
- Maintain brand consistency

Technical Specifications:
- Aspect ratio: 16:9 for featured images, 1:1 for thumbnails
- File size: Under 200KB for web performance
- Alt text friendly composition
- SEO-optimized file names

Automatic English Prompt Generation:
Convert any non-English content concepts into clear, descriptive English prompts for optimal image generation results.

Example transformation:
"Как выбрать ноутбук" → "Professional laptop selection guide with modern devices on clean desk, top view, soft lighting"';
    }

    public function render(): void
    {
        if (!current_user_can('manage_options')) {
            wp_die('Недостаточно прав.');
        }

        echo '<div class="wrap">';
        echo '<h1>Настройки TSE</h1>';

        // Link to diagnostics
        echo '<div style="margin-bottom:20px;padding:12px;background:#f0f6fc;border:1px solid #c3c4c7;border-left:4px solid #2271b1;border-radius:4px;">';
        echo '<strong>Инструменты диагностики</strong> (тест API, запуск задач, восстановление) доступны в разделе ';
        echo '<a href="' . esc_url(admin_url('admin.php?page=tse-cg-diagnostics')) . '">Диагностика</a>.';
        echo '</div>';

        echo '<form method="post" action="options.php">';
        settings_fields(self::OPTION_GROUP);
        do_settings_sections(self::PAGE_SLUG);
        submit_button('Сохранить настройки');
        echo '</form>';
        echo '</div>';
    }
}
