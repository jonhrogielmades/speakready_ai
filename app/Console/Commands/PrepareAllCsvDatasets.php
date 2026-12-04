<?php

namespace App\Console\Commands;

use App\Support\PythonRuntime;
use Illuminate\Console\Command;
use Symfony\Component\Process\Process;

class PrepareAllCsvDatasets extends Command
{
    protected $signature = 'datasets:prepare-all-csvs
        {--output=storage/app/private/datasets/normalized/curated : Output directory for separate normalized datasets.}';

    protected $description = 'Prepare each project CSV separately by dataset type.';

    public function handle(): int
    {
        $output = trim((string) $this->option('output')) ?: 'storage/app/private/datasets/normalized/curated';
        $outputPath = $this->absolutePath($output);
        $script = base_path('scripts/prepare_all_csv_datasets.py');
        $python = PythonRuntime::resolve((string) config('services.local_feedback_model.python', 'python'));

        $process = new Process(
            [
                $python,
                $script,
                '--project-root',
                base_path(),
                '--output-root',
                $outputPath,
            ],
            base_path()
        );
        $process->setTimeout(600);

        $this->line('Preparing every project CSV separately.');
        $process->run(function (string $type, string $buffer): void {
            $this->output->write($buffer);
        });

        if (! $process->isSuccessful()) {
            $this->error('CSV preparation failed.');
            $this->line(trim($process->getErrorOutput() ?: $process->getOutput()));

            return self::FAILURE;
        }

        $this->info("Separate CSV datasets are ready under {$outputPath}.");

        return self::SUCCESS;
    }

    private function absolutePath(string $path): string
    {
        if (preg_match('/^(?:[A-Za-z]:[\\\\\/]|[\\\\\/])/', $path) === 1) {
            return $path;
        }

        return base_path(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $path));
    }
}
