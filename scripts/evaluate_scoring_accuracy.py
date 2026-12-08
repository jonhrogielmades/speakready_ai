#!/usr/bin/env python3
"""Compare provider/local scores with human labels in an offline JSONL file.

Each line is one case, for example::

    {"case_id":"A1","split":"held_out","label_origin":"human_reviewed",
     "review_id":"independent-review-001",
     "language":"English","role":"Customer Service Representative",
     "response_mode":"text",
     "expected":{"score":82,"clarity_score":80,
                 "readiness_band":"Ready for Simulation"},
     "predictions":{"openai":{"score":78,"clarity_score":83,
                              "feedback_correct":true,"question_correct":true},
                    "local":{"score":70,"clarity_score":76}}}

The six score fields match the local feedback model. ``readiness_band`` is an
optional human label; a prediction without a band uses SpeakReady's 60/80
overall-score boundaries. Only cases explicitly marked ``held_out`` and
``human_reviewed`` with a nonempty ``review_id`` enter the human evaluation.
The legacy ``human_reviewed_interview_answer`` exporter tag alone does not
establish an independent review. Training and synthetic cases are rejected
by default. With ``--allow-proxy``, they are diagnostic proxies.
These declarations and reviewer credentials cannot be verified by this script.
``feedback_correct`` and ``question_correct`` are optional human judgments of
each provider's written feedback or generated question. Do not copy a model's
self-assessment into them. A held-out human case may contain only these
judgments and no numeric scores.
No provider API is called, and no case text is printed in the report.
"""

from __future__ import annotations

import argparse
import json
import math
from pathlib import Path
from typing import Any


SCORE_FIELDS = (
    "score",
    "clarity_score",
    "relevance_score",
    "grammar_score",
    "professionalism_score",
    "star_method_score",
)
READINESS_BANDS = ("Developing", "Nearly Ready", "Ready for Simulation")


def readiness_band(score: float) -> str:
    if score >= 80:
        return "Ready for Simulation"
    if score >= 60:
        return "Nearly Ready"
    return "Developing"


def validate_scores(value: Any, location: str) -> dict[str, Any]:
    if not isinstance(value, dict):
        raise ValueError(f"{location} must be an object")
    result: dict[str, Any] = {}
    for field in SCORE_FIELDS:
        if field not in value or value[field] is None:
            continue
        score = value[field]
        if isinstance(score, bool) or not isinstance(score, (int, float)) or not 0 <= score <= 100 or not math.isfinite(score):
            raise ValueError(f"{location}.{field} must be a finite number from 0 to 100")
        result[field] = float(score)
    if "readiness_band" in value and value["readiness_band"] is not None:
        band = value["readiness_band"]
        if not isinstance(band, str) or band.strip() not in READINESS_BANDS:
            raise ValueError(f"{location}.readiness_band must be one of: {', '.join(READINESS_BANDS)}")
        result["readiness_band"] = band.strip()
    for field in ("feedback_correct", "question_correct"):
        if field in value:
            if not isinstance(value[field], bool):
                raise ValueError(f"{location}.{field} must be a human-reviewed boolean")
            result[field] = value[field]
    return result


