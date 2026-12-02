<?php

namespace App\Services;

/** Original practice prompts derived from public job competencies, not official exam items. */
final class StructuredInterviewQuestionBank
{
    private const SOURCES = [
        'structure' => [
            'name' => 'U.S. Office of Personnel Management Structured Interview Guide',
            'url' => 'https://www.opm.gov/policy-data-oversight/assessment-and-selection/structured-interviews/guide.pdf',
            'note' => 'Method for job related behavioral and situational questions and answer anchors.',
        ],
        'customer' => [
            'name' => 'TESDA Contact Center Services NC II Training Regulations',
            'url' => 'https://tesda.gov.ph/Downloadables/TRs/TR%20Contact%20Center%20Services%20NC%20II.pdf',
            'note' => 'Philippine customer service, communication, and process competencies.',
        ],
        'software' => [
            'name' => 'U.S. Bureau of Labor Statistics: Software Developers and Testers',
            'url' => 'https://www.bls.gov/ooh/computer-and-information-technology/software-developers.htm',
            'note' => 'Public description of software design, testing, maintenance, and collaboration duties.',
        ],
        'nursing' => [
            'name' => 'U.S. Bureau of Labor Statistics: Registered Nurses',
            'url' => 'https://www.bls.gov/ooh/healthcare/registered-nurses.htm',
            'note' => 'Public description of patient assessment, records, care coordination, and education duties.',
        ],
    ];

    public static function dataset(): array
    {
        $questions = [];
        foreach (self::ROWS as $row) {
            [$industry, $seniority, $type, $question, $guide, $exemplar, $sourceKey] = $row;
            $source = self::SOURCES[$sourceKey];
            $questions[] = [
                'question_text' => $question,
                'type' => $type,
                'difficulty' => match ($seniority) {
                    'entry' => 'Easy',
                    'senior' => 'Hard',
                    default => 'Medium',
                },
                'industry' => $industry,
                'seniority' => $seniority,
                'expected_guide' => $guide,
                'exemplar_answer' => $exemplar,
                'mapped_skills' => array_values(array_filter(array_map('trim', explode(';', $guide)))),
                'source_name' => $source['name'],
                'source_url' => $source['url'],
                'source_type' => 'curated_public_competency_practice',
                'provenance' => 'original_practice_prompt_and_illustrative_answer',
            ];
        }

        return [
            'key' => 'structured_public_competencies',
            'name' => 'Structured Interview Practice Pack',
            'category' => 'Job Interview',
            'country' => 'General',
            'source_type' => 'curated_public_competency_practice',
            'description' => 'Original practice questions and illustrative answers for customer service, software, and nursing roles. TESDA supports Philippine customer service topics; U.S. occupation profiles support software and nursing topics. Questions and answers are not official or HR validated.',
            'sources' => array_values(self::SOURCES),
            'default_skills' => ['Role Knowledge', 'Communication', 'Evidence'],
            'questions' => $questions,
        ];
    }

