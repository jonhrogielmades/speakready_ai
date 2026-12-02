<?php

namespace App\Services;

/** Deterministic catalog metadata for source questions and curated examples. */
final class QuestionBankMetadataService
{
    private static array $industryByRole = [];

    public static function industry(array $question): string
    {
        $explicit = trim((string) ($question['industry'] ?? ''));
        if ($explicit !== '') {
            return $explicit;
        }

        $roles = (array) ($question['archive_roles'] ?? $question['target_roles'] ?? []);
        $roles = array_merge($roles, array_filter([(string) ($question['role'] ?? $question['target_role'] ?? '')]));
        $industries = [];
        foreach ($roles as $role) {
            $role = trim((string) $role);
            if ($role === '') {
                continue;
            }
            self::$industryByRole[$role] ??= app(JobPositionCategoryService::class)->categoryFor($role);
            if (self::$industryByRole[$role] !== null) {
                $industries[self::$industryByRole[$role]] = true;
            }
        }

        return count($industries) === 1 ? (string) array_key_first($industries) : 'General';
    }

    public static function seniority(array $question): string
    {
        $explicit = strtolower(trim((string) ($question['seniority'] ?? '')));
        if (in_array($explicit, ['all', 'entry', 'mid', 'senior'], true)) {
            return $explicit;
        }

        $levels = (array) ($question['archive_experience_levels'] ?? []);
        if ($levels === []) {
            return 'all';
        }
        $mapped = [];
        foreach ($levels as $level) {
            $value = strtolower(trim((string) $level));
            $category = match (true) {
                preg_match('/\b(?:intern|fresher|student|entry|junior|0|1|2)\b/', $value) === 1 => 'entry',
                preg_match('/\b(?:senior|lead|principal)\b|(?<!\d)(?:[7-9]|\d{2,})\+?\s*years?/', $value) === 1 => 'senior',
                preg_match('/\b(?:mid|intermediate|[3-6])\b/', $value) === 1 => 'mid',
                default => null,
            };
            if ($category !== null) {
                $mapped[$category] = true;
            }
        }

        return count($mapped) === 1 ? (string) array_key_first($mapped) : 'all';
    }

    public static function matches(array $question, ?string $industry, ?string $seniority): bool
    {
        $industry = trim((string) $industry);
        $seniority = strtolower(trim((string) $seniority));

        return ($industry === '' || $industry === 'All industries' || self::industry($question) === $industry)
            && ($seniority === '' || $seniority === 'all' || in_array(self::seniority($question), [$seniority, 'all'], true));
    }
}
