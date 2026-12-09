<?php

namespace Drupal\go_to_webinar\Services;

use Drupal\Component\Datetime\Time;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\State\StateInterface;
use Drupal\node\NodeInterface;
use Psr\Log\LoggerInterface;

/**
 * Imports GoTo Webinar attendee reports via API and stages batches.
 */
class GoToWebinarApiImportService {

  protected EntityTypeManagerInterface $entityTypeManager;
  protected GoToWebinarService $api;
  protected GoToWebinarCsvParser $csvParser;
  protected WebinarBatchStorage $batchStorage;
  protected AttendanceTimeCalculator $attendanceCalculator;
  protected LoggerInterface $logger;
  protected Time $time;
  protected StateInterface $state;
  protected FileSystemInterface $fileSystem;

  public function __construct(
    EntityTypeManagerInterface $entity_type_manager,
    GoToWebinarService $api,
    GoToWebinarCsvParser $csv_parser,
    WebinarBatchStorage $batch_storage,
    AttendanceTimeCalculator $attendance_calculator,
    LoggerInterface $logger,
    Time $time,
    StateInterface $state,
    FileSystemInterface $file_system
  ) {
    $this->entityTypeManager = $entity_type_manager;
    $this->api = $api;
    $this->csvParser = $csv_parser;
    $this->batchStorage = $batch_storage;
    $this->attendanceCalculator = $attendance_calculator;
    $this->logger = $logger;
    $this->time = $time;
    $this->state = $state;
    $this->fileSystem = $file_system;
  }

  /**
   * Run API imports for eligible webinars.
   *
   * @return array
   *   Summary counts.
   */
  public function run(int $limit = 5, int $minAgeHours = 2, int $lookbackHours = 168): array {
    $now = $this->time->getRequestTime();
    $minAgeSeconds = max(1, $minAgeHours) * 3600;
    $lookbackSeconds = max(1, $lookbackHours) * 3600;
    $processed = 0;
    $skipped = 0;
    $errors = 0;

    foreach ($this->loadCandidateWebinars($now, $minAgeSeconds, $lookbackSeconds) as $node) {
      if ($processed >= $limit) {
        break;
      }
      $result = $this->importWebinarNode($node, $now, $minAgeSeconds);
      if ($result === 'imported') {
        $processed++;
      }
      elseif ($result === 'skipped') {
        $skipped++;
      }
      else {
        $errors++;
      }
    }

    return [
      'imported' => $processed,
      'skipped' => $skipped,
      'errors' => $errors,
    ];
  }

  /**
   * Load candidate webinar nodes within the lookback window.
   *
   * @return \Drupal\node\NodeInterface[]
   *   Webinar nodes.
   */
  protected function loadCandidateWebinars(int $now, int $minAgeSeconds, int $lookbackSeconds): array {
    $cutoff = $now - $minAgeSeconds;
    $lookback = $cutoff - $lookbackSeconds;
    $cutoffDate = gmdate('Y-m-d\\TH:i:s', $cutoff);
    $lookbackDate = gmdate('Y-m-d\\TH:i:s', $lookback);

    $storage = $this->entityTypeManager->getStorage('node');
    $query = $storage->getQuery()->accessCheck(FALSE);
    $query->condition('type', ['webinar_presentation', 'manufacturer_webinar'], 'IN');
    $query->exists('field_webinar_id');
    $query->condition('field_event_date.value', $cutoffDate, '<=');
    $query->condition('field_event_date.value', $lookbackDate, '>=');
    $query->sort('field_event_date.value', 'ASC');
    $query->range(0, 200);
    $ids = $query->execute();
    if (empty($ids)) {
      return [];
    }
    return $storage->loadMultiple($ids);
  }

