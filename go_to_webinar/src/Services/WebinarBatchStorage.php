<?php

namespace Drupal\go_to_webinar\Services;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Logger\LoggerChannelInterface;
use Drupal\Core\Password\PasswordGeneratorInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\go_to_webinar\Services\WebinarResultStorageService;
use Drupal\node\NodeInterface;
use Drupal\user\UserInterface;

/**
 * Persists webinar batches/attendees using node entities.
 */
class WebinarBatchStorage {
  use StringTranslationTrait;

  /**
   * Batch bundle machine name.
  */
  public const BUNDLE = 'event_attendance_batch';

  /**
   * Attendee bundle machine name.
   */
  public const ATTENDEE_BUNDLE = 'webinar_attendee';

  /**
   * Custom attendee table name.
   */
  public const ATTENDEE_TABLE = 'go_to_webinar_attendee';

  protected EntityTypeManagerInterface $entityTypeManager;
  protected LoggerChannelInterface $logger;
  protected PasswordGeneratorInterface $passwordGenerator;
  protected WebinarResultStorageService $resultStorage;
  protected Connection $database;

  public function __construct(EntityTypeManagerInterface $entityTypeManager, LoggerChannelInterface $logger, PasswordGeneratorInterface $passwordGenerator, WebinarResultStorageService $resultStorage, Connection $database) {
    $this->entityTypeManager = $entityTypeManager;
    $this->logger = $logger;
    $this->passwordGenerator = $passwordGenerator;
    $this->resultStorage = $resultStorage;
    $this->database = $database;
  }

  /**
   * Create a batch node.
   */
  public function createBatch(array $metadata): NodeInterface {
    $this->ensureContentTypes();
    /** @var \Drupal\node\NodeStorageInterface $storage */
    $storage = $this->entityTypeManager->getStorage('node');
    // Prefer the webinar title (column B1) from the CSV for the node title.
    // Fall back to the webinar key, then a generic placeholder.
    $webinarKey = trim((string) ($metadata['webinar_key'] ?? ''));
    $webinarTitle = trim((string) ($metadata['webinar_title'] ?? ''));
    $initialTitle = $webinarTitle !== '' ? $webinarTitle : ($webinarKey !== '' ? $webinarKey : 'Pending batch');
    $node = $storage->create([
      'type' => self::BUNDLE,
      'title' => $initialTitle,
      'status' => 0,
    ]);
    $node->set('field_webinar_key', $webinarKey);
    $node->set('field_webinar_title', $metadata['webinar_title'] ?? '');
    // $node->set('field_sponsor', $metadata['sponsor'] ?? '');
    $node->set('field_sponsor_provider', $metadata['sponsor'] ?? '');
    $node->set('field_presenter', $metadata['presenter'] ?? '');
    $node->set('field_display_date', $metadata['display_date'] ?? '');
    $presentation = $this->loadPresentationByWebinarId($webinarKey);
    $actualStart = $presentation ? $this->extractPresentationStart($presentation) : NULL;
    if (!$actualStart && !empty($metadata['actual_start'])) {
      $actualStart = (int) $metadata['actual_start'];
    }
    if ($presentation) {
      $node->set('field_webinar_presentation', ['target_id' => $presentation->id()]);
      $groupManager = $this->extractGroupManagerUser($presentation);
      if ($groupManager) {
        $node->set('field_group_manager', ['target_id' => $groupManager]);
      }
    }
    if ($actualStart) {
      $node->set('field_actual_start', $actualStart);
    }
    if (isset($metadata['duration_minutes'])) {
      $node->set('field_duration_minutes', (int) $metadata['duration_minutes']);
    }
    if (isset($metadata['registered_total'])) {
      $node->set('field_registered_total', (int) $metadata['registered_total']);
    }
    if (isset($metadata['attended_total'])) {
      $node->set('field_attended_total', (int) $metadata['attended_total']);
    }
    $node->set('field_batch_status', 'pending');
    $node->set('field_entry_type', 1);
    $bodyValue = $this->buildBatchBody($metadata, $presentation);
    if ($bodyValue !== '') {
      $node->set('body', [
        'value' => $bodyValue,
        'format' => 'basic_html',
      ]);
    }
    $node->save();

    // Keep an internal batch label for identifiers and routes, but do not
    // overwrite the node title so it remains the human-friendly webinar title.
    $label = $webinarKey !== '' ? $webinarKey : sprintf('Batch-%05d', $node->id());
    $node->set('field_batch_label', $label);
    $node->save();
    return $node;
  }

  /**
   * Create attendee nodes referencing the batch.
   */
  public function addAttendees(int $batchId, array $attendees): void {
    $this->ensureContentTypes();
    $batch = $this->loadBatch($batchId);
    if (!$batch) {
      throw new \InvalidArgumentException('Invalid batch id.');
    }
    $this->ensureAttendeeTable();
    $timestamp = \Drupal::time()->getRequestTime();
    foreach ($attendees as $attendee) {
      $values = $this->buildAttendeeValues($attendee, $batchId, $timestamp);
      $this->database->insert(self::ATTENDEE_TABLE)->fields($values)->execute();
    }
    if (!$batch->get('field_batch_metadata')->isEmpty()) {
      $batch->set('field_batch_metadata', NULL);
      $batch->save();
    }
  }

