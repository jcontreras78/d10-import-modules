<?php

namespace Drupal\go_to_webinar\Form;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\go_to_webinar\Services\WebinarBatchStorage;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Form to edit or delete a staged attendee entry.
 */
class BatchAttendeeEditForm extends FormBase {

  protected WebinarBatchStorage $batchStorage;

  protected int $batchId;

  protected int $attendeeId;

  protected ?NodeInterface $batchNode = NULL;
  protected ?array $attendeeRecord = NULL;
  protected bool $isNewAttendee = FALSE;

  public function __construct(WebinarBatchStorage $batchStorage) {
    $this->batchStorage = $batchStorage;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('go_to_webinar.batch_storage')
    );
  }

  public function getFormId() {
    return 'go_to_webinar_batch_attendee_edit';
  }

  public function buildForm(array $form, FormStateInterface $form_state, int $batch = NULL, int $attendee = NULL) {
    $this->batchId = $batch;
    $this->attendeeId = $attendee;
    $this->batchNode = $this->batchStorage->loadBatch($batch);
    if (!$this->batchNode) {
      throw new NotFoundHttpException();
    }
    $this->attendeeRecord = $attendee ? $this->batchStorage->loadAttendee($attendee) : NULL;
    $this->isNewAttendee = !$this->attendeeRecord;
    if (!$this->attendeeRecord) {
      if ($attendee) {
        throw new NotFoundHttpException();
      }
      $this->attendeeRecord = $this->buildEmptyAttendeeRecord();
      $this->attendeeRecord['status'] = 'pending';
    }

    $form['#title'] = $this->t('Edit attendee');
    $form['#prefix'] = '<div id="go-to-webinar-attendee-edit">';
    $form['#suffix'] = '</div>';
    if (!$this->isNewAttendee && !empty($this->attendeeRecord['quiz_result_id'])) {
      $resultId = (int) $this->attendeeRecord['quiz_result_id'];
      $form['quiz_result_info'] = [
        '#type' => 'item',
        '#title' => $this->t('Quiz result ID'),
        '#plain_text' => (string) $resultId,
        '#weight' => -100,
        '#wrapper_attributes' => [
          'class' => ['go-to-webinar-attendee-meta'],
        ],
      ];
    }
    
    // else {
    //   $form['quiz_result_info'] = [
    //     '#type' => 'item',
    //     '#title' => $this->t('Quiz result ID'),
    //     '#plain_text' => ' -- Missing quiz result id --',
    //     '#weight' => -100,
    //     '#wrapper_attributes' => [
    //       'class' => ['go-to-webinar-attendee-meta'],
    //     ],
    //   ];
    // }

    $userDefault = NULL;
    if (!empty($this->attendeeRecord['user_uid'])) {
      $userDefault = \Drupal::entityTypeManager()->getStorage('user')->load((int) $this->attendeeRecord['user_uid']);
    }
    if (empty($this->attendeeRecord['user_uid'])) {
      $form['user_reference'] = [
        '#type' => 'entity_autocomplete',
        '#title' => $this->t('Assign Drupal user'),
        '#target_type' => 'user',
        '#default_value' => $userDefault,
        '#description' => $this->t('Search for an existing user to associate with this attendee. Leave blank to auto-create during import.'),
        '#weight' => -101,
        '#ajax' => [
          'callback' => '::populateUserDefaults',
          'event' => 'autocompleteclose',
          'wrapper' => 'go-to-webinar-attendee-edit',
        ],
      ];
    }

    $form['first_name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('First name'),
      '#default_value' => $this->attendeeRecord['first_name'] ?? '',
      '#required' => TRUE,
    ];
    $form['last_name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Last name'),
      '#default_value' => $this->attendeeRecord['last_name'] ?? '',
      '#required' => TRUE,
    ];
    $form['email'] = [
      '#type' => 'email',
      '#title' => $this->t('Email'),
      '#default_value' => $this->attendeeRecord['email'] ?? '',
      '#required' => TRUE,
    ];
    $form['minutes'] = [
      '#type' => 'number',
      '#title' => $this->t('Minutes in session'),
      '#default_value' => $this->attendeeRecord['minutes'] ?? 0,
      '#min' => 0,
      '#required' => TRUE,
    ];
    $form['registration_time'] = [
      '#type' => 'datetime',
      '#title' => $this->t('Registration time'),
      '#default_value' => $this->datetimeDefault($this->attendeeRecord['registration_time'] ?? NULL),
    ];
    $form['time_start'] = [
      '#type' => 'datetime',
      '#title' => $this->t('Session start'),
      '#default_value' => $this->datetimeDefault($this->attendeeRecord['time_start'] ?? NULL),
    ];
    $form['time_end'] = [
      '#type' => 'datetime',
      '#title' => $this->t('Session end'),
      '#default_value' => $this->datetimeDefault($this->attendeeRecord['time_end'] ?? NULL),
    ];
    $form['raw_join_leave'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Raw join/leave data'),
      '#default_value' => $this->attendeeRecord['raw_join_leave'] ?? '',
    ];
    $form['interest_rating'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Interest rating'),
      '#default_value' => $this->attendeeRecord['interest_rating'] ?? '',
    ];
    $form['attended'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Attended'),
      '#default_value' => !empty($this->attendeeRecord['attended']),
    ];
    $form['unsubscribed'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Unsubscribed'),
      '#default_value' => !empty($this->attendeeRecord['unsubscribed']),
    ];
    $form['status'] = [
      '#type' => 'select',
      '#title' => $this->t('Status'),
      '#options' => [
        'pending' => $this->t('Pending'),
        'ready' => $this->t('Ready'),
        'skipped' => $this->t('Skipped'),
        'imported' => $this->t('Imported'),
        'error' => $this->t('Error'),
      ],
      '#default_value' => $this->attendeeRecord['status'] ?? 'pending',
    ];
    $form['poll_data'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Poll responses (JSON array of question/answer pairs)'),
      '#description' => $this->t('Example: [ {"question": "Poll question", "answer": "Selected option"} ]'),
      '#default_value' => $this->formatPollJsonForDisplay($this->attendeeRecord),
    ];
    $form['webinar_questions'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Webinar questions (JSON)'),
      '#default_value' => $this->formatJsonForDisplay($this->attendeeRecord['webinar_questions'] ?? ''),
    ];
    $form['webinar_answers'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Webinar answers (JSON)'),
      '#default_value' => $this->formatJsonForDisplay($this->attendeeRecord['webinar_answers'] ?? ''),
    ];
    $form['survey_questions'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Survey questions (JSON)'),
      '#default_value' => $this->formatJsonForDisplay($this->attendeeRecord['survey_questions'] ?? ''),
    ];
    $form['survey_answers'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Survey answers (JSON)'),
      '#default_value' => $this->formatJsonForDisplay($this->attendeeRecord['survey_answers'] ?? ''),
    ];

    $form['actions'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['go-to-webinar-attendee-actions']],
    ];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save attendee'),
    ];
    if (!$this->isNewAttendee && !empty($this->attendeeRecord['quiz_result_id'])) {
      $form['actions']['save_and_update'] = [
        '#type' => 'submit',
        '#value' => $this->t('Save attendee and update quiz result'),
        '#submit' => ['::submitUpdateQuizResult'],
      ];
    }
    if (!$this->isNewAttendee) {
      $form['actions']['delete'] = [
        '#type' => 'submit',
        '#value' => $this->t('Delete attendee'),
        '#submit' => ['::deleteAttendee'],
        '#limit_validation_errors' => [],
        '#attributes' => ['class' => ['button', 'button--danger', 'go-to-webinar-attendee-delete']],
      ];
    }
    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state) {
    $record = $this->persistFormValues($form_state);
    $this->messenger()->addStatus($this->t('Attendee @id updated.', ['@id' => $record['id']]));
    $form_state->setRedirect('go_to_webinar.manage_attendance_batch', ['webinar_id' => $this->batchIdentifierValue()]);
  }

  /**
   * Submit handler to save attendee and refresh quiz result.
   */
  public function submitUpdateQuizResult(array &$form, FormStateInterface $form_state): void {
    $record = $this->persistFormValues($form_state);

    if ($this->batchNode) {
      try {
        $summary = $this->batchStorage->rebuildAttendeeQuizResult((int) $this->batchNode->id(), $this->attendeeId);
        if ($summary['imported'] > 0 && !empty($summary['result_id'])) {
          $this->messenger()->addStatus($this->t('Attendee @id saved and quiz result @result refreshed.', [
            '@id' => $record['id'],
            '@result' => $summary['result_id'],
          ]));
        }
        else {
          $this->messenger()->addWarning($this->t('Attendee @id saved, but quiz result could not be recreated.', ['@id' => $record['id']]));
        }
      }
      catch (\Throwable $e) {
        $this->messenger()->addError($this->t('Failed to update quiz result: @message', ['@message' => $e->getMessage()]));
      }
    }
    $form_state->setRedirect('go_to_webinar.manage_attendance_batch', ['webinar_id' => $this->batchIdentifierValue()]);
  }

  /**
   * Delete the attendee row.
   */
  public function deleteAttendee(array &$form, FormStateInterface $form_state) {
    if ($this->attendeeId) {
      $this->batchStorage->deleteAttendeeRecord($this->attendeeId);
      $this->messenger()->addStatus($this->t('Attendee deleted.'));
    }
    $form_state->setRedirect('go_to_webinar.manage_attendance_batch', ['webinar_id' => $this->batchIdentifierValue()]);
  }

  private function datetimeDefault(?int $timestamp): ?DrupalDateTime {
    return $timestamp ? DrupalDateTime::createFromTimestamp($timestamp) : NULL;
  }

  private function timestampValue($value): ?int {
    return $value instanceof DrupalDateTime ? $value->getTimestamp() : NULL;
  }

  private function normalizeJsonField($value): string {
    $value = trim((string) $value);
    $decoded = $value === '' ? [] : json_decode($value, TRUE);
    if (!is_array($decoded)) {
      $decoded = [];
    }
    return json_encode($decoded);
  }

  private function normalizePollJsonField($value): string {
    $value = trim((string) $value);
    $decoded = $value === '' ? [] : json_decode($value, TRUE);
    if (!is_array($decoded)) {
      $decoded = [];
    }
    $normalized = [];
    foreach ($decoded as $entry) {
      if (!is_array($entry)) {
        continue;
      }
      $question = trim((string) ($entry['question'] ?? ''));
      $answer = trim((string) ($entry['answer'] ?? ''));
      if ($question === '' && $answer === '') {
        continue;
      }
      $normalized[] = [
        'question' => $question,
        'answer' => $answer,
      ];
    }
    return json_encode($normalized);
  }

  private function formatJsonForDisplay(?string $value): string {
    if (empty($value)) {
      return json_encode([], JSON_PRETTY_PRINT);
    }
    $decoded = json_decode($value, TRUE);
    if (!is_array($decoded)) {
      $decoded = [];
    }
    return json_encode($decoded, JSON_PRETTY_PRINT);
  }

  private function formatPollJsonForDisplay(array $attendee): string {
    $value = $attendee['poll_data'] ?? '';
    if (empty($value)) {
      $questions = json_decode($attendee['poll_questions'] ?? '[]', TRUE) ?: [];
      $answers = json_decode($attendee['poll_answers'] ?? '[]', TRUE) ?: [];
      $pairs = [];
      foreach ($questions as $index => $question) {
        $question = trim((string) $question);
        $answer = trim((string) ($answers[$index] ?? ''));
        if ($question === '' && $answer === '') {
          continue;
        }
        $pairs[] = [
          'question' => $question,
          'answer' => $answer,
        ];
      }
      return json_encode($pairs, JSON_PRETTY_PRINT);
    }
    $decoded = json_decode($value, TRUE);
    if (!is_array($decoded)) {
      $decoded = [];
    }
    return json_encode($decoded, JSON_PRETTY_PRINT);
  }

  /**
   * AJAX callback to populate attendee defaults from selected user.
   */
  public function populateUserDefaults(array &$form, FormStateInterface $form_state) {
    $uid = (int) $form_state->getValue('user_reference');
    if ($uid) {
      $user = \Drupal::entityTypeManager()->getStorage('user')->load($uid);
      if ($user) {
        $first = '';
        $last = '';
        if ($user->hasField('field_first_name') && !$user->get('field_first_name')->isEmpty()) {
          $first = $user->get('field_first_name')->value;
        }
        if ($user->hasField('field_last_name') && !$user->get('field_last_name')->isEmpty()) {
          $last = $user->get('field_last_name')->value;
        }
        if ((!$first || !$last) && \Drupal::moduleHandler()->moduleExists('profile')) {
          $connection = \Drupal::database();
          $query = $connection->select('profile', 'p');
          $query->fields('p', ['profile_id']);
          $query->condition('p.uid', $user->id());
          $query->condition('p.type', 'contact_information');
          $profileIds = $query->execute()->fetchCol();
          if (!empty($profileIds)) {
            if (!$first) {
              $first = $connection->select('profile__field_first_name', 'fn')
                ->fields('fn', ['field_first_name_value'])
                ->condition('fn.entity_id', $profileIds, 'IN')
                ->range(0, 1)
                ->execute()
                ->fetchField() ?: $first;
            }
            if (!$last) {
              $last = $connection->select('profile__field_last_name', 'ln')
                ->fields('ln', ['field_last_name_value'])
                ->condition('ln.entity_id', $profileIds, 'IN')
                ->range(0, 1)
                ->execute()
                ->fetchField() ?: $last;
            }
          }
        }
        $defaults = [
          'first_name' => $first,
          'last_name' => $last,
          'email' => $user->getEmail() ?? '',
        ];
        foreach ($defaults as $key => $value) {
          $current = $form_state->getValue($key);
          if ($value !== '' && ($current === NULL || $current === '')) {
            $form_state->setValue($key, $value);
            if (isset($form[$key])) {
              $form[$key]['#value'] = $value;
            }
          }
        }
        $form_state->setRebuild(TRUE);
      }
    }
    return $form;
  }

  protected function persistFormValues(FormStateInterface $form_state): array {
    $payload = $this->buildAttendeePayload($form_state);
    $record = $this->batchStorage->saveAttendeeRecord((int) $this->batchNode->id(), $payload, $this->attendeeRecord['id'] ?? NULL);
    $this->attendeeRecord = $record;
    $this->attendeeId = (int) $record['id'];
    $this->isNewAttendee = FALSE;
    return $record;
  }

  protected function buildAttendeePayload(FormStateInterface $form_state): array {
    $payload = [
      'first_name' => trim((string) $form_state->getValue('first_name')),
      'last_name' => trim((string) $form_state->getValue('last_name')),
      'email' => strtolower(trim((string) $form_state->getValue('email'))),
      'minutes' => (int) $form_state->getValue('minutes'),
      'registration_time' => $this->timestampValue($form_state->getValue('registration_time')),
      'time_start' => $this->timestampValue($form_state->getValue('time_start')),
      'time_end' => $this->timestampValue($form_state->getValue('time_end')),
      'raw_join_leave' => $form_state->getValue('raw_join_leave'),
      'interest_rating' => $form_state->getValue('interest_rating'),
      'attended' => (bool) $form_state->getValue('attended'),
      'unsubscribed' => (bool) $form_state->getValue('unsubscribed'),
      'status' => $form_state->getValue('status'),
      'poll_data' => $this->normalizePollJsonField($form_state->getValue('poll_data')),
      'webinar_questions' => $this->normalizeJsonField($form_state->getValue('webinar_questions')),
      'webinar_answers' => $this->normalizeJsonField($form_state->getValue('webinar_answers')),
      'survey_questions' => $this->normalizeJsonField($form_state->getValue('survey_questions')),
      'survey_answers' => $this->normalizeJsonField($form_state->getValue('survey_answers')),
      'poll_questions' => $this->attendeeRecord['poll_questions'] ?? NULL,
      'poll_answers' => $this->attendeeRecord['poll_answers'] ?? NULL,
      'user_uid' => $this->attendeeRecord['user_uid'] ?? NULL,
      'role' => $this->attendeeRecord['role'] ?? '',
    ];
    if ($form_state->hasValue('user_reference')) {
      $uid = (int) $form_state->getValue('user_reference');
      $payload['user_uid'] = $uid ?: NULL;
    }
    return $payload;
  }

  private function buildEmptyAttendeeRecord(): array {
    return [
      'id' => NULL,
      'first_name' => '',
      'last_name' => '',
      'email' => '',
      'minutes' => 0,
      'registration_time' => NULL,
      'time_start' => NULL,
      'time_end' => NULL,
      'raw_join_leave' => '',
      'interest_rating' => '',
      'attended' => 0,
      'unsubscribed' => 0,
      'status' => 'pending',
      'poll_data' => json_encode([]),
      'webinar_questions' => json_encode([]),
      'webinar_answers' => json_encode([]),
      'survey_questions' => json_encode([]),
      'survey_answers' => json_encode([]),
      'poll_questions' => json_encode([]),
      'poll_answers' => json_encode([]),
      'user_uid' => NULL,
      'role' => '',
      'quiz_result_id' => NULL,
    ];
  }

  protected function batchIdentifierValue(): string {
    if ($this->batchNode && $this->batchNode->hasField('field_webinar_key')) {
      $value = $this->batchNode->get('field_webinar_key')->value;
      if (!empty($value)) {
        return (string) $value;
      }
    }
    return (string) ($this->batchNode ? $this->batchNode->id() : $this->batchId);
  }

}
