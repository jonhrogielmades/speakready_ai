#!/usr/bin/env python3
"""Validate a real HR reviewer panel and describe agreement on shared cases.

This program cannot verify a person's license or create human judgments. It
requires a documented roster and independent, complete ratings before it will
produce a consistency report.
"""

from __future__ import annotations

import argparse
import csv
import itertools
import json
from pathlib import Path


SCORE_FIELDS = (
    "overall", "clarity", "relevance", "grammar", "professionalism", "star"
)
QUALIFICATIONS = {"licensed_hr_professional", "corporate_recruiter"}


def read_csv(path: Path, required: set[str]) -> list[dict[str, str]]:
    with path.open("r", encoding="utf-8-sig", newline="") as source:
        reader = csv.DictReader(source)
        if not required.issubset(set(reader.fieldnames or [])):
            missing = ", ".join(sorted(required - set(reader.fieldnames or [])))
            raise ValueError(f"{path.name} is missing columns: {missing}")
        return [{key: (value or "").strip() for key, value in row.items()} for row in reader]


def parse_score(value: str, field: str) -> int | None:
    if value == "" and field == "star":
        return None
    if not value.isdigit() or not 0 <= int(value) <= 100:
        raise ValueError(f"{field} ratings must be whole numbers from 0 to 100")
    return int(value)


def analyze(roster_path: Path, ratings_path: Path, min_cases: int = 10) -> dict:
    roster = read_csv(roster_path, {
        "reviewer_id", "qualification", "credential_reference", "verified_by",
        "signed_form_reference",
    })
    if not 3 <= len(roster) <= 5:
        raise ValueError("Exactly 3 to 5 qualified HR professionals or recruiters are required")

    reviewer_ids = set()
    for reviewer in roster:
        reviewer_id = reviewer["reviewer_id"]
        if not reviewer_id or reviewer_id in reviewer_ids:
            raise ValueError("Reviewer IDs must be nonempty and unique")
        reviewer_ids.add(reviewer_id)
        if reviewer["qualification"] not in QUALIFICATIONS:
            raise ValueError(f"Reviewer {reviewer_id} lacks a qualifying role")
        if not all(reviewer[field] for field in (
            "credential_reference", "verified_by", "signed_form_reference"
        )):
            raise ValueError(f"Reviewer {reviewer_id} lacks credential or signed-form documentation")

    rows = read_csv(ratings_path, {
        "reviewer_id", "case_id", "rubric_version", *SCORE_FIELDS,
    })
    if not rows:
        raise ValueError("No human ratings were supplied")

    versions = {row["rubric_version"] for row in rows}
    if len(versions) != 1 or "" in versions:
        raise ValueError("Every rating must use the same named rubric version")

    by_case: dict[str, dict[str, dict[str, int | None]]] = {}
    for row in rows:
        reviewer_id, case_id = row["reviewer_id"], row["case_id"]
        if reviewer_id not in reviewer_ids or not case_id:
            raise ValueError("A rating has an unknown reviewer or empty case ID")
        case = by_case.setdefault(case_id, {})
        if reviewer_id in case:
            raise ValueError(f"Duplicate rating for reviewer {reviewer_id} and case {case_id}")
        case[reviewer_id] = {
            field: parse_score(row[field], field) for field in SCORE_FIELDS
        }

    if len(by_case) < min_cases:
        raise ValueError(f"At least {min_cases} shared interview cases are required")
    for case_id, case in by_case.items():
        if set(case) != reviewer_ids:
            raise ValueError(f"Case {case_id} was not rated by every reviewer")
        star_present = {scores["star"] is not None for scores in case.values()}
        if len(star_present) != 1:
            raise ValueError(f"STAR applicability differs across reviewers for case {case_id}")

    metrics = {}
    for field in SCORE_FIELDS:
        gaps = []
        for case in by_case.values():
            scores = [rating[field] for rating in case.values() if rating[field] is not None]
            gaps.extend(abs(left - right) for left, right in itertools.combinations(scores, 2))
        if gaps:
            metrics[field] = {
                "pairwise_comparisons": len(gaps),
                "mean_absolute_difference": round(sum(gaps) / len(gaps), 3),
                "within_10_points_percent": round(
                    100 * sum(gap <= 10 for gap in gaps) / len(gaps), 2
                ),
                "maximum_difference": max(gaps),
            }
        else:
            metrics[field] = None

    divergent_cases = []
    for case_id, case in sorted(by_case.items()):
        scores = [rating["overall"] for rating in case.values()]
        spread = max(scores) - min(scores)
        if spread > 20:
            divergent_cases.append({"case_id": case_id, "overall_score_range": spread})

    return {
        "status": "descriptive_human_rubric_consistency",
        "reviewer_count": len(reviewer_ids),
        "case_count": len(by_case),
        "rubric_version": next(iter(versions)),
        "qualification_references_supplied": True,
        "qualification_authenticity_verified_by_script": False,
        "metrics": metrics,
        "cases_with_overall_range_above_20": divergent_cases,
        "interpretation": (
            "These are agreement measures among documented human reviewers, not "
            "AI accuracy or proof of credential authenticity. Inspect divergent "
            "cases and update the rubric before a new blinded validation round."
        ),
    }


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--roster", required=True, type=Path)
    parser.add_argument("--ratings", required=True, type=Path)
    parser.add_argument("--output", required=True, type=Path)
    parser.add_argument("--min-cases", type=int, default=10)
    args = parser.parse_args()
    if args.min_cases < 2:
        parser.error("--min-cases must be at least 2")
    try:
        report = analyze(args.roster, args.ratings, args.min_cases)
    except (OSError, ValueError) as error:
        parser.error(str(error))
    args.output.parent.mkdir(parents=True, exist_ok=True)
    if args.output.exists():
        parser.error("Output already exists; choose a new file")
    args.output.write_text(json.dumps(report, indent=2) + "\n", encoding="utf-8")
    print(f"Validated {report['reviewer_count']} reviewers across {report['case_count']} shared cases")
    print(f"Report: {args.output}")
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
