#!/usr/bin/env python3
"""Train and evaluate the SpeakReady readiness algorithms from a CSV dataset.

The default label is a transparent rubric-derived proxy that mirrors the
current PHP weighted-scoring thresholds.  When an independent label column is
provided, the report treats it as an external outcome instead.
"""

from __future__ import annotations

import argparse
import json
import math
import os
import re
import sys
from pathlib import Path
from typing import Any


try:
    import joblib
    import matplotlib.pyplot as plt
    import numpy as np
    import pandas as pd
    from sklearn.cluster import KMeans
    from sklearn.compose import ColumnTransformer
    from sklearn.impute import SimpleImputer
    from sklearn.linear_model import LogisticRegression
    from sklearn.metrics import (
        accuracy_score,
        balanced_accuracy_score,
        classification_report,
        confusion_matrix,
        f1_score,
        precision_score,
        recall_score,
        silhouette_score,
    )
    from sklearn.model_selection import GroupShuffleSplit
    from sklearn.naive_bayes import GaussianNB
    from sklearn.neighbors import KNeighborsClassifier
    from sklearn.pipeline import Pipeline
    from sklearn.preprocessing import StandardScaler
    from sklearn.ensemble import RandomForestClassifier
    from sklearn.tree import DecisionTreeClassifier
    from sklearn.feature_extraction.text import TfidfVectorizer
    from sklearn.metrics.pairwise import cosine_similarity
except ImportError as exc:  # pragma: no cover - exercised by the CLI
    print(
        json.dumps(
            {
                "status": "missing_dependency",
                "message": "Install requirements-readiness.txt before training.",
                "error": str(exc),
            },
            indent=2,
        ),
        file=sys.stderr,
    )
    raise SystemExit(2)


SEED = 1337
BANDS = ["Developing", "Nearly Ready", "Ready for Simulation"]
FEATURE_COLUMNS = [
    "clarity_score",
    "relevance_score",
    "grammar_score",
    "professionalism_score",
    "confidence_score",
    "star_method_score",
]
WEIGHTED_FIELDS = {
    "clarity_score": 0.25,
    "relevance_score": 0.35,
    "grammar_score": 0.10,
    "professionalism_score": 0.20,
    "star_method_score": 0.10,
}


def normalize_band(value: Any) -> str | None:
    text = str(value or "").strip().lower()
    if not text:
        return None
    if text in {"ready", "ready for simulation", "ready_for_simulation", "2"}:
        return "Ready for Simulation"
    if "nearly" in text or text in {"almost ready", "1"}:
        return "Nearly Ready"
    if "develop" in text or text in {"not ready", "0"}:
        return "Developing"
    return None


def clamp_score(value: Any) -> float:
    try:
        parsed = float(value)
    except (TypeError, ValueError):
        return float("nan")
    if not math.isfinite(parsed):
        return float("nan")
    return max(0.0, min(100.0, parsed))


def weighted_band(frame: pd.DataFrame) -> tuple[pd.Series, pd.Series]:
    weighted_values: list[float] = []
    for _, row in frame.iterrows():
        total = 0.0
        weight_total = 0.0
        for field, weight in WEIGHTED_FIELDS.items():
            value = row.get(field)
            if pd.isna(value) or (field == "star_method_score" and float(value) == 0.0):
                continue
            total += float(value) * weight
            weight_total += weight
        weighted_values.append(total / weight_total if weight_total else 0.0)

    scores = pd.Series(weighted_values, index=frame.index, dtype="float64")
    bands = np.select(
        [scores >= 80.0, scores >= 60.0],
        ["Ready for Simulation", "Nearly Ready"],
        default="Developing",
    )
    return scores, pd.Series(bands, index=frame.index, dtype="object")


def choose_label_column(frame: pd.DataFrame, requested: str | None) -> str | None:
    if requested:
        return requested if requested in frame.columns else None
    for candidate in ("human_readiness_band", "adjudicated_label", "gold_label"):
        if candidate in frame.columns:
            return candidate
    return None


def choose_group_column(frame: pd.DataFrame) -> str | None:
    for candidate in ("user_id", "session_id", "interview_session_id", "record_id", "answer_id"):
        if candidate in frame.columns:
            return candidate
    return None