  /**
   * Create or update an attendee from manual form input.
   */
  public function saveAttendeeRecord(int $batchId, array $values, ?int $attendeeId = NULL): array {
    $this->ensureAttendeeTable();
    $timestamp = \Drupal::time()->getRequestTime();
    $email = strtolower(trim($values['email'] ?? ''));
    $minutes = (int) ($values['minutes'] ?? 0);
    $score = array_key_exists('score', $values) ? (int) $values['score'] : $minutes;
    $fields = [
      'batch_id' => $batchId,
      'first_name' => $values['first_name'] ?? '',
      'last_name' => $values['last_name'] ?? '',
      'email' => $email,
      'minutes' => $minutes,
      'score' => $score,
      'status' => $values['status'] ?? 'pending',
      'user_uid' => $values['user_uid'] ?? NULL,
      'role' => $values['role'] ?? '',
      'registration_time' => $this->normalizeTimestamp($values['registration_time'] ?? NULL),
      'time_start' => $this->normalizeTimestamp($values['time_start'] ?? NULL),
      'time_end' => $this->normalizeTimestamp($values['time_end'] ?? NULL),
      'raw_join_leave' => $values['raw_join_leave'] ?? NULL,
      'interest_rating' => $values['interest_rating'] ?? NULL,
      'attended' => !empty($values['attended']) ? 1 : 0,
      'unsubscribed' => !empty($values['unsubscribed']) ? 1 : 0,
      'poll_data' => $values['poll_data'] ?? NULL,
      'webinar_questions' => $values['webinar_questions'] ?? NULL,
      'webinar_answers' => $values['webinar_answers'] ?? NULL,
      'survey_questions' => $values['survey_questions'] ?? NULL,
      'survey_answers' => $values['survey_answers'] ?? NULL,
    ];
    if (isset($values['poll_questions'])) {
      $fields['poll_questions'] = $values['poll_questions'];
    }
    if (isset($values['poll_answers'])) {
      $fields['poll_answers'] = $values['poll_answers'];
    }

    if ($attendeeId) {
      $fields['changed'] = $timestamp;
      $this->database->update(self::ATTENDEE_TABLE)
        ->fields($fields)
        ->condition('id', $attendeeId)
        ->execute();
      return $this->loadAttendee($attendeeId);
    }

    $fields['uuid'] = \Drupal::service('uuid')->generate();
    $fields['created'] = $timestamp;
    $fields['changed'] = $timestamp;
    $attendeeId = $this->database->insert(self::ATTENDEE_TABLE)
      ->fields($fields)
      ->execute();
    return $this->loadAttendee($attendeeId);
  }

  /**
   * Delete an attendee record.
   */
  public function deleteAttendeeRecord(int $attendeeId): void {
    $this->ensureAttendeeTable();
    $this->database->delete(self::ATTENDEE_TABLE)
      ->condition('id', $attendeeId)
      ->execute();
  }

  /**
   * Build a simple HTML summary describing the batch.
   */
  protected function buildBatchBody(array $metadata, ?NodeInterface $presentation = NULL): string {
    $parts = [];
    $esc = function ($v) { return \Drupal\Component\Utility\Html::escape((string) $v); };
    if (!empty($metadata['webinar_title'])) {
      $parts[] = '<strong>' . $this->t('Title') . ':</strong> ' . $esc($metadata['webinar_title']);
    }
    if (!empty($metadata['display_date'])) {
      $parts[] = '<strong>' . $this->t('Date') . ':</strong> ' . $esc($metadata['display_date']);
    }
    if (!empty($metadata['presenter'])) {
      $parts[] = '<strong>' . $this->t('Presenter') . ':</strong> ' . $esc($metadata['presenter']);
    }
    if (!empty($metadata['sponsor'])) {
      $parts[] = '<strong>' . $this->t('Sponsor') . ':</strong> ' . $esc($metadata['sponsor']);
    }
    if ($presentation && $presentation->hasField('field_webinar_course') && !$presentation->get('field_webinar_course')->isEmpty()) {
      $course = $presentation->get('field_webinar_course')->entity;
      if ($course instanceof NodeInterface) {
        $parts[] = '<strong>' . $this->t('Course') . ':</strong> ' . $course->label();
      }
    }
    return empty($parts) ? '' : implode('<br />', $parts);
  }