def load_cases(path: Path) -> list[dict[str, Any]]:
    cases: list[dict[str, Any]] = []
    seen_ids: set[str] = set()
    with path.open("r", encoding="utf-8-sig") as stream:
        for line_number, line in enumerate(stream, 1):
            if not line.strip():
                continue
            try:
                row = json.loads(line)
            except json.JSONDecodeError as error:
                raise ValueError(f"line {line_number}: invalid JSON: {error.msg}") from error
            if not isinstance(row, dict):
                raise ValueError(f"line {line_number}: case must be an object")
            case_id = row.get("case_id")
            if not isinstance(case_id, str) or not case_id.strip():
                raise ValueError(f"line {line_number}: case_id must be a nonempty string")
            if case_id in seen_ids:
                raise ValueError(f"line {line_number}: duplicate case_id {case_id!r}")
            seen_ids.add(case_id)
            for key in ("split", "label_origin"):
                if not isinstance(row.get(key), str) or not row[key].strip():
                    raise ValueError(f"line {line_number}: {key} must be a nonempty string")
            for key in ("language", "role", "response_mode"):
                if key in row and (not isinstance(row[key], str) or not row[key].strip()):
                    raise ValueError(f"line {line_number}: {key} must be a nonempty string when present")
            if "review_id" in row and (not isinstance(row["review_id"], str) or not row["review_id"].strip()):
                raise ValueError(f"line {line_number}: review_id must be a nonempty string when present")
            expected = validate_scores(row.get("expected"), f"line {line_number} expected")
            if "feedback_correct" in expected or "question_correct" in expected:
                raise ValueError(f"line {line_number}: correctness judgments belong in each reviewed prediction")
            predictions = row.get("predictions")
            if not isinstance(predictions, dict) or not predictions:
                raise ValueError(f"line {line_number}: predictions must contain at least one provider")
            parsed_predictions = {}
            for provider, prediction in predictions.items():
                if not isinstance(provider, str) or not provider.strip():
                    raise ValueError(f"line {line_number}: provider names must be nonempty strings")
                parsed_predictions[provider] = validate_scores(
                    prediction, f"line {line_number} predictions.{provider}"
                )
            has_quality_judgment = any(
                "feedback_correct" in prediction or "question_correct" in prediction
                for prediction in parsed_predictions.values()
            )
            held_out_human = (
                row["split"].strip().lower() == "held_out"
                and row["label_origin"].strip().lower() == "human_reviewed"
                and bool(row.get("review_id", "").strip())
            )
            if not expected and not (held_out_human and has_quality_judgment):
                raise ValueError(
                    f"line {line_number}: expected needs a score or readiness_band, "
                    "or a held-out human review needs feedback_correct or question_correct"
                )
            cases.append({
                "case_id": case_id,
                "split": row["split"].strip().lower(),
                "label_origin": row["label_origin"].strip().lower(),
                "review_id": row.get("review_id", "").strip(),
                "language": row.get("language", "").strip(),
                "role": row.get("role", "").strip(),
                "response_mode": row.get("response_mode", "").strip(),
                "expected": expected,
                "predictions": parsed_predictions,
            })
    if not cases:
        raise ValueError("input contains no cases")
    return cases


def is_held_out_human(case: dict[str, Any]) -> bool:
    return (
        case["split"] == "held_out"
        and case["label_origin"] == "human_reviewed"
        and bool(case["review_id"])
    )


def field_metrics(cases: list[dict[str, Any]], provider: str, field: str) -> dict[str, Any]:
    labeled = [case for case in cases if field in case["expected"]]
    errors = [
        abs(case["expected"][field] - case["predictions"].get(provider, {})[field])
        for case in labeled
        if field in case["predictions"].get(provider, {})
    ]
    return {
        "labeled_cases": len(labeled),
        "predicted_cases": len(errors),
        "coverage_rate": round(len(errors) / len(labeled), 6) if labeled else None,
        "mae": round(sum(errors) / len(errors), 3) if errors else None,
        "within_10_rate": round(sum(error <= 10 for error in errors) / len(errors), 6) if errors else None,
    }


def band_metrics(cases: list[dict[str, Any]], provider: str) -> dict[str, Any] | None:
    labeled = [case for case in cases if "readiness_band" in case["expected"]]
    if not labeled:
        return None
    pairs: list[tuple[str, str]] = []
    for case in labeled:
        prediction = case["predictions"].get(provider, {})
        predicted_band = prediction.get("readiness_band")
        if predicted_band is None and "score" in prediction:
            predicted_band = readiness_band(prediction["score"])
        if predicted_band is not None:
            pairs.append((case["expected"]["readiness_band"], predicted_band))
    labels = sorted({label for pair in pairs for label in pair} |
                    {case["expected"]["readiness_band"] for case in labeled})
    confusion = {expected: {predicted: 0 for predicted in labels} for expected in labels}
    for expected, predicted in pairs:
        confusion[expected][predicted] += 1
    return {
        "labeled_cases": len(labeled),
        "predicted_cases": len(pairs),
        "coverage_rate": round(len(pairs) / len(labeled), 6),
        "accuracy_rate": round(sum(expected == predicted for expected, predicted in pairs) / len(pairs), 6)
        if pairs else None,
        "confusion": confusion,
    }


