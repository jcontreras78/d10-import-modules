<?php

namespace Drupal\go_to_webinar\Services;

use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\datetime\Plugin\Field\FieldType\DateTimeItemInterface;
use Drupal\node\Entity\Node;
use Drupal\node\NodeInterface;
use Drupal\quiz\Entity\QuizResult;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\webform\Entity\WebformSubmission;
use Drupal\webform\WebformInterface;

/**
 * Handles webinar attendance recording as quiz results.
 */
class WebinarResultStorageService {

  /** @var \Psr\Log\LoggerInterface */
  protected $logger;
  protected EntityTypeManagerInterface $entityTypeManager;

  public const ENTRY_TYPE_TERM_ID = 4492;

  public function __construct(LoggerChannelFactoryInterface $logger_factory, EntityTypeManagerInterface $entityTypeManager) {
    $this->logger = $logger_factory->get('go_to_webinar');
    $this->entityTypeManager = $entityTypeManager;
  }

  /**
   * Ensures a webinar-type quiz exists for a given title (webinar ID or name).
   *
   * @param string $webinar_name
   * @return \Drupal\node\Entity\Node
   */
  public function ensureQuizNode(string $webinar_name): Node {
    $existing = \Drupal::entityTypeManager()
      ->getStorage('node')
      ->loadByProperties([
        'type' => 'quiz',
        'title' => $webinar_name,
      ]);

    if ($existing) {
      return reset($existing);
    }

    $quiz_node = Node::create([
      'type' => 'quiz',
      'title' => $webinar_name,
      'status' => 0,
      'promote' => 0,
    ]);
    $quiz_node->save();
    $this->logger->info('Created new hidden quiz node for webinar: @title', ['@title' => $webinar_name]);
    return $quiz_node;
  }

  /**
   * Records a quiz result for a given user and quiz.
   *
   * @param \Drupal\user\Entity\User $user
   * @param \Drupal\node\Entity\Node $quiz
   * @param array $values
   * @return \Drupal\quiz\Entity\QuizResult|null
   */
  public function createQuizResult(User $user, Node $quiz, array $values = []): ?QuizResult {
    $existing = \Drupal::entityTypeManager()
      ->getStorage('quiz_result')
      ->loadByProperties([
        'uid' => $user->id(),
        'quiz_id' => $quiz->id(),
      ]);

    if (!empty($existing)) {
      $this->logger->notice('User @uid already has result for quiz @qid', ['@uid' => $user->id(), '@qid' => $quiz->id()]);
      return NULL;
    }

    $result = QuizResult::create([
      'uid' => $user->id(),
      'quiz_id' => $quiz->id(),
      'score' => $values['score'] ?? 100,
      'is_evaluated' => TRUE,
      'result' => 'completed',
    ]);

    $result->save();
    $this->logger->info('Created quiz result for user @uid on quiz @qid', ['@uid' => $user->id(), '@qid' => $quiz->id()]);

    return $result;
  }

