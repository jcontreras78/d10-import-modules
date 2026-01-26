<?php

namespace Drupal\go_to_webinar\Form;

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

  /**
   * {@inheritdoc}
   */
  public function getQuestion() {
    return $this->t('Import ready attendees into quiz results?');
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
    return $this->t('Import batch');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl() {
    return Url::fromRoute('go_to_webinar.manage_attendance_batch', ['webinar_id' => $this->getBatchIdentifier()]);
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
    try {
      $summary = $this->batchStorage->importAttendeesToQuizResults($this->batchId);
      $this->messenger()->addStatus($this->t('@count quiz results created.', ['@count' => $summary['imported']]));
      if (!empty($summary['skipped'])) {
        $this->messenger()->addWarning($this->t('@count attendees skipped (manually skipped or missing user).', ['@count' => $summary['skipped']]));
      }
    }
    catch (\Throwable $e) {
      $this->messenger()->addError($this->t('Failed to import batch: @message', ['@message' => $e->getMessage()]));
    }
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

  /**
   * Helper to resolve batch label for cancel redirect.
   */
  protected function getBatchIdentifier(): string {
    $batch = $this->batchStorage->loadBatch($this->batchId ?? 0);
    if ($batch && $batch->hasField('field_webinar_key')) {
      $value = $batch->get('field_webinar_key')->value;
      if (!empty($value)) {
        return (string) $value;
      }
    }
    return (string) ($batch ? $batch->id() : $this->batchId);
  }

}