    /** @var list<array{string, string, string, string, string, string, string}> */
    private const ROWS = [
        // Customer service: entry, mid, and senior; each has behavioral, situational, and technical prompts.
        ['Customer and Sales', 'entry', 'Behavioral', 'Tell me about a time you clarified a customer service request before acting. What happened?', 'Listening; Clarifying; Result', 'A customer asked about a charge. I repeated the amount and date to confirm the issue, checked the account record, and explained the next step. The customer agreed I had understood the concern.', 'customer'],
        ['Customer and Sales', 'entry', 'Situational', 'A customer service caller is upset about an order delay. What would you do first?', 'Empathy; Verification; Next step', 'I would let the customer explain, acknowledge the delay, verify the order details, and state what I can check. I would give a realistic update or escalate under the team procedure.', 'customer'],
        ['Customer and Sales', 'entry', 'Technical', 'How would you document a customer service contact so the next agent can continue the case?', 'Accurate records; Privacy; Handoff', 'I would record the verified issue, relevant account details, actions taken, promises made, and next owner in the approved system. I would avoid unnecessary personal information and check the entry before closing.', 'customer'],
        ['Customer and Sales', 'mid', 'Behavioral', 'Describe a customer service case where a standard script did not answer the concern. How did you resolve it?', 'Judgment; Policy; Outcome', 'I confirmed the underlying issue, checked the policy and account history, then explained the valid options in plain language. I escalated the exception and followed up until the customer had a clear resolution.', 'customer'],
        ['Customer and Sales', 'mid', 'Situational', 'Two customer service cases need urgent attention and only one colleague is available. How would you prioritize them?', 'Triage; Coordination; Communication', 'I would assess deadlines and customer impact, handle the higher risk case first, assign a clear next step for the other, and tell both customers when to expect an update.', 'customer'],
        ['Customer and Sales', 'mid', 'Technical', 'How would you investigate repeated customer service complaints about the same billing error?', 'Pattern analysis; Evidence; Escalation', 'I would compare affected records, note when the error began, reproduce the billing path where permitted, and send a concise evidence summary to the responsible team. I would track cases until the fix is confirmed.', 'customer'],
        ['Customer and Sales', 'senior', 'Behavioral', 'Tell me about a time you improved a customer service process using case data. What changed?', 'Evidence; Leadership; Measured result', 'I grouped repeat complaints by cause, reviewed a sample with agents, and updated the handoff checklist. We then tracked repeat contacts and adjusted the checklist when a gap remained.', 'customer'],
        ['Customer and Sales', 'senior', 'Situational', 'A customer service team has a sudden complaint spike after a policy change. How would you lead the response?', 'Incident triage; Policy clarity; Follow through', 'I would verify the pattern and customer impact, brief agents on an approved interim message, coordinate with the policy owner, and monitor cases until the correction and customer updates are complete.', 'customer'],
        ['Customer and Sales', 'senior', 'Technical', 'What measures would you use to audit the quality of customer service case records?', 'Sampling; Accuracy; Improvement', 'I would sample cases across channels and check issue clarity, verification, actions, ownership, and closure. I would calibrate reviewers on examples and use recurring gaps for targeted coaching.', 'customer'],

        // Software development and testing.
        ['IT and Digital', 'entry', 'Behavioral', 'Tell me about a time you found a software defect in a class, training, or work project. What did you do?', 'Reproduction; Communication; Result', 'I reproduced the failure, recorded the inputs and expected behavior, and shared a small test case. After the fix, I reran the test and documented the outcome.', 'software'],
        ['IT and Digital', 'entry', 'Situational', 'A software feature passes your local test but fails for a teammate. What would you check first?', 'Environment; Reproduction; Collaboration', 'I would compare versions, inputs, configuration, and error messages, then reproduce the teammate’s steps. I would share a minimal failing case before changing code.', 'software'],
        ['IT and Digital', 'entry', 'Technical', 'How would you design a basic software test for a form that accepts an email address?', 'Normal cases; Boundary cases; Expected result', 'I would test a valid address, blank input, malformed input, and a long value against the stated requirements. I would check the error message and confirm no invalid data is saved.', 'software'],
        ['IT and Digital', 'mid', 'Behavioral', 'Describe a software change you made after user feedback conflicted with the original design.', 'User need; Tradeoff; Result', 'I clarified the user task, compared it with the original requirement, and proposed a smaller change with testable acceptance criteria. I checked the revised flow with users and documented the decision.', 'software'],
        ['IT and Digital', 'mid', 'Situational', 'A software release has a late defect affecting one important workflow. How would you decide whether to ship?', 'Impact; Options; Decision record', 'I would reproduce the issue, estimate affected users and workarounds, and discuss rollback or delay with the release owner. I would document the decision and verification plan.', 'software'],
        ['IT and Digital', 'mid', 'Technical', 'How would you isolate a slow software API endpoint before optimizing it?', 'Measurement; Bottleneck; Verification', 'I would measure a representative request, inspect logs and query timing, and compare local and production conditions. I would change one bottleneck at a time and repeat the measurement.', 'software'],
        ['IT and Digital', 'senior', 'Behavioral', 'Tell me about a time you led a software reliability improvement across a team.', 'Leadership; Evidence; Measured result', 'I reviewed incident patterns with the team, prioritized the highest impact failure mode, and added a targeted test and recovery runbook. We tracked recurrence after release and revised the approach where needed.', 'software'],
        ['IT and Digital', 'senior', 'Situational', 'A software architecture decision improves speed but raises maintenance risk. How would you guide the team?', 'Tradeoff; Stakeholders; Decision', 'I would define the performance target, quantify the maintenance cost, and compare a simpler option. I would record the choice, ownership, and a review point after production evidence arrives.', 'software'],
        ['IT and Digital', 'senior', 'Technical', 'How would you plan software tests for a migration that changes stored customer data?', 'Data integrity; Rollback; Monitoring', 'I would test representative and edge records, verify counts and invariants before and after, rehearse rollback, and monitor errors after release. I would protect access to sample data.', 'software'],

        // Registered nursing practice; answers stay at communication and process level, not clinical instructions.
        ['Healthcare', 'entry', 'Behavioral', 'Tell me about a nursing handoff where you caught a missing patient detail. How did you respond?', 'Observation; Escalation; Documentation', 'I confirmed the missing detail against the approved record, asked the responsible clinician to clarify it, and documented the update before the next handoff. I checked that the receiving team understood.', 'nursing'],
        ['Healthcare', 'entry', 'Situational', 'A nursing patient says they do not understand the care plan. What would you do?', 'Listening; Scope; Teach back', 'I would ask which part is unclear, explain within my role using plain language, and ask the patient to repeat the next step. I would involve the responsible clinician for questions beyond my scope.', 'nursing'],
        ['Healthcare', 'entry', 'Technical', 'What information belongs in a concise nursing observation record after a patient assessment?', 'Objective findings; Time; Escalation', 'I would record the time, relevant objective findings, patient statements clearly identified as such, actions taken, and who was notified. I would follow local documentation policy and avoid unsupported conclusions.', 'nursing'],
        ['Healthcare', 'mid', 'Behavioral', 'Describe a nursing situation where several care tasks competed for your attention. How did you prioritize?', 'Risk assessment; Team coordination; Result', 'I reassessed urgency and patient risk, alerted the team to the highest priority need, delegated within scope, and updated patients about delays. I documented the actions and checked the result.', 'nursing'],
        ['Healthcare', 'mid', 'Situational', 'A nursing handoff contains conflicting information from two records. How would you resolve it?', 'Verification; Escalation; Safe handoff', 'I would pause the affected decision, compare the source and timestamps, and contact the responsible clinician or team for clarification. I would document the resolution and hand it over explicitly.', 'nursing'],
        ['Healthcare', 'mid', 'Technical', 'How would you check that a nursing care plan update is reflected in the record and the team handoff?', 'Record review; Communication; Confirmation', 'I would confirm the authorized plan change in the designated record, note its effective time, and tell the receiving team what changed. I would use the local handoff procedure to confirm understanding.', 'nursing'],
        ['Healthcare', 'senior', 'Behavioral', 'Tell me about a nursing documentation issue you helped a team correct. What improved?', 'Root cause; Coaching; Measured result', 'I reviewed examples with the team, found an unclear handoff step, and updated the checklist with staff input. We sampled later records to see whether the missing details decreased.', 'nursing'],
        ['Healthcare', 'senior', 'Situational', 'A nursing unit reports repeated handoff omissions. How would you lead a response?', 'Patient safety; Investigation; Follow through', 'I would protect immediate care by clarifying current cases, then review patterns with staff and the quality team. I would test a targeted handoff change and monitor whether omissions recur.', 'nursing'],
        ['Healthcare', 'senior', 'Technical', 'How would you audit nursing handoff quality without exposing unnecessary patient information?', 'Minimum necessary data; Sampling; Feedback', 'I would define a small sample and check timeliness, required details, ownership, and escalation against local policy. I would share aggregate findings and restrict record access to authorized reviewers.', 'nursing'],
    ];
}
