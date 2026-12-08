#!/usr/bin/env python3
"""Evaluate saved ASR transcripts against human-checked reference text.

Input is UTF-8 CSV with required columns ``language,reference,hypothesis,
reference_provenance,reference_review_id``. Each row must declare
``reference_provenance=human_verified`` and identify the human review record.
The script checks those declarations but cannot verify the reviewer or source.
Provider-generated references are rejected so proxy comparisons cannot be
mixed with the human-reference error rates. Optional columns are ``provider,
critical_names,critical_numbers,latency_ms``.
Separate multiple critical phrases with ``|``. Each phrase must occur in its
reference. Language labels (for example en, fil, ceb, or mixed) are supplied by
the evaluator; this script does not infer them. No audio or text leaves the
machine, and the report contains aggregate metrics only.

WER and CER are corpus edit errors divided by reference words and characters.
They can exceed 1.0. Matching ignores case and punctuation but preserves
accents. CER includes spaces between normalized words. Critical phrase recall
is exact after that same normalization, not a semantic number equivalence.
"""

from __future__ import annotations

import argparse
import csv
import json
import math
import unicodedata
from pathlib import Path


REQUIRED_COLUMNS = {
    "language", "reference", "hypothesis", "reference_provenance", "reference_review_id",
}


def normalized_tokens(text: str) -> list[str]:
    normalized = unicodedata.normalize("NFKC", text).casefold()
    cleaned = []
    for character in normalized:
        if unicodedata.category(character)[0] in {"L", "N", "M"}:
            cleaned.append(character)
        elif character in {"'", "’"}:
            continue
        else:
            cleaned.append(" ")
    return "".join(cleaned).split()


def edit_distance(reference: list[str] | str, hypothesis: list[str] | str) -> int:
    """Return Levenshtein distance using memory linear in hypothesis length."""
    previous = list(range(len(hypothesis) + 1))
    for row, expected in enumerate(reference, start=1):
        current = [row]
        for column, actual in enumerate(hypothesis, start=1):
            current.append(min(
                previous[column] + 1,
                current[column - 1] + 1,
                previous[column - 1] + (expected != actual),
            ))
        previous = current
    return previous[-1]


def phrase_present(tokens: list[str], phrase: list[str]) -> bool:
    return any(tokens[index:index + len(phrase)] == phrase
               for index in range(len(tokens) - len(phrase) + 1))


def critical_counts(value: str, reference: list[str], hypothesis: list[str],
                    row_number: int, field: str) -> tuple[int, int]:
    phrases = [normalized_tokens(piece) for piece in value.split("|") if piece.strip()]
    if any(not phrase for phrase in phrases):
        raise ValueError(f"row {row_number}: {field} contains an empty normalized phrase")
    unique_phrases = list(dict.fromkeys(tuple(phrase) for phrase in phrases))
    hits = 0
    for phrase in unique_phrases:
        if not phrase_present(reference, list(phrase)):
            raise ValueError(f"row {row_number}: {field} phrase is absent from reference")
        hits += phrase_present(hypothesis, list(phrase))
    return len(unique_phrases), hits


