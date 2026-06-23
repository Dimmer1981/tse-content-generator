<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Domain\Content;

defined('ABSPATH') || exit;

use wpdb;

final class InternalLinker
{
    private wpdb $db;

    public function __construct(wpdb $db)
    {
        $this->db = $db;
    }

    /**
     * @param array<int,int|string> $postIds
     */
    public function injectLinks(string $html, array $postIds, int $maxLinks = 3): string
    {
        $maxLinks = max(0, $maxLinks);
        $html = trim($html);

        if ($html === '' || $maxLinks === 0) {
            return $html;
        }

        $ids = $this->normalizeIds($postIds);
        if ($ids === []) {
            return $html;
        }

        $posts = $this->loadPosts($ids);
        if ($posts === []) {
            return $html;
        }

        $dom = new \DOMDocument('1.0', 'UTF-8');
        $prev = libxml_use_internal_errors(true);

        $wrapped = '<meta charset="utf-8">' . $html;
        $loaded = $dom->loadHTML($wrapped, LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);

        libxml_clear_errors();
        libxml_use_internal_errors($prev);

        if ($loaded !== true) {
            return $html;
        }

        $root = $dom->documentElement;
        if (!$root instanceof \DOMElement) {
            return $html;
        }

        $linkedPostIds = [];
        $injectedCount = 0;

        foreach ($posts as $p) {
            if ($injectedCount >= $maxLinks) {
                break;
            }
            if (isset($linkedPostIds[$p['id']])) {
                continue;
            }

            $title = $this->normalizeTitle($p['title']);
            if ($title === '') {
                continue;
            }

            $found = $this->linkFirstOccurrence($dom, $root, $title, $p['url']);
            if ($found) {
                $linkedPostIds[$p['id']] = true;
                $injectedCount++;
            }
        }

        $out = $dom->saveHTML($dom->documentElement) ?: '';
        if ($out === '') {
            return $html;
        }

        $out = preg_replace('~^\s*<meta[^>]*charset\s*=\s*([\'"])?utf-8\1[^>]*>\s*~i', '', $out) ?? $out;

        $out = trim($out);
        return $out !== '' ? $out : $html;
    }

    /**
     * @return array<int,int>
     */
    private function normalizeIds(array $postIds): array
    {
        $out = [];
        foreach ($postIds as $v) {
            if (is_int($v) && $v > 0) {
                $out[] = $v;
                continue;
            }
            if (is_string($v) && $v !== '' && ctype_digit($v)) {
                $out[] = (int) $v;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * @param array<int,int> $ids
     * @return array<int,array{id:int,title:string,url:string}>
     */
    private function loadPosts(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $sql = "
            SELECT ID, post_title
            FROM {$this->db->posts}
            WHERE ID IN ({$placeholders})
              AND post_type = 'post'
              AND post_status = 'publish'
        ";

        $prepared = $this->db->prepare($sql, $ids);
        if (!is_string($prepared) || $prepared === '') {
            return [];
        }

        $rows = $this->db->get_results($prepared, ARRAY_A);
        if (!is_array($rows)) {
            return [];
        }

        $out = [];
        foreach ($rows as $r) {
            $id = isset($r['ID']) ? (int) $r['ID'] : 0;
            $title = isset($r['post_title']) ? (string) $r['post_title'] : '';
            if ($id <= 0) {
                continue;
            }
            $url = function_exists('get_permalink') ? (string) get_permalink($id) : '';
            if ($url === '') {
                continue;
            }
            $out[] = ['id' => $id, 'title' => $title, 'url' => $url];
        }

        return $out;
    }

    private function normalizeTitle(string $title): string
    {
        $title = html_entity_decode($title, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? '');
        return $title;
    }

    private function linkFirstOccurrence(\DOMDocument $dom, \DOMElement $root, string $needleTitle, string $url): bool
    {
        $xpath = new \DOMXPath($dom);
        $query = ".//text()[normalize-space(.) != ''"
            . " and not(ancestor::a)"
            . " and not(ancestor::script)"
            . " and not(ancestor::style)"
            . " and not(ancestor::h1)"
            . " and not(ancestor::h2)"
            . " and not(ancestor::h3)"
            . " and not(ancestor::h4)"
            . " and not(ancestor::h5)"
            . " and not(ancestor::h6)"
            . "]";

        $nodes = $xpath->query($query, $root);

        if (!$nodes instanceof \DOMNodeList || $nodes->length === 0) {
            return false;
        }

        $needle = $needleTitle;
        $needleAlt = $this->buildPartialNeedle($needleTitle);

        for ($i = 0; $i < $nodes->length; $i++) {
            $node = $nodes->item($i);
            if (!$node instanceof \DOMText) {
                continue;
            }

            $text = (string) $node->nodeValue;
            if (trim($text) === '') {
                continue;
            }

            $match = $this->findMatch($text, $needle);
            if ($match === null && $needleAlt !== '') {
                $match = $this->findMatch($text, $needleAlt);
            }
            if ($match === null) {
                continue;
            }

            [$pos, $len] = $match;

            $before = mb_substr($text, 0, $pos, 'UTF-8');
            $mid = mb_substr($text, $pos, $len, 'UTF-8');
            $after = mb_substr($text, $pos + $len, null, 'UTF-8');

            $parent = $node->parentNode;
            if (!$parent instanceof \DOMNode) {
                return false;
            }

            $frag = $dom->createDocumentFragment();

            if ($before !== '') {
                $frag->appendChild($dom->createTextNode($before));
            }

            $a = $dom->createElement('a');
            $a->setAttribute('href', esc_url($url));
            $a->setAttribute('rel', 'internal');
            $a->appendChild($dom->createTextNode($mid));
            $frag->appendChild($a);

            if ($after !== '') {
                $frag->appendChild($dom->createTextNode($after));
            }

            $parent->replaceChild($frag, $node);

            return true;
        }

        return false;
    }

    private function buildPartialNeedle(string $title): string
    {
        $t = trim($title);
        if ($t === '') {
            return '';
        }

        $words = preg_split('/\s+/u', $t, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($words) || count($words) < 3) {
            return '';
        }

        $first = array_slice($words, 0, 4);
        return trim(implode(' ', $first));
    }

    /**
     * @return array{0:int,1:int}|null
     */
    private function findMatch(string $haystack, string $needle): ?array
    {
        if ($needle === '') {
            return null;
        }

        $pos = mb_stripos($haystack, $needle, 0, 'UTF-8');
        if ($pos === false) {
            return null;
        }

        $len = mb_strlen($needle, 'UTF-8');

        $before = $pos > 0 ? mb_substr($haystack, $pos - 1, 1, 'UTF-8') : '';
        $after = mb_substr($haystack, $pos + $len, 1, 'UTF-8');

        if ($before !== '' && preg_match('/[\p{L}\p{N}]/u', $before) === 1) {
            return null;
        }
        if ($after !== '' && preg_match('/[\p{L}\p{N}]/u', $after) === 1) {
            return null;
        }

        return [(int) $pos, (int) $len];
    }
}
