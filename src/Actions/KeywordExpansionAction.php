<?php

declare(strict_types=1);

namespace TSE\ContentGenerator\Actions;

defined('ABSPATH') || exit;

use TSE\ContentGenerator\Infra\Mistral\MistralClient;
use TSE\ContentGenerator\Infra\ActionScheduler\Scheduler;

/**
 * Action Scheduler hook for asynchronous AI keyword expansion
 */
final class KeywordExpansionAction
{
    private MistralClient $mistralClient;

    public function __construct(?MistralClient $mistralClient = null)
    {
        $this->mistralClient = $mistralClient instanceof MistralClient ? $mistralClient : new MistralClient();
    }

    /**
     * Register action scheduler hook
     */
    public function register(): void
    {
        add_action('tse_cg_async_expand_keyword', [$this, 'expandKeywordAsync'], 10, 2);
    }

    /**
     * Asynchronous keyword expansion handler
     *
     * @param string $keyword The keyword to expand
     * @param string $taskId Unique task identifier
     */
    public function expandKeywordAsync(string $keyword, string $taskId): void
    {
        // Get system prompt from settings
        $systemPrompt = get_option('tse_cg_system_prompt', $this->getDefaultSystemPrompt());
        
        // Create expansion prompt
        $expansionPrompt = "Given the keyword '{$keyword}', parse it into Main and Auxiliary keywords. Return ONLY the expanded format:\n\n{$keyword};auxiliary1,auxiliary2,auxiliary3,auxiliary4,auxiliary5\n\nRequirements:\n- Main keyword should be the primary focus\n- Auxiliary keywords should be related LSI terms\n- Use Russian language if original keyword is Russian\n- Use English if original keyword is English\n- No duplicates\n- Return ONLY the format, no explanations";
        
        $messages = [
            [
                'role' => 'system',
                'content' => $systemPrompt
            ],
            [
                'role' => 'user', 
                'content' => $expansionPrompt
            ]
        ];
        
        // Call Mistral API
        $response = $this->mistralClient->chat($messages, 800, 0.3);
        
        $result = [
            'task_id' => $taskId,
            'keyword' => $keyword,
            'success' => false,
            'expanded' => '',
            'error' => null,
        ];
        
        if (!$response['ok']) {
            $result['error'] = 'AI expansion failed: ' . ($response['error'] ?? 'Unknown error');
        } else {
            $content = $response['body']['choices'][0]['message']['content'] ?? '';
            
            if (empty($content)) {
                $result['error'] = 'AI returned empty response';
            } else {
                $result['success'] = true;
                $result['expanded'] = $this->parseExpansionResponse($content, $keyword);
                
                // Trigger Outline Generation step
                $this->triggerOutlineGeneration($keyword, $result['expanded']);
            }
        }
        
        // Store result in transient for polling
        set_transient('tse_cg_expansion_result_' . $taskId, $result, 300); // 5 minutes
    }
    
    /**
     * Parse AI expansion response to extract keyword format
     */
    private function parseExpansionResponse(string $response, string $originalKeyword): string
    {
        // Try to extract format: keyword;auxiliary1,auxiliary2,auxiliary3
        if (preg_match('/' . preg_quote($originalKeyword, '/') . '\s*;\s*([^\n]+)/i', $response, $matches)) {
            return $originalKeyword . ';' . trim($matches[1]);
        }
        
        // Fallback: return original with some common LSI terms
        $lsiTerms = 'инструкции,советы,руководство,обзор,сравнение';
        return $originalKeyword . ';' . $lsiTerms;
    }
    
    /**
     * Trigger Outline Generation step via Action Scheduler
     */
    private function triggerOutlineGeneration(string $originalKeyword, string $expandedKeywords): void
    {
        // Parse the expanded keywords to get the main one (first in list)
        $parts = explode(';', $expandedKeywords, 2);
        $mainKeyword = trim($parts[0] ?? $originalKeyword);
        
        // Create a task for outline generation
        if (function_exists('as_enqueue_async_action')) {
            \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::enqueue(
                \TSE\ContentGenerator\Infra\ActionScheduler\Scheduler::HOOK_STEP_OUTLINE,
                [
                    'keyword' => $mainKeyword,
                    'expanded_keywords' => $expandedKeywords,
                    'source' => 'ai_expansion'
                ]
            );
        }
    }
    
    /**
     * Get default system prompt as fallback
     */
    private function getDefaultSystemPrompt(): string
    {
        return 'You are a professional SEO Strategist and content creator working in 2026. Your expertise includes advanced SEO optimization, content strategy, and semantic analysis. Generate high-quality LSI keywords that enhance content relevance and search visibility.';
    }
}