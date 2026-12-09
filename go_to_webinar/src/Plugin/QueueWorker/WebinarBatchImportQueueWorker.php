<?php

namespace Drupal\go_to_webinar\Plugin\QueueWorker;

use Drupal\Core\Queue\QueueWorkerBase;

/**
 * Processes queued webinar batch imports.
 *
 * @QueueWorker(
 *   id = "go_to_webinar_batch_import",
 *   title = @Translation("GoTo Webinar batch import"),
 *   cron = {"time" = 60}
 * )
 */
class WebinarBatchImportQueueWorker extends QueueWorkerBase {

  /**
   * {@inheritdoc}
   */
  public function processItem($data) {
    $batchId = (int) ($data['batch_id'] ?? 0);
    if (!$batchId) {
      return;
    }
    $storage = \Drupal::service('go_to_webinar.batch_storage');
    $batch = $storage->loadBatch($batchId);
    if (!$batch) {
      return;
    }
    $status = '';
    if ($batch->hasField('field_batch_status') && !$batch->get('field_batch_status')->isEmpty()) {
      $status = strtolower((string) $batch->get('field_batch_status')->value);
    }
    if ($status === 'imported') {
      $storage->logBatchEvent($batchId, 'batch_cron_skip', sprintf('Cron skipped batch %d (already imported).', $batchId), [
        'status' => $status,
      ]);
      return;
    }

    $storage->logBatchEvent($batchId, 'batch_cron_start', sprintf('Cron started import for batch %d.', $batchId), [
      'status' => $status,
    ]);
    $summary = $storage->importAttendeesToQuizResults($batchId);
    $storage->logBatchEvent($batchId, 'batch_cron_complete', sprintf('Cron completed import for batch %d.', $batchId), [
      'imported' => (int) ($summary['imported'] ?? 0),
      'skipped' => (int) ($summary['skipped'] ?? 0),
    ]);
  }

}
