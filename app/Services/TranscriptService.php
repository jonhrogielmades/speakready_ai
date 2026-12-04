<?php

namespace App\Services;

final class TranscriptService
{
    /**
     * Written variants of audible filler sounds and common discourse markers.
     * This is a deterministic transcript lexicon, not an audio classifier.
     * Whole-token boundaries prevent matches inside words such as "human".
     */
    private const FILLER_VARIANT_PATTERN = '/(?<![\pL\pN])(?:you\s+know|ya\s+know|y[\'\x{2019}]know|i\s+mean|sort\s+of|sorta|kind\s+of|kinda|u+m+|u+h+m*|e+r+m*|h+m+|m+m+|like|actually|basically|literally)(?![\pL\pN])/iu';

    /**
     * A small pronunciation-to-spelling lexicon for common ASR renderings.
     * Only text variants are matched. No phonemes or raw audio are analyzed.
     */
    private const FILLER_PRONUNCIATION_LEXICON = [
        'um' => ['um', 'umm', 'ummm', 'uhm', 'uhmm', 'uhmmm'],
        'uh' => ['uh', 'uhh', 'uhhh'],
        'erm' => ['er', 'err', 'erm', 'errm'],
        'hmm' => ['hm', 'hmm', 'mmm'],
        'you know' => ['you know', 'ya know', "y'know", "y\u{2019}know"],
        'i mean' => ['i mean'],
        'sort of' => ['sort of', 'sorta'],
        'kind of' => ['kind of', 'kinda'],
        'like' => ['like'],
        'actually' => ['actually'],
        'basically' => ['basically'],
        'literally' => ['literally'],
    ];

    private const WORD_CORRECTIONS = [
        'i' => 'I',
        'im' => "I'm",
        'ive' => "I've",
        'dont' => "don't",
        'doesnt' => "doesn't",
        'didnt' => "didn't",
        'cant' => "can't",
        'couldnt' => "couldn't",
        'shouldnt' => "shouldn't",
        'wouldnt' => "wouldn't",
        'wont' => "won't",
        'isnt' => "isn't",
        'arent' => "aren't",
        'wasnt' => "wasn't",
        'werent' => "weren't",
        'hasnt' => "hasn't",
        'havent' => "haven't",
        'hadnt' => "hadn't",
        'alot' => 'a lot',
        'teh' => 'the',
        'recieve' => 'receive',
        'recieved' => 'received',
        'recieving' => 'receiving',
        'seperate' => 'separate',
        'definately' => 'definitely',
        'occured' => 'occurred',
        'acheive' => 'achieve',
        'acheived' => 'achieved',
        'acheiving' => 'achieving',
        'accomodate' => 'accommodate',
        'accomodated' => 'accommodated',
        'adress' => 'address',
        'responsable' => 'responsible',
        'responsibilty' => 'responsibility',
        'experiance' => 'experience',
        'enviroment' => 'environment',
        'improvment' => 'improvement',
        'improovement' => 'improvement',
        'communcation' => 'communication',
        'communicaton' => 'communication',
        'managment' => 'management',
        'opurtunity' => 'opportunity',
        'oppurtunity' => 'opportunity',
        'recomend' => 'recommend',
        'recomended' => 'recommended',
        'coustomer' => 'customer',
        'custumer' => 'customer',
        'costomer' => 'customer',
        'requirment' => 'requirement',
        'requriement' => 'requirement',
        'succesful' => 'successful',
        'sucessful' => 'successful',
        'sucessfully' => 'successfully',
        'benifit' => 'benefit',
        'benifits' => 'benefits',
        'proffesional' => 'professional',
        'proffesionalism' => 'professionalism',
        'api' => 'API',
        'ai' => 'AI',
        'bpo' => 'BPO',
        'crm' => 'CRM',
        'css' => 'CSS',
        'html' => 'HTML',
        'js' => 'JS',
        'kpi' => 'KPI',
        'ojt' => 'OJT',
        'qa' => 'QA',
        'sla' => 'SLA',
        'sql' => 'SQL',
        'ui' => 'UI',
        'ux' => 'UX',
        'github' => 'GitHub',
        'javascript' => 'JavaScript',
        'laravel' => 'Laravel',
        'vue' => 'Vue',
    ];