  /**
   * Resolve the webinar course/quiz pair for a batch.
   */
  public function resolveWebinarQuizForBatch(NodeInterface $batch): array {
    $webinarId = '';
    if ($batch->hasField('field_webinar_id') && !$batch->get('field_webinar_id')->isEmpty()) {
      $webinarId = trim((string) $batch->get('field_webinar_id')->value);
    }

    $presentation = NULL;
    if ($batch->hasField('field_webinar_presentation') && !$batch->get('field_webinar_presentation')->isEmpty()) {
      $presentation = $batch->get('field_webinar_presentation')->entity;
    }
    if (!$presentation && $webinarId !== '') {
      $matched = $this->findPresentationByWebinarId($webinarId);
      if ($matched) {
        $presentation = $matched;
      }
    }
    $course = NULL;
    if ($presentation) {
      $course = $this->findWebinarCourseForPresentation($presentation);
      if (!$course) {
        throw new \RuntimeException(sprintf('No webinar course found for presentation %d.', $presentation->id()));
      }
      $this->logger->debug('Resolved presentation @pid (@bundle) to course @cid (@cbundle).', [
        '@pid' => $presentation->id(),
        '@bundle' => $presentation->bundle(),
        '@cid' => $course->id(),
        '@cbundle' => $course->bundle(),
      ]);
    }
    elseif ($webinarId !== '') {
      $course = $this->findCourseByWebinarId($webinarId);
      if (!$course) {
        throw new \RuntimeException(sprintf('No Drupal node found with webinar ID %s.', $webinarId));
      }
      $this->logger->debug('Resolved webinar ID @id to course @cid (@cbundle).', [
        '@id' => $webinarId,
        '@cid' => $course->id(),
        '@cbundle' => $course->bundle(),
      ]);
    }
    else {
      throw new \RuntimeException('Batch is missing a webinar presentation reference and webinar ID.');
    }

    $quiz = $this->findQuizForCourse($course);
    if (!$quiz && $presentation) {
      // Fallback: some sites link webinar quizzes to the presentation node.
      $quiz = $this->findQuizForPresentation($presentation);
      if ($quiz) {
        $this->logger->debug('Resolved webinar quiz @qid for presentation @pid (course @cid).', [
          '@qid' => $quiz->id(),
          '@pid' => $presentation->id(),
          '@cid' => $course->id(),
        ]);
      }
    }
    if (!$quiz) {
      $fallbackId = $webinarId ?: ($presentation ? ($presentation->get('field_webinar_id')->value ?? '') : '');
      if ($fallbackId === '' && $course->hasField('field_webinar_id') && !$course->get('field_webinar_id')->isEmpty()) {
        $fallbackId = $course->get('field_webinar_id')->value ?? '';
      }
      $label = $fallbackId !== '' ? $fallbackId : (string) $course->id();
      throw new \RuntimeException(sprintf('No Drupal quiz found with webinar ID %s. Create a webinar_presentation_quiz referencing course %d (or the presentation).', $label, $course->id()));
    }

    return [
      'course' => $course,
      'quiz' => $quiz,
    ];
  }

  /**
   * Create a webinar_result quiz result entity with required metadata.
   */
  public function createWebinarResult(UserInterface $user, ContentEntityInterface $quiz, NodeInterface $course, array $context): ?QuizResult {
    $storage = $this->entityTypeManager->getStorage('quiz_result');
    $score = (int) ($context['score'] ?? 0);
    $timeStart = $context['time_start'] ?? NULL;
    $timeEnd = $context['time_end'] ?? NULL;
    $batchDate = $this->createDate($context['batch_date'] ?? NULL) ?? new DrupalDateTime('now');
    $registrationDate = $this->createDate($context['registration_time'] ?? NULL, (int) $batchDate->getTimestamp()) ?? $batchDate;
    $uploadedBy = (int) ($context['uploaded_by'] ?? $user->id());
    $webinarKey = $context['webinar_key'] ?? '';
    if ($webinarKey === '' && $course->hasField('field_webinar_id') && !$course->get('field_webinar_id')->isEmpty()) {
      $webinarKey = $course->get('field_webinar_id')->value ?? '';
    }
    $attended = !empty($context['attended']) ? 1 : 0;
    $quizRevision = method_exists($quiz, 'getRevisionId') ? (int) $quiz->getRevisionId() : 0;
    if (!$quizRevision && $quiz->hasField('vid') && !$quiz->get('vid')->isEmpty()) {
      $quizRevision = (int) $quiz->get('vid')->value;
    }
    if (!$quizRevision) {
      $quizRevision = (int) $quiz->id();
    }

    $result = QuizResult::create([
      'type' => 'webinar_result',
      'uid' => $user->id(),
      'qid' => $quiz->id(),
      'vid' => $quizRevision,
      'score' => $score,
      'time_start' => $timeStart ?? 0,
      'time_end' => $timeEnd ?? 0,
      'released' => 1,
      'is_evaluated' => 1,
      'attempt' => 1,
      'result' => 'completed',
    ]);

    $result->set('quiz_id', ['target_id' => $quiz->id()]);
    $result->set('field_entry_type', ['target_id' => self::ENTRY_TYPE_TERM_ID]);
    if ($result->hasField('field_event_attendance_batch')) {
      $result->set('field_event_attendance_batch', ['target_id' => $course->id()]);
    }
    if ($result->hasField('field_event_attendance_batch_dat')) {
      $result->set('field_event_attendance_batch_dat', ['value' => $this->formatForStorage($batchDate)]);
    }
    if ($result->hasField('field_webinar_attendance_batch_d')) {
      $result->set('field_webinar_attendance_batch_d', ['value' => $this->formatForStorage($batchDate)]);
    }
    if ($result->hasField('field_uploaded_by')) {
      $result->set('field_uploaded_by', ['target_id' => $uploadedBy ?: 1]);
    }
    if ($result->hasField('field_registration_time')) {
      $result->set('field_registration_time', ['value' => $this->formatForStorage($registrationDate)]);
    }
    if ($result->hasField('field_webinar_key')) {
      $result->set('field_webinar_key', $webinarKey);
    }
    if ($result->hasField('field_attended')) {
      $result->set('field_attended', $attended);
    }

    $attachResult = $this->attachWebinarQuestionFields($result, $context);
    if (!$attachResult['ok']) {
      $this->cleanupCreatedEntities($attachResult['created'] ?? []);
      throw new \RuntimeException($attachResult['error'] ?? 'Failed to attach webinar data.');
    }

    try {
      $result->save();
    }
    catch (\Throwable $e) {
      $this->cleanupCreatedEntities($attachResult['created'] ?? []);
      if ($result->id()) {
        $result->delete();
      }
      throw $e;
    }
    $this->logger->info('Created webinar_result quiz result for user @uid on quiz @qid.', ['@uid' => $user->id(), '@qid' => $quiz->id()]);
    return $result;
  }

