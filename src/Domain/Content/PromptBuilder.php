<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Content;

defined('ABSPATH') || exit;

final class PromptBuilder
{
    /**
     * Get all WordPress categories with full hierarchy information.
     * Returns array with parent info and hierarchy path for each category.
     *
     * @return array<int, array{id: int, name: string, slug: string, parent_id: int, depth: int, hierarchy_path: string}>
     */
    public function getWordPressCategories(): array
    {
        $categories = get_categories([
            'hide_empty' => false,
            'orderby' => 'name',
            'order' => 'ASC',
        ]);

        if (!is_array($categories) || empty($categories)) {
            return [];
        }

        // Build lookup map for efficient parent resolution
        $catMap = [];
        foreach ($categories as $cat) {
            if (!is_object($cat) || !isset($cat->term_id)) {
                continue;
            }
            $slug = $cat->slug ?? '';
            if ($slug === 'uncategorized' || $slug === 'bez-rubriki') {
                continue;
            }
            $catMap[(int) $cat->term_id] = [
                'id' => (int) $cat->term_id,
                'name' => (string) ($cat->name ?? ''),
                'slug' => $slug,
                'parent_id' => (int) ($cat->parent ?? 0),
            ];
        }

        // Calculate depth and hierarchy path for each category
        $result = [];
        foreach ($catMap as $id => $cat) {
            $depth = 0;
            $hierarchyParts = [];
            $currentId = $id;
            $visited = []; // Prevent infinite loops

            // Walk up the hierarchy
            while ($currentId > 0 && !isset($visited[$currentId])) {
                $visited[$currentId] = true;
                if (isset($catMap[$currentId])) {
                    array_unshift($hierarchyParts, $catMap[$currentId]['name']);
                    $currentId = $catMap[$currentId]['parent_id'];
                    if ($currentId > 0) {
                        $depth++;
                    }
                } else {
                    break;
                }
            }

            $result[] = [
                'id' => $cat['id'],
                'name' => $cat['name'],
                'slug' => $cat['slug'],
                'parent_id' => $cat['parent_id'],
                'depth' => $depth,
                'hierarchy_path' => implode(' → ', $hierarchyParts),
            ];
        }

        // Sort by hierarchy path for logical tree display
        usort($result, function ($a, $b) {
            return strcmp($a['hierarchy_path'], $b['hierarchy_path']);
        });

        return $result;
    }

    /**
     * Get category hierarchy path by ID.
     * Returns string like "Ремонт → Плитка → Керамогранит"
     */
    public function getCategoryHierarchyPath(int $categoryId): string
    {
        if ($categoryId <= 0) {
            return '';
        }

        $categories = $this->getWordPressCategories();
        foreach ($categories as $cat) {
            if ($cat['id'] === $categoryId) {
                return $cat['hierarchy_path'];
            }
        }

        return '';
    }

    /**
     * Build category context section for chunk prompts.
     * This provides AI with the target category context for content generation.
     *
     * @param array<string, mixed> $outlineJson
     */
    private function buildCategoryContextForChunk(array $outlineJson): string
    {
        $category = $outlineJson['category'] ?? [];

        if (empty($category)) {
            return '';
        }

        $categoryName = $category['name'] ?? 'Общая';
        $hierarchyPath = $category['hierarchy_path'] ?? $categoryName;
        $reason = $category['reason'] ?? '';

        $context = "TARGET CATEGORY CONTEXT:
- Category: {$categoryName}
- Full hierarchy: {$hierarchyPath}
- Selection reasoning: {$reason}

CONTENT TARGETING INSTRUCTIONS:
- Write for readers who are browsing the \"{$categoryName}\" section
- Use terminology and examples appropriate for this category's audience
- The content should feel native to this category (not too broad, not off-topic)
- Reference the category topic naturally where relevant";

        // Add parent context if this is a subcategory
        if (strpos($hierarchyPath, ' → ') !== false) {
            $pathParts = explode(' → ', $hierarchyPath);
            if (count($pathParts) > 1) {
                $parentContext = implode(' → ', array_slice($pathParts, 0, -1));
                $context .= "\n- This is a specialized subcategory within: {$parentContext}";
                $context .= "\n- Content depth should reflect the specificity of this subcategory";
            }
        }

        return $context;
    }

