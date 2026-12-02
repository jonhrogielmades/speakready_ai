<?php

namespace App\Services;

/**
 * Student-owned STAR checklist. Keyword cues only help students review their
 * own selections; they never raise the assessed STAR or readiness score.
 */
final class StarSelfAssessmentService
{
    public const PARTS = ['situation', 'task', 'action', 'result'];

    private const SITUATION_KEYWORDS = '/\b(?:situation|context|background|when|while|during|at my|in my)\b/iu';
    private const TASK_KEYWORDS = '/\b(?:task|responsibility|goal|needed|objective|role|assigned|expected)\b/iu';
    private const PERSONAL_ACTION_PHRASE = '/\bI\s+(?:(?:personally|also|then|first|carefully|directly)\s+)?(?:have\s+|had\s+)?[\pL]+\b/iu';
    private const RESULT_KEYWORDS = '/\b(?:as a result|this led to|which led to|achieved|improved|reduced|increased|delivered|thanked|saved|resolved|completed|finished|passed|learned|learnt|met|exceeded|dropped|rose|fell|grew|recovered|restored|prevented|avoided|failed|missed|remained|stayed|became)\b/iu';

    public static function normalize(array $submitted): array
    {
        $parts = [];
        foreach (self::PARTS as $part) {
            $parts[$part] = filter_var($submitted[$part] ?? false, FILTER_VALIDATE_BOOLEAN);
        }

        return $parts;
    }

    public static function review(array $submitted, string $answerText): array
    {
        $selected = self::normalize($submitted);
        $evidence = AnswerEvidenceSignals::analyze($answerText, true);
        $keywordTags = [
            'situation' => self::matchingKeywords($answerText, self::SITUATION_KEYWORDS),
            'task' => self::matchingKeywords($answerText, self::TASK_KEYWORDS),
            'action' => self::personalActionTags((array) ($evidence['supporting_excerpts'] ?? [])),
            'result' => self::matchingKeywords(implode(' ', (array) ($evidence['result_excerpts'] ?? [])), self::RESULT_KEYWORDS),
        ];
        $detected = [
            'situation' => $keywordTags['situation'] !== [],
            'task' => $keywordTags['task'] !== [],
            'action' => (bool) ($evidence['has_personal_action'] ?? false),
            'result' => (bool) ($evidence['has_result'] ?? false),
        ];
        $needsEvidence = [];
        foreach (self::PARTS as $part) {
            if ($selected[$part] && ! $detected[$part]) {
                $needsEvidence[] = $part;
            }
        }

        return [
            'selected' => $selected,
            'keyword_cues' => $detected,
            'keyword_tags' => $keywordTags,
            'needs_evidence' => $needsEvidence,
            'note' => 'Keyword cues are prompts for self-review, not proof of answer quality or a scored result.',
        ];
    }

    private static function personalActionTags(array $excerpts): array
    {
        $tags = [];
        foreach ($excerpts as $excerpt) {
            foreach (self::matchingKeywords((string) $excerpt, self::PERSONAL_ACTION_PHRASE) as $phrase) {
                if ((bool) AnswerEvidenceSignals::analyze($phrase, true)['has_personal_action']) {
                    $tags[] = $phrase;
                }
            }
        }

        return array_slice(array_values(array_unique($tags)), 0, 3);
    }

    private static function matchingKeywords(string $text, string $pattern): array
    {
        preg_match_all($pattern, $text, $matches);
        $tags = [];
        $seen = [];
        foreach ($matches[0] ?? [] as $match) {
            $tag = trim(preg_replace('/\s+/u', ' ', (string) $match) ?? (string) $match);
            $key = mb_strtolower($tag, 'UTF-8');
            if ($tag === '' || isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $tags[] = $tag;
            if (count($tags) === 3) {
                break;
            }
        }

        return $tags;
    }
}