def prepare_dataset(path: Path, requested_label: str | None) -> tuple[pd.DataFrame, str, str, str | None]:
    frame = pd.read_csv(path)

    if "confidence_score" not in frame.columns:
        frame["confidence_score"] = np.nan

    missing = [field for field in FEATURE_COLUMNS if field not in frame.columns]
    if missing:
        raise ValueError(f"Dataset is missing readiness feature columns: {', '.join(missing)}")

    for field in FEATURE_COLUMNS:
        frame[field] = pd.to_numeric(frame[field], errors="coerce").map(clamp_score)

    before = len(frame)
    frame = frame.dropna(subset=[field for field in FEATURE_COLUMNS if field != "confidence_score"], how="all").copy()
    if frame.empty:
        raise ValueError("The dataset has no usable readiness score rows.")
    dropped_rows = before - len(frame)

    label_column = choose_label_column(frame, requested_label)
    if requested_label and label_column is None:
        raise ValueError(f"Label column not found: {requested_label}")

    weighted_scores, proxy_bands = weighted_band(frame)
    if label_column:
        labels = frame[label_column].map(normalize_band)
        invalid = int(labels.isna().sum())
        if invalid:
            raise ValueError(f"Label column {label_column} contains {invalid} unsupported or blank labels.")
        label_source = f"provided_column:{label_column}"
        synthetic = (
            "data_origin" in frame.columns
            and frame["data_origin"].astype(str).str.contains("simulat|synthetic", case=False, regex=True).any()
        )
        if synthetic:
            label_interpretation = "provided_labels_on_simulated_answers_not_real_world_accuracy"
        elif label_column not in {"human_readiness_band", "adjudicated_label", "gold_label"}:
            label_interpretation = "provided_label_provenance_unverified"
        else:
            label_interpretation = "external_outcome_accuracy_pending_provenance_check"
    else:
        labels = proxy_bands
        label_source = "automatic_weighted_rubric_proxy"
        label_interpretation = "rubric_agreement_not_independent_accuracy"

    frame = frame.reset_index(drop=True)
    frame["weighted_rubric_score"] = weighted_scores.reset_index(drop=True)
    frame["target_band"] = labels.reset_index(drop=True)
    frame["_original_row"] = np.arange(len(frame))
    frame.attrs["dropped_rows"] = dropped_rows

    if len(frame) < 30:
        raise ValueError("At least 30 usable rows are required for a training/evaluation split.")

    group_column = choose_group_column(frame)
    if group_column:
        groups = frame[group_column].astype(str).fillna("missing-group")
    else:
        group_column = "_original_row"
        groups = frame[group_column].astype(str)

    frame["_group"] = groups
    return frame, label_source, label_interpretation, group_column


def split_frame(frame: pd.DataFrame) -> tuple[pd.DataFrame, pd.DataFrame, pd.DataFrame]:
    groups = frame["_group"].to_numpy()
    indices = np.arange(len(frame))
    test_splitter = GroupShuffleSplit(n_splits=1, test_size=0.15, random_state=SEED)
    development_idx, test_idx = next(test_splitter.split(indices, frame["target_band"], groups))

    development = frame.iloc[development_idx].copy()
    test = frame.iloc[test_idx].copy()
    val_splitter = GroupShuffleSplit(n_splits=1, test_size=(0.15 / 0.85), random_state=SEED + 1)
    train_rel, validation_rel = next(
        val_splitter.split(np.arange(len(development)), development["target_band"], development["_group"])
    )
    train = development.iloc[train_rel].copy()
    validation = development.iloc[validation_rel].copy()
    return train, validation, test


def make_pipeline(estimator: Any, scale: bool = True) -> Pipeline:
    steps: list[tuple[str, Any]] = [("imputer", SimpleImputer(strategy="median", keep_empty_features=True))]
    if scale:
        steps.append(("scaler", StandardScaler()))
    steps.append(("model", estimator))
    return Pipeline(steps)


def classification_metrics(y_true: pd.Series, y_pred: Any) -> dict[str, Any]:
    labels = BANDS
    return {
        "examples": int(len(y_true)),
        "accuracy": round(float(accuracy_score(y_true, y_pred)) * 100.0, 3),
        "balanced_accuracy": round(float(balanced_accuracy_score(y_true, y_pred)) * 100.0, 3),
        "precision_macro": round(float(precision_score(y_true, y_pred, labels=labels, average="macro", zero_division=0)) * 100.0, 3),
        "recall_macro": round(float(recall_score(y_true, y_pred, labels=labels, average="macro", zero_division=0)) * 100.0, 3),
        "f1_macro": round(float(f1_score(y_true, y_pred, labels=labels, average="macro", zero_division=0)) * 100.0, 3),
        "confusion_matrix": confusion_matrix(y_true, y_pred, labels=labels).tolist(),
        "classification_report": classification_report(
            y_true,
            y_pred,
            labels=labels,
            target_names=labels,
            output_dict=True,
            zero_division=0,
        ),
    }


