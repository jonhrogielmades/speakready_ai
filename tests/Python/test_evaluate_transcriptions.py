import csv
import json
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path

from scripts.evaluate_transcriptions import evaluate_csv, normalized_tokens


class EvaluateTranscriptionsTest(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        self.input_path = Path(self.directory.name) / "labeled.csv"

    def write_rows(self, rows):
        columns = [
            "language", "provider", "reference", "hypothesis",
            "reference_provenance", "reference_review_id",
            "critical_names", "critical_numbers", "latency_ms",
        ]
        with self.input_path.open("w", encoding="utf-8", newline="") as stream:
            writer = csv.DictWriter(stream, fieldnames=columns)
            writer.writeheader()
            writer.writerows([
                {"reference_provenance": "human_verified", "reference_review_id": f"review-{index}", **row}
                for index, row in enumerate(rows, start=1)
            ])

    def test_corpus_wer_cer_and_grouped_critical_recall(self):
        self.write_rows([
            {
                "language": "EN", "provider": "OpenAI", "reference": "Call Ana Reyes at 25.",
                "hypothesis": "Call Ana Reyes at 25!", "critical_names": "Ana Reyes",
                "critical_numbers": "25", "latency_ms": "120",
            },
            {
                "language": "en", "provider": "OpenAI", "reference": "Please call Ana Reyes.",
                "hypothesis": "", "critical_names": "Ana Reyes", "latency_ms": "200",
            },
            {
                "language": "fil", "provider": "Gemini", "reference": "Kumusta Maria sa 30.",
                "hypothesis": "Kumusta Maria sa 40", "critical_names": "Maria",
                "critical_numbers": "30", "latency_ms": "150",
            },
        ])
        report = evaluate_csv(self.input_path)
        overall = report["overall"]
        self.assertEqual(3, overall["samples"])
        self.assertEqual(13, overall["reference_words"])
        self.assertEqual(5, overall["word_errors"])
        self.assertEqual(round(5 / 13, 4), overall["wer"])
        self.assertEqual(1, overall["empty_hypotheses"])
        self.assertEqual(2, overall["critical_name_hits"])
        self.assertEqual(3, overall["critical_names"])
        self.assertEqual(.5, overall["critical_number_recall"])
        self.assertEqual(200, overall["p95_latency_ms"])
        self.assertEqual(2, report["by_language"]["en"]["samples"])
        self.assertEqual(1.0, report["by_provider"]["gemini"]["critical_name_recall"])
        self.assertEqual(1, report["by_provider_and_language"]["gemini"]["fil"]["samples"])
        self.assertEqual(
            round(overall["character_errors"] / overall["reference_characters"], 4),
            overall["cer"],
        )

    def test_normalization_and_insertions_can_make_wer_exceed_one(self):
        self.assertEqual(["dont", "panic", "café"], normalized_tokens("DON’T panic, café!"))
        self.write_rows([{
            "language": "en", "reference": "Hello", "hypothesis": "Hello again now",
        }])
        self.assertEqual(2.0, evaluate_csv(self.input_path)["overall"]["wer"])

    def test_rejects_invalid_reference_and_critical_labels(self):
        self.write_rows([{
            "language": "en", "reference": "John arrived", "hypothesis": "John arrived",
            "critical_names": "Jane",
        }])
        with self.assertRaisesRegex(ValueError, "absent from reference"):
            evaluate_csv(self.input_path)
        self.write_rows([{"language": "en", "reference": "...", "hypothesis": "text"}])
        with self.assertRaisesRegex(ValueError, "reference must contain a word"):
            evaluate_csv(self.input_path)

    def test_rejects_proxy_reference_and_missing_review_id(self):
        self.write_rows([{
            "language": "en", "reference": "Hello", "hypothesis": "Hello",
            "reference_provenance": "provider_generated",
        }])
        with self.assertRaisesRegex(ValueError, "reference_provenance must be human_verified"):
            evaluate_csv(self.input_path)
        self.write_rows([{
            "language": "en", "reference": "Hello", "hypothesis": "Hello",
            "reference_review_id": "",
        }])
        with self.assertRaisesRegex(ValueError, "reference_review_id is required"):
            evaluate_csv(self.input_path)

    def test_cli_emits_aggregate_json_without_transcripts(self):
        self.write_rows([{
            "language": "mixed", "reference": "Salamat John", "hypothesis": "Salamat John",
        }])
        script = Path(__file__).resolve().parents[2] / "scripts" / "evaluate_transcriptions.py"
        result = subprocess.run(
            [sys.executable, str(script), str(self.input_path)],
            capture_output=True, text=True, check=True,
        )
        report = json.loads(result.stdout)
        self.assertEqual(0.0, report["overall"]["wer"])
        self.assertIn("Declared human-verified", report["reference_basis"])
        self.assertNotIn("Salamat", result.stdout)


if __name__ == "__main__":
    unittest.main()
