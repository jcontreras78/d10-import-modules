<?php

namespace Drupal\go_to_webinar\Batch;

use Drupal\user\Entity\User;
use Drupal\go_to_webinar\Service\WebinarResultStorageService;

/**
 * Processes webinar attendance data in batch.
 */
class WebinarBatchProcessor {

  /**
   * Batch callback to process a single row.
   *
   * @param array $row
   *   One line from parsed CSV with keys: email, webinar_name, score (optional).
   * @param array $context
   */
  public static function processRow(array $row, array &$context) {
    $logger = \Drupal::logger('go_to_webinar');
    $storage = \Drupal::service('go_to_webinar.result_storage');

    $email = trim($row['email'] ?? '');
    $webinar = trim($row['webinar_name'] ?? '');
    $score = is_numeric($row['score'] ?? NULL) ? (int) $row['score'] : 100;

    if (!$email || !$webinar) {
      $logger->warning('Missing data in row: @row', ['@row' => print_r($row, TRUE)]);
      return;
    }

    $users = \Drupal::entityTypeManager()->getStorage('user')->loadByProperties(['mail' => $email]);
    if (empty($users)) {
      $logger->warning('No user found with email @mail', ['@mail' => $email]);
      return;
    }

    $user = reset($users);
    $quiz_node = $storage->ensureQuizNode($webinar);
    $result = $storage->createQuizResult($user, $quiz_node, ['score' => $score]);

    if (!empty($result)) {
      $context['results']['created'][] = $user->id();
    } else {
      $context['results']['skipped'][] = $user->id();
    }
  }

  /**
   * Batch finished callback.
   */
  public static function finishBatch($success, $results, $operations) {
    $messenger = \Drupal::messenger();
    $count = count($results['created'] ?? []);
    $skipped = count($results['skipped'] ?? []);

    $messenger->addStatus("✔️ $count quiz results created.");
    $messenger->addWarning("⚠️ $skipped users were skipped (possibly duplicate or not found).");
  }
}
