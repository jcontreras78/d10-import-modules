<?php

namespace Drupal\go_to_webinar\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\go_to_webinar\Services\WebinarBatchStorage;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Form to assign an attendee to an existing Drupal user.
 */
class BatchAttendeeAssignForm extends FormBase {

  protected WebinarBatchStorage $batchStorage;

  protected int $batchId;

  protected int $attendeeId;

  protected ?NodeInterface $batchNode = NULL;
  protected EntityTypeManagerInterface $entityTypeManager;
  protected ?array $attendeeRecord = NULL;

  public function __construct(WebinarBatchStorage $batchStorage, EntityTypeManagerInterface $entityTypeManager) {
    $this->batchStorage = $batchStorage;
    $this->entityTypeManager = $entityTypeManager;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('go_to_webinar.batch_storage'),
      $container->get('entity_type.manager')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'go_to_webinar_batch_attendee_assign';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, int $batch = NULL, int $attendee = NULL) {
    $this->batchId = $batch;
    $this->attendeeId = $attendee;

    $this->batchNode = $this->batchStorage->loadBatch($batch);
    if (!$this->batchNode) {
      throw new NotFoundHttpException();
    }

    $this->attendeeRecord = $this->batchStorage->loadAttendee($attendee);
    if (!$this->attendeeRecord) {
      throw new NotFoundHttpException();
    }

    $form['info'] = [
      '#markup' => $this->t('<strong>Attendee:</strong> @name (@mail)', [
        '@name' => trim(($this->attendeeRecord['first_name'] ?? '') . ' ' . ($this->attendeeRecord['last_name'] ?? '')),
        '@mail' => $this->attendeeRecord['email'] ?? '',
      ]),
    ];

    $defaultUser = NULL;
    if (!empty($this->attendeeRecord['user_uid'])) {
      $defaultUser = $this->entityTypeManager->getStorage('user')->load((int) $this->attendeeRecord['user_uid']);
    }

    $form['user'] = [
      '#type' => 'entity_autocomplete',
      '#title' => $this->t('Select user'),
      '#target_type' => 'user',
      '#selection_handler' => 'go_to_webinar',
      '#default_value' => $defaultUser,
      '#required' => TRUE,
    ];

    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Assign user'),
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $uid = (int) $form_state->getValue('user');
    if ($uid <= 0) {
      $this->messenger()->addError($this->t('Please select a valid user.'));
      return;
    }

    $this->batchStorage->assignAttendeeUser($this->attendeeId, $uid);
    if ($this->batchNode) {
      $this->batchStorage->logBatchEvent((int) $this->batchNode->id(), 'attendee_assigned_user', sprintf('User [%d] assigned attendee %d to user %d.', (int) \Drupal::currentUser()->id(), (int) $this->attendeeId, $uid), [
        'attendee_id' => (int) $this->attendeeId,
        'assigned_uid' => $uid,
      ]);
    }
    $this->messenger()->addStatus($this->t('User assignment updated.'));
    $form_state->setRedirect('go_to_webinar.manage_attendance_batch', ['batch' => $this->getBatchIdentifier()]);
  }

  protected function getBatchIdentifier(): string {
    return (string) ($this->batchNode ? $this->batchNode->id() : $this->batchId);
  }

}
