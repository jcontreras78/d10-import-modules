<?php

namespace Drupal\go_to_webinar\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\go_to_webinar\Services\WebinarBatchStorage;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirm form to delete an attendee record.
 */
class BatchAttendeeDeleteForm extends ConfirmFormBase {

  protected WebinarBatchStorage $batchStorage;
  protected int $batchId;
  protected int $attendeeId;
  protected ?array $attendeeRecord = NULL;

  public function __construct(WebinarBatchStorage $batchStorage) {
    $this->batchStorage = $batchStorage;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('go_to_webinar.batch_storage')
    );
  }

  public function getFormId(): string {
    return 'go_to_webinar_batch_attendee_delete';
  }

  public function getQuestion(): string {
    return $this->t('Are you sure you want to delete this attendee record?');
  }

  public function getDescription(): string {
    $label = $this->attendeeRecord
      ? trim(($this->attendeeRecord['first_name'] ?? '') . ' ' . ($this->attendeeRecord['last_name'] ?? ''))
      : '';
    $email = $this->attendeeRecord['email'] ?? '';
    $id = $this->attendeeId;
    $details = trim($label . ($email ? ' (' . $email . ')' : ''));
    $summary = $details !== '' ? $details . ' — ID ' . $id : 'ID ' . $id;
    return $this->t('This cannot be undone. Attendee: @summary', ['@summary' => $summary]);
  }

  public function getCancelUrl(): Url {
    return Url::fromRoute('go_to_webinar.manage_attendance_batch', ['batch' => $this->batchId]);
  }

  public function buildForm(array $form, FormStateInterface $form_state, int $batch = NULL, int $attendee = NULL): array {
    $this->batchId = (int) $batch;
    $this->attendeeId = (int) $attendee;
    $this->attendeeRecord = $this->batchStorage->loadAttendee($this->attendeeId);
    if (!$this->attendeeRecord) {
      throw new NotFoundHttpException();
    }
    if (!empty($this->attendeeRecord['quiz_result_id'])) {
      throw new NotFoundHttpException();
    }
    return parent::buildForm($form, $form_state);
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $this->batchStorage->deleteAttendeeRecord($this->attendeeId);
    $this->messenger()->addStatus($this->t('Attendee deleted.'));
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
