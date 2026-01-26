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
   * Resolve the webinar course/quiz pair for a batch via webinar key.
   */
  public function resolveWebinarQuizForBatch(NodeInterface $batch): array {
    $key = trim((string) $batch->get('field_webinar_key')->value);
    if ($key === '') {
      throw new \RuntimeException('Batch is missing a webinar key.');
    }

    $course = $this->findCourseByWebinarKey($key);
    if (!$course) {
      throw new \RuntimeException(sprintf('No Drupal node found with webinar key %s.', $key));
    }

    $quiz = $this->findQuizForCourse($course);
    if (!$quiz) {
      throw new \RuntimeException(sprintf('No Drupal quiz found with webinar key %s. Create a webinar_presentation_quiz referencing course %d.', $key, $course->id()));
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
    if ($webinarKey === '' && $course->hasField('field_webinar_key') && !$course->get('field_webinar_key')->isEmpty()) {
      $webinarKey = $course->get('field_webinar_key')->value ?? '';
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
    $result->set('field_event_attendance_batch', ['target_id' => $course->id()]);
    $result->set('field_event_attendance_batch_dat', ['value' => $this->formatForStorage($batchDate)]);
    $result->set('field_webinar_attendance_batch_d', ['value' => $this->formatForStorage($batchDate)]);
    $result->set('field_uploaded_by', ['target_id' => $uploadedBy ?: 1]);
    $result->set('field_registration_time', ['value' => $this->formatForStorage($registrationDate)]);
    $result->set('field_webinar_key', $webinarKey);
    $result->set('field_attended', $attended);

    $result->save();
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
      $or->condition('field_webinar_key', $variant, 'CONTAINS');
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
      $courseKey = $course->get('field_webinar_key')->value ?? '';
      if ($this->normalizeKey($courseKey) === $normalizedTarget) {
        return $course;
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
