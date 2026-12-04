<?php

namespace App\Console\Commands;

use App\Services\PendingVoiceRecordingService;
use Illuminate\Console\Command;

class PrunePendingVoiceRecordings extends Command
{
    protected $signature = 'privacy:prune-pending-voice';
    protected $description = 'Delete expired private audio upload references after 30 minutes';

    public function handle(PendingVoiceRecordingService $recordings): int
    {
        $this->info('Deleted '.$recordings->prune().' expired pending recordings.');

        return self::SUCCESS;
    }
}