    private const DUPLICATE_SAFE_WORDS = [
        'i',
        "i'm",
        'the',
        'a',
        'an',
        'and',
        'to',
        'of',
        'for',
        'in',
        'on',
        'it',
        'is',
        'was',
        'were',
        'am',
        'are',
        'my',
        'we',
        'you',
        'that',
        'this',
        'with',
        'um',
        'uh',
        'like',
    ];

    public static function clean(?string $transcript): string
    {
        $text = trim((string) $transcript);
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        $text = self::correctWords($text);

        // A repeated word or phrase can be exactly what the candidate said.
        // Deduplicate overlapping live chunks at the chunk boundary instead of
        // deleting adjacent speech from a complete transcript or typed answer.
        return $text;
    }

    public static function cleanLiveSpeech(?string $transcript): string
    {
        return self::collapseRepeatedLiveSpeech(self::clean($transcript));
    }

    public static function correctWords(?string $transcript): string
    {
        $text = (string) $transcript;
        if (trim($text) === '') {
            return trim($text);
        }

        $corrected = preg_replace_callback(
            '/[\p{L}\p{N}][\p{L}\p{N}\'\x{2019}-]*/u',
            static function (array $matches): string {
                $word = (string) ($matches[0] ?? '');
                $key = self::correctionKey($word);
                if ($key === '' || ! array_key_exists($key, self::WORD_CORRECTIONS)) {
                    return $word;
                }

                return self::applyCorrectionCase($word, self::WORD_CORRECTIONS[$key]);
            },
            $text
        );

        return trim(preg_replace('/\s+/u', ' ', $corrected ?? $text) ?? ($corrected ?? $text));
    }

    public static function wordCount(?string $transcript): int
    {
        preg_match_all('/\b[\pL\pN][\pL\pN\'\x{2019}-]*\b/u', (string) $transcript, $matches);

        return count($matches[0] ?? []);
    }

    public static function countFillerWords(?string $transcript): int
    {
        return array_sum(self::fillerWordBreakdown($transcript));
    }

    /**
     * Return transcript-matched filler candidates as canonical phrase => count.
     *
     * These are transcript matches, not claims about the speaker's intent. Some
     * phrases (for example, "like") can be meaningful in context, so callers
     * must label the result as transcript-detected coaching evidence.
     */
    public static function fillerWordBreakdown(?string $transcript): array
    {
        preg_match_all(
            self::FILLER_VARIANT_PATTERN,
            (string) $transcript,
            $matches
        );

        $breakdown = [];
        foreach (($matches[0] ?? []) as $match) {
            $canonical = self::canonicalFillerWord((string) $match);
            if ($canonical === null) {
                continue;
            }

            $breakdown[$canonical] = ($breakdown[$canonical] ?? 0) + 1;
        }

        arsort($breakdown);

        return $breakdown;
    }

    public static function canonicalFillerWord(?string $word): ?string
    {
        $normalized = function_exists('mb_strtolower')
            ? mb_strtolower(trim((string) $word), 'UTF-8')
            : strtolower(trim((string) $word));
        $normalized = preg_replace('/\s+/u', ' ', $normalized) ?? $normalized;

        foreach (self::FILLER_PRONUNCIATION_LEXICON as $canonical => $variants) {
            if (in_array($normalized, $variants, true)) {
                return $canonical;
            }
        }

        return match (true) {
            preg_match('/^u+m+$/u', $normalized) === 1 => 'um',
            preg_match('/^u+h+m*$/u', $normalized) === 1 => str_contains($normalized, 'm') ? 'um' : 'uh',
            preg_match('/^e+r+m*$/u', $normalized) === 1 => 'erm',
            preg_match('/^(?:h+m+|m+m+)$/u', $normalized) === 1 => 'hmm',
            in_array($normalized, ['ya know', "y'know", "y\u{2019}know"], true) => 'you know',
            $normalized === 'sorta' => 'sort of',
            $normalized === 'kinda' => 'kind of',
            in_array($normalized, [
                'you know', 'i mean', 'sort of', 'kind of', 'like', 'actually', 'basically', 'literally',
            ], true) => $normalized,
            default => null,
        };
    }

    private static function correctionKey(string $word): string
    {
        $normalized = str_replace("\xE2\x80\x99", "'", $word);
        $normalized = function_exists('mb_strtolower')
            ? mb_strtolower($normalized, 'UTF-8')
            : strtolower($normalized);

        return trim($normalized, "-'");
    }

