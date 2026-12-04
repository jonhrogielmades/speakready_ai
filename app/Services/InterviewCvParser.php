<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

final class InterviewCvParser
{
    private const MAX_DOCX_XML_BYTES = 2_000_000;
    private const MAX_PDF_OUTPUT_BYTES = 128_000;
    private const MAX_CONTEXT_CHARACTERS = 8_000;

    /**
     * Extract temporary CV upload text for question context. The source file is never saved.
     */
    public function parse(UploadedFile $file): string
    {
        $path = $file->getRealPath();
        if (! is_string($path) || $path === '') {
            throw ValidationException::withMessages(['resume_file' => 'The CV could not be read. Please upload it again.']);
        }

        $extension = strtolower($file->getClientOriginalExtension());
        $text = match ($extension) {
            'txt' => $this->readText($path),
            'docx' => $this->readDocx($path),
            'pdf' => $this->readPdf($path),
            default => '',
        };
        $text = $this->normalize($text);

        if (mb_strlen($text) < 12) {
            throw ValidationException::withMessages([
                'resume_file' => 'No readable CV text was found. Upload a text-based PDF, DOCX, or TXT file.',
            ]);
        }

        $education = $this->educationLines($text);
        $context = $education !== ''
            ? "Educational background stated in the uploaded CV:\n{$education}\n\nCV text:\n{$text}"
            : "CV text (educational background was not clearly identified):\n{$text}";

        return mb_substr($context, 0, self::MAX_CONTEXT_CHARACTERS);
    }

    private function readText(string $path): string
    {
        $bytes = @file_get_contents($path);

        return is_string($bytes) && ! str_contains($bytes, "\0") ? $bytes : '';
    }

    private function readDocx(string $path): string
    {
        if (! class_exists(\ZipArchive::class)) {
            return '';
        }

        $zip = new \ZipArchive();
        if ($zip->open($path, \ZipArchive::RDONLY) !== true) {
            return '';
        }

        try {
            $entry = $zip->statName('word/document.xml');
            if (! is_array($entry) || $entry['size'] > self::MAX_DOCX_XML_BYTES) {
                return '';
            }

            $xml = $zip->getFromName('word/document.xml', self::MAX_DOCX_XML_BYTES);
            if (! is_string($xml) || $xml === '') {
                return '';
            }
        } finally {
            $zip->close();
        }

        $document = new \DOMDocument();
        if (! @$document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            return '';
        }

        $xpath = new \DOMXPath($document);
        $paragraphs = $xpath->query('//*[local-name()="p"]');
        if ($paragraphs === false) {
            return '';
        }

        $lines = [];
        foreach ($paragraphs as $paragraph) {
            $line = trim((string) $paragraph->textContent);
            if ($line !== '') {
                $lines[] = $line;
            }
        }

        return implode("\n", $lines);
    }

    private function readPdf(string $path): string
    {
        $header = @file_get_contents($path, false, null, 0, 5);
        if ($header !== '%PDF-') {
            return '';
        }

        $binaries = array_unique(array_filter([
            (string) config('services.cv.pdf_to_text_binary', 'pdftotext'),
            PHP_OS_FAMILY === 'Windows' ? 'C:\\laragon\\bin\\git\\mingw64\\bin\\pdftotext.exe' : null,
        ]));

        foreach ($binaries as $binary) {
            $output = '';
            try {
                $process = new Process([$binary, '-f', '1', '-l', '20', '-layout', '-nopgbrk', '-enc', 'UTF-8', $path, '-']);
                $process->setTimeout(8);
                $process->disableOutput();
                $process->run(function (string $type, string $chunk) use (&$output, $process): void {
                    if ($type !== Process::OUT) {
                        return;
                    }
                    $remaining = self::MAX_PDF_OUTPUT_BYTES - strlen($output);
                    $output .= substr($chunk, 0, max(0, $remaining));
                    if (strlen($chunk) >= $remaining) {
                        $process->stop(0);
                    }
                });
            } catch (\Throwable) {
                // Try the next installed binary. Unreadable/image-only PDFs fail closed below.
            }

            if (trim($output) !== '') {
                return $output;
            }
        }

        return '';
    }

    private function normalize(string $text): string
    {
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', ' ', $text) ?? '';
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $lines = array_map(
            fn (string $line): string => trim(preg_replace('/[\t ]+/u', ' ', $line) ?? ''),
            explode("\n", $text)
        );

        return trim(implode("\n", array_slice(array_values(array_filter($lines)), 0, 250)));
    }

    private function educationLines(string $text): string
    {
        $lines = explode("\n", $text);
        $found = [];
        $inEducation = false;
        foreach ($lines as $line) {
            if (preg_match('/^(?:education|academic background|educational background|academic qualifications)\s*:?$/iu', $line)) {
                $inEducation = true;
                continue;
            }
            if ($inEducation && preg_match('/^(?:(?:(?:professional|relevant|work)\s+)?(?:experience|history)|employment|skills|projects|certifications|references|profile|summary)\s*:?$/iu', $line)) {
                break;
            }
            if ($inEducation || preg_match('/\b(?:bachelor|master|doctorate|diploma|associate degree|university|college|polytechnic|senior high school|secondary school|BSc|MSc|MBA|PhD|BS|BA|MS|MA)\b/iu', $line)) {
                $found[] = $line;
            }
            if (count($found) >= 6) {
                break;
            }
        }

        return mb_substr(implode("\n", array_unique($found)), 0, 1_200);
    }
}