  /**
   * Create a DrupalDateTime from timestamp, with fallback.
   */
  protected function createDate(?int $timestamp, ?int $fallback = NULL): ?DrupalDateTime {
    $value = $timestamp ?? $fallback;
    return $value ? DrupalDateTime::createFromTimestamp($value) : NULL;
  }

  /**
   * Format a DrupalDateTime for datetime storage.
   */
  protected function formatForStorage(DrupalDateTime $date): string {
    $clone = clone $date;
    $clone->setTimezone(new \DateTimeZone(DateTimeItemInterface::STORAGE_TIMEZONE));
    return $clone->format(DateTimeItemInterface::DATETIME_STORAGE_FORMAT);
  }

  protected function attachWebinarQuestionFields(QuizResult $result, array $context): array {
    $createdEntities = [];
    $mappings = [
      'poll' => [
        'field' => 'field_webinar_poll',
        'paragraph_type' => 'webinar_poll_questions',
      ],
      'webinar' => [
        'field' => 'field_user_questions',
        'paragraph_type' => 'webinar_user_questions',
      ],
      'survey' => [
        'field' => 'field_webinar_survey_result',
        'paragraph_type' => NULL,
      ],
    ];

    foreach ($mappings as $type => $mapping) {
      $fieldName = $mapping['field'];
      if (!$result->hasField($fieldName)) {
        continue;
      }
      $pairs = $this->extractQuestionAnswerPairs($context, $type);
      if (empty($pairs)) {
        $this->logger->debug('Batch import result @id has no @type question pairs.', [
          '@id' => $result->id(),
          '@type' => $type,
        ]);
        continue;
      }

      if ($type === 'survey') {
        $surveyResult = $this->attachSurveySubmission($result, $context, $pairs);
        if (!$surveyResult['ok']) {
          return [
            'ok' => FALSE,
            'error' => $surveyResult['error'] ?? 'Survey submission failed.',
            'created' => array_merge($createdEntities, $surveyResult['created'] ?? []),
          ];
        }
        $createdEntities = array_merge($createdEntities, $surveyResult['created'] ?? []);
        continue;
      }

      $paragraphType = $mapping['paragraph_type'] ?? $this->resolveParagraphTypeForField($result, $fieldName);
      if (!$paragraphType) {
        return [
          'ok' => FALSE,
          'error' => sprintf('Missing paragraph type for field %s (%s).', $fieldName, $type),
          'created' => $createdEntities,
        ];
      }

      $paragraphResult = $this->attachParagraphPairs($result, $fieldName, $paragraphType, $pairs, $type);
      if (!$paragraphResult['ok']) {
        return [
          'ok' => FALSE,
          'error' => $paragraphResult['error'] ?? sprintf('Failed to save %s data.', $type),
          'created' => array_merge($createdEntities, $paragraphResult['created'] ?? []),
        ];
      }
      $createdEntities = array_merge($createdEntities, $paragraphResult['created'] ?? []);
    }
    return ['ok' => TRUE, 'created' => $createdEntities];
  }

