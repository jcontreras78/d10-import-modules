<?php

namespace Drupal\go_to_webinar\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Batch\BatchBuilder;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\go_to_webinar\Services\WebinarBatchStorage;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirmation form to import a batch into quiz results.
 */
class BatchApproveForm extends ConfirmFormBase {

  protected WebinarBatchStorage $batchStorage;
  protected int $batchId;

  public function __construct(WebinarBatchStorage $batchStorage) {
    $this->batchStorage = $batchStorage;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('go_to_webinar.batch_storage')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'go_to_webinar_batch_approve_form';
  }

  public static function access(AccountInterface $account): AccessResultInterface {
    $roles = $account->getRoles();
    $allowed = in_array('administrator', $roles, TRUE) || in_array('staff', $roles, TRUE);
    return $allowed ? AccessResult::allowed() : AccessResult::forbidden();
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Run import now?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription() {
    return $this->t('This will create quiz results for all attendee rows marked Ready and update the batch status to Imported.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText() {
    return $this->t('Run import now');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    return Url::fromRoute('go_to_webinar.manage_attendance_batch', ['batch' => $this->getBatchIdentifier()]);
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, int $batch = NULL) {
    $node = $this->batchStorage->loadBatch($batch);
    if (!$node) {
      throw new NotFoundHttpException();
    }
    $this->batchId = (int) $node->id();
    $form = parent::buildForm($form, $form_state);

    $attendees = $this->batchStorage->loadAttendees($this->batchId);
    $ready = 0;
    $assigned = 0;
    foreach ($attendees as $attendee) {
      $uid = (int) ($attendee['user_uid'] ?? 0);
      if ($uid) {
        $assigned++;
      }
      if (strtolower($attendee['status'] ?? 'pending') === 'ready' && $uid) {
        $ready++;
      }
    }

    $form['summary'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('Approval summary for @label', ['@label' => $node->label()]),
      '#items' => [
        $this->t('Assigned attendees: @count', ['@count' => $assigned]),
        $this->t('Ready for import: @count', ['@count' => $ready]),
      ],
    ];

    if ($ready === 0) {
      $form['notice'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['messages', 'messages--warning']],
        'text' => [
          '#markup' => $this->t('No attendees are marked Ready. You may continue; all rows will be processed and missing users will be created automatically.'),
        ],
      ];
    }

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $this->removeBatchFromQueue($this->batchId);
    $attendees = $this->batchStorage->loadAttendees($this->batchId);
    $ids = array_map('intval', array_column($attendees, 'id'));

    $builder = (new BatchBuilder())
      ->setTitle($this->t('Importing attendee quiz results'))
      ->setInitMessage($this->t('Starting import...'))
      ->setProgressMessage($this->t('Processing attendees...'))
      ->setErrorMessage($this->t('The import encountered an error.'))
      ->setFinishCallback([static::class, 'finishBatchImport']);

    $chunkSize = 50;
    foreach (array_chunk($ids, $chunkSize) as $chunk) {
      $builder->addOperation([static::class, 'processImportChunk'], [$this->batchId, $chunk, count($ids)]);
    }

    batch_set($builder->toArray());
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

  /**
   * Helper to resolve batch label for cancel redirect.
   */
  protected function getBatchIdentifier(): string {
    $batch = $this->batchStorage->loadBatch($this->batchId ?? 0);
    return (string) ($batch ? $batch->id() : $this->batchId);
  }

  /**
   * Batch operation: import a chunk of attendees.
   */
  public static function processImportChunk(int $batchId, array $attendeeIds, int $totalAttendees, array &$context): void {
    $storage = \Drupal::service('go_to_webinar.batch_storage');
    $context['results']['batch_id'] = $batchId;
    $context['results']['imported'] = $context['results']['imported'] ?? 0;
    $context['results']['skipped'] = $context['results']['skipped'] ?? 0;
    $context['results']['processed'] = $context['results']['processed'] ?? 0;

    try {
      $summary = $storage->importSpecificAttendees($batchId, $attendeeIds);
      $context['results']['imported'] += count($summary['created_ids'] ?? []) + count($summary['updated_ids'] ?? []);
      $context['results']['skipped'] += (int) ($summary['skipped'] ?? 0);
      $context['results']['processed'] += count($attendeeIds);
    }
    catch (\Throwable $e) {
      $context['results']['errors'][] = $e->getMessage();
    }

    $context['message'] = \Drupal::translation()->translate('Processed @current of @total attendees.', [
      '@current' => (int) $context['results']['processed'],
      '@total' => (int) $totalAttendees,
    ]);
  }

  /**
   * Batch finish callback.
   */
  public static function finishBatchImport(bool $success, array $results, array $operations): void {
    $messenger = \Drupal::messenger();
    if (!$success) {
      $messenger->addError(t('Failed to import batch.'));
      return;
    }
    $imported = (int) ($results['imported'] ?? 0);
    $skipped = (int) ($results['skipped'] ?? 0);
    if ($imported > 0) {
      $messenger->addStatus(t('@count quiz results created.', ['@count' => $imported]));
    }
    if ($skipped > 0) {
      $messenger->addWarning(t('@count attendees skipped (manually skipped or missing user).', ['@count' => $skipped]));
    }
    if (!empty($results['errors'])) {
      $messenger->addWarning(t('Some errors occurred during import.'));
      \Drupal::logger('go_to_webinar')->error('Batch import encountered errors: @errors', [
        '@errors' => json_encode($results['errors'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
      ]);
    }

    $batchId = (int) ($results['batch_id'] ?? 0);
    if ($batchId) {
      $storage = \Drupal::service('go_to_webinar.batch_storage');
      $currentUid = \Drupal::currentUser()->id();
      if (!empty($results['errors'])) {
        $batch = $storage->setBatchError($batchId, $results['errors']);
        $storage->logBatchEvent($batchId, 'batch_import_errors', sprintf('Batch import completed with %d error(s).', count($results['errors'])), [
          'errors' => $results['errors'],
        ]);
        if ($batch && $currentUid) {
          $batch->set('field_batch_approver', ['target_id' => $currentUid]);
          $batch->set('field_approved_by', ['target_id' => $currentUid]);
          $batch->save();
        }
      }
      else {
        $batch = $storage->recalculateBatchStatus($batchId);
        if ($batch) {
          $batch->set('field_batch_error', NULL);
          if ($currentUid) {
            $batch->set('field_batch_approver', ['target_id' => $currentUid]);
            $batch->set('field_approved_by', ['target_id' => $currentUid]);
          }
          $batch->save();
        }
      }
      $storage->logBatchEvent($batchId, 'batch_imported', sprintf('User [%d] approved batch and imported quiz results.', (int) \Drupal::currentUser()->id()), [
        'imported' => $imported,
        'skipped' => $skipped,
      ]);
    }
  }

  protected function removeBatchFromQueue(int $batchId): void {
    $queue = \Drupal::queue('go_to_webinar_batch_import');
    $remaining = [];
    $removed = 0;
    while ($item = $queue->claimItem()) {
      $data = $item->data ?? [];
      if ((int) ($data['batch_id'] ?? 0) !== $batchId) {
        $remaining[] = $data;
      }
      else {
        $removed++;
      }
      $queue->deleteItem($item);
    }
    foreach ($remaining as $data) {
      $queue->createItem($data);
    }
    if ($removed > 0) {
      $this->batchStorage->logBatchEvent($batchId, 'batch_queue_cleared', sprintf('User [%d] cleared %d queued items by running import now.', (int) \Drupal::currentUser()->id(), $removed), [
        'removed' => $removed,
      ]);
    }
  }

}
