<?php

namespace Drupal\go_to_webinar\Form;

use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\Core\Url;
use Drupal\go_to_webinar\Services\WebinarBatchStorage;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirm form for auto-creating users for attendees.
 */
class BatchAttendeeAutoCreateConfirmForm extends ConfirmFormBase {

  protected WebinarBatchStorage $batchStorage;
  protected PrivateTempStoreFactory $tempStoreFactory;

  protected ?array $payload = NULL;
  protected string $tempKey = '';

  public function __construct(WebinarBatchStorage $batchStorage, PrivateTempStoreFactory $tempStoreFactory) {
    $this->batchStorage = $batchStorage;
    $this->tempStoreFactory = $tempStoreFactory;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('go_to_webinar.batch_storage'),
      $container->get('tempstore.private')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'go_to_webinar_batch_auto_create_confirm';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, int $batch = NULL) {
    $key = \Drupal::request()->query->get('key');
    $payload = $key ? $this->tempStoreFactory->get('go_to_webinar.bulk')->get($key) : NULL;
    if (!$key || empty($payload) || $payload['action'] !== 'auto_create_users' || (int) $payload['batch_id'] !== (int) $batch) {
      $this->messenger()->addError($this->t('The bulk operation could not be found or has expired.'));
      $form_state->setRedirect('go_to_webinar.manage_attendance_batch', ['batch' => (int) $batch]);
      return $form;
    }
    $this->payload = $payload;
    $this->tempKey = $key;

    $selected = [];
    foreach ($payload['attendee_ids'] as $attendeeId) {
      $attendee = $this->batchStorage->loadAttendee((int) $attendeeId);
      if ($attendee) {
        $selected[] = $attendee;
      }
    }

    $eligible = 0;
    foreach ($selected as $attendee) {
      if (empty($attendee['user_uid'])) {
        $eligible++;
      }
    }

    $form['summary'] = [
      '#theme' => 'item_list',
      '#title' => $this->t('Auto-create user summary'),
      '#items' => [
        $this->t('Attendees selected: @count', ['@count' => count($selected)]),
        $this->t('Eligible for creation (no user assigned): @count', ['@count' => $eligible]),
      ],
    ];

    if ($eligible === 0) {
      $form['warning'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['messages', 'messages--warning']],
        'text' => ['#markup' => $this->t('All selected attendees already have users assigned. There is nothing to create.')],
      ];
    }

    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): string {
    return $this->t('Create new Drupal user accounts for the selected attendees?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): string {
    return $this->t('Accounts will only be created for attendees without a matched user. Newly created users will remain blocked until reviewed.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): string {
    return $this->t('Create users');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    $label = $this->payload['batch_label'] ?? (string) ($this->payload['batch_id'] ?? '');
    return Url::fromRoute('go_to_webinar.manage_attendance_batch', ['batch' => (int) $label]);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $result = $this->batchStorage->autoCreateUsers($this->payload['attendee_ids']);
    if (!empty($result['created'])) {
      $this->messenger()->addStatus($this->t('@count user accounts created.', ['@count' => $result['created']]));
    }
    if (!empty($result['skipped'])) {
      $this->messenger()->addWarning($this->t('@count attendees skipped (already assigned or missing email).', ['@count' => $result['skipped']]));
    }
    if (!empty($this->payload['batch_id'])) {
      $this->batchStorage->logBatchEvent((int) $this->payload['batch_id'], 'batch_auto_create_users', sprintf('User [%d] auto-created users for attendees.', (int) \Drupal::currentUser()->id()), [
        'attendee_ids' => $this->payload['attendee_ids'] ?? [],
        'created' => (int) ($result['created'] ?? 0),
        'skipped' => (int) ($result['skipped'] ?? 0),
      ]);
    }
    $this->tempStoreFactory->get('go_to_webinar.bulk')->delete($this->tempKey);
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
