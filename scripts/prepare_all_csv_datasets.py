#!/usr/bin/env python3
"""Prepare every project CSV as a separate, typed dataset."""

from __future__ import annotations

import argparse
import hashlib
import json
import re
from pathlib import Path
from typing import Any

import pandas as pd


PROJECT_CSV_ROOTS = [
    Path("datasets"),
    Path("storage/app/private/datasets/exports"),
    Path("storage/app/private/datasets/normalized/training"),
    Path("storage/app/private/datasets/raw/question_sources"),
]

FEEDBACK_ALIASES = {
    "record_id": ["record_id", "answer_id", "id"],
    "user_id": ["user_id", "candidate_id"],
    "session_id": ["session_id", "interview_session_id"],
    "role": ["role", "target_position", "job_role", "position"],
    "question": ["question", "question_text", "prompt", "interview_question"],
    "answer": ["answer", "answer_text", "response", "sample_answer"],
    "clarity_score": ["clarity_score", "clarity"],
    "relevance_score": ["relevance_score", "relevance"],
    "grammar_score": ["grammar_score", "grammar"],
    "professionalism_score": ["professionalism_score", "professionalism"],
    "confidence_score": ["confidence_score", "confidence"],
    "star_method_score": ["star_method_score", "star_score", "star_method"],
    "score": ["score", "overall_score", "overall_readiness_score"],
    "human_readiness_band": ["human_readiness_band", "adjudicated_label", "gold_label"],
    "data_origin": ["data_origin"],
    "audit_status": ["audit_status"],
    "label_policy": ["label_policy"],
}


def normalize_name(value: Any) -> str:
    return re.sub(r"[^a-z0-9]+", "_", str(value).lower()).strip("_")


def slug(value: str) -> str:
    return re.sub(r"[^a-zA-Z0-9_-]+", "_", value).strip("_").lower()[:100]


def find_column(frame: pd.DataFrame, aliases: list[str]) -> str | None:
    normalized = {normalize_name(column): column for column in frame.columns}
    for alias in aliases:
        key = normalize_name(alias)
        if key in normalized:
            return normalized[key]
    for key, original in normalized.items():
        if any(normalize_name(alias) in key for alias in aliases):
            return original
    return None


def read_csv(path: Path) -> pd.DataFrame:
    last_error: Exception | None = None
    for encoding in ("utf-8-sig", "utf-8", "cp1252", "latin1"):
        try:
            return pd.read_csv(path, encoding=encoding, on_bad_lines="skip")
        except Exception as error:
            last_error = error
    raise ValueError(f"Unable to read {path}: {last_error}")


def classify(columns: list[str]) -> str:
    names = [normalize_name(column) for column in columns]
    has_score = any("score" in name for name in names)
    has_question = any("question" in name for name in names)
    has_answer = any("answer" in name or "response" in name for name in names)
    has_survey = any(
        "timestamp" in name or "consent" in name or "functional" in name
        for name in names
    )

    if has_score and has_answer:
        return "feedback"
    if has_question or has_answer:
        return "questions_answers"
    if has_survey:
        return "system_evaluation"
    return "other"


def source_id(path: Path, project_root: Path) -> str:
    relative = path.relative_to(project_root).as_posix()
    digest = hashlib.sha1(relative.encode("utf-8")).hexdigest()[:8]
    return f"{slug(path.stem)}_{digest}"


def normalize_feedback(frame: pd.DataFrame, source_file: str) -> pd.DataFrame:
    output: dict[str, Any] = {"source_file": [source_file] * len(frame)}
    for target, aliases in FEEDBACK_ALIASES.items():
        column = find_column(frame, aliases)
        output[target] = frame[column].values if column else [None] * len(frame)

    normalized = pd.DataFrame(output)
    for column in [
        "clarity_score",
        "relevance_score",
        "grammar_score",
        "professionalism_score",
        "confidence_score",
        "star_method_score",
        "score",
    ]:
        normalized[column] = pd.to_numeric(normalized[column], errors="coerce")

    score_fields = [
        "clarity_score",
        "relevance_score",
        "grammar_score",
        "professionalism_score",
        "star_method_score",
    ]
    available = [field for field in score_fields if field in normalized.columns]
    if available:
        normalized = normalized.dropna(subset=available, how="all")

    return normalized.reset_index(drop=True)


