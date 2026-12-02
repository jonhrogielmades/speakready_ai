# Structured interview practice bank

The `structured_public_competencies` pack contains 27 original practice questions: one behavioral, one situational, and one technical question for each entry, mid, and senior level in customer service, software, and nursing. Every question has an expected-answer guide, an illustrative answer, a public role source URL, industry, and seniority. It appears in **Admin → Question Bank → Interview Question Sources** and can be imported without duplicating an existing question. The same questions are available to local interview selection without importing them first.

## Provenance

- The [U.S. Office of Personnel Management Structured Interview Guide](https://www.opm.gov/policy-data-oversight/assessment-and-selection/structured-interviews/guide.pdf) informs question structure and answer anchors.
- [TESDA Contact Center Services NC II](https://tesda.gov.ph/Downloadables/TRs/TR%20Contact%20Center%20Services%20NC%20II.pdf) supports Philippine customer service competencies. The [U.S. Bureau of Labor Statistics software role profile](https://www.bls.gov/ooh/computer-and-information-technology/software-developers.htm) and [registered nurse role profile](https://www.bls.gov/ooh/healthcare/registered-nurses.htm) support general duties for those roles; they are not Philippine practice standards.
- The linked documents did not publish these exact questions or answers. SpeakReady wrote them as practice material. An illustrative answer is an example of useful evidence, not a claim that there is only one correct response or an official HR answer.
- The separate private imported archive remains available for breadth. Its individual records have not been independently reviewed, so it is labeled as an imported archive and ranked below the structured pack. A source link on an archive record is not proof that its wording or exemplar came from that source.

## Editorial review before expanding the pack

For each proposed question, check that the linked source supports the role competency, that the question is appropriate to the tagged industry and seniority, that the exemplar responds to the prompt without invented claims or unsafe instructions, and that wording is original. Record the reviewer, review date, source URL, and any revision in the content review log. Do not mark an imported archive item as curated solely because it has a URL. The HR scoring-rubric validation in suggestion 7 is a separate study and is still pending.

## Quick check

Run `php artisan test --filter=StructuredInterviewQuestionBankTest` and `php artisan test --filter=QuestionBankCatalogTest`. In the admin Question Bank, open **Interview Question Sources**, inspect **Structured Interview Practice Pack**, and import it. Filter the bank by industry and seniority, then check that the source and illustrative answer appear on the question detail. Repeat the import to confirm it skips duplicates.