  public function loadPresentationByWebinarId(string $webinarId): ?NodeInterface {
    if ($webinarId === '') {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $bundles = ['webinar_presentation', 'manufacturer_webinar'];

    // Generate flexible key variants: exact, digits-only, dashed (###-###-###).
    $candidates = [];
    $trimmed = trim($webinarId);
    if ($trimmed !== '') {
      $candidates[] = $trimmed;
    }
    $digits = preg_replace('/\D+/', '', $trimmed);
    if (!empty($digits)) {
      if (!in_array($digits, $candidates, TRUE)) {
        $candidates[] = $digits;
      }
      if (strlen($digits) === 9) {
        $dashed = substr($digits, 0, 3) . '-' . substr($digits, 3, 3) . '-' . substr($digits, 6, 3);
        if (!in_array($dashed, $candidates, TRUE)) {
          $candidates[] = $dashed;
        }
      }
    }

    foreach ($candidates as $value) {
      $query = $storage->getQuery()
        ->condition('field_webinar_id', $value)
        ->condition('type', $bundles, 'IN')
        ->accessCheck(FALSE)
        ->range(0, 1);
      $nids = $query->execute();
      if (!empty($nids)) {
        $nid = reset($nids);
        $entity = $storage->load($nid);
        if ($entity instanceof NodeInterface) {
          return $entity;
        }
      }
    }
    return NULL;
  }

  /**
   * Check if a presentation node exists for the given webinar key.
   */
  public function presentationExistsForWebinarKey(string $webinarId): bool {
    return (bool) $this->loadPresentationByWebinarId($webinarId);
  }

  protected function extractPresentationStart(NodeInterface $presentation): ?int {
    // Prefer event date via helper if available.
    if (function_exists('go_to_webinar_extract_start_timestamp')) {
      [$ts] = go_to_webinar_extract_start_timestamp($presentation);
      if ($ts) {
        return (int) $ts;
      }
    }
    if ($presentation->hasField('field_event_date') && !$presentation->get('field_event_date')->isEmpty()) {
      $item = $presentation->get('field_event_date')->first();
      if ($item) {
        $v = $item->getValue();
        $cand = $v['value'] ?? $v['start_value'] ?? $v['date'] ?? NULL;
        if ($cand) {
          $ts = is_numeric($cand) ? (int) $cand : strtotime($cand);
          if ($ts) {
            return $ts;
          }
        }
      }
    }
    if ($presentation->hasField('field_actual_start') && !$presentation->get('field_actual_start')->isEmpty()) {
      return (int) $presentation->get('field_actual_start')->value;
    }
    return NULL;
  }

  protected function extractGroupManagerUser(NodeInterface $presentation): ?int {
    if ($presentation->hasField('field_group_manager') && !$presentation->get('field_group_manager')->isEmpty()) {
      return (int) $presentation->get('field_group_manager')->target_id;
    }
    return NULL;
  }

  /**
   * Load batch node.
   */
  public function loadBatch(int $batchId): ?NodeInterface {
    $node = $this->entityTypeManager->getStorage('node')->load($batchId);
    if (!$node instanceof NodeInterface) {
      return NULL;
    }
    return $node->bundle() === self::BUNDLE ? $node : NULL;
  }

  /**
   * Load attendee nodes for a batch, migrating metadata if needed.
   */
  public function loadAttendees(int $batchId): array {
    $this->ensureAttendeeTable();
    $query = $this->database->select(self::ATTENDEE_TABLE, 'a')
      ->fields('a')
      ->condition('batch_id', $batchId)
      ->orderBy('created', 'ASC');
    $rows = $query->execute()->fetchAllAssoc('id', \PDO::FETCH_ASSOC);
    if (empty($rows)) {
      $this->migrateLegacyMetadata($batchId);
      $rows = $query->execute()->fetchAllAssoc('id', \PDO::FETCH_ASSOC);
    }
    if (empty($rows)) {
      return [];
    }
    return array_map([$this, 'normalizeAttendeeRow'], array_values($rows));
  }

  /**
   * Assign attendee node to a user.
   */
  public function assignAttendeeUser(int $attendeeId, int $uid): void {
    $this->ensureAttendeeTable();
    $updated = $this->database->update(self::ATTENDEE_TABLE)
      ->fields([
        'user_uid' => $uid,
        'status' => 'ready',
        'changed' => \Drupal::time()->getRequestTime(),
      ])
      ->condition('id', $attendeeId)
      ->execute();
    if (!$updated) {
      throw new \InvalidArgumentException('Attendee not found.');
    }
  }

  /**
   * Create placeholder user and assign.
   */
  public function createUserForAttendee(int $attendeeId, array $values): int {
    $attendee = $this->loadAttendee($attendeeId);
    if (!$attendee) {
      throw new \InvalidArgumentException('Attendee not found.');
    }
    $mail = strtolower(trim($values['mail'] ?? $attendee['email'] ?? ''));
    $name = $values['name'] ?? $mail;
    $userStorage = $this->entityTypeManager->getStorage('user');
    $user = $userStorage->create([
      'name' => $name,
      'mail' => $mail,
      'status' => !empty($values['status']) ? 1 : 0,
      'pass' => $this->passwordGenerator->generate(),
    ]);
    $user->enforceIsNew(TRUE);
    $user->save();
    $uid = (int) $user->id();
    $this->assignAttendeeUser($attendeeId, $uid);
    return $uid;
  }

  /**
   * Check by webinar key.
   */
  public function batchExistsForWebinarKey(string $webinarKey): bool {
    if ($webinarKey === '') {
      return FALSE;
    }
    $count = $this->entityTypeManager->getStorage('node')->getQuery()
      ->condition('type', self::BUNDLE)
      ->condition('field_webinar_key', $webinarKey)
      ->accessCheck(TRUE)
      ->count()
      ->execute();
    return (bool) $count;
  }

  /**
   * Load attendee node.
   */
  public function loadAttendee(int $attendeeId): ?array {
    $this->ensureAttendeeTable();
    $row = $this->database->select(self::ATTENDEE_TABLE, 'a')
      ->fields('a')
      ->condition('id', $attendeeId)
      ->execute()
      ->fetchAssoc();
    return $row ? $this->normalizeAttendeeRow($row) : NULL;
  }

  /**
   * Attempt to migrate legacy metadata rows into attendee nodes.
   */
  protected function migrateLegacyMetadata(int $batchId): void {
    $batch = $this->loadBatch($batchId);
    if (!$batch || $batch->get('field_batch_metadata')->isEmpty()) {
      return;
    }
    $value = $batch->get('field_batch_metadata')->value;
    $decoded = json_decode($value, TRUE);
    if (!is_array($decoded) || empty($decoded['attendees'])) {
      $batch->set('field_batch_metadata', NULL);
      $batch->save();
      return;
    }
    try {
      $this->addAttendees($batchId, $decoded['attendees']);
    }
    catch (\Exception $e) {
      $this->logger->error('Failed migrating legacy attendee metadata for batch @id: @message', ['@id' => $batchId, '@message' => $e->getMessage()]);
    }
  }

  /**
   * Attempt to match user by email.
   */
  protected function matchUserByEmail(string $email): ?int {
    if ($email === '') {
      return NULL;
    }
    $users = $this->entityTypeManager->getStorage('user')->loadByProperties(['mail' => $email]);
    if (!$users) {
      return NULL;
    }
    $user = reset($users);
    return $user ? (int) $user->id() : NULL;
  }

  /**
   * Import ready attendees into quiz results and flag the batch.
   */
  public function importAttendeesToQuizResults(int $batchId): array {
    if (function_exists('go_to_webinar_ensure_batch_content_type')) {
      go_to_webinar_ensure_batch_content_type();
    }
    $batch = $this->loadBatch($batchId);
    if (!$batch) {
      throw new \InvalidArgumentException('Batch not found.');
    }
    $attendees = $this->loadAttendees($batchId);
    $imported = 0;
    $skipped = 0;
    $errors = [];

    try {
      $quizContext = $this->resultStorage->resolveWebinarQuizForBatch($batch);
    }
    catch (\Throwable $e) {
      $message = $e->getMessage();
      $this->markBatchAsError($batch, [$message]);
      \Drupal::messenger()->addError($message);
      return ['imported' => 0, 'skipped' => count($attendees)];
    }

    $quizNode = $quizContext['quiz'];
    $courseNode = $quizContext['course'];
    $currentUid = \Drupal::currentUser()->id();
    $batchDate = $this->resolveBatchDate($batch);
    $webinarKey = trim((string) $batch->get('field_webinar_key')->value);

    $quizResultStorage = $this->entityTypeManager->getStorage('quiz_result');
    foreach ($attendees as $attendee) {
      $status = strtolower($attendee['status'] ?? 'pending');
      $uid = (int) ($attendee['user_uid'] ?? 0);
      if ($status === 'skipped') {
        $skipped++;
        continue;
      }
      if (!$uid) {
        $uid = $this->ensureUserForAttendee($attendee);
        if (!$uid) {
          $mail = $attendee['email'] ?? 'unknown';
          $errors[] = sprintf('Unable to assign or create user for attendee %d (%s).', $attendee['id'], $mail);
        }
      }
      if (!$uid) {
        $skipped++;
        continue;
      }
      $user = $this->entityTypeManager->getStorage('user')->load($uid);
      if (!$user instanceof UserInterface) {
        $errors[] = sprintf('Attendee %d references missing user %d.', $attendee['id'], $uid);
        $skipped++;
        continue;
      }
      $score = (int) ($attendee['score'] ?? $attendee['minutes'] ?? 0);
      $context = [
        'score' => $score,
        'time_start' => $attendee['time_start'] ?? NULL,
        'time_end' => $attendee['time_end'] ?? NULL,
        'registration_time' => $attendee['registration_time'] ?? NULL,
        'batch_date' => $batchDate,
        'webinar_key' => $webinarKey,
        'uploaded_by' => $currentUid,
        'attended' => (int) ($attendee['attended'] ?? 0),
      ];
      $existingResultId = (int) ($attendee['quiz_result_id'] ?? 0);
      if ($existingResultId) {
        if ($existing = $quizResultStorage->load($existingResultId)) {
          $existing->delete();
        }
      }
      $result = NULL;
      try {
        $result = $this->resultStorage->createWebinarResult($user, $quizNode, $courseNode, $context);
      }
      catch (\Throwable $e) {
        $errors[] = sprintf('Quiz result creation failed for attendee %d: %s', $attendee['id'], $e->getMessage());
      }

      if ($result) {
        $this->updateAttendeeRow($attendee['id'], [
          'status' => 'imported',
          'quiz_result_id' => $result->id(),
          'user_uid' => $uid,
        ]);
        $imported++;
      }
      else {
        $skipped++;
      }
    }

    if (!empty($errors)) {
      $this->markBatchAsError($batch, $errors);
    }
    elseif ($imported > 0) {
      $batch->set('field_batch_status', 'imported');
      $batch->set('field_batch_error', NULL);
      if ($currentUid) {
        $batch->set('field_batch_approver', ['target_id' => $currentUid]);
        $batch->set('field_approved_by', ['target_id' => $currentUid]);
      }
      $batch->save();
    }

    return ['imported' => $imported, 'skipped' => $skipped];
  }

  /**
   * Rebuild quiz result for a single attendee.
   */
  public function rebuildAttendeeQuizResult(int $batchId, int $attendeeId): array {
    $batch = $this->loadBatch($batchId);
    $attendee = $this->loadAttendee($attendeeId);
    if (!$batch || !$attendee) {
      throw new \InvalidArgumentException('Batch or attendee not found.');
    }
    try {
      $quizContext = $this->resultStorage->resolveWebinarQuizForBatch($batch);
    }
    catch (\Throwable $e) {
      throw new \RuntimeException($e->getMessage());
    }
    $quizNode = $quizContext['quiz'];
    $courseNode = $quizContext['course'];
    $currentUid = \Drupal::currentUser()->id();
    $batchDate = $this->resolveBatchDate($batch);
    $webinarKey = trim((string) $batch->get('field_webinar_key')->value);

    if (in_array(strtolower($attendee['status'] ?? 'pending'), ['skipped', 'error'], TRUE)) {
      $this->updateAttendeeRow($attendee['id'], ['status' => 'ready']);
      $attendee['status'] = 'ready';
    }

    $existingResultId = (int) ($attendee['quiz_result_id'] ?? 0);
    $resultStorage = $this->entityTypeManager->getStorage('quiz_result');
    if ($existingResultId) {
      $existingResult = $resultStorage->load($existingResultId);
      if ($existingResult) {
        $existingResult->delete();
      }
      $this->updateAttendeeRow($attendee['id'], ['quiz_result_id' => NULL]);
      $attendee['quiz_result_id'] = NULL;
    }

    $uid = (int) ($attendee['user_uid'] ?? 0);
    if (!$uid) {
      $uid = $this->ensureUserForAttendee($attendee);
    }
    if (!$uid) {
      return ['imported' => 0, 'skipped' => 1];
    }
    $user = $this->entityTypeManager->getStorage('user')->load($uid);
    if (!$user instanceof UserInterface) {
      return ['imported' => 0, 'skipped' => 1];
    }
    $score = (int) ($attendee['score'] ?? $attendee['minutes'] ?? 0);
    $context = [
      'score' => $score,
      'time_start' => $attendee['time_start'] ?? NULL,
      'time_end' => $attendee['time_end'] ?? NULL,
      'registration_time' => $attendee['registration_time'] ?? NULL,
      'batch_date' => $batchDate,
      'webinar_key' => $webinarKey,
      'uploaded_by' => $currentUid,
      'attended' => (int) ($attendee['attended'] ?? 0),
    ];
    $resultId = NULL;
    try {
      $result = $this->resultStorage->createWebinarResult($user, $quizNode, $courseNode, $context);
      if ($result) {
        $resultId = $result->id();
      }
    }
    catch (\Throwable $e) {
      throw new \RuntimeException($e->getMessage());
    }
    if ($result) {
      $this->updateAttendeeRow($attendee['id'], [
        'status' => 'imported',
        'quiz_result_id' => $resultId,
        'user_uid' => $uid,
      ]);
      return ['imported' => 1, 'skipped' => 0, 'result_id' => $resultId];
    }
    return ['imported' => 0, 'skipped' => 1, 'result_id' => NULL];
  }

  /**
   * Delete a batch and all staged attendees.
   */
  public function deleteBatchWithAttendees(int $batchId): bool {
    $batch = $this->loadBatch($batchId);
    if (!$batch) {
      return FALSE;
    }
    $this->ensureAttendeeTable();
    try {
      $this->database->delete(self::ATTENDEE_TABLE)
        ->condition('batch_id', $batchId)
        ->execute();
    }
    catch (\Throwable $e) {
      $this->logger->error('Failed to delete attendees for batch @batch: @message', [
        '@batch' => $batchId,
        '@message' => $e->getMessage(),
      ]);
    }
    try {
      $batch->delete();
    }
    catch (\Throwable $e) {
      $this->logger->error('Failed to delete batch @batch: @message', [
        '@batch' => $batchId,
        '@message' => $e->getMessage(),
      ]);
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Import quiz results for selected attendees only.
   */
  public function importSpecificAttendees(int $batchId, array $attendeeIds): array {
    $this->ensureContentTypes();
    $batch = $this->loadBatch($batchId);
    if (!$batch) {
      throw new \InvalidArgumentException('Batch not found.');
    }
    try {
      $quizContext = $this->resultStorage->resolveWebinarQuizForBatch($batch);
    }
    catch (\Throwable $e) {
      throw new \RuntimeException($e->getMessage());
    }
    $quizNode = $quizContext['quiz'];
    $courseNode = $quizContext['course'];
    $currentUid = \Drupal::currentUser()->id();
    $batchDate = $this->resolveBatchDate($batch);
    $webinarKey = trim((string) $batch->get('field_webinar_key')->value);

    $this->ensureAttendeeTable();
    $idList = array_unique(array_map('intval', $attendeeIds));
    if (empty($idList)) {
      return ['created_ids' => [], 'updated_ids' => [], 'skipped' => 0];
    }
    $query = $this->database->select(self::ATTENDEE_TABLE, 'a')
      ->fields('a')
      ->condition('batch_id', $batchId)
      ->condition('id', $idList, 'IN');
    $attendees = array_map([$this, 'normalizeAttendeeRow'], $query->execute()->fetchAllAssoc('id', \PDO::FETCH_ASSOC));
    $skipped = 0;
    $createdIds = [];
    $updatedIds = [];
    $quizResultStorage = $this->entityTypeManager->getStorage('quiz_result');

    foreach ($attendees as $attendee) {
      $status = strtolower($attendee['status'] ?? 'pending');
      if ($status === 'skipped') {
        $skipped++;
        continue;
      }
      $uid = (int) ($attendee['user_uid'] ?? 0);
      if (!$uid) {
        $uid = $this->ensureUserForAttendee($attendee);
      }
      if (!$uid) {
        $skipped++;
        continue;
      }
      $user = $this->entityTypeManager->getStorage('user')->load($uid);
      if (!$user instanceof UserInterface) {
        $skipped++;
        continue;
      }
      $score = (int) ($attendee['score'] ?? $attendee['minutes'] ?? 0);
      $context = [
        'score' => $score,
        'time_start' => $attendee['time_start'] ?? NULL,
        'time_end' => $attendee['time_end'] ?? NULL,
        'registration_time' => $attendee['registration_time'] ?? NULL,
        'batch_date' => $batchDate,
        'webinar_key' => $webinarKey,
        'uploaded_by' => $currentUid,
        'attended' => (int) ($attendee['attended'] ?? 0),
      ];
      $existingResult = NULL;
      $existingResultId = (int) ($attendee['quiz_result_id'] ?? 0);
      if ($existingResultId) {
        $existingResult = $quizResultStorage->load($existingResultId);
      }
      if (!$existingResult) {
        $resultIds = $quizResultStorage->getQuery()
          ->condition('uid', $uid)
          ->condition('quiz_id', $quizNode->id())
          ->accessCheck(FALSE)
          ->range(0, 1)
          ->execute();
        if (!empty($resultIds)) {
          $existingResult = $quizResultStorage->load(reset($resultIds));
        }
      }
      if ($existingResult) {
        $existingResult->delete();
      }

      try {
        $result = $this->resultStorage->createWebinarResult($user, $quizNode, $courseNode, $context);
      }
      catch (\Throwable $e) {
        $result = NULL;
      }
      if ($result) {
        $this->updateAttendeeRow($attendee['id'], [
          'status' => 'imported',
          'quiz_result_id' => $result->id(),
          'user_uid' => $uid,
        ]);
        if ($existingResultId) {
          $updatedIds[] = $attendee['id'];
        }
        else {
          $createdIds[] = $attendee['id'];
        }
      }
      else {
        $skipped++;
      }
    }

    if (!empty($createdIds) || !empty($updatedIds)) {
      $batch->set('field_batch_status', 'imported');
      if (
        $batch->hasField('field_approved_by')
        && $batch->get('field_approved_by')->isEmpty()
        && $batch->hasField('field_batch_approver')
        && !$batch->get('field_batch_approver')->isEmpty()
      ) {
        $batch->set('field_approved_by', $batch->get('field_batch_approver')->getValue());
      }
      $batch->save();
    }

    return [
      'created_ids' => $createdIds,
      'updated_ids' => $updatedIds,
      'skipped' => $skipped,
    ];
  }

  protected function resolveBatchDate(NodeInterface $batch): int {
    $timestamp = $batch->get('field_actual_start')->value ?? NULL;
    if ($timestamp) {
      return (int) $timestamp;
    }
    return (int) $batch->getCreatedTime();
  }

  protected function markBatchAsError(NodeInterface $batch, array $errors): void {
    $messages = array_unique(array_filter($errors));
    $batch->set('field_batch_status', 'error');
    $batch->set('field_batch_error', implode("\n", $messages));
    $batch->save();
  }

  /**
   * Ensure the batch/attendee node types exist before saving data.
   */
  protected function ensureContentTypes(): void {
    if (function_exists('go_to_webinar_ensure_batch_content_type')) {
      go_to_webinar_ensure_batch_content_type();
    }
  }

  /**
   * Convert poll data into a normalized JSON string.
   */
  protected function encodePollData(array $attendee): string {
    $pairs = $attendee['poll_data'] ?? NULL;
    if (!is_array($pairs) || empty($pairs)) {
      $questions = $attendee['poll_questions'] ?? [];
      $answers = $attendee['poll_answers'] ?? [];
      $pairs = [];
      foreach ($questions as $index => $question) {
        $question = trim((string) $question);
        $answer = trim((string) ($answers[$index] ?? ''));
        if ($question === '' && $answer === '') {
          continue;
        }
        $pairs[] = [
          'question' => $question,
          'answer' => $answer,
        ];
      }
    }
    return json_encode($pairs ?? []);
  }

  /**
   * Normalize parallel question/answer arrays into indexed lists.
   */
  protected function normalizeQAEntries(array $questions, array $answers): array {
    $normalizedQuestions = [];
    $normalizedAnswers = [];
    $count = max(count($questions), count($answers));
    for ($i = 0; $i < $count; $i++) {
      $question = trim((string) ($questions[$i] ?? ''));
      $answer = trim((string) ($answers[$i] ?? ''));
      if ($question === '' && $answer === '') {
        continue;
      }
      $normalizedQuestions[] = $question;
      $normalizedAnswers[] = $answer;
    }
    return [$normalizedQuestions, $normalizedAnswers];
  }

  /**
   * Auto-create Drupal users for attendees lacking assignments.
   */
  public function autoCreateUsers(array $attendeeIds): array {
    $created = 0;
    $skipped = 0;
    foreach ($attendeeIds as $attendeeId) {
      $attendee = $this->loadAttendee((int) $attendeeId);
      if (!$attendee || !empty($attendee['user_uid'])) {
        $skipped++;
        continue;
      }
      $mail = strtolower(trim($attendee['email'] ?? ''));
      if ($mail === '' || $this->matchUserByEmail($mail)) {
        $skipped++;
        continue;
      }
      $username = $this->generateUniqueUsername($attendee, $mail);
      try {
        $uid = $this->createUserForAttendee((int) $attendeeId, [
          'mail' => $mail,
          'name' => $username,
          'status' => 0,
        ]);
        if ($uid) {
          $created++;
        }
        else {
          $skipped++;
        }
      }
      catch (\Throwable $e) {
        $this->logger->error('Failed to auto-create user for attendee @attendee: @message', ['@attendee' => $attendeeId, '@message' => $e->getMessage()]);
        $skipped++;
      }
    }

    return ['created' => $created, 'skipped' => $skipped];
  }

  /**
   * Remove quiz results for selected attendees and reset their status.
   */
  public function resetAttendeeQuizResults(int $batchId, array $attendeeIds): array {
    $this->ensureContentTypes();
    $batch = $this->loadBatch($batchId);
    if (!$batch) {
      throw new \InvalidArgumentException('Batch not found.');
    }
    $attendeeIds = array_unique(array_map('intval', $attendeeIds));
    if (empty($attendeeIds)) {
      return ['deleted' => 0, 'missing' => 0, 'reset' => 0];
    }

    try {
      $quizContext = $this->resultStorage->resolveWebinarQuizForBatch($batch);
    }
    catch (\Throwable $e) {
      throw new \RuntimeException($e->getMessage());
    }
    $quizId = (int) $quizContext['quiz']->id();

    $this->ensureAttendeeTable();
    $quizResultStorage = $this->entityTypeManager->getStorage('quiz_result');
    $query = $this->database->select(self::ATTENDEE_TABLE, 'a')
      ->fields('a')
      ->condition('batch_id', $batchId)
      ->condition('id', $attendeeIds, 'IN');
    $attendees = array_map([$this, 'normalizeAttendeeRow'], $query->execute()->fetchAllAssoc('id', \PDO::FETCH_ASSOC));

    $deleted = 0;
    $missing = 0;
    $reset = 0;
    $notImported = 0;
    $webinarKey = trim((string) $batch->get('field_webinar_key')->value);
    foreach ($attendees as $attendee) {
      $status = strtolower($attendee['status'] ?? 'pending');
      if ($status !== 'imported') {
        $notImported++;
        continue;
      }
      $quizResult = NULL;
      $resultId = (int) ($attendee['quiz_result_id'] ?? 0);
      if ($resultId) {
        $quizResult = $quizResultStorage->load($resultId);
      }
      if (!$quizResult) {
        $uid = (int) ($attendee['user_uid'] ?? 0);
        if (!$uid) {
          $uid = $this->ensureUserForAttendee($attendee) ?? 0;
        }
        if ($uid) {
          $query = $quizResultStorage->getQuery()
            ->condition('uid', $uid)
            ->accessCheck(FALSE)
            ->range(0, 1);
          if ($quizId) {
            $query->condition('quiz_id', $quizId);
          }
          if ($webinarKey !== '') {
            $query->condition('field_webinar_key.value', $webinarKey);
          }
          $resultIds = $query->execute();
          if (!empty($resultIds)) {
            $quizResult = $quizResultStorage->load(reset($resultIds));
          }
        }
      }
      if ($quizResult) {
        $quizResult->delete();
        $deleted++;
      }
      else {
        $missing++;
      }
      $this->updateAttendeeRow($attendee['id'], [
        'quiz_result_id' => NULL,
        'status' => 'ready',
      ]);
      $reset++;
    }

    if ($reset > 0) {
      $batch->set('field_batch_status', 'in_review');
      $batch->save();
    }

    return [
      'deleted' => $deleted,
      'missing' => $missing,
      'reset' => $reset,
      'not_imported' => $notImported,
    ];
  }

  /**
   * Ensure an attendee has a user; create blocked account if needed.
   */
  protected function ensureUserForAttendee(array $attendee): ?int {
    $uid = (int) ($attendee['user_uid'] ?? 0);
    if ($uid) {
      return $uid;
    }
    $email = strtolower(trim($attendee['email'] ?? ''));
    if ($email === '') {
      return NULL;
    }
    $existing = $this->matchUserByEmail($email);
    if ($existing) {
      $this->assignAttendeeUser((int) $attendee['id'], $existing);
      return $existing;
    }
    try {
      return $this->createUserForAttendee((int) $attendee['id'], [
        'mail' => $email,
        'name' => $email,
        'status' => 0,
      ]);
    }
    catch (\Throwable $e) {
      $this->logger->error('Auto-create user failed for attendee @id: @message', [
        '@id' => $attendee['id'],
        '@message' => $e->getMessage(),
      ]);
      return NULL;
    }
  }

  /**
   * Build a unique username for a new attendee account.
   */
  protected function generateUniqueUsername(array $attendee, string $mail): string {
    $label = trim(($attendee['first_name'] ?? '') . ' ' . ($attendee['last_name'] ?? ''));
    if ($label === '' && !empty($attendee['email'])) {
      $label = strstr($attendee['email'], '@', TRUE) ?: '';
    }
    if ($label === '') {
      $label = strstr($mail, '@', TRUE) ?: 'attendee';
    }
    $base = preg_replace('/[^a-z0-9_]+/i', '_', strtolower($label));
    $base = trim($base, '_') ?: 'attendee';

    $username = $base;
    $suffix = 1;
    $userStorage = $this->entityTypeManager->getStorage('user');
    while ($userStorage->loadByProperties(['name' => $username])) {
      $username = $base . '_' . $suffix;
      $suffix++;
    }
    return $username;
  }

  /**
   * Ensure the attendee table exists.
   */
  protected function ensureAttendeeTable(): void {
    $schema = $this->database->schema();
    if ($schema->tableExists(self::ATTENDEE_TABLE)) {
      return;
    }
    $definition = NULL;
    if (function_exists('go_to_webinar_schema')) {
      $tables = go_to_webinar_schema();
      $definition = $tables[self::ATTENDEE_TABLE] ?? NULL;
    }
    // Fallback: inline schema definition in case hook_schema() is not loaded.
    if ($definition === NULL) {
      $definition = [
        'description' => 'Stores staged attendee records for webinar attendance batches.',
        'fields' => [
          'id' => ['type' => 'serial', 'unsigned' => TRUE, 'not null' => TRUE],
          'uuid' => ['type' => 'varchar', 'length' => 128, 'not null' => FALSE],
          'batch_id' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => TRUE],
          'first_name' => ['type' => 'varchar', 'length' => 255, 'not null' => FALSE],
          'last_name' => ['type' => 'varchar', 'length' => 255, 'not null' => FALSE],
          'email' => ['type' => 'varchar', 'length' => 255, 'not null' => TRUE, 'default' => ''],
          'minutes' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
          'score' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
          'status' => ['type' => 'varchar', 'length' => 32, 'not null' => TRUE, 'default' => 'pending'],
          'user_uid' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => FALSE],
          'role' => ['type' => 'varchar', 'length' => 64, 'not null' => FALSE],
          'registration_time' => ['type' => 'int', 'not null' => FALSE],
          'time_start' => ['type' => 'int', 'not null' => FALSE],
          'time_end' => ['type' => 'int', 'not null' => FALSE],
          'raw_join_leave' => ['type' => 'text', 'size' => 'big', 'not null' => FALSE],
          'interest_rating' => ['type' => 'varchar', 'length' => 64, 'not null' => FALSE],
          'attended' => ['type' => 'int', 'size' => 'tiny', 'not null' => TRUE, 'default' => 0],
          'unsubscribed' => ['type' => 'int', 'size' => 'tiny', 'not null' => TRUE, 'default' => 0],
          'poll_questions' => ['type' => 'text', 'size' => 'big', 'not null' => FALSE],
          'poll_answers' => ['type' => 'text', 'size' => 'big', 'not null' => FALSE],
          'poll_data' => ['type' => 'text', 'size' => 'big', 'not null' => FALSE],
          'webinar_questions' => ['type' => 'text', 'size' => 'big', 'not null' => FALSE],
          'webinar_answers' => ['type' => 'text', 'size' => 'big', 'not null' => FALSE],
          'survey_questions' => ['type' => 'text', 'size' => 'big', 'not null' => FALSE],
          'survey_answers' => ['type' => 'text', 'size' => 'big', 'not null' => FALSE],
          'quiz_result_id' => ['type' => 'int', 'unsigned' => TRUE, 'not null' => FALSE],
          'created' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
          'changed' => ['type' => 'int', 'not null' => TRUE, 'default' => 0],
        ],
        'primary key' => ['id'],
        'indexes' => [
          'batch_id' => ['batch_id'],
          'email' => ['email'],
          'status' => ['status'],
          'user_uid' => ['user_uid'],
          'quiz_result' => ['quiz_result_id'],
        ],
      ];
    }
    if ($definition) {
      $schema->createTable(self::ATTENDEE_TABLE, $definition);
    }
  }

  /**
   * List of attendee table columns managed by this service.
   */
  protected function attendeeColumns(): array {
    return [
      'id',
      'uuid',
      'batch_id',
      'first_name',
      'last_name',
      'email',
      'minutes',
      'score',
      'status',
      'user_uid',
      'role',
      'registration_time',
      'time_start',
      'time_end',
      'raw_join_leave',
      'interest_rating',
      'attended',
      'unsubscribed',
      'poll_questions',
      'poll_answers',
      'poll_data',
      'webinar_questions',
      'webinar_answers',
      'survey_questions',
      'survey_answers',
      'quiz_result_id',
      'created',
      'changed',
    ];
  }

  /**
   * Normalize a database row into a consistent attendee array.
   */
  protected function normalizeAttendeeRow(array $row): array {
    $row['id'] = (int) $row['id'];
    $row['batch_id'] = (int) $row['batch_id'];
    $row['minutes'] = (int) ($row['minutes'] ?? 0);
    $row['score'] = (int) ($row['score'] ?? 0);
    $row['user_uid'] = isset($row['user_uid']) ? (int) $row['user_uid'] : NULL;
    $row['registration_time'] = isset($row['registration_time']) ? (int) $row['registration_time'] : NULL;
    $row['time_start'] = isset($row['time_start']) ? (int) $row['time_start'] : NULL;
    $row['time_end'] = isset($row['time_end']) ? (int) $row['time_end'] : NULL;
    $row['attended'] = (int) ($row['attended'] ?? 0);
    $row['unsubscribed'] = (int) ($row['unsubscribed'] ?? 0);
    $row['quiz_result_id'] = isset($row['quiz_result_id']) ? (int) $row['quiz_result_id'] : NULL;
    $row['created'] = (int) ($row['created'] ?? 0);
    $row['changed'] = (int) ($row['changed'] ?? 0);
    $row['email'] = strtolower(trim((string) ($row['email'] ?? '')));
    $row['status'] = strtolower(trim((string) ($row['status'] ?? 'pending')));
    return $row;
  }

  /**
   * Normalize any timestamp input into an integer.
   */
  protected function normalizeTimestamp($value): ?int {
    if ($value === NULL || $value === '' || $value === 0) {
      return NULL;
    }
    if (is_numeric($value)) {
      return (int) $value;
    }
    $timestamp = strtotime((string) $value);
    return $timestamp ? (int) $timestamp : NULL;
  }

  /**
   * Build insert/update values for an attendee row.
   */
  protected function buildAttendeeValues(array $attendee, int $batchId, int $timestamp): array {
    $email = strtolower(trim($attendee['email'] ?? ''));
    $email = $this->sanitizeText($email, 255);
    $uid = $this->matchUserByEmail($email);
    $status = $uid ? 'ready' : 'pending';
    [$webinarQuestions, $webinarAnswers] = $this->normalizeQAEntries($attendee['webinar_questions'] ?? [], $attendee['webinar_answers'] ?? []);
    [$surveyQuestions, $surveyAnswers] = $this->normalizeQAEntries($attendee['survey_questions'] ?? [], $attendee['survey_answers'] ?? []);

    $values = [
      'uuid' => \Drupal::service('uuid')->generate(),
      'batch_id' => $batchId,
      'first_name' => $this->sanitizeText($attendee['first_name'] ?? '', 255),
      'last_name' => $this->sanitizeText($attendee['last_name'] ?? '', 255),
      'email' => $email,
      'minutes' => (int) ($attendee['minutes_in_session'] ?? 0),
      'score' => (int) ($attendee['score'] ?? $attendee['minutes_in_session'] ?? 0),
      'status' => $status,
      'user_uid' => $uid,
      'role' => $this->sanitizeText($attendee['role'] ?? '', 64),
      'registration_time' => $this->normalizeTimestamp($attendee['registration_time'] ?? NULL),
      'time_start' => $this->normalizeTimestamp($attendee['time_start'] ?? NULL),
      'time_end' => $this->normalizeTimestamp($attendee['time_end'] ?? NULL),
      'raw_join_leave' => $this->sanitizeLongText($attendee['raw_join_leave'] ?? NULL),
      'interest_rating' => $this->sanitizeText($attendee['interest_rating'] ?? '', 64) ?: NULL,
      'attended' => !empty($attendee['attended']) ? 1 : 0,
      'unsubscribed' => !empty($attendee['unsubscribed']) ? 1 : 0,
      'poll_questions' => !empty($attendee['poll_questions']) ? $this->safeJson($attendee['poll_questions']) : NULL,
      'poll_answers' => !empty($attendee['poll_answers']) ? $this->safeJson($attendee['poll_answers']) : NULL,
      'poll_data' => $this->encodePollData($attendee),
      'webinar_questions' => $webinarQuestions ? $this->safeJson($webinarQuestions) : NULL,
      'webinar_answers' => $webinarAnswers ? $this->safeJson($webinarAnswers) : NULL,
      'survey_questions' => $surveyQuestions ? $this->safeJson($surveyQuestions) : NULL,
      'survey_answers' => $surveyAnswers ? $this->safeJson($surveyAnswers) : NULL,
      'quiz_result_id' => NULL,
      'created' => $timestamp,
      'changed' => $timestamp,
    ];
    return $values;
  }

  /**
   * Sanitize a short text field by trimming, stripping control chars, and
   * enforcing max length.
   */
  protected function sanitizeText(?string $value, int $maxLen): string {
    $value = (string) $value;
    // Remove non-printable control characters.
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);
    $value = trim($value);
    if (strlen($value) > $maxLen) {
      $value = substr($value, 0, $maxLen);
    }
    return $value;
  }

  /**
   * Sanitize potentially long text content.
   */
  protected function sanitizeLongText($value): ?string {
    if ($value === NULL || $value === '') {
      return NULL;
    }
    $value = (string) $value;
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value);
    return $value;
  }

  /**
   * Safe JSON encoding with UTF-8 substitution.
   */
  protected function safeJson($data): string {
    return json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
  }

  /**
   * Persist updated attendee column values.
   */
  protected function updateAttendeeRow(int $attendeeId, array $fields): void {
    if (empty($fields)) {
      return;
    }
    $fields['changed'] = \Drupal::time()->getRequestTime();
    $this->database->update(self::ATTENDEE_TABLE)
      ->fields($fields)
      ->condition('id', $attendeeId)
      ->execute();
  }

}