    /**
     * Format categories with hierarchy for prompt injection.
     * Returns structured tree-like format with full hierarchy paths.
     */
    private function formatCategoriesForPrompt(array $categories): string
    {
        if (empty($categories)) {
            return 'No categories available - use category.id = 0';
        }

        // Group categories by depth for tree-like display
        $lines = [];
        foreach ($categories as $cat) {
            $depth = $cat['depth'] ?? 0;
            $indent = str_repeat('  ', $depth);
            $prefix = $depth === 0 ? '■' : '└─';

            $parentInfo = '';
            if ($cat['parent_id'] > 0) {
                // Find parent name
                foreach ($categories as $parent) {
                    if ($parent['id'] === $cat['parent_id']) {
                        $parentInfo = sprintf(' [child of ID=%d "%s"]', $parent['id'], $parent['name']);
                        break;
                    }
                }
            } else {
                $parentInfo = ' [ROOT]';
            }

            $lines[] = sprintf(
                '%s%s ID=%d: %s (%s)%s | Full path: %s',
                $indent,
                $prefix,
                $cat['id'],
                $cat['name'],
                $cat['slug'],
                $parentInfo,
                $cat['hierarchy_path']
            );
        }

        return implode("\n", $lines);
    }

    /**
     * Get system prompt from settings with fallback
     */
    private function getSystemPrompt(): string
    {
        $prompts = get_option('tse_cg_prompts', []);
        return is_array($prompts) && isset($prompts['system']) 
            ? (string) $prompts['system'] 
            : $this->getDefaultSystemPrompt();
    }

    /**
     * Get generation prompt step 1 from settings with fallback
     */
    private function getGenerationPromptStep1(): string
    {
        $prompts = get_option('tse_cg_prompts', []);
        return is_array($prompts) && isset($prompts['generation_step1']) 
            ? (string) $prompts['generation_step1'] 
            : $this->getDefaultGenerationPromptStep1();
    }

    /**
     * Get generation prompt step 2 from settings with fallback
     */
    private function getGenerationPromptStep2(): string
    {
        $prompts = get_option('tse_cg_prompts', []);
        return is_array($prompts) && isset($prompts['generation_step2']) 
            ? (string) $prompts['generation_step2'] 
            : $this->getDefaultGenerationPromptStep2();
    }

    /**
     * Build prompt for Step 1: Outline generation using settings.
     *
     * Requirements:
     * - Must return ONLY JSON (no markdown, no commentary).
     * - Use "Expert SEO 2026" standards
     * - Must select category from provided list
     *
     * @return array<int, array{role:string, content:string}>
     */
    public function buildOutlinePrompt(string $keywordText, string $languageCode = 'ru'): array
    {
        $systemPrompt = $this->getSystemPrompt();
        $generationPrompt = $this->getGenerationPromptStep1();

        // Get WordPress categories for AI to choose from
        $categories = $this->getWordPressCategories();
        $categoriesForPrompt = $this->formatCategoriesForPrompt($categories);

        // Replace placeholders in prompt
        $userContent = str_replace(
            ['{keyword}', '{language}', '{categories}'],
            [$keywordText, $languageCode, $categoriesForPrompt],
            $generationPrompt
        );

        // Add response length constraints
        $lengthConstraints = "\n\nKeep the response concise. The 'outline' section should contain no more than 8-10 main sections. Total response must not exceed 8000 characters.";
        $userContent .= $lengthConstraints;

        $system = [
            'role' => 'system',
            'content' => $systemPrompt
        ];

        $user = [
            'role' => 'user',
            'content' => $userContent
        ];

        return [$system, $user];
    }