  /**
   * Import a single webinar node.
   */
  protected function importWebinarNode(NodeInterface $node, int $now, int $minAgeSeconds): string {
    $webinarKey = $this->extractWebinarKey($node);
    if ($webinarKey === '') {
      return 'skipped';
    }

    if (!$this->batchStorage->presentationExistsForWebinarKey($webinarKey)) {
      $this->logger->warning('Skipping GTW API import for @key: no presentation found.', ['@key' => $webinarKey]);
      return 'skipped';
    }

    $endTs = $this->resolveWebinarEndTimestamp($node);
    if (!$endTs) {
      $this->logger->warning('Skipping GTW API import for @key: no end timestamp.', ['@key' => $webinarKey]);
      return 'skipped';
    }

    if ($now < ($endTs + $minAgeSeconds)) {
      return 'skipped';
    }

    if ($this->batchStorage->batchExistsForWebinarKey($webinarKey, NULL)) {
      return 'skipped';
    }

    $recentKey = sprintf('go_to_webinar.api_import:%s', $webinarKey);
    $lastAttempt = (int) ($this->state->get($recentKey) ?? 0);
    if ($lastAttempt && ($now - $lastAttempt) < 3600) {
      return 'skipped';
    }
    $this->state->set($recentKey, $now);

    try {
      $csv = $this->api->fetchAttendeeReportCsv($webinarKey);
      if (strpos($csv, "\0") !== FALSE || strpos($csv, ',') === FALSE) {
        throw new \RuntimeException('Report response does not appear to be CSV.');
      }

      $tmpUri = 'temporary://gtw-api-report-' . $webinarKey . '-' . $now . '.csv';
      $this->fileSystem->saveData($csv, $tmpUri, FileSystemInterface::EXISTS_REPLACE);

      $parsed = $this->csvParser->parse($tmpUri);
      $parsed['metadata']['batch_source'] = 'gtw_api_import';
      $parsed['metadata']['webinar_id'] = $parsed['metadata']['webinar_key'] ?? $webinarKey;

      $batchNode = $this->batchStorage->createBatch($parsed['metadata']);
      $this->recalculateMinutesAgainstPresentation($webinarKey, $parsed['attendees']);
      $this->batchStorage->addAttendees((int) $batchNode->id(), $parsed['attendees']);

      if ($this->batchStorage->allAttendeesAssigned((int) $batchNode->id())) {
        $batchNode->set('field_batch_status', 'queued');
        $batchNode->set('field_batch_error', NULL);
        $batchNode->save();
        \Drupal::queue('go_to_webinar_batch_import')->createItem([
          'batch_id' => (int) $batchNode->id(),
        ]);
        $this->batchStorage->logBatchEvent((int) $batchNode->id(), 'batch_queued', sprintf('GTW API queued batch for cron import.'), [
          'source' => 'gtw_api_import',
        ]);
      }

      return 'imported';
    }
    catch (\Throwable $e) {
      $this->logger->error('GTW API import failed for @key: @message', [
        '@key' => $webinarKey,
        '@message' => $e->getMessage(),
      ]);
      return 'error';
    }
  }

  protected function extractWebinarKey(NodeInterface $node): string {
    if ($node->hasField('field_webinar_id') && !$node->get('field_webinar_id')->isEmpty()) {
      return trim((string) $node->get('field_webinar_id')->value);
    }
    if ($node->hasField('field_webinar_key') && !$node->get('field_webinar_key')->isEmpty()) {
      return trim((string) $node->get('field_webinar_key')->value);
    }
    return '';
  }

  protected function resolveWebinarEndTimestamp(NodeInterface $node): ?int {
    $start = NULL;
    if (function_exists('go_to_webinar_extract_start_timestamp')) {
      [$ts] = go_to_webinar_extract_start_timestamp($node);
      $start = $ts ?: NULL;
    }
    if (!$start && $node->hasField('field_event_date') && !$node->get('field_event_date')->isEmpty()) {
      $item = $node->get('field_event_date')->first();
      if ($item) {
        $v = $item->getValue();
        $cand = $v['value'] ?? $v['start_value'] ?? $v['date'] ?? NULL;
        if ($cand) {
          $start = is_numeric($cand) ? (int) $cand : strtotime($cand);
        }
      }
    }
    if (!$start) {
      return NULL;
    }
    $duration = NULL;
    if ($node->hasField('field_duration_minutes') && !$node->get('field_duration_minutes')->isEmpty()) {
      $duration = (int) $node->get('field_duration_minutes')->value;
    }
    if ($duration === NULL && $node->hasField('field_duration') && !$node->get('field_duration')->isEmpty()) {
      $duration = (int) $node->get('field_duration')->value;
    }
    if ($duration === NULL && $node->hasField('field_required_time_in_session') && !$node->get('field_required_time_in_session')->isEmpty()) {
      $duration = (int) $node->get('field_required_time_in_session')->value;
    }
    if ($duration !== NULL && $duration > 0) {
      return $start + ($duration * 60);
    }
    if ($node->hasField('field_event_date') && !$node->get('field_event_date')->isEmpty()) {
      $item = $node->get('field_event_date')->first();
      if ($item) {
        $v = $item->getValue();
        $end = $v['value2'] ?? $v['end_value'] ?? NULL;
        if ($end) {
          $endTs = is_numeric($end) ? (int) $end : strtotime($end);
          if ($endTs) {
            return $endTs;
          }
        }
      }
    }
    return NULL;
  }

  protected function recalculateMinutesAgainstPresentation(string $webinarKey, array &$attendees): void {
    $presentation = $this->batchStorage->loadPresentationByWebinarId($webinarKey);
    if (!$presentation || !function_exists('go_to_webinar_extract_start_timestamp')) {
      return;
    }
    [$startTs] = go_to_webinar_extract_start_timestamp($presentation);
    if (!$startTs) {
      return;
    }
    foreach ($attendees as &$att) {
      $raw = $att['raw_join_leave'] ?? '';
      $calc = $this->attendanceCalculator->calculate((string) $raw, (int) $startTs);
      $att['time_start'] = $calc['time_start'];
      $att['time_end'] = $calc['time_end'];
      $att['minutes_in_session'] = $calc['minutes'];
    }
    unset($att);
  }

}
