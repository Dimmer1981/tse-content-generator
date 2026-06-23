<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Images;

/**
 * Shared utility for translating Russian keywords to English
 * and extracting short search terms from AI image prompts.
 */
final class KeywordTranslator
{
    /**
     * Russian → English category mappings for stock photo search.
     */
    private const TRANSLATIONS = [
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

    /**
     * Cyrillic → Latin transliteration map.
     */
    private const TRANSLIT_MAP = [
        'а' => 'a', 'б' => 'b', 'в' => 'v', 'г' => 'g', 'д' => 'd',
        'е' => 'e', 'ё' => 'yo', 'ж' => 'zh', 'з' => 'z', 'и' => 'i',
        'й' => 'y', 'к' => 'k', 'л' => 'l', 'м' => 'm', 'н' => 'n',
        'о' => 'o', 'п' => 'p', 'р' => 'r', 'с' => 's', 'т' => 't',
        'у' => 'u', 'ф' => 'f', 'х' => 'h', 'ц' => 'ts', 'ч' => 'ch',
        'ш' => 'sh', 'щ' => 'sch', 'ъ' => '', 'ы' => 'y', 'ь' => '',
        'э' => 'e', 'ю' => 'yu', 'я' => 'ya',
    ];

    /**
     * Words to strip from AI image prompts when extracting search terms.
     */
    private const STYLE_WORDS = [
        'photorealistic', 'hyperrealistic', 'cinematic', 'dramatic',
        'professional', 'high quality', 'ultra detailed', 'sharp focus',
        'natural lighting', 'soft lighting', 'studio lighting',
        'no text', 'no watermark', 'no logo', 'no words',
        'bokeh', 'depth of field', 'wide angle', 'close up',
        'landscape orientation', 'portrait orientation',
        '4k', '8k', 'hdr', 'uhd',
    ];

    /**
     * Translate a Russian keyword to English for stock photo search.
     *
     * 1. Tries direct Russian→English dictionary lookup.
     * 2. If no Cyrillic detected, returns cleaned input.
     * 3. Falls back to transliteration.
     */
    public static function translate(string $keyword): string
    {
        $keyword = mb_strtolower(trim($keyword), 'UTF-8');

        // Check for direct translations
        foreach (self::TRANSLATIONS as $rus => $eng) {
            if (mb_strpos($keyword, $rus) !== false) {
                return $eng;
            }
        }

        // Check if already English (no Cyrillic)
        if (!preg_match('/[а-яё]/iu', $keyword)) {
            $cleaned = preg_replace('/[^\w\s-]/u', ' ', $keyword);
            return trim(preg_replace('/\s+/', ' ', $cleaned));
        }

        // Fallback: transliterate Russian to Latin
        $result = '';
        $chars = preg_split('//u', $keyword, -1, PREG_SPLIT_NO_EMPTY);
        foreach ($chars as $char) {
            $lower = mb_strtolower($char, 'UTF-8');
            if (isset(self::TRANSLIT_MAP[$lower])) {
                $result .= self::TRANSLIT_MAP[$lower];
            } else {
                $result .= $char;
            }
        }

        return trim($result);
    }

    /**
     * Extract short search terms from an AI image prompt.
     *
     * AI prompts contain style instructions ("Photorealistic, no text, cinematic...")
     * that are useless for stock photo search. This method strips them and returns
     * the first 3-5 meaningful content words.
     */
    public static function extractSearchTerms(string $prompt): string
    {
        $text = strtolower($prompt);

        // Remove style/technical words
        foreach (self::STYLE_WORDS as $word) {
            $text = str_ireplace($word, '', $text);
        }

        // Remove everything after common prompt separators
        foreach (['. style:', ', style:', '. --', ', --'] as $sep) {
            $pos = strpos($text, $sep);
            if ($pos !== false) {
                $text = substr($text, 0, $pos);
            }
        }

        // Clean punctuation, extra spaces
        $text = preg_replace('/[,;.!?()"\[\]{}]/u', ' ', $text);
        $text = preg_replace('/\s+/', ' ', trim($text));

        // If text contains Cyrillic, translate first
        if (preg_match('/[а-яё]/iu', $text)) {
            $text = self::translate($text);
        }

        // Take first 5 meaningful words (>2 chars)
        $words = array_filter(
            explode(' ', $text),
            fn(string $w) => strlen($w) > 2
        );

        $words = array_slice(array_values($words), 0, 5);

        return implode(' ', $words) ?: 'stock photo';
    }
}