  protected function resolveParagraphTypeForField(QuizResult $result, string $fieldName): ?string {
    $definition = $result->getFieldDefinition($fieldName);
    $settings = $definition->getSetting('handler_settings') ?? [];
    $bundles = $settings['target_bundles'] ?? [];
    if (!empty($bundles)) {
      return array_key_first($bundles);
    }
    return NULL;
  }

  protected function attachParagraphPairs(QuizResult $result, string $fieldName, string $paragraphType, array $pairs, string $type): array {
    if (!$result->hasField($fieldName)) {
      return [
        'ok' => FALSE,
        'error' => sprintf('Quiz result is missing field %s for %s data.', $fieldName, $type),
        'created' => [],
      ];
    }

    $references = [];
    $questionCount = 0;
    $answerCount = 0;
    $created = [];
    foreach ($pairs as $pair) {
      $question = trim((string) ($pair['question'] ?? ''));
      $answer = trim((string) ($pair['answer'] ?? ''));
      if ($question === '' && $answer === '') {
        continue;
      }
      $paragraph = Paragraph::create(['type' => $paragraphType]);
      if ($paragraph->hasField('field_question') && $question !== '') {
        $paragraph->set('field_question', $question);
        $questionCount++;
      }
      if ($paragraph->hasField('field_answer') && $answer !== '') {
        $paragraph->set('field_answer', $answer);
        $answerCount++;
      }
      $paragraph->save();
      $created[] = $paragraph;

      $item = ['target_id' => $paragraph->id()];
      $storageDefinition = $result->getFieldDefinition($fieldName)->getFieldStorageDefinition();
      if ($storageDefinition->getType() === 'entity_reference_revisions') {
        $item['target_revision_id'] = $paragraph->getRevisionId();
      }
      $references[] = $item;
    }

    if (empty($references)) {
      return [
        'ok' => FALSE,
        'error' => sprintf('No %s question/answer pairs were saved.', $type),
        'created' => $created,
      ];
    }
    $result->set($fieldName, $references);
    $this->logger->debug('Stored question/answer pairs for @type on result @id.', [
      '@questions' => $questionCount,
      '@answers' => $answerCount,
      '@type' => $type,
      '@id' => $result->id(),
    ]);
    return ['ok' => TRUE, 'created' => $created];
  }

  protected function attachSurveySubmission(QuizResult $result, array $context, array $pairs): array {
    $fieldName = 'field_webinar_survey_result';
    if (!$result->hasField($fieldName)) {
      return [
        'ok' => FALSE,
        'error' => 'Quiz result is missing field_webinar_survey_result.',
        'created' => [],
      ];
    }

    $presentation = NULL;
    $presentationId = (int) ($context['presentation_id'] ?? 0);
    if ($presentationId) {
      $presentation = $this->entityTypeManager->getStorage('node')->load($presentationId);
    }

    $webform = $this->resolveSurveyWebform($presentation);
    if (!$webform) {
      return [
        'ok' => FALSE,
        'error' => 'Unable to resolve webinar survey webform.',
        'created' => [],
      ];
    }

    $dataResult = $this->buildSurveySubmissionData($context, $webform, $presentation, $pairs);
    if (!$dataResult['ok']) {
      return [
        'ok' => FALSE,
        'error' => $dataResult['error'] ?? 'Survey data mapping failed.',
        'created' => [],
      ];
    }

    $values = [
      'webform_id' => $webform->id(),
      'uid' => $result->getOwnerId(),
      'data' => $dataResult['data'] ?? [],
    ];
    if ($presentation) {
      $values['entity_type'] = 'node';
      $values['entity_id'] = $presentation->id();
    }

    $submission = WebformSubmission::create($values);
    $submission->save();

    $result->set($fieldName, ['target_id' => $submission->id()]);
    return ['ok' => TRUE, 'created' => [$submission]];
  }

  protected function resolveSurveyWebform(?NodeInterface $presentation): ?WebformInterface {
    if ($presentation && $presentation->hasField('field_survey') && !$presentation->get('field_survey')->isEmpty()) {
      $target = $presentation->get('field_survey')->entity;
      if ($target instanceof WebformInterface) {
        return $target;
      }
    }
    return NULL;
  }