def numeric_features(frame: pd.DataFrame) -> pd.DataFrame:
    return frame[FEATURE_COLUMNS].astype(float)


def fit_kmeans(train: pd.DataFrame) -> tuple[Pipeline, dict[int, str]]:
    estimator = make_pipeline(KMeans(n_clusters=3, random_state=SEED, n_init=10), scale=True)
    estimator.fit(numeric_features(train))
    clusters = estimator.predict(numeric_features(train))
    mapping: dict[int, str] = {}
    labels = train["target_band"].to_numpy()
    for cluster in sorted(set(int(value) for value in clusters)):
        members = labels[clusters == cluster]
        mapping[cluster] = str(pd.Series(members).mode().iloc[0]) if len(members) else "Developing"
    return estimator, mapping


def predict_kmeans(estimator: Pipeline, mapping: dict[int, str], frame: pd.DataFrame) -> np.ndarray:
    clusters = estimator.predict(numeric_features(frame))
    return np.array([mapping.get(int(cluster), "Developing") for cluster in clusters], dtype=object)


def fit_tfidf(train: pd.DataFrame) -> TfidfVectorizer | None:
    if "answer" not in train.columns and "question" not in train.columns:
        return None
    vectorizer = TfidfVectorizer(ngram_range=(1, 2), min_df=1, max_features=10000)
    vectorizer.fit(text_series(train))
    return vectorizer


def text_series(frame: pd.DataFrame) -> pd.Series:
    question = frame["question"].fillna("").astype(str) if "question" in frame.columns else pd.Series("", index=frame.index)
    answer = frame["answer"].fillna("").astype(str) if "answer" in frame.columns else pd.Series("", index=frame.index)
    return (question + " " + answer).str.strip()


def predict_tfidf(vectorizer: TfidfVectorizer, train: pd.DataFrame, target: pd.DataFrame) -> np.ndarray:
    train_vectors = vectorizer.transform(text_series(train))
    target_vectors = vectorizer.transform(text_series(target))
    nearest_indices: list[np.ndarray] = []
    chunk_size = 128
    for start in range(0, target_vectors.shape[0], chunk_size):
        stop = min(start + chunk_size, target_vectors.shape[0])
        similarities = cosine_similarity(
            target_vectors[start:stop],
            train_vectors,
            dense_output=True,
        )
        nearest_indices.append(np.asarray(similarities.argmax(axis=1)).ravel())
    nearest = np.concatenate(nearest_indices) if nearest_indices else np.array([], dtype=int)
    return train.iloc[nearest]["target_band"].to_numpy()


def evaluate_algorithm(
    name: str,
    predictor: Any,
    train: pd.DataFrame,
    validation: pd.DataFrame,
    test: pd.DataFrame,
) -> tuple[dict[str, Any], dict[str, Any], dict[str, Any]]:
    validation_prediction = predictor(validation)
    test_prediction = predictor(test)
    return (
        classification_metrics(validation["target_band"], validation_prediction),
        classification_metrics(test["target_band"], test_prediction),
        {"validation": validation_prediction.tolist(), "test": test_prediction.tolist()},
    )


def save_chart(results: dict[str, dict[str, Any]], output_dir: Path, metric: str, filename: str, title: str) -> None:
    names = list(results.keys())
    values = [float(results[name]["test"][metric]) for name in names]
    plt.figure(figsize=(11, 6))
    bars = plt.bar(names, values, color="#2563eb")
    plt.ylim(0, 110)
    plt.ylabel("Percent")
    plt.title(title, pad=18)
    plt.xticks(rotation=25, ha="right")
    for bar, value in zip(bars, values):
        plt.text(bar.get_x() + bar.get_width() / 2, value + 1, f"{value:.1f}%", ha="center", va="bottom", fontsize=9)
    plt.tight_layout(rect=[0, 0, 1, 0.95])
    plt.savefig(output_dir / filename, dpi=180)
    plt.close()


def save_confusion_chart(best_name: str, metrics: dict[str, Any], output_dir: Path) -> None:
    matrix = np.asarray(metrics[best_name]["test"]["confusion_matrix"])
    plt.figure(figsize=(7, 6))
    plt.imshow(matrix, interpolation="nearest", cmap="Blues")
    plt.title(f"Confusion Matrix - {best_name}")
    plt.colorbar()
    tick_marks = np.arange(len(BANDS))
    plt.xticks(tick_marks, BANDS, rotation=25, ha="right")
    plt.yticks(tick_marks, BANDS)
    threshold = matrix.max() / 2.0 if matrix.size else 0
    for row in range(matrix.shape[0]):
        for col in range(matrix.shape[1]):
            plt.text(col, row, int(matrix[row, col]), ha="center", va="center", color="white" if matrix[row, col] > threshold else "black")
    plt.ylabel("Actual")
    plt.xlabel("Predicted")
    plt.tight_layout()
    plt.savefig(output_dir / "confusion_matrix.png", dpi=180)
    plt.close()


