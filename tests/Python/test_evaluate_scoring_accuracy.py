"""Offline checks for human-label scoring evaluation and provenance separation."""

from __future__ import annotations

import json
import subprocess
import sys
import tempfile
import unittest
from pathlib import Path


ROOT = Path(__file__).resolve().parents[2]
sys.path.insert(0, str(ROOT / "scripts"))
import evaluate_scoring_accuracy as scoring  # noqa: E402


class ScoringAccuracyEvaluationTest(unittest.TestCase):
    def write_cases(self, rows: list[dict]) -> Path:
        directory = tempfile.TemporaryDirectory()
        self.addCleanup(directory.cleanup)
        path = Path(directory.name) / "cases.jsonl"
        path.write_text("\n".join(json.dumps(row) for row in rows) + "\n", encoding="utf-8")
        return path

    def human_cases(self) -> list[dict]:
        return [
            {
                "case_id": "C1", "split": "held_out", "label_origin": "human_reviewed",
                "review_id": "review-C1",
                "language": "English", "role": "Customer Service Representative",
                "response_mode": "text",
                "expected": {"score": 80, "clarity_score": 90, "readiness_band": "Ready for Simulation"},
                "predictions": {
                    "openai": {"score": 75, "clarity_score": 80,
                               "readiness_band": "Ready for Simulation", "feedback_correct": True},
                    "local": {"score": 80, "clarity_score": 88, "feedback_correct": True},
                },
            },
            {
                "case_id": "C2", "split": "held_out",
                "label_origin": "human_reviewed", "review_id": "review-C2",
                "language": "Cebuano",
                "response_mode": "voice",
                "expected": {"score": 50, "clarity_score": 60, "readiness_band": "Developing"},
                "predictions": {
                    "openai": {"score": 60, "clarity_score": 70, "feedback_correct": False},
                    "local": {"score": 59},
                },
            },
        ]

    def test_numeric_band_and_review_metrics_use_their_own_denominators(self) -> None:
        report = scoring.evaluate(scoring.load_cases(self.write_cases(self.human_cases())))
        self.assertEqual("held_out_human_evaluation", report["status"])
        self.assertEqual(0, report["cohorts"]["proxy_or_training"]["case_count"])
        self.assertFalse(report["label_provenance_verified_by_script"])
        providers = report["cohorts"]["held_out_human"]["providers"]
        openai = providers["openai"]
        local = providers["local"]
        self.assertEqual(7.5, openai["fields"]["score"]["mae"])
        self.assertEqual(1.0, openai["fields"]["score"]["within_10_rate"])
        self.assertEqual(0.5, openai["readiness_band"]["accuracy_rate"])
        self.assertEqual(1, openai["readiness_band"]["confusion"]["Developing"]["Nearly Ready"])
        self.assertEqual(0.5, openai["human_feedback_correctness"]["correct_rate"])
        self.assertEqual(1.0, local["readiness_band"]["accuracy_rate"])
        self.assertEqual(0.5, local["fields"]["clarity_score"]["coverage_rate"])
        self.assertEqual(2.0, local["fields"]["clarity_score"]["mae"])
        self.assertIsNone(local["fields"]["star_method_score"]["mae"])
        self.assertEqual(0.5, local["human_feedback_correctness"]["review_coverage_rate"])
        segments = report["cohorts"]["held_out_human"]["segments"]
        self.assertEqual(1, segments["language"]["Cebuano"]["case_count"])
        self.assertEqual(10.0, segments["language"]["Cebuano"]["providers"]["openai"]["fields"]["score"]["mae"])
        self.assertEqual(1, segments["role"]["(unspecified)"]["case_count"])
        self.assertEqual(1, segments["role"]["Customer Service Representative"]["case_count"])
        self.assertEqual(1, segments["response_mode"]["voice"]["case_count"])

    def test_proxy_or_training_cases_need_explicit_opt_in_and_stay_separate(self) -> None:
        rows = self.human_cases() + [{
            "case_id": "S1", "split": "training", "label_origin": "simulated_bootstrap_unique",
            "expected": {"score": 100}, "predictions": {"openai": {"score": 100, "question_correct": True}},
        }]
        cases = scoring.load_cases(self.write_cases(rows))
        with self.assertRaisesRegex(ValueError, "lack held-out, human-reviewed"):
            scoring.evaluate(cases)
        report = scoring.evaluate(cases, allow_proxy=True)
        self.assertEqual(2, report["cohorts"]["held_out_human"]["case_count"])
        self.assertEqual(1, report["cohorts"]["proxy_or_training"]["case_count"])
        self.assertEqual(7.5, report["cohorts"]["held_out_human"]["providers"]["openai"]["fields"]["score"]["mae"])
        self.assertEqual(0.0, report["cohorts"]["proxy_or_training"]["providers"]["openai"]["fields"]["score"]["mae"])
        self.assertIsNone(report["cohorts"]["proxy_or_training"]["providers"]["openai"]["human_question_correctness"])

    def test_human_quality_judgments_can_be_evaluated_without_numeric_labels(self) -> None:
        rows = [
            {
                "case_id": "Q1", "split": "held_out", "label_origin": "human_reviewed",
                "review_id": "review-Q1", "expected": {},
                "predictions": {
                    "openai": {"feedback_correct": True, "question_correct": False},
                    "local": {"question_correct": True},
                },
            },
            {
                "case_id": "Q2", "split": "held_out", "label_origin": "human_reviewed",
                "review_id": "review-Q2", "expected": {},
                "predictions": {"openai": {"feedback_correct": False, "question_correct": True}},
            },
        ]
        report = scoring.evaluate(scoring.load_cases(self.write_cases(rows)))
        openai = report["cohorts"]["held_out_human"]["providers"]["openai"]
        local = report["cohorts"]["held_out_human"]["providers"]["local"]
        self.assertEqual(0, openai["fields"]["score"]["labeled_cases"])
        self.assertIsNone(openai["fields"]["score"]["mae"])
        self.assertEqual(0.5, openai["human_feedback_correctness"]["correct_rate"])
        self.assertEqual(0.5, openai["human_question_correctness"]["correct_rate"])
        self.assertIsNone(local["human_feedback_correctness"])
        self.assertEqual(1.0, local["human_question_correctness"]["correct_rate"])

        rows[0]["predictions"] = {"openai": {"score": 70}}
        with self.assertRaisesRegex(ValueError, "expected needs a score"):
            scoring.load_cases(self.write_cases([rows[0]]))
        rows[0]["split"] = "training"
        rows[0]["predictions"] = {"openai": {"question_correct": True}}
        with self.assertRaisesRegex(ValueError, "held-out human review"):
            scoring.load_cases(self.write_cases([rows[0]]))

    def test_proxy_only_report_cannot_be_mistaken_for_human_accuracy(self) -> None:
        case = self.human_cases()[0]
        case["split"] = "training"
        cases = scoring.load_cases(self.write_cases([case]))
        with self.assertRaises(ValueError):
            scoring.evaluate(cases)
        report = scoring.evaluate(cases, allow_proxy=True)
        self.assertEqual("proxy_only_no_human_accuracy", report["status"])
        self.assertEqual(0, report["cohorts"]["held_out_human"]["case_count"])
        self.assertIsNone(report["cohorts"]["proxy_or_training"]["providers"]["openai"]["human_feedback_correctness"])

    def test_legacy_origin_and_missing_review_reference_are_not_human_ground_truth(self) -> None:
        legacy = self.human_cases()[0]
        legacy["label_origin"] = "human_reviewed_interview_answer"
        missing_reference = self.human_cases()[1]
        del missing_reference["review_id"]
        cases = scoring.load_cases(self.write_cases([legacy, missing_reference]))
        with self.assertRaisesRegex(ValueError, "review_id"):
            scoring.evaluate(cases)
        report = scoring.evaluate(cases, allow_proxy=True)
        self.assertEqual("proxy_only_no_human_accuracy", report["status"])
        self.assertEqual(2, report["cohorts"]["proxy_or_training"]["case_count"])

    def test_malformed_scores_reviews_and_duplicate_ids_are_rejected(self) -> None:
        invalid_score = self.human_cases()[0]
        invalid_score["expected"]["score"] = True
        with self.assertRaisesRegex(ValueError, "finite number"):
            scoring.load_cases(self.write_cases([invalid_score]))

        invalid_review = self.human_cases()[0]
        invalid_review["predictions"]["openai"]["feedback_correct"] = "yes"
        with self.assertRaisesRegex(ValueError, "human-reviewed boolean"):
            scoring.load_cases(self.write_cases([invalid_review]))

        invalid_question_review = self.human_cases()[0]
        invalid_question_review["predictions"]["openai"]["question_correct"] = 1
        with self.assertRaisesRegex(ValueError, "human-reviewed boolean"):
            scoring.load_cases(self.write_cases([invalid_question_review]))

        duplicate = self.human_cases()[0]
        with self.assertRaisesRegex(ValueError, "duplicate case_id"):
            scoring.load_cases(self.write_cases([duplicate, duplicate]))

        invalid_language = self.human_cases()[0]
        invalid_language["language"] = ""
        with self.assertRaisesRegex(ValueError, "language must be a nonempty string"):
            scoring.load_cases(self.write_cases([invalid_language]))

        invalid_band = self.human_cases()[0]
        invalid_band["expected"]["readiness_band"] = "Ready"
        with self.assertRaisesRegex(ValueError, "readiness_band must be one of"):
            scoring.load_cases(self.write_cases([invalid_band]))

    def test_cli_rejects_proxy_by_default_and_emits_json_with_opt_in(self) -> None:
        case = self.human_cases()[0]
        case["label_origin"] = "generated_rubric"
        path = self.write_cases([case])
        command = [sys.executable, str(ROOT / "scripts" / "evaluate_scoring_accuracy.py"), "--input", str(path)]
        rejected = subprocess.run(command, text=True, capture_output=True)
        self.assertEqual(2, rejected.returncode)
        self.assertIn("--allow-proxy", rejected.stderr)
        allowed = subprocess.run(command + ["--allow-proxy"], text=True, capture_output=True, check=True)
        self.assertEqual("proxy_only_no_human_accuracy", json.loads(allowed.stdout)["status"])


if __name__ == "__main__":
    unittest.main()
