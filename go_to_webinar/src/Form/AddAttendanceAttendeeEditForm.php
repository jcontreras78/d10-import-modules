<?php

namespace Drupal\go_to_webinar\Form;

use Drupal\Core\Ajax\AjaxResponse;
use Drupal\Core\Ajax\CloseDialogCommand;
use Drupal\Core\Ajax\RedirectCommand;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Modal form to edit a single attendee entry.
 */
class AddAttendanceAttendeeEditForm extends FormBase {

  protected PrivateTempStoreFactory $tempStoreFactory;
  protected ?NodeInterface $webinarNode = NULL;
  protected ?int $index = NULL;

  public function __construct(PrivateTempStoreFactory $tempStoreFactory) {
    $this->tempStoreFactory = $tempStoreFactory;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('tempstore.private')
    );
  }

  public function getFormId(): string {
    return 'go_to_webinar_add_attendance_attendee_edit_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state, int $webinar = NULL, int $index = NULL): array {
    $node = $webinar ? \Drupal::entityTypeManager()->getStorage('node')->load($webinar) : NULL;
    if (!$node || !in_array($node->bundle(), ['webinar_presentation', 'manufacturer_webinar'], TRUE)) {
      $form['message'] = [
        '#markup' => $this->t('Sorry, No existing webinar. please contant a ronblank adinistrator'),
      ];
      return $form;
    }
    if (!AddAttendanceForm::userCanSubmit($this->currentUser(), $node)) {
      $form['message'] = [
        '#markup' => $this->t('Sorry, no existing webinar results were found for this webinar.'),
      ];
      return $form;
    }
    if (!AddAttendanceForm::isWithinSubmissionWindow($node)) {
      $form['message'] = [
        '#markup' => $this->t('Time to submit new attendees for this webinar has expired.'),
      ];
      return $form;
    }
    $this->webinarNode = $node;
    $this->index = $index;

    $attendees = $this->loadAttendees();
    $current = $attendees[$index] ?? NULL;
    if ($current === NULL) {
      $form['message'] = [
        '#markup' => $this->t('Attendee not found.'),
      ];
      return $form;
    }

    $form['first_name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('First name'),
      '#required' => TRUE,
      '#default_value' => $current['first_name'] ?? '',
    ];
    $form['last_name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Last name'),
      '#required' => TRUE,
      '#default_value' => $current['last_name'] ?? '',
    ];
    $form['email'] = [
      '#type' => 'email',
      '#title' => $this->t('Email'),
      '#required' => TRUE,
      '#default_value' => $current['email'] ?? '',
    ];

    $form['actions'] = [
      '#type' => 'actions',
      'submit' => [
        '#type' => 'submit',
        '#value' => $this->t('Save'),
        '#ajax' => [
          'callback' => '::ajaxSubmit',
        ],
      ],
    ];

    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if ($this->webinarNode === NULL || $this->index === NULL) {
      return;
    }
    $attendees = $this->loadAttendees();
    if (!isset($attendees[$this->index])) {
      return;
    }
    $attendees[$this->index] = [
      'first_name' => trim((string) $form_state->getValue('first_name')),
      'last_name' => trim((string) $form_state->getValue('last_name')),
      'email' => strtolower(trim((string) $form_state->getValue('email'))),
    ];
    $this->saveAttendees($attendees);
  }

  public function ajaxSubmit(array &$form, FormStateInterface $form_state) {
    if ($form_state->hasAnyErrors()) {
      return $form;
    }
    $response = new AjaxResponse();
    $url = Url::fromRoute('go_to_webinar.manage_attendance_reimport', [
      'webinar' => (int) $this->webinarNode->id(),
    ])->toString();
    $response->addCommand(new CloseDialogCommand());
    $response->addCommand(new RedirectCommand($url));
    return $response;
  }

  protected function tempStoreKey(): string {
    $nid = $this->webinarNode ? (int) $this->webinarNode->id() : 0;
    return sprintf('add_attendance:%d:%d', $nid, (int) $this->currentUser()->id());
  }

  protected function loadAttendees(): array {
    $store = $this->tempStoreFactory->get('go_to_webinar.add_attendance');
    $attendees = $store->get($this->tempStoreKey());
    return is_array($attendees) ? $attendees : [];
  }

  protected function saveAttendees(array $attendees): void {
    $store = $this->tempStoreFactory->get('go_to_webinar.add_attendance');
    $store->set($this->tempStoreKey(), $attendees);
  }

}
