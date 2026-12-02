import csv
import tempfile
import unittest
from pathlib import Path

from scripts.analyze_hr_rubric_validation import analyze


class HrRubricValidationTest(unittest.TestCase):
    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.addCleanup(self.directory.cleanup)
        root = Path(self.directory.name)
        self.roster = root / "reviewers.csv"
        self.ratings = root / "ratings.csv"
        self.reviewers = [
            {
                "reviewer_id": f"R{index}",
                "qualification": "licensed_hr_professional" if index < 3 else "corporate_recruiter",
                "credential_reference": f"credential-{index}",
                "verified_by": "researcher",
                "signed_form_reference": f"secure-form-{index}",
            }
            for index in range(1, 4)
        ]
        self.rows = [
            {
                "reviewer_id": reviewer["reviewer_id"],
                "case_id": f"C{case}",
                "rubric_version": "frozen-v9",
                "overall": str(70 + index * 5),
                "clarity": "80",
                "relevance": "75",
                "grammar": "80",
                "professionalism": "90",
                "star": "70" if case <= 5 else "",
            }
            for case in range(1, 11)
            for index, reviewer in enumerate(self.reviewers)
        ]

    def write_csv(self, path, rows):
        with path.open("w", encoding="utf-8", newline="") as stream:
            writer = csv.DictWriter(stream, fieldnames=list(rows[0]))
            writer.writeheader()
            writer.writerows(rows)

    def test_reports_consistency_for_complete_independent_panel(self):
        self.write_csv(self.roster, self.reviewers)
        self.write_csv(self.ratings, self.rows)

        result = analyze(self.roster, self.ratings)

        self.assertEqual(3, result["reviewer_count"])
        self.assertEqual(10, result["case_count"])
        self.assertEqual(30, result["metrics"]["overall"]["pairwise_comparisons"])
        self.assertEqual(100.0, result["metrics"]["overall"]["within_10_points_percent"])
        self.assertEqual(15, result["metrics"]["star"]["pairwise_comparisons"])
        self.assertFalse(result["qualification_authenticity_verified_by_script"])

    def test_rejects_missing_credential_evidence_and_incomplete_cases(self):
        self.reviewers[0]["credential_reference"] = ""
        self.write_csv(self.roster, self.reviewers)
        self.write_csv(self.ratings, self.rows)
        with self.assertRaisesRegex(ValueError, "credential"):
            analyze(self.roster, self.ratings)

        self.reviewers[0]["credential_reference"] = "credential-1"
        self.write_csv(self.roster, self.reviewers)
        self.write_csv(self.ratings, self.rows[:-1])
        with self.assertRaisesRegex(ValueError, "not rated by every reviewer"):
            analyze(self.roster, self.ratings)


if __name__ == "__main__":
    unittest.main()