  protected function buildSurveySubmissionData(array $context, WebformInterface $webform, ?NodeInterface $presentation, array $pairs): array {
    [$questionMap, $elementMap] = $this->buildSurveyQuestionMap($webform);

    $data = [];
    $unmapped = [];
    foreach ($pairs as $pair) {
      $question = trim((string) ($pair['question'] ?? ''));
      $answer = trim((string) ($pair['answer'] ?? ''));
      if ($question === '' && $answer === '') {
        continue;
      }
      $key = $this->matchSurveyKey($questionMap, $question);
      if (!$key) {
        $unmapped[] = $question;
        continue;
      }
      $data[$key] = $this->formatSurveyAnswer($elementMap, $key, $answer);
    }

    if (!empty($unmapped)) {
      $this->logger->error('Survey questions could not be mapped: @questions', [
        '@questions' => implode(' | ', $unmapped),
      ]);
      return [
        'ok' => FALSE,
        'error' => sprintf('Survey questions could not be mapped: %s', implode(' | ', $unmapped)),
      ];
    }

    $presentationId = $presentation ? $presentation->id() : (int) ($context['presentation_id'] ?? 0);
    if (!$presentationId) {
      return [
        'ok' => FALSE,
        'error' => 'Missing webinar presentation ID for survey submission.',
      ];
    }
    $userId = (int) ($context['user_id'] ?? 0);
    if (!$userId) {
      return [
        'ok' => FALSE,
        'error' => 'Missing user ID for survey submission.',
      ];
    }

    $data['webinar_presentation'] = $presentationId;
    $data['user_id'] = $userId;

    return ['ok' => TRUE, 'data' => $data];
  }

  protected function buildSurveyQuestionMap(WebformInterface $webform): array {
    $elements = method_exists($webform, 'getElementsDecoded') ? $webform->getElementsDecoded() : [];
    $map = [];
    $elementMap = [];
    $this->collectSurveyElements($elements, $map, $elementMap);
    return [$map, $elementMap];
  }

  protected function collectSurveyElements(array $elements, array &$map, array &$elementMap): void {
    foreach ($elements as $key => $element) {
      if (!is_string($key) || $key === '' || $key[0] === '#') {
        continue;
      }
      if (!is_array($element)) {
        continue;
      }
      $type = $element['#type'] ?? '';
      if ($type && in_array($type, ['fieldset', 'webform_wizard_page', 'container'], TRUE)) {
        $children = array_filter(
          $element,
          static fn($childKey) => is_string($childKey) && $childKey !== '' && $childKey[0] !== '#',
          ARRAY_FILTER_USE_KEY
        );
        $this->collectSurveyElements($children, $map, $elementMap);
        continue;
      }
      if ($type === 'webform_computed_token') {
        continue;
      }
      $title = $element['#title'] ?? '';
      if ($title !== '') {
        $map[$this->normalizeSurveyKey($title)] = $key;
      }
      $elementMap[$key] = $element;
    }
  }

  protected function matchSurveyKey(array $map, string $question): ?string {
    $normalized = $this->normalizeSurveyKey($question);
    return $map[$normalized] ?? NULL;
  }

  protected function normalizeSurveyKey(string $value): string {
    $value = strtolower(trim($value));
    $value = preg_replace('/\s+/', ' ', $value);
    $value = preg_replace('/[^a-z0-9 ]/', '', $value);
    return $value;
  }

  protected function formatSurveyAnswer(array $elementMap, string $key, string $answer) {
    $element = $elementMap[$key] ?? NULL;
    $type = is_array($element) ? ($element['#type'] ?? '') : '';
    $options = is_array($element) ? ($element['#options'] ?? []) : [];
    if (in_array($type, ['checkboxes', 'webform_checkboxes_other'], TRUE)) {
      $parts = preg_split('/\s*[,;|]\s*/', $answer) ?: [];
      $values = [];
      foreach ($parts as $part) {
        $part = trim($part);
        if ($part === '') {
          continue;
        }
        if (isset($options[$part])) {
          $values[] = $part;
          continue;
        }
        $matched = $this->matchOptionByLabel($options, $part);
        if ($matched !== NULL) {
          $values[] = $matched;
        }
      }
      return array_values(array_unique($values));
    }
    if ($type === 'radios') {
      if (isset($options[$answer])) {
        return $answer;
      }
      $matched = $this->matchOptionByLabel($options, $answer);
      if ($matched !== NULL) {
        return $matched;
      }
    }
    return $answer;
  }

