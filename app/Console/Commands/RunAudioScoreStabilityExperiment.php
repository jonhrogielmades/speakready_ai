<?php

namespace App\Console\Commands;

use App\Services\AIService;
use App\Services\AudioScoreStabilityService;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use RuntimeException;

class RunAudioScoreStabilityExperiment extends Command
{
    protected $signature = 'ai:audio-score-stability
        {audio : Path to one consented interview audio file}
        {--question= : Exact interview question answered in the audio}
        {--role=General : Target job role}
        {--question-type=Behavioral : Behavioral, Technical, or Situational}
        {--language=en : Spoken language code}
        {--provider= : Feedback provider key; uses the configured first priority when omitted}
        {--runs=10 : Independent audio-to-feedback trials}
        {--output= : JSON output path; defaults to private application storage}';

    protected $description = 'Repeat one consented audio answer and report transcript and AI score stability';

    public function handle(AudioScoreStabilityService $stability): int
    {
        $path = realpath((string) $this->argument('audio'));
        if ($path === false || ! is_file($path) || ! is_readable($path) || filesize($path) === 0) {
            $this->error('Provide a readable, nonempty consented audio file.');
            return self::FAILURE;
        }

        $question = trim((string) $this->option('question'));
        if ($question === '') {
            $this->error('Provide the exact interview question with --question.');
            return self::FAILURE;
        }

        $runs = filter_var($this->option('runs'), FILTER_VALIDATE_INT);
        if ($runs === false || $runs < 2 || $runs > 50) {
            $this->error('--runs must be an integer between 2 and 50. Use 10 for the requested experiment.');
            return self::FAILURE;
        }

        $requested = AIService::normalizeProviderKey($this->option('provider'));
        $configuredProviders = array_values(array_filter(
            AIService::detailedReviewProviderPriority(),
            fn (string $candidate): bool => AIService::providerIsConfigured($candidate)
        ));
        $provider = $requested !== '' ? $requested : ($configuredProviders[0] ?? '');
        if ($provider === '' || ! AIService::providerIsConfigured($provider)) {
            $this->error('No configured feedback provider is available for this experiment.');
            return self::FAILURE;
        }

        $role = trim((string) $this->option('role')) ?: 'General';
        $questionType = trim((string) $this->option('question-type')) ?: 'Behavioral';
        $language = trim((string) $this->option('language')) ?: 'en';
        $output = trim((string) $this->option('output'));
        if ($output === '') {
            $output = storage_path('app/private/evals/audio-stability-'.now()->format('Ymd_His').'-'.bin2hex(random_bytes(4)).'.json');
        }
        if (File::exists($output)) {
            $this->error('Output file already exists; choose a new --output path.');
            return self::FAILURE;
        }
        File::ensureDirectoryExists(dirname($output));
        if (! is_writable(dirname($output))) {
            $this->error('The report directory is not writable.');
            return self::FAILURE;
        }
        $audioHash = hash_file('sha256', $path);
        $this->line("Running {$runs} independent trials. Transcript text and feedback narratives will not be saved.");

        $summary = $stability->run($runs, function (int $_number) use ($path, $question, $role, $questionType, $language, $provider): array {
            $startedAt = microtime(true);
            $file = new UploadedFile($path, basename($path), null, null, true);
            $transcription = AIService::transcribeSpeechResult($file, $language, ['final_recording' => true]);
            $transcript = trim((string) ($transcription['transcript'] ?? ''));
            if (($transcription['status'] ?? '') !== 'transcribed' || $transcript === '') {
                throw new RuntimeException('Transcription did not return a usable answer.');
            }

            $feedback = AIService::generateFeedback(
                [
                    'target_position' => $role,
                    'difficulty' => 'Medium',
                    'interview_focus' => 'Interview practice',
                    'target_language' => $language,
                ],
                [[
                    'id' => 1,
                    'question' => $question,
                    'question_type' => $questionType,
                    'answer' => $transcript,
                    'response_mode' => 'voice',
                    'is_skipped' => false,
                ]],
                $provider,
                true,
                false,
                [
                    'require_provider_narratives' => true,
                    'answer_only_completion' => true,
                    'allow_provider_completion' => false,
                    'timeout_seconds' => 30,
                    'deadline_seconds' => 120,
                    'max_attempts' => 1,
                    'http_attempts' => 1,
                ]
            );
            $item = $feedback['per_question_feedback'][0] ?? null;
            $actualProvider = AIService::normalizeProviderKey($feedback['_provider_key'] ?? null);
            if (! is_array($item)
                || ($feedback['_repair_applied'] ?? true) !== false
                || $actualProvider !== $provider
                || ($item['answer_review_source'] ?? null) !== 'ai_provider'
                || ($item['provider_narratives_verified'] ?? false) !== true
                || data_get($item, 'feedback_quality.status') !== 'verified') {
                throw new RuntimeException('Feedback was not a verified provider result.');
            }

            return [
                'transcript_sha256' => hash('sha256', $transcript),
                'transcription_provider' => (string) ($transcription['provider'] ?? ''),
                'feedback_provider' => $actualProvider,
                'elapsed_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'scores' => array_intersect_key($item, array_flip([
                    'score', 'clarity_score', 'relevance_score', 'grammar_score',
                    'professionalism_score', 'star_method_score',
                ])),
            ];
        });

        $report = [
            'experiment' => 'same_audio_ai_score_test_retest',
            'created_at' => now()->toIso8601String(),
            'audio_sha256' => $audioHash,
            'question_sha256' => hash('sha256', $question),
            'role' => $role,
            'question_type' => $questionType,
            'language' => $language,
            'requested_feedback_provider' => $provider,
            ...$summary,
        ];

        $written = File::put($output, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        if ($written === false) {
            $this->error('Could not write the stability report.');
            return self::FAILURE;
        }

        $overall = $summary['score_statistics']['score'];
        $this->line('Successful runs: '.$summary['successful_runs'].' / '.$runs);
        if ($overall !== null) {
            $this->line('Overall score mean: '.$overall['mean'].'; range: '.$overall['range'].'; sample variance: '.($overall['sample_variance'] ?? 'n/a').'; sample SD: '.($overall['sample_standard_deviation'] ?? 'n/a'));
        }
        $this->line($summary['interpretation']);
        $this->info('Report: '.$output);

        return $summary['successful_runs'] === $runs ? self::SUCCESS : self::FAILURE;
    }
}