    private static function applyCorrectionCase(string $original, string $correction): string
    {
        if (preg_match('/[A-Z]{2,}|[a-z][A-Z]|^I(?:[\'\x{2019}]|$)/u', $correction) === 1) {
            return $correction;
        }

        $lettersOnly = preg_replace('/[^\p{L}]+/u', '', $original) ?? $original;
        if ($lettersOnly !== '' && self::isAllUpper($lettersOnly)) {
            return function_exists('mb_strtoupper') ? mb_strtoupper($correction, 'UTF-8') : strtoupper($correction);
        }

        if (self::isTitleCase($lettersOnly)) {
            return self::ucfirstUtf8($correction);
        }

        return $correction;
    }

    private static function collapseRepeatedLiveSpeech(string $text): string
    {
        $words = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
        if (! is_array($words) || count($words) < 2) {
            return trim($text);
        }

        $index = 0;
        while ($index < count($words)) {
            $collapsed = false;
            $maxWindow = min(12, intdiv(count($words) - $index, 2));

            for ($size = $maxWindow; $size >= 1; $size--) {
                $first = self::normalizedSpeechPhrase(array_slice($words, $index, $size));
                $second = self::normalizedSpeechPhrase(array_slice($words, $index + $size, $size));

                if ($first !== '' && $first === $second && self::shouldCollapseDuplicateWindow($size, $first)) {
                    array_splice($words, $index + $size, $size);
                    $index = max(0, $index - $size);
                    $collapsed = true;
                    break;
                }
            }

            if (! $collapsed) {
                $index++;
            }
        }

        $collapsedText = implode(' ', $words);

        return trim(preg_replace('/\s+/u', ' ', $collapsedText) ?? $collapsedText);
    }

    private static function normalizedSpeechPhrase(array $words): string
    {
        $normalized = array_map(
            static fn (string $word): string => self::normalizeSpeechWord($word),
            $words
        );

        return trim(implode(' ', array_filter($normalized, static fn (string $word): bool => $word !== '')));
    }

    private static function normalizeSpeechWord(string $word): string
    {
        $normalized = str_replace("\xE2\x80\x99", "'", $word);
        $normalized = function_exists('mb_strtolower')
            ? mb_strtolower($normalized, 'UTF-8')
            : strtolower($normalized);

        $normalized = preg_replace('/[^\p{L}\p{N}\'\x{2019}]+/u', '', $normalized) ?? $normalized;

        return trim($normalized, "-'");
    }

    private static function shouldCollapseDuplicateWindow(int $size, string $normalizedPhrase): bool
    {
        if ($normalizedPhrase === '') {
            return false;
        }

        return $size >= 2
            || strlen($normalizedPhrase) > 2
            || in_array($normalizedPhrase, self::DUPLICATE_SAFE_WORDS, true);
    }

    private static function isAllUpper(string $value): bool
    {
        if ($value === '') {
            return false;
        }

        $upper = function_exists('mb_strtoupper') ? mb_strtoupper($value, 'UTF-8') : strtoupper($value);
        $lower = function_exists('mb_strtolower') ? mb_strtolower($value, 'UTF-8') : strtolower($value);

        return $value === $upper && $value !== $lower;
    }

    private static function isTitleCase(string $value): bool
    {
        if ($value === '') {
            return false;
        }

        $first = function_exists('mb_substr') ? mb_substr($value, 0, 1, 'UTF-8') : substr($value, 0, 1);
        $rest = function_exists('mb_substr') ? mb_substr($value, 1, null, 'UTF-8') : substr($value, 1);
        $upperFirst = function_exists('mb_strtoupper') ? mb_strtoupper($first, 'UTF-8') : strtoupper($first);
        $lowerRest = function_exists('mb_strtolower') ? mb_strtolower($rest, 'UTF-8') : strtolower($rest);

        return $first === $upperFirst && $rest === $lowerRest;
    }

    private static function ucfirstUtf8(string $value): string
    {
        if ($value === '') {
            return '';
        }

        $first = function_exists('mb_substr') ? mb_substr($value, 0, 1, 'UTF-8') : substr($value, 0, 1);
        $rest = function_exists('mb_substr') ? mb_substr($value, 1, null, 'UTF-8') : substr($value, 1);
        $upperFirst = function_exists('mb_strtoupper') ? mb_strtoupper($first, 'UTF-8') : strtoupper($first);

        return $upperFirst.$rest;
    }
}