  protected function matchOptionByLabel(array $options, string $label): ?string {
    $normalized = strtolower(trim($label));
    foreach ($options as $key => $optionLabel) {
      if (strtolower(trim((string) $optionLabel)) === $normalized) {
        return (string) $key;
      }
    }
    return NULL;
  }

  protected function cleanupCreatedEntities(array $created): void {
    if (empty($created)) {
      return;
    }
    $byType = [];
    foreach ($created as $entity) {
      if (!$entity instanceof ContentEntityInterface) {
        continue;
      }
      $byType[$entity->getEntityTypeId()][$entity->id()] = $entity;
    }
    foreach ($byType as $entityType => $entities) {
      $storage = $this->entityTypeManager->getStorage($entityType);
      $storage->delete($entities);
    }
  }

  protected function extractQuestionAnswerPairs(array $context, string $type): array {
    $dataKey = $type . '_data';
    if (!empty($context[$dataKey]) && is_array($context[$dataKey])) {
      return $this->normalizeQuestionAnswerPairs($context[$dataKey]);
    }

    $questions = $this->ensureStringList($context[$type . '_questions'] ?? []);
    $answers = $this->ensureStringList($context[$type . '_answers'] ?? []);
    $pairs = [];
    $count = max(count($questions), count($answers));
    for ($i = 0; $i < $count; $i++) {
      $pairs[] = [
        'question' => $questions[$i] ?? '',
        'answer' => $answers[$i] ?? '',
      ];
    }
    return $pairs;
  }

  protected function normalizeQuestionAnswerPairs(array $pairs): array {
    $normalized = [];
    foreach ($pairs as $pair) {
      if (!is_array($pair)) {
        continue;
      }
      $normalized[] = [
        'question' => trim((string) ($pair['question'] ?? '')),
        'answer' => trim((string) ($pair['answer'] ?? '')),
      ];
    }
    return $normalized;
  }

  protected function ensureStringList($value): array {
    if (is_string($value)) {
      $value = trim($value);
      return $value === '' ? [] : [$value];
    }
    if (is_array($value)) {
      return array_values(array_map('strval', $value));
    }
    return [];
  }

