<?php

namespace App\Console\Commands;

use App\Jobs\GenerateInterviewFeedback;
use App\Jobs\GenerateSessionProviderPreview;
use App\Models\InterviewSession;
use App\Services\DetailedFeedbackReviewService;
use App\Support\SystemSettings;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class RequeueStaleInterviewFeedback extends Command
{
    protected $signature = 'feedback:requeue-stale
        {--limit=50 : Maximum reviews to recover per run}
        {--reset-config-failures : Requeue terminal credential or model failures after fixing provider configuration}
        {--reset-review-failures : Requeue terminal provider review failures after fixing review code or provider access}';

    protected $description = 'Requeue provider feedback when a worker or provider attempt did not finish';

    public function handle(DetailedFeedbackReviewService $reviewService): int
    {
        if (! SystemSettings::enabled('int_ai_eval', true)) {
            $this->info('AI interview evaluation is disabled; no provider reviews were requeued.');
            return self::SUCCESS;
        }

        $limit = max(1, min(500, (int) $this->option('limit')));
        $pendingCutoff = now()->subMinutes(3);
        $processingCutoff = now()->subMinutes(5);
        $failedCutoff = now()->subMinutes(15);
        $resetConfigFailures = (bool) $this->option('reset-config-failures');
        $resetReviewFailures = (bool) $this->option('reset-review-failures');
        $configurationFailureCodes = ['no_provider_credentials', 'provider_authentication', 'provider_model'];
        $reviewFailureCodes = [
            'provider_review_failed', 'provider_response_rejected', 'provider_invalid_response',
            'provider_rate_limit', 'provider_timeout', 'provider_network',
            'provider_server_error', 'provider_circuit_open', 'retry_limit_exceeded',
            'queue_dispatch_failed',
        ];
        $queued = 0;

        // A worker may die after starting its ninth attempt, before Laravel
        // can invoke failed(). Surface that exhausted review as failed rather
        // than leaving the review page in a permanent processing state.
        InterviewSession::query()
            ->where('status', 'completed')
            ->whereNull('game_level_id')
            ->where('feedback_attempts', '>=', 9)
            ->where(function ($query) use ($processingCutoff): void {
                $query->where(fn ($pending) => $pending->where('feedback_status', 'pending')->where('updated_at', '<=', $processingCutoff))
                    ->orWhere(fn ($processing) => $processing->where('feedback_status', 'processing')->where('feedback_started_at', '<=', $processingCutoff));
            })
            ->update([
                'feedback_status' => 'failed',
                // Retain an authentication or model error so an operator can
                // recover it after correcting the provider configuration.
                'feedback_failure_code' => DB::raw("COALESCE(feedback_failure_code, 'retry_limit_exceeded')"),
            ]);

        $sessions = InterviewSession::query()
            ->where('status', 'completed')
            ->whereNull('game_level_id')
            ->where(function ($query) use ($resetConfigFailures, $configurationFailureCodes, $resetReviewFailures, $reviewFailureCodes): void {
                $query->where('feedback_attempts', '<', 9);
                if ($resetConfigFailures) {
                    $query->orWhere(fn ($failed) => $failed->where('feedback_status', 'failed')
                        ->where('feedback_attempts', '>=', 9)
                        ->whereIn('feedback_failure_code', $configurationFailureCodes));
                }
                if ($resetReviewFailures) {
                    $query->orWhere(fn ($failed) => $failed->where('feedback_status', 'failed')
                        ->where('feedback_attempts', '>=', 9)
                        ->whereIn('feedback_failure_code', $reviewFailureCodes));
                }
            })
            ->where(function ($query) use ($pendingCutoff, $processingCutoff, $failedCutoff, $resetConfigFailures, $configurationFailureCodes, $resetReviewFailures, $reviewFailureCodes): void {
                $query->where(fn ($pending) => $pending->where('feedback_status', 'pending')->where('updated_at', '<=', $pendingCutoff))
                    ->orWhere(fn ($processing) => $processing->where('feedback_status', 'processing')->where('feedback_started_at', '<=', $processingCutoff))
                    ->orWhere(fn ($failed) => $failed->where('feedback_status', 'failed')->where('updated_at', '<=', $failedCutoff));
                if ($resetConfigFailures) {
                    $query->orWhere(fn ($failed) => $failed->where('feedback_status', 'failed')
                        ->where('feedback_attempts', '>=', 9)
                        ->whereIn('feedback_failure_code', $configurationFailureCodes));
                }
                if ($resetReviewFailures) {
                    $query->orWhere(fn ($failed) => $failed->where('feedback_status', 'failed')
                        ->where('feedback_attempts', '>=', 9)
                        ->whereIn('feedback_failure_code', $reviewFailureCodes));
                }
            })
            ->orderBy('id')
            // Stream candidates so early ended sessions cannot consume the limit
            // and starve valid reviews with larger IDs.
            ->cursor();

        foreach ($sessions as $session) {
            if ($queued >= $limit) {
                break;
            }
            if ((bool) data_get($session->action_plan ?? [], 'ended_early', false)) {
                continue;
            }

            $resetAttempts = $session->feedback_status === 'failed'
                && $session->feedback_attempts >= 9
                && (($resetConfigFailures && in_array($session->feedback_failure_code, $configurationFailureCodes, true))
                    || ($resetReviewFailures && in_array($session->feedback_failure_code, $reviewFailureCodes, true)));

            if ($this->requeue($session, $resetAttempts)) {
                $queued++;
            }
        }

        // A report verified under an older policy, or a legacy report without
        // a recognized status, can appear failed despite a healthy provider.
        // These need separate inspection because the normal stale query skips
        // their persisted statuses.
        // Audit a bounded page per run and resume from its last ID so a large
        // history of current reports cannot starve later stale reports.
        if ($queued < $limit) {
            $queued += $this->requeueUntrackedReports($reviewService, $limit - $queued);
        }

        $this->info("Requeued {$queued} provider feedback reviews.");

        return self::SUCCESS;
    }

    private function requeueUntrackedReports(DetailedFeedbackReviewService $reviewService, int $remaining): int
    {
        $cursorKey = 'feedback:untracked-review-audit-cursor';
        $afterId = max(0, (int) Cache::get($cursorKey, 0));
        $batchSize = max(100, min(500, $remaining * 10));
        $candidates = fn (int $id) => InterviewSession::query()
            ->with(['answers.question', 'feedback', 'score'])
            ->where('status', 'completed')
            ->whereNull('game_level_id')
            ->where(function ($query): void {
                $query->where('feedback_status', 'verified')
                    ->orWhereNull('feedback_status')
                    ->orWhereNotIn('feedback_status', ['pending', 'processing', 'verified', 'failed']);
            })
            ->where('id', '>', $id)
            ->orderBy('id')
            ->limit($batchSize)
            ->get();

        $sessions = $candidates($afterId);
        if ($sessions->isEmpty() && $afterId > 0) {
            $afterId = 0;
            $sessions = $candidates(0);
        }

        $lastId = $afterId;
        $queued = 0;
        foreach ($sessions as $session) {
            $lastId = (int) $session->id;
            if ((bool) data_get($session->action_plan ?? [], 'ended_early', false)) {
                continue;
            }

            try {
                if (! $reviewService->shouldRefreshWithProvider($session)) {
                    continue;
                }
            } catch (\Throwable $error) {
                Log::warning('Untracked provider feedback could not be audited.', [
                    'session_id' => $session->id,
                    'error_type' => $error::class,
                ]);
                continue;
            }

            if ($this->requeue($session, true)) {
                $queued++;
            }
            if ($queued >= $remaining) {
                break;
            }
        }

        Cache::put($cursorKey, $lastId, now()->addDays(7));

        return $queued;
    }

    private function requeue(InterviewSession $session, bool $resetAttempts): bool
    {
        $claimToken = (string) Str::uuid();
        $claimed = InterviewSession::query()
            ->whereKey($session->id)
            ->where('feedback_status', $session->feedback_status)
            ->where('feedback_attempts', $session->feedback_attempts)
            // A token claim stays exclusive even when database timestamps
            // have only one-second precision.
            ->when(
                $session->feedback_processing_token !== null,
                fn ($query) => $query->where('feedback_processing_token', $session->feedback_processing_token),
                fn ($query) => $query->whereNull('feedback_processing_token')
            )
            ->update([
                'feedback_status' => 'pending',
                'feedback_failure_code' => null,
                'feedback_attempts' => $resetAttempts ? 0 : $session->feedback_attempts,
                'feedback_processing_token' => $claimToken,
                'updated_at' => now(),
            ]);
        if ($claimed !== 1) {
            return false;
        }

        try {
            GenerateSessionProviderPreview::dispatch((int) $session->id, (int) $session->user_id);
        } catch (\Throwable $error) {
            Log::warning('Stale provider summary preview could not be requeued.', [
                'session_id' => $session->id,
                'error_type' => $error::class,
            ]);
        }

        try {
            GenerateInterviewFeedback::dispatch((int) $session->id, (int) $session->user_id);
            return true;
        } catch (\Throwable $error) {
            InterviewSession::query()->whereKey($session->id)->where('feedback_status', 'pending')
                ->where('feedback_processing_token', $claimToken)
                ->update([
                    'feedback_status' => 'failed',
                    'feedback_failure_code' => 'queue_dispatch_failed',
                    'feedback_processing_token' => null,
                ]);
            Log::warning('Stale provider feedback could not be requeued.', [
                'session_id' => $session->id,
                'error_type' => $error::class,
            ]);
            return false;
        }
    }
}
