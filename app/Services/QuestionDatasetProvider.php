<?php

namespace App\Services;

use App\Models\Category;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class QuestionDatasetProvider
{
 private const STORAGE_DATASET_MAP = [
 'ph_job_interview' => 'ph_job_interview',
 'ph_job_interview_expanded' => 'ph_job_interview',
 'general_interview_official' => 'ph_job_interview',
 'candidate_questions' => 'ph_job_interview',
 'ph_bpo_communication' => 'ph_bpo_communication',
 ];

 private const PH_COMMON_TARGET_POSITIONS = [
 ['label' => 'Customer Service Representative', 'aliases' => ['customer service representative']],
 ['label' => 'Call Center Agent', 'aliases' => ['call center agent']],
 ['label' => 'Customer Service Agent', 'aliases' => ['customer service agent']],
 ['label' => 'Administrative Assistant', 'aliases' => ['administrative assistant']],
 ['label' => 'Executive Assistant', 'aliases' => ['executive assistant']],
 ['label' => 'Receptionist', 'aliases' => ['receptionist']],
 ['label' => 'Office Manager', 'aliases' => ['office manager']],
 ['label' => 'Sales Manager', 'aliases' => ['sales manager']],
 ['label' => 'Marketing Associate', 'aliases' => ['marketing associate']],
 ['label' => 'Digital Marketing Analyst', 'aliases' => ['digital marketing analyst']],
 ['label' => 'Nurse', 'aliases' => ['nurse']],
 ['label' => 'Medical Assistant', 'aliases' => ['medical assistant']],
 ['label' => 'Home Health Aide', 'aliases' => ['home health aide']],
 ['label' => 'Software Engineer', 'aliases' => ['software engineer']],
 ['label' => 'Web Developer', 'aliases' => ['web developer']],
 ['label' => 'Technical Support Engineer', 'aliases' => ['technical support engineer']],
 ['label' => 'Data Analyst', 'aliases' => ['data analyst']],
 ['label' => 'Business Analyst', 'aliases' => ['business analyst']],
 ['label' => 'QA Analyst', 'aliases' => ['qa analyst', 'quality assurance']],
 ['label' => 'Operations Manager', 'aliases' => ['operations manager']],
 ];

 private static?array $storageQuestionBank = null;
 private static?object $storageQuestionBankDisk = null;
 private static?array $datasetCache = null;

 public static function all(): array
 {
 if (self::$datasetCache !== null && ! app()->runningUnitTests()) {
 return self::$datasetCache;
 }

 $datasets = self::mergeStorageQuestionBank([
 'ph_job_interview' => [
 'key' => 'ph_job_interview',
 'name' => 'Job Interview Questions',
 'category' => 'Job Interview',
 'country' => 'Philippines',
 'source_type' => 'career_question_bank',
 'description' => 'General practice prompts, a source-linked structured starter pack, and an imported private archive. Archive records require individual review before they are treated as authoritative.',
 'sources' => [
 [
 'name' => 'Michael Page Career Advice',
 'url' => 'https://www.michaelpage.com.ph/advice/career-advice/interview/common-job-interview-questions',
 'note' => 'General interview questions and sample-answer guidance for candidates.',
 ],
 [
 'name' => 'Bossjob Career Advice',
 'url' => 'https://bossjob.ph/blog/job-search-tips/5623/interview-questions/',
 'note' => 'Common and industry-specific interview questions for Filipino job seekers.',
 ],
 ],
 'default_skills' => ['Communication', 'Role Fit', 'Self Awareness', 'STAR Method'],
 'questions' => [
 [
 'question_text' => 'Tell me about yourself and why this role in your Southern Leyte or Philippine context fits your next step.',
 'type' => 'Personal',
 'difficulty' => 'Easy',
 'expected_guide' => 'Summarize relevant background, key skills, one concrete achievement, and why the role fits your next step.',
 'mapped_skills' => ['Self Introduction', 'Communication', 'Role Fit'],
 ],
 [
 'question_text' => 'Why should a employer hire you for this role?',
 'type' => 'Behavioral',
 'difficulty' => 'Medium',
 'expected_guide' => 'Connect role requirements to specific experience, strengths, measurable results, and motivation for the company.',
 'mapped_skills' => ['Role Fit', 'Persuasion', 'Evidence'],
 ],
 [
 'question_text' => 'What is your greatest strength?',
 'type' => 'Personal',
 'difficulty' => 'Easy',
 'expected_guide' => 'Name one relevant strength, support it with a specific example, and tie it to the target role.',
 'mapped_skills' => ['Self Awareness', 'Evidence', 'Role Fit'],
 ],
 [
 'question_text' => 'What is your greatest weakness?',
 'type' => 'Personal',
 'difficulty' => 'Medium',
 'expected_guide' => 'Share a real but manageable weakness, explain concrete improvement actions, and show learning or progress.',
 'mapped_skills' => ['Self Awareness', 'Growth Mindset', 'Professionalism'],
 ],
 [
 'question_text' => 'Can you describe a challenge you faced at work, school, training, or internship and how you solved it?',
 'type' => 'Behavioral',
 'difficulty' => 'Medium',
 'expected_guide' => 'Use STAR: situation, task, action, result. Include ownership, decision-making, and measurable impact.',
  'exemplar_answer' => 'During a team project, our deadline moved forward. I was responsible for the handoff, so I reorganized the tasks and checked progress with each teammate. We delivered the work on time and documented the process for the next project.',
 'mapped_skills' => ['Problem Solving', 'STAR Method', 'Impact'],
 ],
 [
 'question_text' => 'Where do you see yourself in five years, and how does this fit your Southern Leyte or Philippine career path?',
 'type' => 'Personal',
 'difficulty' => 'Medium',
 'expected_guide' => 'Show realistic career direction, growth mindset, and alignment with the role and organization.',
 'mapped_skills' => ['Career Planning', 'Role Fit', 'Commitment'],
 ],
 [
 'question_text' => 'Why did you leave your previous job, and what are you looking for in your next workplace?',
 'type' => 'Situational',
 'difficulty' => 'Medium',
 'expected_guide' => 'Keep the answer professional, forward-looking, and focused on growth or better alignment.',
 'mapped_skills' => ['Professionalism', 'Communication', 'Judgment'],
 ],
 [
 'question_text' => 'Give an example of how you acted like a team player.',
 'type' => 'Behavioral',
 'difficulty' => 'Medium',
 'expected_guide' => 'Describe team context, your contribution, collaboration habits, and the outcome.',
 'mapped_skills' => ['Teamwork', 'Communication', 'STAR Method'],
 ],
 [
 'question_text' => 'What work setup helps you do your best work: onsite, hybrid, remote, shifting, or regular hours?',
 'type' => 'Personal',
 'difficulty' => 'Easy',
 'expected_guide' => 'Describe preferred working conditions honestly while matching realistic traits of the target workplace.',
 'mapped_skills' => ['Self Awareness', 'Culture Fit', 'Communication'],
 ],
 ],
 ],
 'ph_bpo_communication' => [
 'key' => 'ph_bpo_communication',
 'name' => 'BPO and Communication',
 'category' => 'BPO / Customer Support',
 'country' => 'Philippines',
 'source_type' => 'competency_source',
 'description' => 'Communication and customer-contact prompts grounded in BPO interview guidance and TESDA competency standards.',
 'sources' => [
 [
 'name' => 'Bossjob Career Advice',
 'url' => 'https://bossjob.ph/blog/job-search-tips/5623/interview-questions/',
 'note' => 'Includes BPO and customer-facing interview questions for local job seekers.',
 ],
 [
 'name' => 'TESDA Contact Center Services NC II Training Regulation',
 'url' => 'https://www.tesda.gov.ph/Downloadables/TR%20Contact%20Center%20Services%20NC%20II.pdf',
 'note' => 'Official competency basis for communication, listening, customer service, and oral English performance.',
 ],
 [
 'name' => 'TESDA Assessment and Certification FAQ',
 'url' => 'https://www.tesda.gov.ph/About/Tesda/127',
 'note' => 'Official basis for assessment methods such as interview, oral questioning, and demonstration.',
 ],
 ],
 'default_skills' => ['Clarity', 'Listening', 'Customer Service', 'Professionalism'],
 'questions' => [
 [
 'question_text' => 'How do you handle irate customers in a BPO or customer-support setting?',
 'type' => 'Situational',
 'difficulty' => 'Medium',
 'expected_guide' => 'Show empathy, active listening, calm tone, policy awareness, and a clear resolution path.',
  'industry' => 'Customer and Sales',
  'seniority' => 'entry',
  'exemplar_answer' => 'I would first listen without interrupting, confirm the customer’s concern, and check the relevant policy. I would explain the available options clearly, resolve what I can, and escalate anything outside my authority while keeping the customer updated.',
 'mapped_skills' => ['Customer Service', 'Emotional Control', 'Problem Solving'],
 ],
 [
 'question_text' => 'Tell me about a time you had to explain something clearly to a confused customer or teammate.',
 'type' => 'Behavioral',
 'difficulty' => 'Medium',
 'expected_guide' => 'Use a specific example showing clarity, conciseness, audience awareness, and confirmation of understanding.',
 'mapped_skills' => ['Clarity', 'Conciseness', 'Listening'],
 ],
 [
 'question_text' => 'How do you confirm that you understood a customer concern before giving a solution?',
 'type' => 'Situational',
 'difficulty' => 'Easy',
 'expected_guide' => 'Mention paraphrasing, clarifying questions, checking details, and confirming next steps.',
 'mapped_skills' => ['Active Listening', 'Customer Service', 'Accuracy'],
 ],
 [
 'question_text' => 'Describe a time you followed a procedure while still making the customer feel heard.',
 'type' => 'Behavioral',
 'difficulty' => 'Medium',
 'expected_guide' => 'Balance compliance with empathy; include the procedure, communication approach, and result.',
 'mapped_skills' => ['Process Discipline', 'Empathy', 'Professionalism'],
 ],
 [
 'question_text' => 'How do you adapt your communication style for local or international customers with different backgrounds?',
 'type' => 'Situational',
 'difficulty' => 'Hard',
 'expected_guide' => 'Discuss audience awareness, plain language, tone, pacing, and cultural sensitivity.',
 'mapped_skills' => ['Audience Awareness', 'Adaptability', 'Cross-Cultural Communication'],
 ],
 ],
 ],
 ]);

 $structured = StructuredInterviewQuestionBank::dataset();
 $datasets['ph_job_interview']['questions'] = self::uniqueQuestionRows(array_merge(
 $structured['questions'],
 $datasets['ph_job_interview']['questions']
 ));
 $datasets['ph_job_interview']['sources'] = array_merge(
 $datasets['ph_job_interview']['sources'],
 $structured['sources']
 );
 $datasets[$structured['key']] = $structured;

 if (! app()->runningUnitTests()) {
 self::$datasetCache = $datasets;
 }

 return $datasets;
 }

 public static function targetPositionOptionGroups(?array $datasets = null): array
 {
 if ($datasets === null && ! app()->runningUnitTests()) {
 return self::mergeConfiguredTargetPositionGroups(self::cachedTargetPositionOptionGroups());
 }

 $datasets??= self::all();

 return self::mergeConfiguredTargetPositionGroups(self::targetPositionOptionGroupsFromDatasets($datasets));
 }

 private static function mergeConfiguredTargetPositionGroups(array $datasetGroups): array
 {
 $groups = [];
 $seen = [];

 foreach ((array) config('speakready_scope.job_positions', []) as $category => $positions) {
  $category = trim((string) $category);
  if ($category === '') {
   continue;
  }

  foreach ((array) $positions as $position) {
   $role = self::cleanTargetRoleOption((string) $position);
   $key = self::targetRoleDedupeKey($role);
   if ($key === '' || isset($seen[$key])) {
    continue;
   }

   $groups[$category][] = $role;
   $seen[$key] = true;
  }
 }

 foreach ($datasetGroups as $positions) {
  foreach ((array) $positions as $position) {
   $role = self::cleanTargetRoleOption((string) $position);
   $key = self::targetRoleDedupeKey($role);
   if ($key === '' || isset($seen[$key])) {
    continue;
   }

   $category = app(JobPositionCategoryService::class)->categoryFor($role)
    ?? JobPositionCategoryService::OTHER_CATEGORY;
   $groups[$category][] = $role;
   $seen[$key] = true;
  }
 }

 return $groups;
 }

 private static function cachedTargetPositionOptionGroups(): array
 {
 return Cache::remember('question_dataset_target_position_option_groups_v3', now()->addHours(12), function (): array {
 $groups = self::fastTargetPositionOptionGroups();

 return $groups!== []? $groups: self::targetPositionOptionGroupsFromDatasets(self::all());
 });
 }

 private static function fastTargetPositionOptionGroups(): array
 {
 $positions = collect(self::PH_COMMON_TARGET_POSITIONS)
 ->pluck('label')
 ->map(fn ($position): string => self::cleanTargetRoleOption($position))
 ->filter()
 ->unique(fn (string $position): string => self::targetRoleDedupeKey($position))
 ->values()
 ->all();

 return $positions === []? []: [$positions];
 }

 private static function targetPositionOptionGroupsFromDatasets(array $datasets): array
 {
 $roleCounts = [];

 foreach ($datasets as $dataset) {
 foreach (($dataset['questions']?? []) as $question) {
 if (! is_array($question)) {
 continue;
 }

 foreach (self::questionTargetRoles($question) as $role) {
 $key = self::targetRoleDedupeKey($role);
 if ($key === '') {
 continue;
 }

 $roleCounts[$key]??= [
 'label' => $role,
 'count' => 0,
 ];
 $roleCounts[$key]['count']++;
 }
 }
 }

 uasort($roleCounts, function (array $left, array $right): int {
 if ($left['count'] === $right['count']) {
 return strcasecmp($left['label'], $right['label']);
 }

 return $right['count'] <=> $left['count'];
 });

 $positions = collect($roleCounts)
 ->pluck('label')
 ->values()
 ->all();

 if ($positions === []) {
 return self::fallbackTargetPositionOptionGroups();
 }

 return [
 self::commonPhilippinesTargetPositions($roleCounts),
 ];
 }

 public static function targetPositionExamples(int $limit = 3,?array $groups = null): string
 {
 $positions = collect($groups?? self::targetPositionOptionGroups())
 ->flatMap(fn ($positions) => is_array($positions)? $positions: [$positions])
 ->map(fn ($position): string => self::cleanTargetRoleOption($position))
 ->filter()
 ->unique(fn (string $position): string => self::targetRoleDedupeKey($position))
 ->take(max(1, $limit))
 ->values()
 ->all();

 if ($positions === []) {
 return 'HR Specialist, Software Engineer, or Data Scientist';
 }

 if (count($positions) === 1) {
 return $positions[0];
 }

 $last = array_pop($positions);

 return implode(', ', $positions).', or '.$last;
 }

 private static function commonPhilippinesTargetPositions(array $roleCounts): array
 {
 $selected = [];
 $used = [];

 foreach (self::PH_COMMON_TARGET_POSITIONS as $position) {
 foreach ($position['aliases'] as $alias) {
 $key = self::targetRoleDedupeKey($alias);
 if ($key === '' || ! isset($roleCounts[$key]) || isset($used[$key])) {
 continue;
 }

 $selected[] = $position['label'];
 $used[$key] = true;
 break;
 }
 }

 return array_slice($selected, 0, count(self::PH_COMMON_TARGET_POSITIONS));
 }

 private static function fallbackTargetPositionOptionGroups(): array
 {
 $configuredPositions = collect(config('speakready_scope.job_positions', []))
 ->flatMap(fn ($positions) => is_array($positions)? $positions: [$positions])
 ->map(fn ($position): string => self::cleanTargetRoleOption($position))
 ->filter()
 ->unique(fn (string $position): string => self::targetRoleDedupeKey($position))
 ->take(count(self::PH_COMMON_TARGET_POSITIONS))
 ->values()
 ->all();

 return [
 $configuredPositions,
 ];
 }

 private static function questionTargetRoles(array $question): array
 {
 $roles = [];

 foreach (['archive_roles', 'target_roles', 'roles'] as $key) {
 foreach (self::targetRoleValues($question[$key]?? []) as $role) {
 $roles[] = $role;
 }
 }

 foreach (['role', 'target_role', 'position', 'target_position'] as $key) {
 foreach (self::targetRoleValues($question[$key]?? null) as $role) {
 $roles[] = $role;
 }
 }

 return collect($roles)
 ->map(fn ($role): string => self::cleanTargetRoleOption($role))
 ->filter(fn (string $role): bool => self::isUsableTargetRole($role))
 ->unique(fn (string $role): string => self::targetRoleDedupeKey($role))
 ->values()
 ->all();
 }

 private static function targetRoleValues(mixed $value): array
 {
 if (is_string($value)) {
 return preg_split('/\s*[;,]\s*/u', $value)?: [];
 }

 if (is_array($value)) {
 return $value;
 }

 return [];
 }

 private static function cleanTargetRoleOption(mixed $role): string
 {
 $role = trim((string) $role);
 $role = preg_replace('/\s+/u', ' ', $role)?? $role;

 return trim($role);
 }

 private static function isUsableTargetRole(string $role): bool
 {
 if ($role === '' || mb_strlen($role) > 100 || ! preg_match('/[A-Za-z]/', $role)) {
 return false;
 }

 $normalized = self::targetRoleDedupeKey($role);
 if ($normalized === '') {
 return false;
 }

 $genericRoles = [
 'career readiness',
 'general',
 'interview',
 'job interview',
 'job interview candidate',
 'role knowledge',
 ];

 return ! in_array($normalized, $genericRoles, true);
 }

 private static function targetRoleDedupeKey(mixed $role): string
 {
 return trim((string) preg_replace('/[^a-z0-9]+/u', ' ', mb_strtolower((string) $role)));
 }

 private static function mergeStorageQuestionBank(array $datasets): array
 {
 $bank = self::storageQuestionBank();
 if ($bank === [] || empty($bank['questions'])) {
 return $datasets;
 }

 $sourceKeysByDataset = [];
 $recordsByDataset = [];
 foreach ($bank['questions'] as $question) {
 $targetKey = self::storageTargetDatasetKey((string) ($question['dataset_key']?? ''));
 if (! $targetKey ||! isset($datasets[$targetKey])) {
 continue;
 }

 $normalized = self::normalizeStorageQuestion($question, $bank['sources']?? []);
 if (! $normalized) {
 continue;
 }

 $datasets[$targetKey]['questions'][] = $normalized;
 $recordsByDataset[$targetKey] = ($recordsByDataset[$targetKey]?? 0) + 1;
 foreach ($normalized['source_keys']?? [] as $sourceKey) {
 $sourceKeysByDataset[$targetKey][$sourceKey] = true;
 }
 }

 foreach ($datasets as $key => $dataset) {
 if (($recordsByDataset[$key]?? 0) <= 0) {
 continue;
 }

 $datasets[$key]['questions'] = self::uniqueQuestionRows($dataset['questions']?? []);

 $datasets[$key]['sources'] = self::mergeDatasetSources(
 $dataset['sources']?? [],
 array_keys($sourceKeysByDataset[$key]?? []),
 $bank['sources']?? []
 );

 $datasets[$key]['storage_question_bank'] = [
 'dataset' => $bank['manifest']['dataset']?? 'speakready_reliable_questions',
 'version' => $bank['manifest']['version']?? null,
 'records_used' => $recordsByDataset[$key],
 'manifest_path' => $bank['manifest_path']?? null,
 'normalized_path' => $bank['normalized_path']?? null,
 ];
 }

 return $datasets;
 }

 private static function storageTargetDatasetKey(string $datasetKey):?string
 {
 return self::STORAGE_DATASET_MAP[$datasetKey]?? null;
 }

 private static function normalizeStorageQuestion(array $question, array $sources):?array
 {
 $questionText = trim((string) ($question['question_text']?? ''));
 if ($questionText === '') {
 return null;
 }

 $sourceKeys = array_values(array_filter(array_map(
 fn ($sourceKey) => trim((string) $sourceKey),
 (array) ($question['source_keys']?? [])
 )));
 $primarySource = null;
 foreach ($sourceKeys as $sourceKey) {
 if (isset($sources[$sourceKey])) {
 $primarySource = $sources[$sourceKey];
 break;
 }
 }

 $mappedSkills = $question['mapped_skills']?? [];
 if (is_string($mappedSkills)) {
 $mappedSkills = array_map('trim', explode(',', $mappedSkills));
 }

 return self::catalogQuestion([
 'question_text' => $questionText,
 'type' => trim((string) ($question['type']?? 'Behavioral'))?: 'Behavioral',
 'difficulty' => ucfirst(strtolower(trim((string) ($question['difficulty']?? 'Medium')))),
 'expected_guide' => trim((string) ($question['expected_guide']?? '')),
  'exemplar_answer' => trim((string) ($question['exemplar_answer']?? $question['sample_answer']?? '')),
  'industry' => trim((string) ($question['industry']?? '')),
  'seniority' => trim((string) ($question['seniority']?? '')),
 'mapped_skills' => array_values(array_filter((array) $mappedSkills)),
 'source_name' => $primarySource['name']?? 'SpeakReady imported question archive',
 'source_url' => $primarySource['url']?? null,
 'source_type' => 'speakready_imported_question_archive',
 'source_keys' => $sourceKeys,
 'dataset_record_id' => $question['id']?? null,
 'provenance' => $question['provenance']?? 'adapted_practice_prompt',
 'archive_category' => $question['archive_category']?? null,
 'archive_roles' => array_values(array_filter(array_map(
 fn ($role): string => self::cleanTargetRoleOption($role),
 self::targetRoleValues($question['archive_roles']?? [])
 ))),
 'archive_experience_levels' => array_values(array_filter((array) ($question['archive_experience_levels']?? []))),
  ]);
 }

 private static function mergeDatasetSources(array $existingSources, array $sourceKeys, array $indexedSources): array
 {
 $sources = $existingSources;
 $seen = collect($sources)
 ->map(fn (array $source) => mb_strtolower((string) ($source['url']?? $source['name']?? '')))
 ->filter()
 ->flip()
 ->all();

 foreach ($sourceKeys as $sourceKey) {
 $source = $indexedSources[$sourceKey]?? null;
 if (! $source) {
 continue;
 }

 $dedupeKey = mb_strtolower((string) ($source['url']?? $source['name']?? $sourceKey));
 if ($dedupeKey!== '' && isset($seen[$dedupeKey])) {
 continue;
 }

 $sources[] = [
 'name' => $source['name']?? $sourceKey,
 'url' => $source['url']?? null,
 'note' => 'Imported source reference; individual question wording and answers have not been independently reviewed.',
 ];
 $seen[$dedupeKey] = true;
 }

 return $sources;
 }

 private static function storageQuestionBank(): array
 {
 try {
 $disk = Storage::disk('datasets');
 if (self::$storageQuestionBank !== null && self::$storageQuestionBankDisk === $disk) {
 return self::$storageQuestionBank;
 }
 self::$storageQuestionBankDisk = $disk;
 self::$storageQuestionBank = null;
 $manifestPath = self::latestQuestionBankManifestPath($disk);
 if (! $manifestPath) {
 return self::$storageQuestionBank = [];
 }

 $manifest = json_decode($disk->get($manifestPath), true, 512, JSON_THROW_ON_ERROR);
 $normalizedFiles = collect($manifest['normalized_files']?? [])
 ->filter(fn ($file) => is_array($file)
 && is_string($file['path']?? null)
 && $disk->exists($file['path']))
 ->values()
 ->all();

 if ($normalizedFiles === []) {
 return self::$storageQuestionBank = [];
 }

 $sourceIndexPath = data_get($manifest, 'raw_source_index.path');
 $sources = self::indexedQuestionSources($disk, is_string($sourceIndexPath)? $sourceIndexPath: null);
 $questionRows = [];

 foreach ($normalizedFiles as $file) {
 $path = (string) $file['path'];
 $questionRows = array_merge($questionRows, self::readQuestionRows(
 $disk->get($path),
 (string) ($file['format']?? pathinfo($path, PATHINFO_EXTENSION)),
 $path,
 ));
 }

 $questions = self::uniqueQuestionRows($questionRows);

 if ($questions === []) {
 return self::$storageQuestionBank = [];
 }

 $normalizedPaths = collect($normalizedFiles)
 ->pluck('path')
 ->map(fn ($path) => (string) $path)
 ->values()
 ->all();

 return self::$storageQuestionBank = [
 'manifest' => $manifest,
 'manifest_path' => $manifestPath,
 'normalized_path' => $normalizedPaths[0]?? null,
 'normalized_paths' => $normalizedPaths,
 'sources' => $sources,
 'questions' => $questions,
 ];
 } catch (Throwable $exception) {
 Log::warning('Imported question archive could not be loaded; using built-in question sets.', [
 'error' => $exception->getMessage(),
 ]);

 return self::$storageQuestionBank = [];
 }
 }

 private static function latestQuestionBankManifestPath($disk):?string
 {
 return collect($disk->files('manifests'))
 ->filter(fn (string $path) => preg_match('/^manifests\/speakready_reliable_questions_\d{4}-\d{2}-\d{2}\.json$/', $path))
 ->sortDesc()
 ->values()
 ->first();
 }

 private static function indexedQuestionSources($disk,?string $sourceIndexPath): array
 {
 if (! $sourceIndexPath ||! $disk->exists($sourceIndexPath)) {
 return [];
 }

 $index = json_decode($disk->get($sourceIndexPath), true, 512, JSON_THROW_ON_ERROR);

 return collect($index['sources']?? [])
 ->filter(fn (array $source) => filled($source['key']?? null))
 ->mapWithKeys(fn (array $source) => [(string) $source['key'] => $source])
 ->all();
 }

 private static function readQuestionJsonl(string $contents): array
 {
 return collect(preg_split('/\R/u', $contents)?: [])
 ->map(fn (string $line) => trim($line))
 ->filter()
 ->map(fn (string $line) => json_decode($line, true, 512, JSON_THROW_ON_ERROR))
 ->filter(fn ($row) => is_array($row) && filled($row['question_text']?? null))
 ->values()
 ->all();
 }

 private static function readQuestionRows(string $contents, string $format,?string $path = null): array
 {
 return strtolower(trim($format)) === 'csv'? self::readQuestionCsv($contents, $path): self::readQuestionJsonl($contents);
 }

 private static function uniqueQuestionRows(iterable $rows): array
 {
 $questions = [];
 $seen = [];

 foreach ($rows as $row) {
 if (! is_array($row)) {
 continue;
 }

 $questionText = trim((string) ($row['question_text']?? ''));
 $dedupeKey = self::questionDedupeKey($questionText);

 if ($questionText === '' || $dedupeKey === '') {
 continue;
 }

 if (isset($seen[$dedupeKey])) {
  $existingIndex = $seen[$dedupeKey];
  foreach (['exemplar_answer', 'industry', 'seniority'] as $field) {
   if (empty($questions[$existingIndex][$field]) && ! empty($row[$field])) {
    $questions[$existingIndex][$field] = $row[$field];
   }
  }
  continue;
 }

 $seen[$dedupeKey] = count($questions);
 $row['question_text'] = $questionText;
 $questions[] = $row;
 }

 return $questions;
 }

 private static function questionDedupeKey(mixed $question): string
 {
 return trim((string) preg_replace('/[^a-z0-9]+/u', ' ', mb_strtolower((string) $question)));
 }

 private static function questionSelectionScore(array $question, array $dataset, string $position, string $difficulty, array $selectedTypes): int
 {
 $score = 0;
 $questionDifficulty = ucfirst(strtolower(trim((string) ($question['difficulty']?? 'Medium'))));
 $questionType = trim((string) ($question['type']?? ''));
 $sourceType = mb_strtolower((string) ($question['source_type']?? $dataset['source_type']?? ''));

 if ($questionDifficulty === $difficulty) {
 $score += 40;
 }

 if ($selectedTypes!== [] && in_array($questionType, $selectedTypes, true)) {
 $score += 30;
 } elseif ($selectedTypes === [] && $questionType!== '') {
 $score += 8;
 }

 if ($sourceType === 'curated_public_competency_practice') {
 $score += 24;
 } elseif (str_contains($sourceType, 'speakready_imported_question_archive') || str_contains($sourceType, 'speakready_reliable_question_bank')) {
 $score += 6;
 } elseif (str_contains($sourceType, 'official') || str_contains($sourceType, 'competency')) {
 $score += 12;
 } elseif ($sourceType!== '') {
 $score += 6;
 }

 if (! empty($question['source_keys']?? [])) {
 $score += 6;
 }

 if (! empty($question['dataset_record_id']?? $question['id']?? null)) {
 $score += 4;
 }

 $roleTokens = self::selectionTokens($position);
 if ($roleTokens!== []) {
 $haystack = implode(' ', [
 (string) ($question['question_text']?? ''),
 (string) ($question['expected_guide']?? ''),
 implode(' ', (array) ($question['mapped_skills']?? [])),
 implode(' ', (array) ($question['archive_roles']?? [])),
 (string) ($question['category']?? $dataset['category']?? ''),
 ]);
 $haystackTokens = array_flip(self::selectionTokens($haystack));
 $matches = 0;

 foreach ($roleTokens as $token) {
 if (isset($haystackTokens[$token])) {
 $matches++;
 }
 }

 $score += min(30, $matches * 8);

 $normalizedPosition = self::questionDedupeKey($position);
 $normalizedHaystack = self::questionDedupeKey($haystack);
 if ($normalizedPosition!== '' && str_contains(" {$normalizedHaystack} ", " {$normalizedPosition} ")) {
 $score += 16;
 }
 }

 return $score;
 }

 private static function selectionTokens(string $text): array
 {
 $stopWords = [
 'about' => true,
 'after' => true,
 'also' => true,
 'and' => true,
 'are' => true,
 'for' => true,
 'from' => true,
 'have' => true,
 'how' => true,
 'interview' => true,
 'into' => true,
 'job' => true,
 'role' => true,
 'that' => true,
 'the' => true,
 'this' => true,
 'what' => true,
 'when' => true,
 'where' => true,
 'with' => true,
 'would' => true,
 'you' => true,
 'your' => true,
 ];

 return collect(preg_split('/[^a-z0-9]+/u', mb_strtolower($text))?: [])
 ->map(fn (string $token) => trim($token))
 ->filter(fn (string $token) => strlen($token) >= 3 && ! isset($stopWords[$token]))
 ->unique()
 ->values()
 ->all();
 }

 private static function readQuestionCsv(string $contents,?string $path = null): array
 {
 $stream = fopen('php://temp', 'r+');
 if (! $stream) {
 return [];
 }

 fwrite($stream, $contents);
 rewind($stream);

 $delimiter = self::detectCsvDelimiter($contents);
 $headers = fgetcsv($stream, 0, $delimiter);
 if (! is_array($headers)) {
 fclose($stream);
 return [];
 }

 $headers = array_map([self::class, 'normalizeCsvHeader'], $headers);
 $rows = [];
 $rowNumber = 0;
 while (($values = fgetcsv($stream, 0, $delimiter))!== false) {
 $rowNumber++;
 if ($values === [null] || $values === []) {
 continue;
 }

 $row = [];
 foreach ($headers as $index => $header) {
 if ($header!== '') {
 $row[$header] = $values[$index]?? null;
 }
 }

 $questionText = self::csvValue($row, 'question_text', 'question');
 if (! $questionText) {
 continue;
 }

 $role = self::csvValue($row, 'role', 'target_role');
 $answer = self::csvValue($row, 'answer', 'expected_answer', 'ideal_answer', 'sample_answer');
 $defaults = self::csvDatasetDefaults($path, $role, $answer);
 $category = self::csvValue($row, 'category')?: ($defaults['category']?? 'Job Interview');
 $sourceKeys = self::csvList($row, 'source_keys');
 if ($sourceKeys === []) {
 $sourceKeys = [$defaults['source_key']];
 }

 $mappedSkills = self::csvList($row, 'mapped_skills');
 if ($mappedSkills === [] && $role) {
 $mappedSkills = [$role, 'Role Knowledge', 'Career Readiness'];
 } elseif ($mappedSkills === []) {
 $mappedSkills = $defaults['mapped_skills']?? [];
 }

 $archiveRoles = self::csvList($row, 'archive_roles');
 if ($archiveRoles === [] && $role) {
 $archiveRoles = [$role];
 } elseif ($archiveRoles === []) {
 $archiveRoles = $defaults['archive_roles']?? [];
 }

 $rows[] = [
 'id' => self::csvValue($row, 'record_id', 'id')?: $defaults['id_prefix'].'-'.str_pad((string) $rowNumber, 4, '0', STR_PAD_LEFT),
 'dataset_key' => self::csvValue($row, 'dataset_key')?: 'ph_job_interview',
 'category' => $category,
 'country' => self::csvValue($row, 'country')?: 'General',
 'question_text' => $questionText,
 'type' => self::csvValue($row, 'type')?: self::csvQuestionType($category, $role, $answer),
 'difficulty' => self::csvValue($row, 'difficulty')?: 'Medium',
 'expected_guide' => self::csvValue($row, 'expected_guide')?: ($answer?: self::csvDefaultExpectedGuide($role, $category)),
  'exemplar_answer' => $answer?: self::csvValue($row, 'exemplar_answer', 'model_answer'),
  'industry' => self::csvValue($row, 'industry'),
  'seniority' => self::csvValue($row, 'seniority', 'experience_level'),
 'mapped_skills' => $mappedSkills,
 'source_keys' => $sourceKeys,
 'provenance' => self::csvValue($row, 'provenance')?: $defaults['provenance'],
 'archive_category' => self::csvValue($row, 'archive_category')?: $defaults['archive_category'],
 'archive_record_count' => (int) (self::csvValue($row, 'archive_record_count')?: 0),
 'archive_roles' => $archiveRoles,
 'archive_experience_levels' => self::csvList($row, 'archive_experience_levels'),
 ];
 }

 fclose($stream);

 return $rows;
 }

 private static function detectCsvDelimiter(string $contents): string
 {
 foreach (preg_split('/\R/u', $contents)?: [] as $line) {
 $line = trim($line);
 if ($line === '') {
 continue;
 }

 $counts = [
 ',' => substr_count($line, ','),
 ';' => substr_count($line, ';'),
 "\t" => substr_count($line, "\t"),
 ];
 arsort($counts);

 return (string) array_key_first($counts);
 }

 return ',';
 }

 private static function csvDatasetDefaults(?string $path,?string $role,?string $answer): array
 {
 $normalizedPath = mb_strtolower(str_replace('\\', '/', (string) $path));

 if (str_contains($normalizedPath, 'career_qa_dataset')) {
 return [
 'id_prefix' => 'career-qa-csv',
 'source_key' => 'career_qa_dataset_csv',
 'provenance' => 'user_supplied_career_qa_csv',
 'archive_category' => 'Career QA',
 'category' => 'Job Interview',
 'mapped_skills' => [],
 'archive_roles' => [],
 ];
 }

 if (str_contains($normalizedPath, 'full_interview_questions_dataset')) {
 return [
 'id_prefix' => 'full-interview-csv',
 'source_key' => 'full_interview_questions_dataset_csv',
 'provenance' => 'user_supplied_full_interview_questions_csv',
 'archive_category' => 'Full Interview Questions',
 'category' => 'Job Interview',
 'mapped_skills' => [],
 'archive_roles' => [],
 ];
 }

 if (str_contains($normalizedPath, 'quality_assurance_interview_questions_dataset')) {
 return [
 'id_prefix' => 'qa-interview-csv',
 'source_key' => 'quality_assurance_interview_questions_csv',
 'provenance' => 'user_supplied_quality_assurance_interview_csv',
 'archive_category' => 'Quality Assurance',
 'category' => 'Technical',
 'mapped_skills' => ['Quality Assurance', 'Software Testing', 'Technical Interview'],
 'archive_roles' => ['Quality Assurance'],
 ];
 }

 return [
 'id_prefix' => 'question-csv',
 'source_key' => 'uploaded_hr_interview_questions_archive',
 'provenance' => 'user_supplied_hr_archive_normalized',
 'archive_category' => ($role && $answer)? 'Career QA': null,
 'category' => 'Job Interview',
 'mapped_skills' => [],
 'archive_roles' => [],
 ];
 }

 private static function csvQuestionType(?string $category,?string $role,?string $answer): string
 {
 $categoryType = mb_strtolower(trim((string) $category));

 if (in_array($categoryType, ['behavioral', 'situational', 'technical', 'personal'], true)) {
 return ucfirst($categoryType);
 }

 return ($role && $answer)? 'Technical': 'Behavioral';
 }

 private static function csvDefaultExpectedGuide(?string $role,?string $category): string
 {
 if ($role) {
 return "Frame the answer for the {$role} role. Include a clear explanation, a practical example, and a concise takeaway.";
 }

 if ($category) {
 return "Frame the answer for this {$category} interview prompt. Include a clear explanation, a practical example, and a concise takeaway.";
 }

 return 'Give a clear interview answer with a practical example and a concise takeaway.';
 }

 private static function normalizeCsvHeader(?string $header): string
 {
 $header = preg_replace('/^\xEF\xBB\xBF/u', '', (string) $header);

 return trim((string) preg_replace('/[^a-z0-9]+/', '_', mb_strtolower($header)), '_');
 }

 private static function csvValue(array $row, string...$keys):?string
 {
 foreach ($keys as $key) {
 $value = trim((string) ($row[$key]?? ''));
 if ($value!== '') {
 return $value;
 }
 }

 return null;
 }

 private static function csvList(array $row, string $key): array
 {
 $value = self::csvValue($row, $key);
 if (! $value) {
 return [];
 }

 return collect(preg_split('/\s*[;,]\s*/u', $value)?: [])
 ->map(fn (string $item) => trim($item))
 ->filter()
 ->values()
 ->all();
 }

 public static function find(?string $key):?array
 {
 if (!$key || $key === 'auto') {
 return null;
 }

 return self::all()[$key]?? null;
 }

 public static function exists(?string $key): bool
 {
 return self::find($key)!== null;
 }

 public static function forCategory(Category $category): array
 {
 $key = self::defaultKeyForCategory($category->title);
 return self::all()[$key]?? self::all()['ph_job_interview'];
 }

 public static function defaultKeyForCategory(?string $categoryTitle): string
 {
 $title = strtolower((string) $categoryTitle);

 return match (true) {
 str_contains($title, 'bpo'), str_contains($title, 'customer support'), str_contains($title, 'contact center'), str_contains($title, 'call center') => 'ph_bpo_communication',
 str_contains($title, 'communication'), str_contains($title, 'public speaking'), str_contains($title, 'conflict') => 'ph_bpo_communication',
 default => 'ph_job_interview',
 };
 }

 public static function promptContext(array $dataset): string
 {
 $sources = collect($dataset['sources']?? [])
 ->map(fn (array $source) => "- {$source['name']}: ".($source['url']?? 'private source snapshot')." ({$source['note']})")
 ->implode("\n");

 $examplesByIndustry = [];
 $exampleCounts = [];
 foreach (($dataset['questions']?? []) as $question) {
 if (! is_array($question) || trim((string) ($question['question_text']?? '')) === '') {
 continue;
 }
 $industry = QuestionBankMetadataService::industry($question);
 if (($exampleCounts[$industry]?? 0) >= 2) {
 continue;
 }
 $examplesByIndustry[] = "- {$question['question_text']} [{$question['type']}, {$question['difficulty']}, {$industry}]";
 $exampleCounts[$industry] = ($exampleCounts[$industry]?? 0) + 1;
 if (count($examplesByIndustry) >= 8) {
 break;
 }
 }
 if (count($examplesByIndustry) < 8) {
 foreach (($dataset['questions']?? []) as $question) {
 if (! is_array($question) || trim((string) ($question['question_text']?? '')) === '') {
 continue;
 }
 $industry = QuestionBankMetadataService::industry($question);
 $example = "- {$question['question_text']} [{$question['type']}, {$question['difficulty']}, {$industry}]";
 if (! in_array($example, $examplesByIndustry, true)) {
 $examplesByIndustry[] = $example;
 }
 if (count($examplesByIndustry) >= 8) {
 break;
 }
 }
 }
 $examples = implode("\n", $examplesByIndustry);
 $questionBank = $dataset['storage_question_bank']?? null;
 $questionBankSummary = is_array($questionBank)? "Imported private question-bank version: ".($questionBank['version']?? 'unknown')."; normalized records connected to this source dataset: ".($questionBank['records_used']?? 0)."; individual records have not been independently reviewed.\n": '';

 return "Source dataset: {$dataset['name']}\n". "Description: {$dataset['description']}\n". $questionBankSummary. "Source references (check each record's provenance):\n{$sources}\n". "Representative question patterns:\n{$examples}\n". "Rules: Generate role-relevant practice questions grounded in these sources. Do not claim the wording is a direct quote from a source unless it exactly is. Do not claim to reproduce confidential, leaked, or actual protected exam items. If the source is an official FAQ or competency standard, adapt the same topic or competency into an interview-practice question.";
 }

 public static function sourceMetadata(array $dataset): array
 {
 $source = $dataset['sources'][0]?? [];

 return [
 'source_name' => $source['name']?? $dataset['name']?? null,
 'source_url' => $source['url']?? null,
 'source_type' => $dataset['source_type']?? 'dataset',
 ];
 }

 public static function fallbackQuestion(array $dataset, Category $category, string $position, string $difficulty): array
 {
 $questions = collect($dataset['questions']?? []);
 $difficulty = ucfirst(strtolower($difficulty));

 $question = $questions->firstWhere('difficulty', $difficulty)?? $questions->first()?? [
 'question_text' => "For a {$position} role, describe a situation where you used {$category->title}. What action did you take and what result followed?",
 'type' => 'Behavioral',
 'difficulty' => $difficulty,
 'expected_guide' => 'Use a specific example, explain your action, and include the result.',
 'mapped_skills' => $dataset['default_skills']?? ['Communication'],
 ];

 return array_merge(self::sourceMetadata($dataset), self::catalogQuestion($question), [
 'category' => $dataset['category']?? $category->title,
 ]);
 }

 public static function rankedQuestions(array $dataset, string $position, string $difficulty, array $questionTypes = [], int $limit = 1, array $excludeQuestionTexts = [], ?string $industry = null, ?string $seniority = null): array
 {
 $limit = max(1, min(30, $limit));
 $difficulty = ucfirst(strtolower(trim($difficulty)))?: 'Medium';
 $selectedTypes = collect($questionTypes)
 ->map(fn ($type) => ucfirst(strtolower(trim((string) $type))))
 ->filter()
 ->unique()
 ->values()
 ->all();
 $excluded = collect($excludeQuestionTexts)
 ->map(fn ($question) => self::questionDedupeKey($question))
 ->filter()
 ->flip()
 ->all();
 $metadata = self::sourceMetadata($dataset);
 $questions = collect($dataset['questions']?? [])
 ->filter(fn ($question) => is_array($question) && QuestionBankMetadataService::matches($question, $industry, $seniority));

 if ($selectedTypes!== []) {
 $questions = $questions->filter(fn (array $question) => in_array(
 ucfirst(strtolower(trim((string) ($question['type']?? '')))),
 $selectedTypes,
 true
 ));
 }

 return $questions
 ->values()
 ->map(function (array $question, int $index) use ($dataset, $metadata, $position, $difficulty, $selectedTypes, $excluded):?array {
 $text = trim((string) ($question['question_text']?? ''));
 $dedupeKey = self::questionDedupeKey($text);

 if ($text === '' || $dedupeKey === '' || isset($excluded[$dedupeKey])) {
 return null;
 }

 return [
 'index' => $index,
 'score' => self::questionSelectionScore($question, $dataset, $position, $difficulty, $selectedTypes),
 'record' => array_merge($metadata, [
 'question_text' => $text,
 'type' => ucfirst(strtolower(trim((string) ($question['type']?? 'Behavioral'))))?: 'Behavioral',
 'difficulty' => ucfirst(strtolower(trim((string) ($question['difficulty']?? $difficulty))))?: $difficulty,
 'expected_guide' => trim((string) ($question['expected_guide']?? '')),
 'industry' => QuestionBankMetadataService::industry($question),
 'seniority' => QuestionBankMetadataService::seniority($question),
 'exemplar_answer' => trim((string) ($question['exemplar_answer']?? '')),
 'mapped_skills' => array_values(array_filter((array) ($question['mapped_skills']?? ($dataset['default_skills']?? [])))),
 'source_name' => $question['source_name']?? $metadata['source_name']?? null,
 'source_url' => $question['source_url']?? $metadata['source_url']?? null,
 'source_type' => $question['source_type']?? $metadata['source_type']?? 'dataset',
 'source_keys' => array_values(array_filter((array) ($question['source_keys']?? []))),
 'dataset_record_id' => $question['dataset_record_id']?? $question['id']?? null,
 'provenance' => $question['provenance']?? null,
 ]),
 ];
 })
 ->filter()
 ->sort(function (array $left, array $right): int {
 if ($left['score'] === $right['score']) {
 return $left['index'] <=> $right['index'];
 }

 return $right['score'] <=> $left['score'];
 })
 ->pluck('record')
 ->unique(fn (array $question) => self::questionDedupeKey($question['question_text']?? ''))
 ->take($limit)
 ->values()
 ->all();
 }

 public static function preparedQuestions(string $key): array
 {
 $dataset = self::find($key);

 if (!$dataset) {
 return [];
 }

 $metadata = self::sourceMetadata($dataset);

 return collect($dataset['questions']?? [])
 ->map(fn (array $question) => array_merge($metadata, self::catalogQuestion($question), [
 'category' => $dataset['category']?? 'Community Datasets',
 ]))
 ->all();
 }

 public static function catalogQuestion(array $question): array
 {
  $question['industry'] = QuestionBankMetadataService::industry($question);
  $question['seniority'] = QuestionBankMetadataService::seniority($question);
  $question['exemplar_answer'] = trim((string) ($question['exemplar_answer']?? ''));

  return $question;
 }

 public static function filterQuestions(array $questions, ?string $industry = null, ?string $seniority = null): array
 {
  $selectedSeniority = strtolower(trim((string) $seniority));
  $filtered = array_values(array_map(
   self::catalogQuestion(...),
   array_filter($questions, fn ($question) => is_array($question)
    && QuestionBankMetadataService::matches($question, $industry, $seniority))
  ));

  if (in_array($selectedSeniority, ['entry', 'mid', 'senior'], true)) {
   $exact = array_values(array_filter($filtered, fn (array $question): bool => $question['seniority'] === $selectedSeniority));
   $general = array_values(array_filter($filtered, fn (array $question): bool => $question['seniority'] !== $selectedSeniority));
   return array_merge($exact, $general);
  }

  return $filtered;
 }
}