def main() -> int:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--input", required=True, help="Input CSV path")
    parser.add_argument("--output", required=True, help="Output directory")
    parser.add_argument("--label-column", default="", help="Independent readiness-band column, if available")
    parser.add_argument("--limit", type=int, default=0, help="Optional maximum number of rows for a quick smoke test")
    args = parser.parse_args()

    input_path = Path(args.input).resolve()
    output_dir = Path(args.output).resolve()
    output_dir.mkdir(parents=True, exist_ok=True)
    models_dir = output_dir / "models"
    models_dir.mkdir(parents=True, exist_ok=True)

    frame, label_source, label_interpretation, group_column = prepare_dataset(input_path, args.label_column or None)
    if args.limit > 0:
        frame = frame.head(args.limit).copy()
        frame.attrs["dropped_rows"] = int(frame.attrs.get("dropped_rows", 0))
    train, validation, test = split_frame(frame)
    X_train = numeric_features(train)

    model_factories = {
        "Decision Tree": make_pipeline(DecisionTreeClassifier(max_depth=4, min_samples_leaf=2, random_state=SEED), scale=False),
        "Naive Bayes": make_pipeline(GaussianNB(), scale=True),
        "Logistic Regression": make_pipeline(LogisticRegression(max_iter=1000, class_weight="balanced", random_state=SEED), scale=True),
        "KNN": make_pipeline(KNeighborsClassifier(n_neighbors=5, weights="distance"), scale=True),
        "Random Forest": make_pipeline(RandomForestClassifier(n_estimators=200, max_depth=8, min_samples_leaf=2, class_weight="balanced", random_state=SEED, n_jobs=-1), scale=False),
    }

    results: dict[str, dict[str, Any]] = {}
    predictions: dict[str, dict[str, list[str]]] = {}

    weighted_validation = weighted_band(validation)[1].to_numpy()
    weighted_test = weighted_band(test)[1].to_numpy()
    results["Weighted Scoring"] = {
        "validation": classification_metrics(validation["target_band"], weighted_validation),
        "test": classification_metrics(test["target_band"], weighted_test),
        "type": "deterministic_baseline",
    }
    predictions["Weighted Scoring"] = {"validation": weighted_validation.tolist(), "test": weighted_test.tolist()}

    for name, model in model_factories.items():
        model.fit(X_train, train["target_band"])
        validation_prediction = model.predict(numeric_features(validation))
        test_prediction = model.predict(numeric_features(test))
        results[name] = {
            "validation": classification_metrics(validation["target_band"], validation_prediction),
            "test": classification_metrics(test["target_band"], test_prediction),
            "type": "supervised_classifier",
        }
        predictions[name] = {"validation": validation_prediction.tolist(), "test": test_prediction.tolist()}
        model_filename = re.sub(r"[^a-z0-9]+", "_", name.lower()).strip("_") + ".joblib"
        joblib.dump(model, models_dir / model_filename)

    kmeans, kmeans_mapping = fit_kmeans(train)
    kmeans_validation = predict_kmeans(kmeans, kmeans_mapping, validation)
    kmeans_test = predict_kmeans(kmeans, kmeans_mapping, test)
    kmeans_metrics = {
        "validation": classification_metrics(validation["target_band"], kmeans_validation),
        "test": classification_metrics(test["target_band"], kmeans_test),
        "type": "cluster_with_train_only_label_mapping",
        "cluster_to_band": {str(key): value for key, value in kmeans_mapping.items()},
    }
    for split_name, split_frame_value, split_prediction in (("validation", validation, kmeans_validation), ("test", test, kmeans_test)):
        scaled_values = kmeans.named_steps["scaler"].transform(kmeans.named_steps["imputer"].transform(numeric_features(split_frame_value)))
        raw_clusters = kmeans.named_steps["model"].predict(scaled_values)
        if len(set(int(value) for value in raw_clusters)) > 1:
            kmeans_metrics[split_name]["silhouette_score"] = round(float(silhouette_score(scaled_values, raw_clusters)), 6)
    results["K-Means"] = kmeans_metrics
    predictions["K-Means"] = {"validation": kmeans_validation.tolist(), "test": kmeans_test.tolist()}
    joblib.dump({"pipeline": kmeans, "cluster_to_band": kmeans_mapping}, models_dir / "k_means.joblib")

    vectorizer = fit_tfidf(train)
    if vectorizer is not None:
        tfidf_validation = predict_tfidf(vectorizer, train, validation)
        tfidf_test = predict_tfidf(vectorizer, train, test)
        results["TF-IDF Similarity"] = {
            "validation": classification_metrics(validation["target_band"], tfidf_validation),
            "test": classification_metrics(test["target_band"], tfidf_test),
            "type": "nearest_text_similarity_proxy",
        }
        predictions["TF-IDF Similarity"] = {"validation": tfidf_validation.tolist(), "test": tfidf_test.tolist()}
        joblib.dump(vectorizer, models_dir / "tfidf_vectorizer.joblib")

    validation_ranking = sorted(
        results.items(),
        key=lambda item: (item[1]["validation"]["f1_macro"], item[1]["validation"]["accuracy"]),
        reverse=True,
    )
    best_name = validation_ranking[0][0]
    chart_scope = "Independent-label test" if label_interpretation == "external_outcome_accuracy_pending_provenance_check" else "Rubric-label test"
    save_chart(results, output_dir, "accuracy", "algorithm_accuracy.png", f"{chart_scope} Accuracy / Agreement")
    save_chart(results, output_dir, "f1_macro", "algorithm_macro_f1.png", f"{chart_scope} Macro-F1")
    save_confusion_chart(best_name, results, output_dir)

    prediction_rows: list[dict[str, Any]] = []
    for split_name, split_frame_value in (("validation", validation), ("test", test)):
        for position, (_, row) in enumerate(split_frame_value.iterrows()):
            item: dict[str, Any] = {
                "split": split_name,
                "row_id": int(row["_original_row"]),
                "actual_band": row["target_band"],
            }
            for algorithm_name, values in predictions.items():
                item[algorithm_name] = values[split_name][position]
            prediction_rows.append(item)
    pd.DataFrame(prediction_rows).to_csv(output_dir / "predictions.csv", index=False)

    serializable_results = results
    report = {
        "status": "completed",
        "input": str(input_path),
        "output": str(output_dir),
        "label_source": label_source,
        "label_interpretation": label_interpretation,
        "warning": (
            "These results are rubric agreement on simulated answers, not independent human accuracy."
            if label_interpretation == "rubric_agreement_not_independent_accuracy"
            else "A label column was supplied. Verify that its ratings are independent and that the answers represent the target population before making a real-world accuracy claim."
        ),
        "rows": int(len(frame)),
        "dropped_rows": int(frame.attrs.get("dropped_rows", 0)),
        "group_column": group_column,
        "split_counts": {
            "training": int(len(train)),
            "validation": int(len(validation)),
            "test": int(len(test)),
        },
        "bands": {str(key): int(value) for key, value in frame["target_band"].value_counts().to_dict().items()},
        "selected_algorithm_by_validation_macro_f1": best_name,
        "algorithms": serializable_results,
    }
    with open(output_dir / "metrics.json", "w", encoding="utf-8") as handle:
        json.dump(report, handle, ensure_ascii=False, indent=2)
    pd.DataFrame(
        [
            {
                "algorithm": name,
                "type": values["type"],
                "validation_accuracy_percent": values["validation"]["accuracy"],
                "validation_macro_f1_percent": values["validation"]["f1_macro"],
                "test_accuracy_percent": values["test"]["accuracy"],
                "test_macro_f1_percent": values["test"]["f1_macro"],
                "test_precision_macro_percent": values["test"]["precision_macro"],
                "test_recall_macro_percent": values["test"]["recall_macro"],
            }
            for name, values in results.items()
        ]
    ).to_csv(output_dir / "results.csv", index=False)

    print(json.dumps({
        "status": "completed",
        "label_source": label_source,
        "label_interpretation": label_interpretation,
        "training_examples": len(train),
        "validation_examples": len(validation),
        "test_examples": len(test),
        "best_algorithm": best_name,
        "best_test_accuracy_percent": results[best_name]["test"]["accuracy"],
        "metrics": str(output_dir / "metrics.json"),
        "results": str(output_dir / "results.csv"),
        "charts": [
            str(output_dir / "algorithm_accuracy.png"),
            str(output_dir / "algorithm_macro_f1.png"),
            str(output_dir / "confusion_matrix.png"),
        ],
    }, indent=2))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
