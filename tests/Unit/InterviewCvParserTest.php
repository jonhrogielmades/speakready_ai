<?php

namespace Tests\Unit;

use App\Services\InterviewCvParser;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class InterviewCvParserTest extends TestCase
{
    public function test_txt_cv_identifies_education_and_keeps_document_text(): void
    {
        $file = UploadedFile::fake()->createWithContent('student-resume.txt', "Education\nBachelor of Science in Computer Science\nFar Eastern University\nExperience\nStudent web development project");

        $context = app(InterviewCvParser::class)->parse($file);

        $this->assertStringContainsString('Educational background stated in the uploaded CV:', $context);
        $this->assertStringContainsString('Bachelor of Science in Computer Science', $context);
        $this->assertStringContainsString('Student web development project', $context);
    }

    public function test_docx_cv_extracts_paragraphs(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'cv-docx-');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>Education</w:t></w:r></w:p><w:p><w:r><w:t>Bachelor of Science in Nursing</w:t></w:r></w:p><w:p><w:r><w:t>Manila Central University</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();

        try {
            $context = app(InterviewCvParser::class)->parse(new UploadedFile($path, 'student-resume.docx', null, null, true));
            $this->assertStringContainsString('Bachelor of Science in Nursing', $context);
            $this->assertStringContainsString('Manila Central University', $context);
        } finally {
            @unlink($path);
        }
    }

    public function test_unreadable_pdf_is_rejected_instead_of_inventing_education(): void
    {
        $file = UploadedFile::fake()->createWithContent('scanned-resume.pdf', "%PDF-1.4\nimage-only placeholder");

        $this->expectException(ValidationException::class);
        app(InterviewCvParser::class)->parse($file);
    }

    public function test_text_based_pdf_cv_extracts_education_when_pdf_tool_is_available(): void
    {
        try {
            $check = new Process(['pdftotext', '-v']);
            $check->run();
            $available = $check->isSuccessful();
        } catch (\Throwable) {
            $available = false;
        }
        if (! $available && ! is_file('C:\\laragon\\bin\\git\\mingw64\\bin\\pdftotext.exe')) {
            $this->markTestSkipped('pdftotext is not installed.');
        }

        $stream = "BT /F1 12 Tf 50 700 Td (Education) Tj 0 -20 Td (Bachelor of Science in Nursing) Tj ET";
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 4 0 R >> >> /Contents 5 0 R >>',
            '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>',
            '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream",
        ];
        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objects as $index => $body) {
            $offsets[] = strlen($pdf);
            $pdf .= ($index + 1)." 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 6\n0000000000 65535 f \n";
        foreach (array_slice($offsets, 1) as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        $pdf .= "trailer\n<< /Size 6 /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";

        $context = app(InterviewCvParser::class)->parse(UploadedFile::fake()->createWithContent('resume.pdf', $pdf));
        $this->assertStringContainsString('Bachelor of Science in Nursing', $context);
    }
}
