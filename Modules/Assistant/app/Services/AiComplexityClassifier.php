<?php

namespace Modules\Assistant\Services;

class AiComplexityClassifier
{
    /**
     * Detect obvious slot-filling continuations (phone numbers, single digits, "new")
     * so Judith skips the LLM intent-shift check cleanly at $0.
     */
    public function isObviousContinuation(string $text): bool
    {
        $trimmed = trim($text);
        if ($trimmed === '') {
            return true;
        }

        if (preg_match('/^(?:\d{1,2}|new)$/i', $trimmed)) {
            return true;
        }

        // Pure phone number or phone + email without conversational question cues
        if (preg_match('/^\+?[\d\s\-()]{7,18}(?:\s+[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,})?$/i', $trimmed)) {
            return true;
        }

        // Pure email address
        if (filter_var($trimmed, FILTER_VALIDATE_EMAIL) !== false) {
            return true;
        }

        return false;
    }

    /**
     * Route straightforward 1-3 item drafts to Low tier, escalating complex/multi-clause drafts to High tier.
     */
    public function classifyDraft(string $prompt): string
    {
        $clean = trim($prompt);
        if (mb_strlen($clean) > 350) {
            return AiGatewayService::TIER_HIGH;
        }

        $lineOrCommaParts = count(array_filter(
            preg_split('/[\n,;]+/', $clean) ?: [],
            fn (string $p): bool => trim($p) !== '',
        ));
        if ($lineOrCommaParts >= 4) {
            return AiGatewayService::TIER_HIGH;
        }

        $modifierCount = 0;
        foreach (['/\bvat\b/i', '/\bwht\b/i', '/\bdiscount\b/i', '/\bschedul/i', '/\brecur/i', '/\b(usd|gbp|eur)\b/i'] as $pattern) {
            if (preg_match($pattern, $clean)) {
                $modifierCount++;
            }
        }

        return $modifierCount >= 3 ? AiGatewayService::TIER_HIGH : AiGatewayService::TIER_LOW;
    }

    /**
     * Route single-snapshot advisory queries to Low tier, reserving High tier for comparisons, forecasts, or strategy.
     */
    public function classifyAdvisory(string $prompt): string
    {
        $clean = trim($prompt);
        if (mb_strlen($clean) > 220) {
            return AiGatewayService::TIER_HIGH;
        }

        if (preg_match('/\b(compar|forecast|strateg|analy[sz]|audit|anomal|trend|recommend|why|risk|priorit|best way)\b/i', $clean)) {
            return AiGatewayService::TIER_HIGH;
        }

        return AiGatewayService::TIER_LOW;
    }

    /**
     * Route single-turn workspace Q&A to Low tier and nuanced/multi-turn/tax-heavy questions to High tier.
     */
    public function classifyWorkspaceQa(string $prompt, int $historyCount = 0): string
    {
        $clean = trim($prompt);
        if (mb_strlen($clean) > 260 || $historyCount >= 6) {
            return AiGatewayService::TIER_HIGH;
        }

        if (preg_match('/\b(compar|difference between|calculate|explain in detail|strateg|forecast|firs|cit|paye|audit|reconcil|multi[- ]?step)\b/i', $clean)) {
            return AiGatewayService::TIER_HIGH;
        }

        return AiGatewayService::TIER_LOW;
    }
}
