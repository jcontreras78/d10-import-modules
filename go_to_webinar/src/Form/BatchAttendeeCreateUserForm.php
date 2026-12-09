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
 * Form to create a new Drupal user for an attendee.
 */
class BatchAttendeeCreateUserForm extends FormBase {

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
    return 'go_to_webinar_batch_attendee_create_user';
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

    $form['description'] = [
      '#markup' => $this->t('Create a blocked user account for <strong>@name</strong>.', [
        '@name' => trim(($this->attendeeRecord['first_name'] ?? '') . ' ' . ($this->attendeeRecord['last_name'] ?? '')),
      ]),
    ];

    $defaultMail = strtolower($this->attendeeRecord['email'] ?? '');
    $form['mail'] = [
      '#type' => 'email',
      '#title' => $this->t('Email'),
      '#default_value' => $defaultMail,
      '#required' => TRUE,
    ];

    $form['name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Username'),
      '#default_value' => $defaultMail,
      '#required' => TRUE,
    ];

    $form['status'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Active account'),
      '#default_value' => 0,
      '#description' => $this->t('Leave unchecked to create the account as blocked.'),
    ];

    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Create user'),
    ];

    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $mail = strtolower($form_state->getValue('mail'));
    $existing = $this->entityTypeManager->getStorage('user')->loadByProperties(['mail' => $mail]);
    if (!empty($existing)) {
      $form_state->setErrorByName('mail', $this->t('A user with this email already exists.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    $values = [
      'mail' => strtolower($form_state->getValue('mail')),
      'name' => $form_state->getValue('name'),
      'status' => $form_state->getValue('status'),
    ];
    try {
      $uid = $this->batchStorage->createUserForAttendee($this->attendeeId, $values);
      if ($this->batchNode) {
        $this->batchStorage->logBatchEvent((int) $this->batchNode->id(), 'attendee_create_user', sprintf('User [%d] created user %d for attendee %d.', (int) \Drupal::currentUser()->id(), (int) $uid, (int) $this->attendeeId), [
          'attendee_id' => (int) $this->attendeeId,
          'created_uid' => (int) $uid,
        ]);
      }
      $this->messenger()->addStatus($this->t('Created user @uid and linked to attendee.', ['@uid' => $uid]));
    }
    catch (\Exception $e) {
      $this->messenger()->addError($this->t('Unable to create user: @message', ['@message' => $e->getMessage()]));
    }
    $form_state->setRedirect('go_to_webinar.manage_attendance_batch', ['batch' => $this->getBatchIdentifier()]);
  }

  protected function getBatchIdentifier(): string {
    return (string) ($this->batchNode ? $this->batchNode->id() : $this->batchId);
  }

}
