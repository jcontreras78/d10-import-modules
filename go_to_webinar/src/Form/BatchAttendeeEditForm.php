<?php

namespace Drupal\go_to_webinar\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\Element\EntityAutocomplete;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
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

  /**
   * Custom access callback for editing/adding attendees.
   */
  public static function access(AccountInterface $account, int $batch = NULL): AccessResult {
    if ($batch === NULL || $batch === 0) {
      return AccessResult::forbidden()->addCacheContexts(['user.roles']);
    }
    $roles = $account->getRoles();
    if (in_array('administrator', $roles, TRUE) || in_array('staff', $roles, TRUE)) {
      return AccessResult::allowed()->addCacheContexts(['user.roles']);
    }
    $batchNode = \Drupal::service('go_to_webinar.batch_storage')->loadBatch($batch);
    if (!$batchNode || !$batchNode->hasField('field_batch_source')) {
      return AccessResult::forbidden()->addCacheContexts(['user']);
    }
    $source = strtolower((string) $batchNode->get('field_batch_source')->value);
    if ($source !== 'manual') {
      return AccessResult::forbidden()->addCacheContexts(['user']);
    }
    $webinarId = (string) ($batchNode->get('field_webinar_id')->value ?? '');
    if ($webinarId === '') {
      return AccessResult::forbidden()->addCacheContexts(['user']);
    }
    $hasResult = static::hasQuizResultForWebinar($account->id(), $webinarId);
    return AccessResult::allowedIf($hasResult)->addCacheContexts(['user']);
  }

  protected static function hasQuizResultForWebinar(int $uid, string $webinarId): bool {
    if ($webinarId === '') {
      return FALSE;
    }
    $bundleInfo = \Drupal::service('entity_type.bundle.info')->getBundleInfo('quiz_result');
    $fieldManager = \Drupal::service('entity_field.manager');
    $bundlesByField = [
      'field_webinar_key' => [],
      'field_webinar_id' => [],
    ];
    foreach (array_keys($bundleInfo) as $bundle) {
      $defs = $fieldManager->getFieldDefinitions('quiz_result', $bundle);
      if (isset($defs['field_webinar_key'])) {
        $bundlesByField['field_webinar_key'][] = $bundle;
      }
      if (isset($defs['field_webinar_id'])) {
        $bundlesByField['field_webinar_id'][] = $bundle;
      }
    }
    $bundleKey = \Drupal::entityTypeManager()->getDefinition('quiz_result')->getKey('bundle');
    foreach (['field_webinar_key', 'field_webinar_id'] as $fieldName) {
      $bundles = $bundlesByField[$fieldName];
      if (empty($bundles)) {
        continue;
      }
      $query = \Drupal::entityQuery('quiz_result')
        ->accessCheck(FALSE)
        ->condition('uid', $uid)
        ->condition($fieldName, $webinarId)
        ->range(0, 1);
      if ($bundleKey) {
        $query->condition($bundleKey, $bundles, 'IN');
      }
      if ($query->execute()) {
        return TRUE;
      }
    }
    return FALSE;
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

    $firstNameDefault = $this->resolveFormValue($form_state, 'first_name', $this->attendeeRecord['first_name'] ?? '');
    $lastNameDefault = $this->resolveFormValue($form_state, 'last_name', $this->attendeeRecord['last_name'] ?? '');
    $emailDefault = $this->resolveFormValue($form_state, 'email', $this->attendeeRecord['email'] ?? '');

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

    $isStaff = $this->canApproveBatch();
    if ($isStaff) {
      $userDefault = NULL;
      $selectedUid = (int) $form_state->getValue('user_reference');
      if ($selectedUid > 0) {
        $userDefault = \Drupal::entityTypeManager()->getStorage('user')->load($selectedUid);
      }
      elseif (!empty($this->attendeeRecord['user_uid'])) {
        $userDefault = \Drupal::entityTypeManager()->getStorage('user')->load((int) $this->attendeeRecord['user_uid']);
      }
      $form['user_reference'] = [
        '#type' => 'entity_autocomplete',
        '#title' => $this->t('Assign Drupal user'),
        '#target_type' => 'user',
        '#selection_handler' => 'go_to_webinar',
        '#default_value' => $userDefault,
        '#description' => $this->t('Search for an existing user to associate with this attendee. Leave blank to auto-create during import.'),
        '#weight' => -101,
      '#ajax' => [
        'callback' => '::populateUserDefaults',
        'event' => 'autocompletechange',
        'wrapper' => 'go-to-webinar-attendee-edit',
      ],
    ];
    }

    if (!$isStaff) {
      $form['first_name'] = [
        '#type' => 'textfield',
        '#title' => $this->t('First name'),
        '#default_value' => $firstNameDefault,
        '#required' => TRUE,
      ];
      $form['last_name'] = [
        '#type' => 'textfield',
        '#title' => $this->t('Last name'),
        '#default_value' => $lastNameDefault,
        '#required' => TRUE,
      ];
      $form['email'] = [
        '#type' => 'email',
        '#title' => $this->t('Email'),
        '#default_value' => $emailDefault,
        '#required' => TRUE,
      ];
      $form['actions'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['go-to-webinar-attendee-actions']],
      ];
      $form['actions']['submit'] = [
        '#type' => 'submit',
        '#value' => $this->t('Save attendee'),
      ];
      return $form;
    }

    $form['first_name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('First name'),
      '#default_value' => $firstNameDefault,
      '#required' => TRUE,
    ];
    $form['last_name'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Last name'),
      '#default_value' => $lastNameDefault,
      '#required' => TRUE,
    ];
    $form['email'] = [
      '#type' => 'email',
      '#title' => $this->t('Email'),
      '#default_value' => $emailDefault,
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
    // $form['status'] = [
    //   '#type' => 'select',
    //   '#title' => $this->t('Status'),
    //   '#options' => [
    //     'pending' => $this->t('Pending'),
    //     'ready' => $this->t('Ready'),
    //     'skipped' => $this->t('Skipped'),
    //     'imported' => $this->t('Imported'),
    //     'error' => $this->t('Error'),
    //   ],
    //   '#default_value' => $this->attendeeRecord['status'] ?? 'pending',
    // ];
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
    if (!$this->isNewAttendee && empty($this->attendeeRecord['quiz_result_id'])) {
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

  protected function canApproveBatch(): bool {
    $roles = $this->currentUser()->getRoles();
    return in_array('administrator', $roles, TRUE) || in_array('staff', $roles, TRUE);
  }

  public function submitForm(array &$form, FormStateInterface $form_state) {
    $record = $this->persistFormValues($form_state);
    if ($this->isNewAttendee && $this->batchNode) {
      $userId = (int) ($record['user_uid'] ?? 0);
      $this->batchStorage->logBatchEvent((int) $this->batchNode->id(), 'attendee_added', sprintf('User [%d] added new attendee %d to batch.', (int) \Drupal::currentUser()->id(), (int) $record['id']), [
        'attendee_id' => (int) $record['id'],
        'attendee_user_uid' => $userId ?: NULL,
        'attendee_email' => $record['email'] ?? '',
      ]);
    }
    elseif ($this->batchNode) {
      $this->batchStorage->logBatchEvent((int) $this->batchNode->id(), 'attendee_updated', sprintf('User [%d] updated attendee %d.', (int) \Drupal::currentUser()->id(), (int) $record['id']), [
        'attendee_id' => (int) $record['id'],
        'attendee_user_uid' => (int) ($record['user_uid'] ?? 0) ?: NULL,
        'attendee_email' => $record['email'] ?? '',
      ]);
    }
    $this->messenger()->addStatus($this->t('Attendee @id updated.', ['@id' => $record['id']]));
    $form_state->setRedirect('go_to_webinar.manage_attendance_batch', ['batch' => $this->batchIdentifierValue()]);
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
          $this->batchStorage->logBatchEvent((int) $this->batchNode->id(), 'attendee_quiz_refreshed', sprintf('User [%d] refreshed quiz result for attendee %d.', (int) \Drupal::currentUser()->id(), (int) $record['id']), [
            'attendee_id' => (int) $record['id'],
            'quiz_result_id' => (int) $summary['result_id'],
          ]);
        }
        else {
          $this->messenger()->addWarning($this->t('Attendee @id saved, but quiz result could not be recreated.', ['@id' => $record['id']]));
        }
      }
      catch (\Throwable $e) {
        $this->messenger()->addError($this->t('Failed to update quiz result: @message', ['@message' => $e->getMessage()]));
      }
    }
    $form_state->setRedirect('go_to_webinar.manage_attendance_batch', ['batch' => $this->batchIdentifierValue()]);
  }

  /**
   * Delete the attendee row.
   */
  public function deleteAttendee(array &$form, FormStateInterface $form_state) {
    if ($this->attendeeId) {
      if ($this->batchNode) {
        $this->batchStorage->logBatchEvent((int) $this->batchNode->id(), 'attendee_deleted', sprintf('User [%d] deleted attendee %d.', (int) \Drupal::currentUser()->id(), (int) $this->attendeeId), [
          'attendee_id' => (int) $this->attendeeId,
        ]);
      }
      $this->batchStorage->deleteAttendeeRecord($this->attendeeId);
      $this->messenger()->addStatus($this->t('Attendee deleted.'));
    }
    $form_state->setRedirect('go_to_webinar.manage_attendance_batch', ['batch' => $this->batchIdentifierValue()]);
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
    $userReferenceElement = $form['user_reference'] ?? [];
    $uid = $this->resolveEntityAutocompleteId($form_state->getValue('user_reference'), $form_state, $userReferenceElement);
    if ($uid) {
      $form_state->setValue('user_reference', $uid);
      $user = \Drupal::entityTypeManager()->getStorage('user')->load($uid);
      if ($user) {
        $form_state->setValueForElement($form['user_reference'], ['target_id' => $uid]);
        if (isset($form['user_reference'])) {
          $form['user_reference']['#default_value'] = $user;
        }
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
        // Minutes default is handled on initial form build for non-staff.
        foreach ($defaults as $key => $value) {
          if ($value === '') {
            continue;
          }
          $form_state->setValue($key, $value);
          if (isset($form[$key])) {
            $form_state->setValueForElement($form[$key], $value);
            $form[$key]['#value'] = $value;
          }
        }
        $form_state->setRebuild(TRUE);
      }
    }
    return $form;
  }

  private function resolveEntityAutocompleteId($value, FormStateInterface $form_state, array $element): int {
    $uid = $this->extractAutocompleteTargetIdFromInput($form_state, $element);
    if ($uid === NULL) {
      $uid = $this->extractAutocompleteEntityId($value);
    }
    return (int) $uid;
  }

  private function extractAutocompleteEntityId($value): ?int {
    if (is_array($value)) {
      $value = $value['target_id'] ?? NULL;
    }
    if ($value === NULL) {
      return NULL;
    }
    if (is_int($value)) {
      return $value;
    }
    $value = (string) $value;
    if ($value === '') {
      return NULL;
    }
    if (ctype_digit($value)) {
      return (int) $value;
    }
    $match = EntityAutocomplete::extractEntityIdFromAutocompleteInput($value);
    if ($match !== NULL && ctype_digit($match)) {
      return (int) $match;
    }
    return NULL;
  }

  private function extractAutocompleteTargetIdFromInput(FormStateInterface $form_state, array $element): ?int {
    $name = $element['#name'] ?? implode('_', $element['#parents'] ?? []);
    if ($name === '') {
      return NULL;
    }
    $input = $form_state->getUserInput();
    $targetId = $input[$name . '_target_id'] ?? NULL;
    if ($targetId === NULL && isset($input[$name]) && is_array($input[$name])) {
      $targetId = $input[$name]['target_id'] ?? NULL;
    }
    if ($targetId === NULL && isset($input[$name]) && is_scalar($input[$name])) {
      return $this->extractAutocompleteEntityId((string) $input[$name]);
    }
    if ($targetId === NULL) {
      return NULL;
    }
    if (is_array($targetId)) {
      $targetId = reset($targetId);
    }
    $targetId = (string) $targetId;
    return $targetId === '' ? NULL : (ctype_digit($targetId) ? (int) $targetId : NULL);
  }

  private function resolveFormValue(FormStateInterface $form_state, string $key, $default = NULL) {
    return $form_state->hasValue($key) ? $form_state->getValue($key) : $default;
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
    $userDefaults = $this->resolveUserDefaults($form_state);
    $record = $this->attendeeRecord ?? $this->buildEmptyAttendeeRecord();
    $minutesFallback = (int) ($record['minutes'] ?? 0);
    if (!$this->canApproveBatch() && !$form_state->hasValue('minutes')) {
      $webinarId = (string) ($this->batchNode?->get('field_webinar_id')->value ?? '');
      if ($webinarId !== '') {
        $minutes = $this->findQuizResultMinutes((int) $this->currentUser()->id(), [$webinarId]);
        if ($minutes !== NULL) {
          $minutesFallback = (int) $minutes;
        }
      }
    }
    $payload = [
      'first_name' => $userDefaults['first_name'] !== '' ? $userDefaults['first_name'] : ($record['first_name'] ?? ''),
      'last_name' => $userDefaults['last_name'] !== '' ? $userDefaults['last_name'] : ($record['last_name'] ?? ''),
      'email' => $userDefaults['email'] !== '' ? $userDefaults['email'] : ($record['email'] ?? ''),
      'minutes' => $form_state->hasValue('minutes') ? (int) $form_state->getValue('minutes') : $minutesFallback,
      'registration_time' => $form_state->hasValue('registration_time')
        ? $this->timestampValue($form_state->getValue('registration_time'))
        : ($record['registration_time'] ?? NULL),
      'time_start' => $form_state->hasValue('time_start')
        ? $this->timestampValue($form_state->getValue('time_start'))
        : ($record['time_start'] ?? NULL),
      'time_end' => $form_state->hasValue('time_end')
        ? $this->timestampValue($form_state->getValue('time_end'))
        : ($record['time_end'] ?? NULL),
      'raw_join_leave' => $form_state->hasValue('raw_join_leave')
        ? $form_state->getValue('raw_join_leave')
        : ($record['raw_join_leave'] ?? ''),
      'interest_rating' => $form_state->hasValue('interest_rating')
        ? $form_state->getValue('interest_rating')
        : ($record['interest_rating'] ?? ''),
      'attended' => $form_state->hasValue('attended')
        ? (bool) $form_state->getValue('attended')
        : (bool) ($record['attended'] ?? 0),
      'unsubscribed' => $form_state->hasValue('unsubscribed')
        ? (bool) $form_state->getValue('unsubscribed')
        : (bool) ($record['unsubscribed'] ?? 0),
      'status' => $form_state->hasValue('status')
        ? $form_state->getValue('status')
        : ($record['status'] ?? 'pending'),
      'poll_data' => $form_state->hasValue('poll_data')
        ? $this->normalizePollJsonField($form_state->getValue('poll_data'))
        : ($record['poll_data'] ?? NULL),
      'webinar_questions' => $form_state->hasValue('webinar_questions')
        ? $this->normalizeJsonField($form_state->getValue('webinar_questions'))
        : ($record['webinar_questions'] ?? NULL),
      'webinar_answers' => $form_state->hasValue('webinar_answers')
        ? $this->normalizeJsonField($form_state->getValue('webinar_answers'))
        : ($record['webinar_answers'] ?? NULL),
      'survey_questions' => $form_state->hasValue('survey_questions')
        ? $this->normalizeJsonField($form_state->getValue('survey_questions'))
        : ($record['survey_questions'] ?? NULL),
      'survey_answers' => $form_state->hasValue('survey_answers')
        ? $this->normalizeJsonField($form_state->getValue('survey_answers'))
        : ($record['survey_answers'] ?? NULL),
      'poll_questions' => $record['poll_questions'] ?? NULL,
      'poll_answers' => $record['poll_answers'] ?? NULL,
      'user_uid' => $record['user_uid'] ?? NULL,
      'role' => $record['role'] ?? '',
    ];
    if ($form_state->hasValue('user_reference')) {
      $uid = (int) $form_state->getValue('user_reference');
      $payload['user_uid'] = $uid ?: NULL;
    }
    return $payload;
  }

  protected function findQuizResultMinutes(int $uid, array $identifiers): ?int {
    $connection = \Drupal::database();
    $schema = $connection->schema();
    $fieldTables = [
      'field_webinar_key' => 'quiz__field_webinar_key',
      'field_webinar_id' => 'quiz__field_webinar_id',
    ];

    foreach ($identifiers as $identifier) {
      foreach ($fieldTables as $fieldName => $table) {
        if (!$schema->tableExists($table)) {
          continue;
        }
        $fieldColumn = $fieldName === 'field_webinar_key'
          ? 'field_webinar_key_value'
          : 'field_webinar_id_value';
        $query = $connection->select('quiz_result', 'qr');
        $query->innerJoin($table, 'fq', 'fq.entity_id = qr.result_id AND fq.deleted = 0');
        $query->fields('qr', ['score'])
          ->condition('qr.uid', $uid)
          ->condition('fq.' . $fieldColumn, $identifier)
          ->orderBy('qr.result_id', 'DESC')
          ->range(0, 1);
        $value = $query->execute()->fetchField();
        if ($value !== FALSE && $value !== NULL && $value !== '') {
          return (int) $value;
        }
      }
    }

    $bundleInfo = \Drupal::service('entity_type.bundle.info')->getBundleInfo('quiz_result');
    if (empty($bundleInfo)) {
      return NULL;
    }
    $fieldManager = \Drupal::service('entity_field.manager');
    $bundlesByField = [
      'field_webinar_key' => [],
      'field_webinar_id' => [],
    ];
    foreach (array_keys($bundleInfo) as $bundle) {
      $defs = $fieldManager->getFieldDefinitions('quiz_result', $bundle);
      if (isset($defs['field_webinar_key'])) {
        $bundlesByField['field_webinar_key'][] = $bundle;
      }
      if (isset($defs['field_webinar_id'])) {
        $bundlesByField['field_webinar_id'][] = $bundle;
      }
    }

    $storage = \Drupal::entityTypeManager()->getStorage('quiz_result');
    $bundleKey = \Drupal::entityTypeManager()->getDefinition('quiz_result')->getKey('bundle');

    foreach ($identifiers as $identifier) {
      foreach (['field_webinar_key', 'field_webinar_id'] as $fieldName) {
        $bundles = $bundlesByField[$fieldName];
        if (empty($bundles)) {
          continue;
        }
        $query = \Drupal::entityQuery('quiz_result')
          ->accessCheck(FALSE)
          ->condition('uid', $uid)
          ->condition($fieldName, $identifier)
          ->range(0, 1)
          ->sort('result_id', 'DESC');
        if ($bundleKey) {
          $query->condition($bundleKey, $bundles, 'IN');
        }
        $ids = $query->execute();
        if (!empty($ids)) {
          $result = $storage->load(reset($ids));
          if ($result && $result->hasField('score')) {
            $value = $result->get('score')->value;
            if ($value !== NULL && $value !== '') {
              return (int) $value;
            }
          }
        }
      }
    }

    return NULL;
  }

  protected function findQuizResultInterestLevel(int $uid, array $identifiers): ?int {
    $connection = \Drupal::database();
    $schema = $connection->schema();
    if (!$schema->tableExists('quiz__field_interest_level')) {
      return NULL;
    }

    $fieldTables = [
      'field_webinar_key' => 'quiz__field_webinar_key',
      'field_webinar_id' => 'quiz__field_webinar_id',
    ];

    foreach ($identifiers as $identifier) {
      foreach ($fieldTables as $fieldName => $table) {
        if (!$schema->tableExists($table)) {
          continue;
        }
        $fieldColumn = $fieldName === 'field_webinar_key'
          ? 'field_webinar_key_value'
          : 'field_webinar_id_value';
        $query = $connection->select('quiz_result', 'qr');
        $query->innerJoin('quiz__field_interest_level', 'fi', 'fi.entity_id = qr.result_id AND fi.deleted = 0');
        $query->innerJoin($table, 'fw', 'fw.entity_id = qr.result_id AND fw.deleted = 0');
        $query->fields('fi', ['field_interest_level_value'])
          ->condition('qr.uid', $uid)
          ->condition('fw.' . $fieldColumn, $identifier)
          ->orderBy('qr.result_id', 'DESC')
          ->range(0, 1);
        $value = $query->execute()->fetchField();
        if ($value !== FALSE && $value !== NULL && $value !== '') {
          return (int) $value;
        }
      }
    }

    return NULL;
  }

  protected function resolveUserDefaults(FormStateInterface $form_state): array {
    $first = trim((string) $form_state->getValue('first_name'));
    $last = trim((string) $form_state->getValue('last_name'));
    $email = strtolower(trim((string) $form_state->getValue('email')));

    if ($first !== '' && $last !== '' && $email !== '') {
      return [
        'first_name' => $first,
        'last_name' => $last,
        'email' => $email,
      ];
    }

    $uid = (int) $form_state->getValue('user_reference');
    if ($uid > 0) {
      $user = \Drupal::entityTypeManager()->getStorage('user')->load($uid);
      if ($user) {
        $name = function_exists('go_to_webinar_get_user_name_parts')
          ? go_to_webinar_get_user_name_parts($user)
          : ['first' => '', 'last' => ''];
        if ($first === '' && !empty($name['first'])) {
          $first = $name['first'];
        }
        if ($last === '' && !empty($name['last'])) {
          $last = $name['last'];
        }
        if ($email === '' && $user->getEmail()) {
          $email = strtolower($user->getEmail());
        }
      }
    }

    return [
      'first_name' => $first,
      'last_name' => $last,
      'email' => $email,
    ];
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
    return (string) ($this->batchNode ? $this->batchNode->id() : $this->batchId);
  }

}
