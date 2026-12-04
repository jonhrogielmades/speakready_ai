#!/usr/bin/env python3
"""Turn a readiness training run into an auditable, Colab-style figure report."""

from __future__ import annotations

import argparse
import hashlib
import json
import sys
from pathlib import Path

import matplotlib

matplotlib.use("Agg")
import matplotlib.pyplot as plt
import numpy as np
import pandas as pd
import sklearn

from train_readiness_models import BANDS, FEATURE_COLUMNS, prepare_dataset


COLORS = ["#ef8354", "#f5b841", "#246bce"]
SHORT_BANDS = ["Developing", "Nearly ready", "Ready"]


def save_figure(path: Path) -> None:
    plt.savefig(path, dpi=180, bbox_inches="tight", facecolor="white")
    plt.close()


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--dataset", type=Path, required=True)
    parser.add_argument("--evaluation", type=Path, required=True)
    parser.add_argument("--question-inventory", type=Path, required=True)
    parser.add_argument("--output", type=Path, required=True)
    args = parser.parse_args()

    output = args.output.resolve()
    figures = output / "figures"
    figures.mkdir(parents=True, exist_ok=True)
    evaluation = args.evaluation.resolve()
    report = json.loads((evaluation / "metrics.json").read_text(encoding="utf-8"))
    metrics = pd.read_csv(evaluation / "results.csv")
    predictions = pd.read_csv(evaluation / "predictions.csv")
    inventory = pd.read_csv(args.question_inventory)
    source = pd.read_csv(args.dataset)
    prepared, label_source, interpretation, group_column = prepare_dataset(args.dataset, None)

    if report["rows"] != len(prepared):
        raise ValueError("Report row count does not match the training CSV")
    if report["label_source"] != label_source or report["label_interpretation"] != interpretation:
        raise ValueError("The training results and source labels disagree")
    if interpretation != "rubric_agreement_not_independent_accuracy":
        raise ValueError("This report layout is for rubric-proxy experiments only; review the independent-label protocol separately")
    for split in ("validation", "test"):
        actual = (predictions["split"] == split).sum()
        if actual != report["split_counts"][split]:
            raise ValueError(f"Prediction row count differs for {split}")

    digest = hashlib.sha256(args.dataset.read_bytes()).hexdigest()
    origin_counts = source["data_origin"].fillna("missing").value_counts().to_dict() if "data_origin" in source else {"unrecorded": len(source)}
    class_counts = prepared["target_band"].value_counts().reindex(BANDS, fill_value=0)
    human_label_count = int(source["human_readiness_band"].notna().sum()) if "human_readiness_band" in source else 0
    audit = {
        "source_csv": str(args.dataset.resolve()),
        "source_sha256": digest,
        "source_rows": int(len(source)),
        "source_columns": list(source.columns),
        "usable_rows": int(len(prepared)),
        "data_origin_counts": {str(k): int(v) for k, v in origin_counts.items()},
        "human_labeled_rows": human_label_count,
        "feature_columns_absent": [k for k in FEATURE_COLUMNS if k not in source.columns],
        "missing_feature_values": {k: int(source[k].isna().sum()) for k in FEATURE_COLUMNS if k in source},
        "unique_record_ids": int(source["record_id"].nunique()) if "record_id" in source else None,
        "duplicate_question_answer_pairs": int(source.duplicated(["question", "answer"]).sum()) if {"question", "answer"}.issubset(source.columns) else None,
        "readiness_band_counts": {k: int(class_counts[k]) for k in BANDS},
        "split_counts": report["split_counts"],
        "split_group_column": group_column,
        "label_source": label_source,
        "interpretation": interpretation,
        "question_datasets_indexed": int((inventory["status"] == "indexed").sum()),
        "question_records_indexed": int(inventory["indexed_rows"].sum()),
        "training_script_seed": 1337,
        "environment": {
            "python": sys.version.split()[0],
            "pandas": pd.__version__,
            "numpy": np.__version__,
            "scikit_learn": sklearn.__version__,
            "matplotlib": matplotlib.__version__,
        },
    }
    (output / "data_audit.json").write_text(json.dumps(audit, indent=2), encoding="utf-8")
    labeled_metrics = metrics.copy()
    labeled_metrics.insert(0, "evaluation_scope", "simulated_rubric_agreement" if interpretation == "rubric_agreement_not_independent_accuracy" else interpretation)
    labeled_metrics.to_csv(output / "model_metrics_labeled.csv", index=False)

    plt.rcParams.update({"font.size": 10, "axes.spines.top": False, "axes.spines.right": False})

    fig, ax = plt.subplots(figsize=(8, 6))
    ax.pie(
        class_counts.values,
        labels=SHORT_BANDS,
        colors=COLORS,
        autopct=lambda p: f"{p:.1f}%",
        startangle=90,
        wedgeprops={"edgecolor": "white", "linewidth": 2},
        textprops={"fontsize": 10},
    )
    ax.set_title("Readiness bands from the scoring rubric\n40,000 simulated answers", pad=18)
    save_figure(figures / "01_readiness_band_pie.png")

    fig, ax = plt.subplots(figsize=(8, 4.5))
    names = ["Training", "Validation", "Test"]
    counts = [report["split_counts"][k] for k in ("training", "validation", "test")]
    bars = ax.bar(names, counts, color=["#246bce", "#6e9dea", "#9fc3ee"], width=0.55)
    for bar, count in zip(bars, counts):
        ax.text(bar.get_x() + bar.get_width() / 2, count + 300, f"{count:,}\n({count / sum(counts):.0%})", ha="center")
    ax.set_ylim(0, max(counts) * 1.18)
    ax.set_ylabel("Answers")
    ax.set_title("Training, validation, and held-out test records")
    save_figure(figures / "02_data_split.png")

    ordered = metrics.sort_values(["test_macro_f1_percent", "test_accuracy_percent"], ascending=True)
    fig, ax = plt.subplots(figsize=(11, 6.7))
    positions = np.arange(len(ordered))
    h = 0.36
    ax.barh(positions - h / 2, ordered["test_accuracy_percent"], h, label="Accuracy", color="#246bce")
    ax.barh(positions + h / 2, ordered["test_macro_f1_percent"], h, label="Macro F1", color="#f5b841")
    ax.set_yticks(positions, ordered["algorithm"])
    ax.set_xlim(0, 112)
    ax.set_xlabel("Agreement with rubric labels (%)   |   Blue: accuracy   Gold: macro F1")
    ax.set_title("Held-out test results on simulated answers")
    for i, row in enumerate(ordered.itertuples()):
        ax.text(row.test_accuracy_percent + 0.5, i - h / 2, f"{row.test_accuracy_percent:.1f}", va="center", fontsize=8)
        ax.text(row.test_macro_f1_percent + 0.5, i + h / 2, f"{row.test_macro_f1_percent:.1f}", va="center", fontsize=8)
    fig.text(0.5, 0.01, "These percentages measure rubric agreement; they are not accuracy against real user ratings.", ha="center", fontsize=9)
    save_figure(figures / "03_model_comparison.png")

    selected = ["Weighted Scoring", "Random Forest", "K-Means", "TF-IDF Similarity"]
    fig, axes = plt.subplots(2, 2, figsize=(12, 10))
    for ax, name in zip(axes.flat, selected):
        matrix = np.asarray(report["algorithms"][name]["test"]["confusion_matrix"])
        ax.imshow(matrix, cmap="Blues", vmin=0, vmax=max(1, matrix.max()))
        for row in range(3):
            for col in range(3):
                value = int(matrix[row, col])
                ax.text(col, row, f"{value:,}", ha="center", va="center", color="white" if value > matrix.max() / 2 else "#14273d", fontsize=11)
        ax.set_xticks(range(3), SHORT_BANDS, rotation=25, ha="right")
        ax.set_yticks(range(3), SHORT_BANDS)
        ax.set_xlabel("Predicted")
        ax.set_ylabel("Rubric label")
        ax.set_title(name)
    fig.suptitle("Confusion matrices on 6,000 held-out simulated answers", fontsize=15)
    fig.tight_layout(rect=[0, 0, 1, 0.96])
    save_figure(figures / "04_confusion_matrices.png")

    class_f1 = np.array([
        [report["algorithms"][name]["test"]["classification_report"][band]["f1-score"] * 100 for band in BANDS]
        for name in metrics["algorithm"]
    ])
    fig, ax = plt.subplots(figsize=(9, 6))
    ax.imshow(class_f1, cmap="YlGnBu", vmin=0, vmax=100, aspect="auto")
    ax.set_xticks(range(3), SHORT_BANDS)
    ax.set_yticks(range(len(metrics)), metrics["algorithm"])
    for row in range(class_f1.shape[0]):
        for col in range(3):
            val = class_f1[row, col]
            ax.text(col, row, f"{val:.1f}%", ha="center", va="center", color="white" if val > 75 else "#14273d")
    ax.set_title("Per-band F1 against rubric labels")
    fig.tight_layout()
    save_figure(figures / "05_per_band_f1.png")

    fig, ax = plt.subplots(figsize=(10, 5.2))
    for band, color in zip(BANDS, COLORS):
        values = prepared.loc[prepared["target_band"] == band, "weighted_rubric_score"]
        ax.hist(values, bins=np.arange(0, 103, 2), alpha=0.72, color=color, label=band)
    for threshold in (60, 80):
        ax.axvline(threshold, color="#283746", linestyle="--", linewidth=1.5)
        ax.text(threshold + 0.7, ax.get_ylim()[1] * 0.85, f"{threshold} threshold", rotation=90, va="top")
    ax.set_xlabel("Weighted rubric score")
    ax.set_ylabel("Answer count")
    ax.set_title("Band labels are determined by the 60 and 80 score cutoffs")
    ax.legend()
    save_figure(figures / "06_score_distribution.png")

    if not inventory.empty:
        inv = inventory.sort_values("indexed_rows")
        fig, ax = plt.subplots(figsize=(11, max(5, len(inv) * 0.48)))
        labels = [name[:48] + ("…" if len(name) > 48 else "") for name in inv["dataset"]]
        bars = ax.barh(labels, inv["indexed_rows"], color="#4c91cc")
        for bar, count in zip(bars, inv["indexed_rows"]):
            ax.text(bar.get_width() + max(1, inv["indexed_rows"].max() * 0.006), bar.get_y() + bar.get_height() / 2, f"{count:,}", va="center", fontsize=8)
        ax.set_xlim(0, inv["indexed_rows"].max() * 1.13)
        ax.set_xlabel("Indexed question/answer records")
        ax.set_title("Question CSVs indexed separately for TF-IDF retrieval")
        save_figure(figures / "07_question_dataset_inventory.png")

    majority_band = class_counts.idxmax()
    test_actual = predictions.loc[predictions["split"] == "test", "actual_band"]
    majority_accuracy = 100 * (test_actual == majority_band).mean()
    by_algorithm = metrics.set_index("algorithm")
    supervised = metrics.loc[metrics["type"] == "supervised_classifier", "test_accuracy_percent"]
    kmeans_row = by_algorithm.loc["K-Means"]
    tfidf_row = by_algorithm.loc["TF-IDF Similarity"]
    table = [
        "| Algorithm | Type | Test accuracy vs rubric | Macro F1 | Macro precision | Macro recall |",
        "| --- | --- | ---: | ---: | ---: | ---: |",
    ]
    for row in metrics.itertuples():
        table.append(
            f"| {row.algorithm} | {row.type.replace('_', ' ')} | {row.test_accuracy_percent:.2f}% | {row.test_macro_f1_percent:.2f}% | {row.test_precision_macro_percent:.2f}% | {row.test_recall_macro_percent:.2f}% |"
        )

    origin_text = ", ".join(f"{key}: {value:,}" for key, value in origin_counts.items())
    md = f"""# SpeakReady readiness model training results

This report was generated from the project's CSV data with Python and scikit-learn. The figures follow a notebook-style sequence: data audit, split, model comparison, error analysis, and question retrieval inventory.

## Scope and interpretation

- Feedback records: **{len(source):,}**; usable for this run: **{len(prepared):,}**.
- Data origin: **{origin_text}**.
- Independently human-rated records: **{human_label_count:,}**.
- Label source: **{label_source}**. The readiness bands were calculated from the same weighted scores used as model inputs.
- Recorded score features: clarity, relevance, grammar, professionalism, and STAR method. The CSV has no `confidence_score`; the trainer leaves that optional feature empty and imputes a constant zero. It does not substitute the overall score.
- Split: **{counts[0]:,} training / {counts[1]:,} validation / {counts[2]:,} held-out test**, seed 1337. The available group field was `{group_column}`.
- The percentages below measure **agreement with rubric-derived labels on simulated answers**. An accuracy percentage against independent, real interview ratings is **unavailable** from these CSVs.

![Readiness band proportions](figures/01_readiness_band_pie.png)

![Training split](figures/02_data_split.png)

## Test metrics

{chr(10).join(table)}

A majority-class predictor that always says “{majority_band}” would agree with **{majority_accuracy:.2f}%** of the held-out rubric labels. Weighted Scoring is a deterministic reference, and K-Means is a cluster method mapped to bands using training labels. TF-IDF Similarity uses nearest text from the training split.

Suggested Results wording: “We evaluated the readiness algorithms on {len(prepared):,} simulated interview answers using a {counts[0]:,}/{counts[1]:,}/{counts[2]:,} training/validation/test split. Labels were generated by the weighted readiness rubric. On the held-out set, supervised classifiers achieved {supervised.min():.2f}%–{supervised.max():.2f}% agreement with those labels; K-Means achieved {kmeans_row['test_accuracy_percent']:.2f}% agreement (macro F1 {kmeans_row['test_macro_f1_percent']:.2f}%) and TF-IDF nearest-text similarity achieved {tfidf_row['test_accuracy_percent']:.2f}% agreement (macro F1 {tfidf_row['test_macro_f1_percent']:.2f}%). These figures assess reproduction of rubric labels on synthetic examples. Independent accuracy against real candidate ratings remains unmeasured.”

![Model comparison](figures/03_model_comparison.png)

![Confusion matrices](figures/04_confusion_matrices.png)

![Per-band F1](figures/05_per_band_f1.png)

![Score distribution](figures/06_score_distribution.png)

## Question and answer retrieval

**{int((inventory['status'] == 'indexed').sum())}** question/answer CSVs were indexed individually, with **{int(inventory['indexed_rows'].sum()):,}** total indexed rows across those files. Some source files may contain the same questions, so this total is a count of file rows rather than unique questions across the project. TF-IDF produces similarity scores for retrieval. No independently judged relevant-question set was provided, so retrieval accuracy and ranking metrics are unavailable.

![Question dataset inventory](figures/07_question_dataset_inventory.png)

## Reproducibility and panel use

The source SHA-256 is `{digest}`. See `data_audit.json`, `model_metrics_labeled.csv`, `model_evaluation/metrics.json`, `model_evaluation/predictions.csv`, and `question_indexes/index_inventory.csv` for the underlying counts and predictions. The source CSV contains **{int(source['record_id'].nunique()) if 'record_id' in source else 'unrecorded'}** unique record IDs; that does not establish independence between generated examples sharing the same template.

For a defensible real-world accuracy claim, collect actual interview responses with an independently assigned `human_readiness_band`, keep all responses from each person/session in a single split, freeze the test set, and report accuracy, macro precision, macro recall, macro F1, and confusion matrix on that set. Keep the simulated rubric agreement results in a separate validation subsection.
"""
    (output / "REPORT.md").write_text(md, encoding="utf-8")
    print(json.dumps({"status": "completed", "report": str(output / "REPORT.md"), "figures": len(list(figures.glob("*.png"))), "data_audit": str(output / "data_audit.json"), "majority_baseline_accuracy_percent": round(majority_accuracy, 3)}, indent=2))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
