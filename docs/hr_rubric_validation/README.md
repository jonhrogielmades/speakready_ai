# Human validation of the interview scoring rubric

This protocol prepares suggestion 7. It does **not** count as completed human
validation until a real panel has rated the same anonymized interview answers.
The software cannot recruit experts, verify licenses, or create their judgments.

1. Freeze the application commit, the rubric text and version, the provider and
   prompt configuration, and a set of at least 10 consented, anonymized interview
   answers. Include behavioral, technical, and situational questions. Keep the
   candidate's exact answer and the question together; do not give reviewers AI
   scores or each other's ratings.
2. Recruit 3–5 distinct licensed HR professionals or corporate recruiters.
   Independently check each qualification and retain the signed evaluation or
   consent form securely. Record only pseudonymous IDs and document references
   in `reviewers_template.csv`.
3. Give all reviewers the same rubric and cases. Each reviewer independently
   scores overall, clarity, relevance, grammar, and professionalism from 0–100.
   Score STAR only when the question calls for a behavioral example; leave it
   blank for all reviewers on other cases. Record the frozen rubric version on
   every row of `ratings_template.csv`.
4. Run the analyzer with the completed files:

   ```sh
   python scripts/analyze_hr_rubric_validation.py \
     --roster path/to/reviewers.csv \
     --ratings path/to/ratings.csv \
     --output storage/app/private/evals/hr-rubric-validation.json
   ```

The analyzer rejects an incomplete panel, duplicate ratings, cases not scored by
every reviewer, mixed rubric versions, and invalid scores. It reports pairwise
mean absolute score differences, the proportion of pairs within 10 points,
maximum differences, and cases with overall score ranges above 20 points. These
are descriptive inter-reviewer consistency measures. They do not establish AI
accuracy or authenticate credentials. A researcher must inspect disagreements,
revise the rubric if needed, and validate any revised rubric on a new blinded
case set. Keep signed forms and raw answers out of the repository.
