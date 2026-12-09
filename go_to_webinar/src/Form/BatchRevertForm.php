<?php

namespace Drupal\go_to_webinar\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\go_to_webinar\Services\WebinarBatchStorage;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirmation form to revert a batch import.
 */
class BatchRevertForm extends ConfirmFormBase {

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

  public function getFormId() {
    return 'go_to_webinar_batch_revert_form';
  }

  public static function access(AccountInterface $account): AccessResultInterface {
    $roles = $account->getRoles();
    $allowed = in_array('administrator', $roles, TRUE) || in_array('staff', $roles, TRUE);
    return $allowed ? AccessResult::allowed() : AccessResult::forbidden();
  }

  public function getQuestion() {
    return $this->t('Revert quiz results imported from this batch?');
  }

  public function getDescription() {
    return $this->t('This will delete quiz results for attendees imported from this batch and reset their status to Ready.');
  }

  public function getConfirmText() {
    return $this->t('Revert import');
  }

  public function getCancelUrl() {
    return Url::fromRoute('go_to_webinar.manage_attendance_batch', ['batch' => $this->getBatchIdentifier()]);
  }

  public function buildForm(array $form, FormStateInterface $form_state, int $batch = NULL) {
    $node = $this->batchStorage->loadBatch($batch);
    if (!$node) {
      throw new NotFoundHttpException();
    }
    $this->batchId = (int) $node->id();
    $form = parent::buildForm($form, $form_state);

    $attendees = $this->batchStorage->loadAttendees($this->batchId);
    $imported = 0;
    foreach ($attendees as $attendee) {
      if (strtolower($attendee['status'] ?? '') === 'imported') {
        $imported++;
      }
    }

    $form['summary'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('Revert summary for @label', ['@label' => $node->label()]),
      '#items' => [
        $this->t('Imported attendees: @count', ['@count' => $imported]),
      ],
    ];

    if ($imported === 0) {
      $form['notice'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['messages', 'messages--warning']],
        'text' => [
          '#markup' => $this->t('No attendees are marked Imported. You may continue to attempt cleanup of any quiz results still linked to this batch.'),
        ],
      ];
    }

    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state) {
    try {
      $attendees = $this->batchStorage->loadAttendees($this->batchId);
      $ids = array_map('intval', array_column($attendees, 'id'));
      $summary = $this->batchStorage->resetAttendeeQuizResults($this->batchId, $ids);
      if ($summary['deleted'] > 0) {
        $this->messenger()->addStatus($this->t('Removed @count quiz results for this batch.', [
          '@count' => $summary['deleted'],
        ]));
      }
      if ($summary['missing'] > 0) {
        $this->messenger()->addWarning($this->t('@count attendees had no quiz result to remove.', ['@count' => $summary['missing']]));
      }
      if (!empty($summary['not_imported'])) {
        $this->messenger()->addWarning($this->t('@count attendees were not imported, so their quiz results were left intact.', ['@count' => $summary['not_imported']]));
      }
      $this->messenger()->addStatus($this->t('@count attendee rows reset to Ready.', [
        '@count' => $summary['reset'],
      ]));
      $batch = $this->batchStorage->loadBatch($this->batchId);
      if ($batch) {
        $connection = \Drupal::database();
        $total = (int) $connection->select('go_to_webinar_attendee', 'a')
          ->condition('batch_id', $this->batchId)
          ->countQuery()
          ->execute()
          ->fetchField();
        $imported = (int) $connection->select('go_to_webinar_attendee', 'a')
          ->condition('batch_id', $this->batchId)
          ->condition('status', 'imported')
          ->countQuery()
          ->execute()
          ->fetchField();
        if ($total === 0 || $imported === 0) {
          $batch->set('field_batch_status', 'pending');
        }
        elseif ($imported < $total) {
          $batch->set('field_batch_status', 'in_review');
        }
        else {
          $batch->set('field_batch_status', 'imported');
        }
        $batch->save();
      }
      $this->batchStorage->logBatchEvent($this->batchId, 'batch_reverted', sprintf('User [%d] reverted batch import.', (int) \Drupal::currentUser()->id()), [
        'deleted' => (int) $summary['deleted'],
        'reset' => (int) $summary['reset'],
      ]);
    }
    catch (\Throwable $e) {
      $this->messenger()->addError($this->t('Failed to revert batch: @message', ['@message' => $e->getMessage()]));
    }
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

  protected function getBatchIdentifier(): string {
    $batch = $this->batchStorage->loadBatch($this->batchId ?? 0);
    return (string) ($batch ? $batch->id() : $this->batchId);
  }

}