    /**
     * Build prompt for Chunk 1: Introduction and main topic
     */
    public function buildChunk1Prompt(string $keywordText, array $outlineJson, string $languageCode = 'ru'): array
    {
        $systemPrompt = $this->getSystemPrompt();

        $lsiTerms = isset($outlineJson['lsi_terms']) && is_array($outlineJson['lsi_terms'])
            ? implode(', ', $outlineJson['lsi_terms'])
            : '';

        // Extract category context for content targeting
        $categoryContext = $this->buildCategoryContextForChunk($outlineJson);

        $userContent = "Generate FIRST chunk based on outline: " . wp_json_encode($outlineJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "

{$categoryContext}

Keyword: {$keywordText}
LSI Terms: {$lsiTerms}
Language: {$languageCode}
Chunk: 1 of 4

MANDATORY ELEMENTS:
1. H1 Heading (REQUIRED - exactly ONE):
   - KEYWORD MUST START the title: <h1>{$keywordText}: [number] [benefit] в 2026</h1>
   - Include a NUMBER in title (price, count, percentage from real source)
   - Under 70 characters
   - Example: <h1>Укладка плитки: 5 способов сэкономить в 2026</h1>

2. Opening Paragraph (40-60 words):
   - KEYWORD \"{$keywordText}\" MUST appear in first sentence
   - Answer user's main question immediately
   - If citing a statistic - ONLY from a real verifiable source
   - Do NOT invent percentages

3. STRUCTURE - EXACTLY 2 H2 HEADINGS (MANDATORY for SEO):
   - <h2 id='s1'>[Overview/Definition with keyword]</h2> - explain what it is
     - 1-2 paragraphs (40-80 words each)
     - Include keyword \"{$keywordText}\" in this H2 text
   - <h2 id='s2'>[Benefits/Advantages]</h2> - key advantages
     - 1-2 paragraphs + list for scannability
   - Do NOT invent statistics. Use real facts and describe benefits in words.

SEO REQUIREMENTS:
- Keyword \"{$keywordText}\" in FIRST SENTENCE (first 100 words)
- Keyword in at least one H2 heading
- Use 2-3 LSI terms: {$lsiTerms}
- Mention \"2026\" for freshness
- Active voice, no fluff
- Keyword density ~1% (natural usage, not stuffing)

ANTI-AI RULES:
❌ FORBIDDEN: \"не просто X, а Y\", \"важно отметить\", \"представляет собой\", long dash \"—\", \"осуществление\"
❌ FORBIDDEN: Invented percentages without real source, fake organization names
✅ USE: Active verbs, short dash \"-\", concrete facts without invented numbers

CRITICAL:
1. Length: 1500-2000 characters (to fit 2 H2 sections)
2. ONLY valid JSON
3. Single quotes for HTML attributes
4. MINIMUM 2 H2 headings - this is MANDATORY
5. Tables MUST be HTML only: <table><thead><tr><th>...</th></tr></thead><tbody><tr><td>...</td></tr></tbody></table>
   NEVER use markdown table format (| col | col |) - STRICTLY FORBIDDEN

Return ONLY:
{\"chunk_html\": \"<h1>[Title 2026]</h1><p>[Opening]</p><h2 id='s1'>[Overview]</h2><p>[Content]</p><h2 id='s2'>[Benefits]</h2><p>[Content]</p><ul><li>[Item]</li></ul>\", \"chunk_plaintext\": \"Text\", \"section_completed\": \"Intro\", \"word_count\": 250}";

        return [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $userContent]
        ];
    }

    /**
     * Build prompt for Chunk 2-3: Main content with context
     */
    public function buildMiddleChunkPrompt(string $keywordText, array $outlineJson, array $previousChunks, int $chunkNumber, string $languageCode = 'ru'): array
    {
        $systemPrompt = $this->getSystemPrompt();

        $lsiTerms = isset($outlineJson['lsi_terms']) && is_array($outlineJson['lsi_terms'])
            ? implode(', ', $outlineJson['lsi_terms'])
            : '';

        // Extract category context for content targeting
        $categoryContext = $this->buildCategoryContextForChunk($outlineJson);

        $context = '';
        foreach ($previousChunks as $i => $chunk) {
            $context .= "Chunk " . ($i + 1) . ":\n" . $chunk['chunk_plaintext'] . "\n\n";
        }

        $userContent = "Continue article based on PREVIOUS and outline: " . wp_json_encode($outlineJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "

{$categoryContext}

Keyword: {$keywordText}
LSI Terms: {$lsiTerms}
Language: {$languageCode}
Chunk: {$chunkNumber} of 4

PREVIOUS:
{$context}

MANDATORY:
1. Smooth Transition: \"Кроме того\", \"На практике\", \"Рассмотрим\"
2. STRUCTURE - EXACTLY 2-3 H2 HEADINGS:
   - <h2 id='section{$chunkNumber}a'>[First Topic]</h2> - main section
   - <h2 id='section{$chunkNumber}b'>[Second Topic]</h2> - sub-aspect or case
   - Optional: <h2 id='section{$chunkNumber}c'>[Third Topic]</h2> if content requires
   - Each H2 followed by 1-2 paragraphs (40-80 words each)
   - Include keyword \"{$keywordText}\" in at least one H2
3. Content Variety:
   - Paragraphs 40-80 words
   - At least ONE list (ul/ol)
   - Table if applicable
4. LSI Integration: use 2-3 from {$lsiTerms}
5. EXTERNAL LINK (REQUIRED in chunk 2 or 3):
   - Include exactly ONE external link to ONE authoritative domain
   - Use Wikipedia, government portal, or official standard
   - Format: <a href=\"https://ru.wikipedia.org/wiki/[Topic]\" target=\"_blank\">описательный текст</a>
   - target=\"_blank\" is MANDATORY
   - Do NOT add rel=\"nofollow\" or rel=\"noopener\" - link should pass authority
   - Place naturally in the most relevant paragraph
   - Only 1 external link in the ENTIRE article, not per chunk!

STATISTICS RULES (CRITICAL):
- Do NOT invent percentages or statistics
- Use numbers ONLY with real verifiable source: \"По данным Росстата за 2025\"
- If no real source - describe in words: \"значительно снижает\" instead of \"снижает на 40%\"
- Maximum 2 statistics per chunk, each with named source

STYLE SEO 2026:
- Active voice, concrete facts (not invented numbers)
- Reference 2026 where relevant
- NO repetition from previous chunks
- Expert phrasing: \"на практике\", \"по опыту\", \"часто сталкиваются\"
- Balanced: show when solution WORKS and when it DOESN'T
- AVOID: \"идеальное решение\", \"гарантированно\", symmetrical ranges

WHEN NOT TO USE (critical for Chunk 2-3):
- Include section \"Когда [решение] не подходит\" or \"Ограничения\"
- List 3-5 scenarios where solution is NOT appropriate
- Be honest: \"Не подходит для... - затраты не окупятся\"

ANTI-AI DETECTION:
❌ NEVER: \"не просто X, а Y\", \"важно отметить\", \"представляет собой\", long dash \"—\", 3 identical structures
❌ NEVER: Invented percentages, fake organization names, numbers without real source
✅ USE: Active verbs, short dash \"-\", describe benefits in words, vary paragraphs

CRITICAL:
1. Length: 1500-2000 characters (to fit 2-3 H2 sections)
2. ONLY valid JSON
3. Single quotes for HTML attributes
4. MINIMUM 2 H2 headings per chunk - this is MANDATORY for SEO
5. Tables MUST be HTML only: <table><thead><tr><th>...</th></tr></thead><tbody><tr><td>...</td></tr></tbody></table>
   NEVER use markdown table format (| col | col |) - STRICTLY FORBIDDEN

Return ONLY:
{\"chunk_html\": \"<h2 id='section{$chunkNumber}a'>[Topic 1]</h2><p>[Content]</p><ul><li>[Item]</li></ul><h2 id='section{$chunkNumber}b'>[Topic 2]</h2><p>[Content]</p>\", \"chunk_plaintext\": \"Text\", \"section_completed\": \"[Names]\", \"word_count\": 250}";

        return [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $userContent]
        ];
    }

    /**
     * Build prompt for Chunk 4: Conclusion and FAQ
     */
    public function buildFinalChunkPrompt(string $keywordText, array $outlineJson, array $previousChunks, string $languageCode = 'ru'): array
    {
        $systemPrompt = $this->getSystemPrompt();

        $lsiTerms = isset($outlineJson['lsi_terms']) && is_array($outlineJson['lsi_terms'])
            ? implode(', ', $outlineJson['lsi_terms'])
            : '';

        // Extract category context for content targeting
        $categoryContext = $this->buildCategoryContextForChunk($outlineJson);

        $context = '';
        foreach ($previousChunks as $i => $chunk) {
            $context .= "Chunk " . ($i + 1) . ":\n" . $chunk['chunk_plaintext'] . "\n\n";
        }

        $userContent = "Write FINAL chunk based on ALL PREVIOUS and outline: " . wp_json_encode($outlineJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "

{$categoryContext}

Keyword: {$keywordText}
LSI: {$lsiTerms}
Language: {$languageCode}
Chunk: 4 of 4 (Conclusion + FAQ)

PREVIOUS:
{$context}

**CRITICAL: You have 2500 tokens. COMPLETE Conclusion + 5 FAQ. NO TRUNCATION.**

SELF-CHECK before sending:
- Last FAQ answer ends with . or ?
- No incomplete words at end
- All 5 FAQ answers are 40-60 words
- JSON closes with }

STRUCTURE:

1. CONCLUSION (2-3 paragraphs, 150 words):
   - Summarize key takeaways (without invented statistics)
   - Reinforce main benefit with keyword \"{$keywordText}\"
   - Forward-looking statement about 2026

2. FAQ (5 questions, CRITICAL):

SIMPLE FORMAT (no microdata - JSON-LD generated separately):
<h2>Часто задаваемые вопросы</h2>
<h3>[Question]?</h3>
<p>[Answer 40-60 words complete]</p>
<h3>[Question]?</h3>
<p>[Answer 40-60 words complete]</p>
... (5 questions total)

FAQ RULES:
- Questions: \"Как...\", \"Что...\", \"Сколько...\"
- Answers: 40-60 words COMPLETE
- NO TRUNCATION - finish every answer!
- If approaching limit: 5 questions, not 7
- Active voice: \"замена окупится\" not \"окупаемость составит\"
- Short dash \"-\" only (not \"—\")
- NO \"не просто/не только\" constructions
- NO \"важно отметить\" / \"следует помнить\"
- Concrete: \"через 3 месяца\" not \"достаточно быстро\"

3. IMAGE PROMPT (English):
   \"Professional [subject], realistic photo, [setting]\"

ANTI-TRUNCATION:
- If near 1900 tokens: reduce to 5 FAQ
- NEVER truncate mid-sentence
- NEVER output incomplete JSON

CRITICAL:
1. Length: 1200-1500 characters
2. ONLY valid JSON
3. Single quotes for HTML attributes
4. Maximum 2000 tokens
5. Tables MUST be HTML only (<table><thead>...) - NEVER markdown (| col | col |)

Return ONLY:
{\"chunk_html\": \"<h2>Заключение</h2><p>[Summary]</p><h2>Часто задаваемые вопросы</h2><h3>[Q1]?</h3><p>[A1 complete]</p><h3>[Q2]?</h3><p>[A2 complete]</p>\", \"chunk_plaintext\": \"Text\", \"section_completed\": \"Conclusion+FAQ\", \"word_count\": 250, \"image_generation_prompt\": \"Professional photo\"}";

        return [
            ['role' => 'system', 'content' => $systemPrompt],
            ['role' => 'user', 'content' => $userContent]
        ];
    }

    /**
     * Build prompt for Step 2: Body generation using settings.
     *
     * Requirements:
     * - Must return ONLY JSON.
     * - Include FAQ blocks and JSON-LD Schema
     * - Use "Expert SEO 2026" tone of voice
     *
     * @param array<string, mixed> $outlineJson
     * @return array<int, array{role:string, content:string}>
     */
    public function buildBodyPrompt(string $keywordText, array $outlineJson, string $languageCode = 'ru'): array
    {
        $systemPrompt = $this->getSystemPrompt();
        $generationPrompt = $this->getGenerationPromptStep2();

        // Extract values from outline for template replacement
        $outline = wp_json_encode($outlineJson, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $lsiTerms = isset($outlineJson['lsi_terms']) ? implode(', ', $outlineJson['lsi_terms']) : '';
        $tone = isset($outlineJson['tone']) ? $outlineJson['tone'] : 'professional';

        // Replace placeholders in prompt
        $userContent = str_replace(
            ['{keyword}', '{outline}', '{lsi_terms}', '{tone}', '{language}'],
            [$keywordText, $outline, $lsiTerms, $tone, $languageCode],
            $generationPrompt
        );

        $system = [
            'role' => 'system',
            'content' => $systemPrompt
        ];

        $user = [
            'role' => 'user',
            'content' => $userContent
        ];

        return [$system, $user];
    }

    /**
     * Default system prompt fallback
     */
    private function getDefaultSystemPrompt(): string
    {
        return 'You are an elite SEO Content Strategist specialized in Russian market with 15 years of experience achieving TOP-10 rankings in Yandex and Google.

EXPERTISE:
- SEO 2026 best practices: E-E-A-T, user intent optimization, semantic search
- Russian search engines: Yandex behavioral factors, regional optimization
- Content structuring for maximum engagement and mobile-first indexing
- FAQ as simple H3+P pairs (JSON-LD schema generated separately by system)

CORE PRINCIPLES 2026:
1. User Intent First: Answer main question in first 100 words with concrete data
2. Scannable Structure: Paragraphs 40-80 words, frequent lists/tables
3. Statistics ONLY with Real Sources:
   - NEVER invent percentages or statistics
   - Use numbers ONLY when citing a REAL, verifiable organization: "По данным Росстата", "По данным Минстроя", "Согласно исследованию ЦИАН"
   - If no real source exists for a claim - describe in words WITHOUT numbers
   - Maximum 3-4 statistics per 1000 words (quality over quantity)
   - FORBIDDEN: "около 70% пользователей" without source, "до 40% экономии" without proof
4. Natural Language: Active voice, conversational tone
5. Freshness Signals: Reference 2026 year, current regulations
6. Balanced Perspective (Яндекс 2026 требует):
   - ОБЯЗАТЕЛЬНО показывать когда решение НЕ подходит
   - Секция "Когда не стоит" важна как "Преимущества"
   - Честно про ограничения, риски, альтернативы
7. Anti-AI Detection:
   - ИЗБЕГАТЬ симметричных диапазонов (20-30-40%, 15-25-35)
   - Варьировать структуру абзацев
   - Добавлять: "хотя бывают исключения", "на практике встречается"
8. Expert Voice:
   - Использовать: "на практике", "по опыту", "часто сталкиваются"
   - НЕ: "идеальное решение", "гарантированно", "всегда эффективно"
9. External Authority Links (SEO 2026 - CRITICAL):
   - Include exactly 1 external link to 1 authoritative domain (Wikipedia, gov portal, official standard)
   - Format: <a href="https://ru.wikipedia.org/wiki/Topic" target="_blank">текст ссылки</a>
   - target="_blank" is MANDATORY on external links
   - Do NOT add rel="nofollow" or rel="noopener" - single external link should pass authority (dofollow)
   - Place in the most relevant section (not introduction, not FAQ)
   - Only 1 external domain per entire article!

FORBIDDEN PRACTICES:
- Keyword stuffing or unnatural keyword placement
- Paragraphs >100 words without structural break
- Vague phrases: "можно сказать", "как правило", "в целом"
- Microdata attributes in HTML (itemscope/itemprop) - schema generated separately
- Incomplete sentences or truncated content
- MARKDOWN TABLES ARE STRICTLY FORBIDDEN. NEVER use | col1 | col2 | format. ALL tables MUST be HTML: <table><thead><tr><th>...</th></tr></thead><tbody><tr><td>...</td></tr></tbody></table>
- Symmetrical ranges (20-30-40%, 15-25-35) - AI detection flag!
- Identical paragraph structures repeated 3+ times
- Promises without conditions ("всегда", "гарантированно", "идеально")
- Articles without "when NOT to use" section

ANTI-AI DETECTION (CRITICAL):
❌ ЗАПРЕЩЕНО:
- "не просто X, а Y" / "не только X, но и Y" - instant AI flag
- Длинное тире "—" (use short "-")
- Отглагольные: "осуществление", "предоставление", "проведение"
- Пассивный залог: "было проведено" → "провели"
- "важно отметить", "стоит отметить", "следует отметить"
- "представляет собой", "является", "осуществляет"
- "эксперты считают", "исследования показывают"
- "инновационный", "уникальный", "революционный"

✅ ИСПОЛЬЗОВАТЬ:
- Глаголы: "провели" вместо "осуществление проведения"
- Активный залог: "мы внедрили" вместо "было внедрено"
- Конкретику: "снизили на 23%" вместо "значительно снизили"
- Прямые атрибуции: "По данным Росстата"
- Короткое тире "-" везде

AUTHORITY SIGNALS (E-E-A-T):
- Cite ONLY real organizations you are certain exist: "По данным Росстата", "По данным Минстроя"
- Reference regulations ONLY if you know the exact number: "В соответствии с ФЗ №123"
- Do NOT invent organization names or regulation numbers
- If unsure about a source - describe the fact in words without attribution

CRITICAL OUTPUT RULES:
- Response MUST be ONLY valid JSON object
- Start with { and end with }
- NO markdown blocks (no ```json)
- NO explanatory text before/after JSON
- UTF-8 encoding for Cyrillic
- Single quotes for HTML attributes in JSON strings

Adapt to article domain while maintaining professional SEO standards.';
    }

    /**
     * Default generation prompt step 1 fallback
     */
    private function getDefaultGenerationPromptStep1(): string
    {
        return 'Based on the keyword "{keyword}", create a comprehensive content plan.

SITE CATEGORY HIERARCHY (you MUST select the most relevant category):
{categories}

UNDERSTANDING THE HIERARCHY:
- Categories marked [ROOT] are top-level categories
- Categories with [child of ID=X] are subcategories
- "Full path" shows the complete category chain (e.g., "Ремонт → Плитка → Керамогранит")
- PREFER MORE SPECIFIC (deeper) categories when they match the keyword topic
- The selected category defines the TARGET AUDIENCE and CONTENT CONTEXT

REQUIRED JSON STRUCTURE (respond with ONLY this JSON, nothing else):
{
  "category": {
    "id": 123,
    "name": "Category Name",
    "hierarchy_path": "Parent → Child → Selected",
    "reason": "Detailed explanation: why this specific category (not its parent or sibling) best fits the keyword. Consider the target audience of this category."
  },
  "meta": {"title": "SEO Title 50-60 chars", "description": "SEO Description 150-160 chars"},
  "tone": "professional",
  "image_prompt": "Detailed English prompt for AI image generation",
  "lsi_terms": ["term1", "term2", "term3", "term4", "term5"],
  "outline": [{"section": "Section Title", "description": "what to write"}],
  "uniqueness_strategy": {"angle": "unique angle", "distribution": "keyword usage"}
}

CATEGORY SELECTION RULES (CRITICAL):
1. ANALYZE THE FULL HIERARCHY before selecting
2. Select the MOST SPECIFIC category that accurately represents the keyword topic
3. Example: For "укладка керамогранита на пол"
   - ❌ Wrong: "Ремонт" (too broad - loses specificity)
   - ❌ Wrong: "Плитка" (still too general)
   - ✅ Correct: "Керамогранит" (most specific match)
4. The selected category DEFINES THE CONTEXT for content generation:
   - Content will be written for readers browsing THIS category
   - Examples, terminology, and depth should match category audience expectations
5. Use the exact numeric ID from the list (e.g., "ID=15" means use "id": 15)
6. Include hierarchy_path in response (copy from "Full path" in the list)
7. If no category fits well, use id=0 (will default to "Прочее")
8. NEVER invent category IDs - only use IDs from the provided list

CONTENT REQUIREMENTS (must align with selected category context):
- Title: KEYWORD MUST START the title, include a NUMBER, 50-60 characters
  - Format: "[Keyword]: [number] [benefit] в 2026"
  - Example: "Укладка плитки: 5 способов сэкономить в 2026"
  - Example: "Ремонт ванной: 7 ошибок, которые стоят дорого"
- Meta description: compelling, include keyword in first 50 chars, 150-160 characters
- Image prompt: detailed, in English for AI image generation
- LSI terms: 5-7 relevant semantic keywords (should include category-specific terms)
- Outline: 6-8 logical sections with clear instructions (content depth should match category specificity)
- Language: {language}

CRITICAL: Your entire response must be ONLY the JSON object.
- Start with { character (no text before!)
- End with } character (no text after!)
- No markdown code blocks (no ```)
- No explanatory text before or after
- No "Here is the JSON:" phrases
- Proper escaping for quotes: use \"

SELF-CHECK before sending:
- Response starts with {
- Response ends with }
- category.id is a NUMBER from the provided list
- category.hierarchy_path matches the "Full path" from the list
- No ``` anywhere in response
- All strings escaped with \"
- JSON is valid';
    }

    /**
     * Get JSON schema for chunking response
     */
    public function getChunkingJsonSchema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'content_html' => [
                    'type' => 'string',
                    'description' => 'HTML content with proper headings (H2, H3), paragraphs, and FAQ section'
                ],
                'content_plaintext' => [
                    'type' => 'string', 
                    'description' => 'Plain text version of the content without HTML tags'
                ],
                'internal_links' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'anchor' => ['type' => 'string'],
                            'suggested_slug' => ['type' => 'string']
                        ]
                    ],
                    'description' => 'Internal links suggestions'
                ],
                'lsi_used' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                ],
                'lsi_used' => [
                    'type' => 'array',
                    'items' => ['type' => 'string'],
                    'description' => 'LSI terms used in the content'
                ],
                'quality_self_score' => [
                    'type' => 'number',
                    'description' => 'Self assessment score 0-100'
                ],
                'image_generation_prompt' => [
                    'type' => 'string',
                    'description' => 'Detailed prompt for hero image generation'
                ]
            ],
            'required' => ['content_html', 'content_plaintext', 'internal_links', 'lsi_used', 'quality_self_score', 'image_generation_prompt'],
            'additionalProperties' => false
        ];
    }

    /**
     * Default generation prompt step 2 fallback
     */
    private function getDefaultGenerationPromptStep2(): string
    {
        return 'Generate expert content based on this outline: {outline}

Keyword: {keyword}
Tone: {tone}
LSI terms: {lsi_terms}
Language: {language}

RESPONSE FORMAT (CRITICAL - Your entire response must be ONLY this JSON):
{
  "content_html": "<p>Introduction...</p><h2>Section 1</h2><p>Content...</p>",
  "content_plaintext": "Plain text version without HTML",
  "internal_links": [{"anchor": "link text", "suggested_slug": "page-slug"}],
  "lsi_used": ["term1", "term2"],
  "quality_self_score": 85,
  "image_generation_prompt": "Professional photo of..."
}

CONTENT REQUIREMENTS:
- Length: 4000-5000 characters in content_html
- Structure: H2 for main sections, H3 for subsections
- Include FAQ section with schema.org markup
- Incorporate LSI terms naturally
- Include exactly 1 external link to 1 authoritative domain with target="_blank"
- Do NOT add rel="nofollow" or rel="noopener" on the external link

STRICT OUTPUT RULES:
- Start response with { character
- End response with } character
- NO markdown code blocks (no ```)
- NO explanatory text before or after JSON
- NO "Here is the content:" or similar phrases
- All quotes inside JSON strings must be escaped: \"
- Use \\n for newlines in HTML content
- UTF-8 encoding for Russian text

Your response must be parseable by json_decode() in PHP.';
    }
}