  /**
   * Locate webinar presentation course by GoTo key variants.
   */
  protected function findCourseByWebinarKey(string $key): ?NodeInterface {
    $variants = $this->buildKeyVariants($key);
    if (empty($variants)) {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $query = $storage->getQuery()
      ->condition('type', ['webinar_presentation', 'manufacturer_webinar'], 'IN')
      ->accessCheck(FALSE);
    $or = $query->orConditionGroup();
    foreach ($variants as $variant) {
      $or->condition('field_webinar_id', $variant, 'CONTAINS');
    }
    $query->condition($or);
    $nids = $query->execute();
    if (empty($nids)) {
      return NULL;
    }
    $courses = $storage->loadMultiple($nids);
    if (!$courses) {
      return NULL;
    }
    $normalizedTarget = $this->normalizeKey($key);
    foreach ($courses as $course) {
    $courseKey = $course->get('field_webinar_id')->value ?? '';
      if ($this->normalizeKey($courseKey) === $normalizedTarget) {
        return $course;
      }
    }
    return NULL;
  }

  /**
   * Locate webinar presentation by GoTo webinar ID.
   */
  protected function findPresentationByWebinarId(string $webinarId): ?NodeInterface {
    $variants = $this->buildKeyVariants($webinarId);
    if (empty($variants)) {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $query = $storage->getQuery()
      ->condition('type', ['webinar_presentation', 'manufacturer_webinar'], 'IN')
      ->accessCheck(FALSE);
    $or = $query->orConditionGroup();
    foreach ($variants as $variant) {
      $or->condition('field_webinar_id', $variant, 'CONTAINS');
    }
    $query->condition($or);
    $nids = $query->execute();
    if (empty($nids)) {
      return NULL;
    }
    $nodes = $storage->loadMultiple($nids);
    if (!$nodes) {
      return NULL;
    }
    $normalizedTarget = $this->normalizeKey($webinarId);
    foreach ($nodes as $node) {
      $nodeIdValue = $node->get('field_webinar_id')->value ?? '';
      if ($this->normalizeKey($nodeIdValue) === $normalizedTarget) {
        return $node;
      }
    }
    return NULL;
  }

  /**
   * Resolve the webinar course node for a presentation.
   */
  protected function findWebinarCourseForPresentation(NodeInterface $presentation): ?NodeInterface {
    if ($presentation->hasField('field_webinar_course') && !$presentation->get('field_webinar_course')->isEmpty()) {
      $course = $presentation->get('field_webinar_course')->entity;
      if ($course instanceof NodeInterface) {
        return $course;
      }
    }
    $bundle = $presentation->bundle();
    if (in_array($bundle, ['manufacturer_webinar', 'manufacturer_course', 'webinar_course'], TRUE)) {
      return $presentation;
    }
    return NULL;
  }

  /**
   * Locate webinar course by GoTo webinar ID on course-type nodes.
   */
  protected function findCourseByWebinarId(string $webinarId): ?NodeInterface {
    $variants = $this->buildKeyVariants($webinarId);
    if (empty($variants)) {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $query = $storage->getQuery()
      ->condition('type', ['webinar_course', 'manufacturer_course'], 'IN')
      ->accessCheck(FALSE);
    $or = $query->orConditionGroup();
    foreach ($variants as $variant) {
      $or->condition('field_webinar_id', $variant, 'CONTAINS');
    }
    $query->condition($or);
    $nids = $query->execute();
    if (empty($nids)) {
      return NULL;
    }
    $nodes = $storage->loadMultiple($nids);
    if (!$nodes) {
      return NULL;
    }
    $normalizedTarget = $this->normalizeKey($webinarId);
    foreach ($nodes as $node) {
      $nodeIdValue = $node->get('field_webinar_id')->value ?? '';
      if ($this->normalizeKey($nodeIdValue) === $normalizedTarget) {
        return $node;
      }
    }
    return NULL;
  }

  /**
   * Find existing webinar quiz for a course.
   */
  protected function findQuizForCourse(NodeInterface $course): ?ContentEntityInterface {
    $storage = $this->entityTypeManager->getStorage('quiz');
    $ids = $storage->getQuery()
      ->condition('type', 'webinar_presentation_quiz')
      ->condition('field_course.target_id', $course->id())
      ->accessCheck(FALSE)
      ->range(0, 1)
      ->execute();
    if (empty($ids)) {
      return NULL;
    }
    $quizzes = $storage->loadMultiple($ids);
    return $quizzes ? reset($quizzes) : NULL;
  }

  /**
   * Find existing webinar quiz for a presentation node.
   */
  protected function findQuizForPresentation(NodeInterface $presentation): ?ContentEntityInterface {
    $storage = $this->entityTypeManager->getStorage('quiz');
    $ids = $storage->getQuery()
      ->condition('type', 'webinar_presentation_quiz')
      ->condition('field_course.target_id', $presentation->id())
      ->accessCheck(FALSE)
      ->range(0, 1)
      ->execute();
    if (empty($ids)) {
      return NULL;
    }
    $quizzes = $storage->loadMultiple($ids);
    return $quizzes ? reset($quizzes) : NULL;
  }

  /**
   * Build variations of a GoTo webinar key for matching.
   */
  protected function buildKeyVariants(string $key): array {
    $key = trim($key);
    $variants = [];
    if ($key !== '') {
      $variants[] = $key;
    }
    $normalized = $this->normalizeKey($key);
    if ($normalized !== '' && $normalized !== $key) {
      $variants[] = $normalized;
    }
    if ($normalized !== '' && strlen($normalized) === 9) {
      $variants[] = substr($normalized, 0, 3) . '-' . substr($normalized, 3, 3) . '-' . substr($normalized, 6);
      $variants[] = substr($normalized, 0, 3) . ' ' . substr($normalized, 3, 3) . ' ' . substr($normalized, 6);
    }
    return array_values(array_unique(array_filter($variants)));
  }

  /**
   * Normalize webinar keys by stripping non-alphanumerics.
   */
  protected function normalizeKey(string $key): string {
    return preg_replace('/[^0-9A-Za-z]/', '', strtolower(trim($key)));
  }

}