def read_records(path: Path) -> list[dict]:
    records = []
    with path.open("r", encoding="utf-8-sig", newline="") as source:
        reader = csv.DictReader(source)
        columns = set(reader.fieldnames or [])
        if not REQUIRED_COLUMNS.issubset(columns):
            missing = ", ".join(sorted(REQUIRED_COLUMNS - columns))
            raise ValueError(f"missing CSV columns: {missing}")
        for row_number, row in enumerate(reader, start=2):
            if None in row:
                raise ValueError(f"row {row_number}: too many CSV fields")
            if (row["reference_provenance"] or "").strip().casefold() != "human_verified":
                raise ValueError(
                    f"row {row_number}: reference_provenance must be human_verified; "
                    "provider-generated references require separate proxy analysis"
                )
            if not (row["reference_review_id"] or "").strip():
                raise ValueError(f"row {row_number}: reference_review_id is required")
            language = (row["language"] or "").strip().casefold()
            if not language:
                raise ValueError(f"row {row_number}: language is required")
            reference = normalized_tokens(row["reference"] or "")
            hypothesis = normalized_tokens(row["hypothesis"] or "")
            if not reference:
                raise ValueError(f"row {row_number}: reference must contain a word")
            provider = (row.get("provider") or "unspecified").strip().casefold() or "unspecified"
            name_total, name_hits = critical_counts(
                row.get("critical_names") or "", reference, hypothesis, row_number, "critical_names"
            )
            number_total, number_hits = critical_counts(
                row.get("critical_numbers") or "", reference, hypothesis, row_number, "critical_numbers"
            )
            latency_text = (row.get("latency_ms") or "").strip()
            latency = None
            if latency_text:
                try:
                    latency = float(latency_text)
                except ValueError as error:
                    raise ValueError(f"row {row_number}: latency_ms must be nonnegative") from error
                if not math.isfinite(latency) or latency < 0:
                    raise ValueError(f"row {row_number}: latency_ms must be nonnegative")
            reference_chars = " ".join(reference)
            hypothesis_chars = " ".join(hypothesis)
            records.append({
                "language": language,
                "provider": provider,
                "reference_words": len(reference),
                "word_errors": edit_distance(reference, hypothesis),
                "reference_characters": len(reference_chars),
                "character_errors": edit_distance(reference_chars, hypothesis_chars),
                "empty_hypothesis": not hypothesis,
                "critical_names": name_total,
                "critical_names_hit": name_hits,
                "critical_numbers": number_total,
                "critical_numbers_hit": number_hits,
                "latency_ms": latency,
            })
    if not records:
        raise ValueError("CSV has no labeled transcription rows")
    return records


def summarize(records: list[dict]) -> dict:
    count = len(records)
    reference_words = sum(row["reference_words"] for row in records)
    word_errors = sum(row["word_errors"] for row in records)
    reference_characters = sum(row["reference_characters"] for row in records)
    character_errors = sum(row["character_errors"] for row in records)
    names = sum(row["critical_names"] for row in records)
    name_hits = sum(row["critical_names_hit"] for row in records)
    numbers = sum(row["critical_numbers"] for row in records)
    number_hits = sum(row["critical_numbers_hit"] for row in records)
    latencies = sorted(row["latency_ms"] for row in records if row["latency_ms"] is not None)
    return {
        "samples": count,
        "reference_words": reference_words,
        "word_errors": word_errors,
        "wer": round(word_errors / reference_words, 4),
        "reference_characters": reference_characters,
        "character_errors": character_errors,
        "cer": round(character_errors / reference_characters, 4),
        "empty_hypotheses": sum(row["empty_hypothesis"] for row in records),
        "empty_hypothesis_rate": round(sum(row["empty_hypothesis"] for row in records) / count, 4),
        "critical_names": names,
        "critical_name_hits": name_hits,
        "critical_name_recall": round(name_hits / names, 4) if names else None,
        "critical_numbers": numbers,
        "critical_number_hits": number_hits,
        "critical_number_recall": round(number_hits / numbers, 4) if numbers else None,
        "latency_samples": len(latencies),
        "p95_latency_ms": round(latencies[math.ceil(.95 * len(latencies)) - 1], 2)
        if latencies else None,
    }


def evaluate_csv(path: Path) -> dict:
    records = read_records(path)
    languages = sorted({row["language"] for row in records})
    providers = sorted({row["provider"] for row in records})
    return {
        "metric_definition": "Corpus WER/CER after Unicode NFKC, casefolding, and punctuation removal; CER includes spaces.",
        "reference_basis": "Declared human-verified transcripts; reviewer provenance is not independently verified by this script.",
        "overall": summarize(records),
        "by_language": {
            language: summarize([row for row in records if row["language"] == language])
            for language in languages
        },
        "by_provider": {
            provider: summarize([row for row in records if row["provider"] == provider])
            for provider in providers
        },
        "by_provider_and_language": {
            provider: {
                language: summarize([
                    row for row in records
                    if row["provider"] == provider and row["language"] == language
                ])
                for language in languages
                if any(row["provider"] == provider and row["language"] == language for row in records)
            }
            for provider in providers
        },
    }


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("csv_path", type=Path, help="Local labeled transcription CSV")
    parser.add_argument("--output", type=Path, help="Optional aggregate JSON report path")
    args = parser.parse_args()
    try:
        report = evaluate_csv(args.csv_path)
        output = json.dumps(report, ensure_ascii=False, indent=2) + "\n"
        if args.output:
            args.output.write_text(output, encoding="utf-8")
    except (OSError, UnicodeError, ValueError) as error:
        parser.error(str(error))
    print(output, end="")


if __name__ == "__main__":
    main()