def correctness_metrics(cases: list[dict[str, Any]], provider: str, field: str) -> dict[str, Any] | None:
    reviewed = [
        case["predictions"][provider][field]
        for case in cases
        if field in case["predictions"].get(provider, {})
    ]
    if not reviewed:
        return None
    correct = sum(reviewed)
    return {
        "reviewed_cases": len(reviewed),
        "correct_cases": correct,
        "review_coverage_rate": round(len(reviewed) / len(cases), 6),
        "correct_rate": round(correct / len(reviewed), 6),
    }


def evaluate(cases: list[dict[str, Any]], allow_proxy: bool = False) -> dict[str, Any]:
    providers = sorted({provider for case in cases for provider in case["predictions"]})
    human_cases = [case for case in cases if is_held_out_human(case)]
    proxy_cases = [case for case in cases if not is_held_out_human(case)]
    if proxy_cases and not allow_proxy:
        raise ValueError(
            f"{len(proxy_cases)} case(s) lack held-out, human-reviewed labels with review_id; "
            "use --allow-proxy for a separate diagnostic proxy report"
        )

    def cohort_report(
        cohort: list[dict[str, Any]],
        *,
        human_labels: bool,
        include_segments: bool = True,
    ) -> dict[str, Any]:
        report = {
            "case_count": len(cohort),
            "providers": {
                provider: {
                    "fields": {field: field_metrics(cohort, provider, field) for field in SCORE_FIELDS},
                    "readiness_band": band_metrics(cohort, provider),
                    "human_feedback_correctness": correctness_metrics(cohort, provider, "feedback_correct") if human_labels else None,
                    "human_question_correctness": correctness_metrics(cohort, provider, "question_correct") if human_labels else None,
                }
                for provider in providers
            },
        }
        if include_segments:
            report["segments"] = {}
            for dimension in ("language", "role", "response_mode"):
                if not any(case[dimension] for case in cohort):
                    continue
                values = sorted({case[dimension] or "(unspecified)" for case in cohort})
                report["segments"][dimension] = {
                    value: cohort_report(
                        [case for case in cohort if (case[dimension] or "(unspecified)") == value],
                        human_labels=human_labels,
                        include_segments=False,
                    )
                    for value in values
                }
        return report

    return {
        "status": "held_out_human_evaluation" if human_cases else "proxy_only_no_human_accuracy",
        "case_count": len(cases),
        "providers": providers,
        "label_provenance_verified_by_script": False,
        "cohorts": {
            "held_out_human": cohort_report(human_cases, human_labels=True),
            "proxy_or_training": cohort_report(proxy_cases, human_labels=False),
        },
        "interpretation": (
            "Held-out human metrics use self-declared human-reviewed labels; verify review provenance, "
            "sampling, and representativeness before making an accuracy claim. "
            "Proxy/training metrics are diagnostic only and are never combined with held-out human metrics."
        ),
    }


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--input", type=Path, required=True, help="JSONL cases with expected scores and named predictions")
    parser.add_argument("--allow-proxy", action="store_true", help="Report synthetic or training cases separately as diagnostic proxies")
    args = parser.parse_args()
    try:
        result = evaluate(load_cases(args.input), allow_proxy=args.allow_proxy)
    except (OSError, ValueError) as error:
        parser.error(str(error))
    print(json.dumps(result, indent=2, sort_keys=True))


if __name__ == "__main__":
    main()
