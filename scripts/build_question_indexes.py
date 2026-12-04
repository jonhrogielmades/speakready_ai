#!/usr/bin/env python3
"""Build one reproducible TF-IDF retrieval index per curated question CSV."""

from __future__ import annotations

import argparse
import json
from pathlib import Path

import joblib
import pandas as pd
from scipy.sparse import save_npz
from sklearn.feature_extraction.text import TfidfVectorizer


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--input-root", type=Path, required=True)
    parser.add_argument("--output-root", type=Path, required=True)
    args = parser.parse_args()

    input_root = args.input_root.resolve()
    output_root = args.output_root.resolve()
    output_root.mkdir(parents=True, exist_ok=True)
    files = sorted(input_root.glob("*.csv"))
    if not files:
        raise SystemExit(f"No question CSV files found in {input_root}")

    inventory: list[dict[str, object]] = []
    for source in files:
        frame = pd.read_csv(source).fillna("")
        for column in ("source_file", "role", "category", "question", "answer"):
            if column not in frame.columns:
                frame[column] = ""

        texts = (
            frame["question"].astype(str).str.strip()
            + " "
            + frame["answer"].astype(str).str.strip()
        ).str.strip()
        usable = texts.ne("")
        frame = frame.loc[usable].reset_index(drop=True)
        texts = texts.loc[usable].reset_index(drop=True)
        entry: dict[str, object] = {
            "dataset": source.stem,
            "source_csv": str(source),
            "source_rows": int(len(usable)),
            "indexed_rows": int(len(frame)),
            "status": "indexed" if len(frame) else "empty",
        }
        if frame.empty:
            inventory.append(entry)
            continue

        vectorizer = TfidfVectorizer(ngram_range=(1, 2), max_features=20_000)
        matrix = vectorizer.fit_transform(texts)
        destination = output_root / source.stem
        destination.mkdir(parents=True, exist_ok=True)
        joblib.dump(vectorizer, destination / "tfidf_vectorizer.joblib")
        save_npz(destination / "tfidf_matrix.npz", matrix)
        frame[["source_file", "role", "category", "question", "answer"]].to_csv(
            destination / "records.csv", index=False
        )
        entry["vocabulary_features"] = int(matrix.shape[1])
        entry["nonzero_weights"] = int(matrix.nnz)
        entry["output_dir"] = str(destination)
        inventory.append(entry)
        print(f"Indexed {source.name}: {len(frame)} rows, {matrix.shape[1]} features", flush=True)

    pd.DataFrame(inventory).to_csv(output_root / "index_inventory.csv", index=False)
    (output_root / "index_inventory.json").write_text(
        json.dumps(inventory, indent=2), encoding="utf-8"
    )
    print(json.dumps({"datasets": len(files), "indexed": sum(x["status"] == "indexed" for x in inventory), "inventory": str(output_root / "index_inventory.csv")}, indent=2))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