def normalize_questions_answers(frame: pd.DataFrame, source_file: str) -> pd.DataFrame:
    question_column = find_column(
        frame,
        ["question", "question_text", "prompt", "interview_question"],
    )
    answer_column = find_column(
        frame,
        ["answer", "answer_text", "response", "sample_answer", "model_answer"],
    )
    role_column = find_column(
        frame,
        ["role", "target_position", "job_role", "position"],
    )
    category_column = find_column(
        frame,
        ["category", "question_type", "type"],
    )

    normalized = pd.DataFrame(
        {
            "source_file": source_file,
            "role": frame[role_column] if role_column else "",
            "category": frame[category_column] if category_column else "",
            "question": frame[question_column] if question_column else "",
            "answer": frame[answer_column] if answer_column else "",
        }
    )
    normalized["question"] = normalized["question"].fillna("").astype(str)
    normalized["answer"] = normalized["answer"].fillna("").astype(str)
    normalized = normalized[
        (normalized["question"].str.strip() != "")
        | (normalized["answer"].str.strip() != "")
    ]
    return normalized.drop_duplicates().reset_index(drop=True)


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--project-root", required=True)
    parser.add_argument("--output-root", required=True)
    args = parser.parse_args()

    project_root = Path(args.project_root).resolve()
    output_root = Path(args.output_root).resolve()
    output_root.mkdir(parents=True, exist_ok=True)

    files: list[Path] = []
    seen: set[str] = set()
    for relative_root in PROJECT_CSV_ROOTS:
        root = project_root / relative_root
        if not root.exists():
            continue
        for path in sorted(root.rglob("*.csv")):
            key = str(path.resolve()).lower()
            if key not in seen:
                seen.add(key)
                files.append(path)

    manifest: list[dict[str, Any]] = []
    counts: dict[str, int] = {}

    for path in files:
        try:
            columns = list(read_csv(path).columns)
            dataset_type = classify(columns)
            item_id = source_id(path, project_root)
            frame = read_csv(path)

            item: dict[str, Any] = {
                "source_file": str(path.relative_to(project_root)),
                "dataset_id": item_id,
                "dataset_type": dataset_type,
                "source_rows": int(len(frame)),
                "source_columns": int(len(columns)),
                "output_file": None,
                "status": "skipped",
                "reason": None,
            }

            if dataset_type == "feedback":
                normalized = normalize_feedback(frame, item["source_file"])
                output_path = output_root / "feedback" / f"{item_id}.csv"
                output_path.parent.mkdir(parents=True, exist_ok=True)
                normalized.to_csv(output_path, index=False)
                item["output_file"] = str(output_path)
                item["output_rows"] = int(len(normalized))
                item["status"] = "prepared"

            elif dataset_type == "questions_answers":
                normalized = normalize_questions_answers(frame, item["source_file"])
                output_path = output_root / "questions_answers" / f"{item_id}.csv"
                output_path.parent.mkdir(parents=True, exist_ok=True)
                normalized.to_csv(output_path, index=False)
                item["output_file"] = str(output_path)
                item["output_rows"] = int(len(normalized))
                item["status"] = "prepared"

            elif dataset_type == "system_evaluation":
                output_path = output_root / "system_evaluation" / f"{item_id}.csv"
                output_path.parent.mkdir(parents=True, exist_ok=True)
                frame.to_csv(output_path, index=False)
                item["output_file"] = str(output_path)
                item["output_rows"] = int(len(frame))
                item["status"] = "prepared_separate"
                item["reason"] = "system evaluation data; not readiness training labels"

            else:
                item["reason"] = "not a supported training/evaluation CSV shape"

            counts[dataset_type] = counts.get(dataset_type, 0) + 1
            manifest.append(item)

        except Exception as error:
            manifest.append(
                {
                    "source_file": str(path.relative_to(project_root)),
                    "dataset_id": source_id(path, project_root),
                    "dataset_type": "read_error",
                    "status": "failed",
                    "reason": str(error),
                }
            )

    manifest_dir = output_root / "manifests"
    manifest_dir.mkdir(parents=True, exist_ok=True)
    with open(manifest_dir / "all_csv_datasets.json", "w", encoding="utf-8") as handle:
        json.dump(
            {
                "status": "completed",
                "project_root": str(project_root),
                "output_root": str(output_root),
                "counts": counts,
                "datasets": manifest,
            },
            handle,
            ensure_ascii=False,
            indent=2,
        )

    pd.DataFrame(manifest).to_csv(
        manifest_dir / "all_csv_datasets.csv",
        index=False,
    )

    print(
        json.dumps(
            {
                "status": "completed",
                "files_found": len(files),
                "counts": counts,
                "output_root": str(output_root),
                "manifest": str(manifest_dir / "all_csv_datasets.json"),
            },
            indent=2,
        )
    )
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
