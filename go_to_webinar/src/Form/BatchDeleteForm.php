<?php

namespace Drupal\go_to_webinar\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\go_to_webinar\Services\WebinarBatchStorage;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class BatchDeleteForm extends ConfirmFormBase {

  protected WebinarBatchStorage $batchStorage;
  protected int $batchId;
  protected ?NodeInterface $batchNode = NULL;

  public function __construct(WebinarBatchStorage $batchStorage) {
    $this->batchStorage = $batchStorage;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('go_to_webinar.batch_storage')
    );
  }

  public function getFormId() {
    return 'go_to_webinar_batch_delete_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state, int $batch = NULL) {
    $this->batchId = $batch;
    $this->batchNode = $this->batchStorage->loadBatch($batch);
    if (!$this->batchNode) {
      throw new NotFoundHttpException();
    }
    return parent::buildForm($form, $form_state);
  }

  public function getQuestion() {
    return $this->t('Delete batch @label and all staged attendees?', ['@label' => $this->batchNode->label()]);
  }

  public function getDescription() {
    return $this->t('This will permanently delete the batch and every attendee record created from the GoToWebinar report. This action cannot be undone.');
  }

  public function getConfirmText() {
    return $this->t('Confirm delete');
  }

  public function getCancelUrl() {
    return Url::fromRoute('go_to_webinar.manage_attendance');
  }

  public function submitForm(array &$form, FormStateInterface $form_state) {
    $deleted = $this->batchStorage->deleteBatchWithAttendees($this->batchId);
    if ($deleted) {
      $this->messenger()->addStatus($this->t('Batch @label and all staged attendees were deleted.', ['@label' => $this->batchNode->label()]));
    }
    else {
      $this->messenger()->addError($this->t('Failed to delete the selected batch.'));
    }
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
