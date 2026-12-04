<?php

namespace App\Services;

/**
 * Student-owned STAR checklist. Keyword cues only help students review their
 * own selections; they never raise the assessed STAR or readiness score.
 */
final class StarSelfAssessmentService
{
    public const PARTS = ['situation', 'task', 'action', 'result'];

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
        $detected = [
            'situation' => preg_match('/\b(?:situation|context|background|when|while|during|at my|in my)\b/iu', $answerText) === 1,
            'task' => preg_match('/\b(?:task|responsibility|goal|needed|objective|role|assigned|expected)\b/iu', $answerText) === 1,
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
            'needs_evidence' => $needsEvidence,
            'note' => 'Keyword cues are prompts for self-review, not proof of answer quality or a scored result.',
        ];
    }
}
