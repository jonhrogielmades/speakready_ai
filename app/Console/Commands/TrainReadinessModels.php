<?php

namespace App\Console\Commands;

use App\Support\PythonRuntime;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

class TrainReadinessModels extends Command
{
    protected $signature = 'ai:train-readiness-models
        {--dataset=normalized/training/feedback_train.csv : CSV path on the private datasets disk.}
        {--output=evals/readiness : Output directory on the private datasets disk.}
        {--label-column= : Optional independent readiness-band column.}
        {--limit=0 : Optional maximum number of rows for a quick smoke test.}
        {--timeout=600 : Maximum training time in seconds.}';

    protected $description = 'Train and evaluate all SpeakReady readiness algorithms from a CSV dataset.';

    public function handle(): int
    {
        $disk = Storage::disk('datasets');
        $dataset = trim((string) $this->option('dataset')) ?: 'normalized/training/feedback_train.csv';
        $datasetPath = $this->absoluteDatasetPath($dataset, (string) config('filesystems.disks.datasets.root'));

        if (! is_file($datasetPath)) {
            $this->error("Readiness dataset not found: {$datasetPath}");
            $this->line('Provide a CSV with score columns or run the feedback export first.');

            return self::FAILURE;
        }

        $output = trim((string) $this->option('output')) ?: 'evals/readiness';
        $outputPath = $this->absoluteDatasetPath($output, (string) config('filesystems.disks.datasets.root'));
        $script = base_path((string) config('services.readiness_models.script', 'scripts/train_readiness_models.py'));
        $python = PythonRuntime::resolve((string) config('services.readiness_models.python', 'python'));

        $command = [
            $python,
            $script,
            '--input',
            $datasetPath,
            '--output',
            $outputPath,
        ];

        $labelColumn = trim((string) $this->option('label-column'));
        if ($labelColumn !== '') {
            $command[] = '--label-column';
            $command[] = $labelColumn;
        }

        $limit = max(0, (int) $this->option('limit'));
        if ($limit > 0) {
            $command[] = '--limit';
            $command[] = (string) $limit;
        }

        $process = new Process($command, base_path());
        $process->setTimeout(max(30, (int) $this->option('timeout')));
        $this->line("Training readiness algorithms from {$datasetPath}");

        try {
            $process->run(function (string $type, string $buffer): void {
                $this->output->write($buffer);
            });
        } catch (\Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        if (! $process->isSuccessful()) {
            $this->error('Readiness training failed.');
            $this->line(trim($process->getErrorOutput() ?: $process->getOutput()));

            return self::FAILURE;
        }

        $this->newLine();
        $this->info("Readiness training completed. Results: {$outputPath}");
        $this->line('Review metrics.json before describing the percentages as independent accuracy.');

        return self::SUCCESS;
    }

    private function absoluteDatasetPath(string $path, string $root): string
    {
        if (preg_match('/^(?:[A-Za-z]:[\\\\\/]|[\\\\\/])/', $path) === 1) {
            return $path;
        }

        return rtrim($root, DIRECTORY_SEPARATOR.'\\\/').DIRECTORY_SEPARATOR.str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path);
    }
}
