<?php

namespace Modules\Assistant\Services;

use Modules\Shared\Copilot\Contracts\CopilotSkill;
use Modules\Shared\Copilot\CopilotContext;
use Modules\Shared\Copilot\CopilotSkillRegistry;
use Modules\Shared\Services\PlatformBrand;

class CopilotIntentRouter
{
    public const MIN_CONFIDENCE = 0.60;

    public function __construct(
        private readonly AiGatewayService $ai,
    ) {}

    /**
     * @param  list<array{role: string, content: string}>  $recentHistory
     */
    public function route(
        string $prompt,
        CopilotSkillRegistry $registry,
        array $recentHistory = [],
        ?CopilotContext $ctx = null,
    ): ?CopilotSkill {
        return $this->routeWithDetails($prompt, $registry, $recentHistory, $ctx)['skill'];
    }

    /**
     * @param  list<array{role: string, content: string}>  $recentHistory
     * @return array{skill: ?CopilotSkill, ambiguous: bool, candidates: list<CopilotSkill>, confidence: float}
     */
    public function routeWithDetails(
        string $prompt,
        CopilotSkillRegistry $registry,
        array $recentHistory = [],
        ?CopilotContext $ctx = null,
    ): array {
        $skills = $ctx !== null ? $registry->availableFor($ctx) : $registry->all();
        if ($skills === []) {
            return ['skill' => null, 'ambiguous' => false, 'candidates' => [], 'confidence' => 0.0];
        }

        if (count($skills) === 1) {
            return ['skill' => $skills[0], 'ambiguous' => false, 'candidates' => [$skills[0]], 'confidence' => 1.0];
        }

        // Fast deterministic shortcut if one skill strongly matches without ambiguity
        $bestKeywordSkill = $this->bestKeywordMatch($prompt, $skills);
        if ($bestKeywordSkill !== null && $bestKeywordSkill->keywordScore($prompt) >= 45) {
            return ['skill' => $bestKeywordSkill, 'ambiguous' => false, 'candidates' => [$bestKeywordSkill], 'confidence' => 1.0];
        }

        if ($this->ai->hasExternalProvider()) {
            $llmResult = $this->classifyWithLlm($prompt, $skills, $recentHistory);
            if ($llmResult['ambiguous']) {
                return $llmResult;
            }
            if ($llmResult['skill'] !== null) {
                return $llmResult;
            }
        }

        if ($bestKeywordSkill !== null) {
            return ['skill' => $bestKeywordSkill, 'ambiguous' => false, 'candidates' => [$bestKeywordSkill], 'confidence' => 0.75];
        }

        $fallback = $ctx !== null
            ? ($registry->findFor('workspace_assistant', $ctx) ?? $registry->findFor('invoicing', $ctx) ?? $skills[0])
            : ($registry->find('workspace_assistant') ?? $registry->find('invoicing') ?? $skills[0]);

        return ['skill' => $fallback, 'ambiguous' => false, 'candidates' => [$fallback], 'confidence' => 0.5];
    }

    /**
     * @param  list<CopilotSkill>  $skills
     */
    private function bestKeywordMatch(string $prompt, array $skills): ?CopilotSkill
    {
        $topSkill = null;
        $topScore = 0;

        foreach ($skills as $skill) {
            $score = $skill->keywordScore($prompt);
            if ($score > $topScore) {
                $topScore = $score;
                $topSkill = $skill;
            }
        }

        return $topScore > 0 ? $topSkill : null;
    }

    /**
     * @param  list<CopilotSkill>  $skills
     * @param  list<array{role: string, content: string}>  $recentHistory
     * @return array{skill: ?CopilotSkill, ambiguous: bool, candidates: list<CopilotSkill>, confidence: float}
     */
    private function classifyWithLlm(string $prompt, array $skills, array $recentHistory = []): array
    {
        $skillDescriptions = [];
        $byKey = [];
        foreach ($skills as $skill) {
            $byKey[$skill->key()] = $skill;
            $skillDescriptions[] = "- \"{$skill->key()}\": {$skill->intentDescription()}";
        }

        $historyBlock = '';
        if ($recentHistory !== []) {
            $lines = array_map(
                fn (array $m) => strtoupper($m['role']).': '.mb_substr($m['content'], 0, 280),
                array_slice($recentHistory, -8),
            );
            $historyBlock = "\nRecent conversation:\n".implode("\n", $lines)."\n";
        }

        $brandName = PlatformBrand::name();
        $system = "You are {$brandName} Copilot's intent router. Pick the single best module skill key for the user's request.\n"
            ."Available skills:\n".implode("\n", $skillDescriptions)."\n"
            .$historyBlock."\n"
            .'Return ONLY JSON: {"skill":"<key>","confidence":0.0_to_1.0,"alternatives":["<key2>"]}';

        $result = $this->ai->generateJson($system, $prompt, ['tier' => AiGatewayService::TIER_FREE]);
        $data = is_array($result['data'] ?? null) ? $result['data'] : [];
        $pickedKey = strtolower(trim((string) ($data['skill'] ?? '')));
        $confidence = isset($data['confidence']) ? (float) $data['confidence'] : 0.0;

        if (($pickedKey === '' || $confidence < self::MIN_CONFIDENCE) && $this->ai->hasDistinctTier(AiGatewayService::TIER_LOW)) {
            $escalated = $this->ai->generateJson($system, $prompt, ['tier' => AiGatewayService::TIER_LOW]);
            $escData = is_array($escalated['data'] ?? null) ? $escalated['data'] : [];
            $escKey = strtolower(trim((string) ($escData['skill'] ?? '')));
            $escConfidence = isset($escData['confidence']) ? (float) $escData['confidence'] : 0.0;
            if ($escKey !== '' && $escConfidence >= $confidence) {
                $data = $escData;
                $pickedKey = $escKey;
                $confidence = $escConfidence;
            }
        }

        $candidates = [];
        if (isset($byKey[$pickedKey])) {
            $candidates[] = $byKey[$pickedKey];
        }
        $alternatives = is_array($data['alternatives'] ?? null) ? $data['alternatives'] : [];
        foreach ($alternatives as $alt) {
            $altKey = strtolower(trim((string) $alt));
            if (isset($byKey[$altKey]) && ! in_array($byKey[$altKey], $candidates, true)) {
                $candidates[] = $byKey[$altKey];
            }
        }

        // Fill up to 2 candidates using deterministic keyword scores if needed
        if (count($candidates) < 2) {
            $sorted = $skills;
            usort($sorted, fn (CopilotSkill $a, CopilotSkill $b): int => $b->keywordScore($prompt) <=> $a->keywordScore($prompt));
            foreach ($sorted as $s) {
                if (! in_array($s, $candidates, true)) {
                    $candidates[] = $s;
                }
                if (count($candidates) >= 2) {
                    break;
                }
            }
        }
        $topTwo = array_slice($candidates, 0, 2);

        if ($pickedKey !== '' && $confidence < self::MIN_CONFIDENCE && count($topTwo) >= 2) {
            return [
                'skill' => null,
                'ambiguous' => true,
                'candidates' => $topTwo,
                'confidence' => $confidence,
            ];
        }

        $picked = $byKey[$pickedKey] ?? null;

        return [
            'skill' => $picked,
            'ambiguous' => false,
            'candidates' => $picked ? [$picked] : $topTwo,
            'confidence' => $confidence,
        ];
    }
}
