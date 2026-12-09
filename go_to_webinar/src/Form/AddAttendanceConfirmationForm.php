<?php

namespace Drupal\go_to_webinar\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Confirmation page for submitted group attendance.
 */
class AddAttendanceConfirmationForm extends FormBase {

  protected PrivateTempStoreFactory $tempStoreFactory;

  public function __construct(PrivateTempStoreFactory $tempStoreFactory) {
    $this->tempStoreFactory = $tempStoreFactory;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('tempstore.private')
    );
  }

  public function getFormId(): string {
    return 'go_to_webinar_add_attendance_confirmation_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state): array {
    $attendees = $this->loadSubmittedAttendees();
    $rows = [];
    foreach ($attendees as $attendee) {
      $rows[] = [
        'data' => [
          $attendee['first_name'] ?? '',
          $attendee['last_name'] ?? '',
          $attendee['email'] ?? '',
        ],
      ];
    }

    $form['submitted_table'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('First name'),
        $this->t('Last name'),
        $this->t('Email'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No attendees were submitted.'),
      '#attributes' => ['class' => ['go-to-webinar-batch-table']],
    ];

    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // No submit actions; this is a read-only confirmation page.
  }

  protected function loadSubmittedAttendees(): array {
    $store = $this->tempStoreFactory->get('go_to_webinar.add_attendance');
    $key = $store->get(sprintf('add_attendance:%d:last_submission', (int) $this->currentUser()->id())) ?: $this->tempStoreKey();
    $attendees = $store->get($key . ':submitted');
    return is_array($attendees) ? $attendees : [];
  }

  protected function tempStoreKey(): string {
    return sprintf('add_attendance:%d', (int) $this->currentUser()->id());
  }

}
