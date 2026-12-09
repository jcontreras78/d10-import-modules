<?php

namespace Drupal\go_to_webinar\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\Core\Url;
use Drupal\go_to_webinar\Services\WebinarBatchStorage;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Collect attendee submissions before creating a new batch.
 */
class AddAttendanceForm extends FormBase {

  protected WebinarBatchStorage $batchStorage;
  protected PrivateTempStoreFactory $tempStoreFactory;
  protected ?NodeInterface $webinarNode = NULL;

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

  public function getFormId(): string {
    return 'go_to_webinar_add_attendance_form';
  }

  public static function access(AccountInterface $account, int $webinar = NULL): AccessResult {
    if (!$account->isAuthenticated()) {
      return AccessResult::forbidden()->addCacheContexts(['user']);
    }
    return AccessResult::allowed()->addCacheContexts(['user.roles', 'user']);
  }

  public static function userCanSubmit(AccountInterface $account, NodeInterface $node): bool {
    $roles = $account->getRoles();
    if (in_array('administrator', $roles, TRUE) || in_array('staff', $roles, TRUE)) {
      return TRUE;
    }
    $webinarId = (string) ($node->get('field_webinar_id')->value ?? '');
    if ($webinarId === '') {
      return FALSE;
    }
    return static::hasQuizResultForWebinar($account->id(), $webinarId);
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

  public function buildForm(array $form, FormStateInterface $form_state, int $webinar = NULL): array {
    $node = $webinar ? \Drupal::entityTypeManager()->getStorage('node')->load($webinar) : NULL;
    if (!$node || !in_array($node->bundle(), ['webinar_presentation', 'manufacturer_webinar'], TRUE)) {
      $form['message'] = [
        '#markup' => $this->t('Sorry, No existing webinar. please contant a ronblank adinistrator'),
      ];
      return $form;
    }
    $this->webinarNode = $node;
    if (!static::userCanSubmit($this->currentUser(), $node)) {
      $form['message'] = [
        '#markup' => $this->t('Sorry, no existing webinar results were found for this webinar.'),
      ];
      return $form;
    }
    if (!static::isWithinSubmissionWindow($node)) {
      $form['message'] = [
        '#markup' => $this->t('Time to submit new attendees for this webinar has expired.'),
      ];
      return $form;
    }

    $form['intro'] = [
      '#markup' => $this->t('Add attendees for the webinar: @title', ['@title' => $node->label()]),
    ];

    $form['actions_top'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['go-to-webinar-batch-actions']],
      'add_attendee' => [
        '#type' => 'link',
        '#title' => $this->t('Add attendee'),
        '#url' => Url::fromRoute('go_to_webinar.add_attendance_attendee', ['webinar' => (int) $node->id()]),
        '#attributes' => [
          'class' => ['button', 'use-ajax', 'go-to-webinar-add-attendee'],
          'data-dialog-type' => 'modal',
          'data-dialog-options' => json_encode(['width' => 600]),
        ],
      ],
    ];

    $attendees = $this->loadAttendees();
    $rows = [];
    foreach ($attendees as $index => $attendee) {
      $rows[] = [
        'data' => [
          $attendee['first_name'] ?? '',
          $attendee['last_name'] ?? '',
          $attendee['email'] ?? '',
          Link::fromTextAndUrl($this->t('Edit'), Url::fromRoute('go_to_webinar.add_attendance_attendee_edit', [
            'webinar' => (int) $node->id(),
            'index' => (int) $index,
          ], [
            'attributes' => [
              'class' => ['use-ajax', 'button', 'button--small'],
              'data-dialog-type' => 'modal',
              'data-dialog-options' => json_encode(['width' => 600]),
            ],
          ]))->toString(),
        ],
      ];
    }

    $form['attendees'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('First name'),
        $this->t('Last name'),
        $this->t('Email'),
        $this->t('Actions'),
      ],
      '#rows' => $rows,
      '#empty' => $this->t('No attendees have been added yet.'),
      '#attributes' => ['class' => ['go-to-webinar-batch-table']],
      '#attached' => [
        'library' => [
          'core/drupal.dialog.ajax',
        ],
      ],
    ];

    $form['actions'] = [
      '#type' => 'actions',
      '#attributes' => [
        'class' => ['go-to-webinar-attendee-actions'],
        'style' => 'text-align: right;',
      ],
      'submit' => [
        '#type' => 'submit',
        '#value' => $this->t('Submit attendees'),
      ],
    ];

    return $form;
  }

  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (empty($this->loadAttendees())) {
      $form_state->setErrorByName('attendees', $this->t('Please add at least one attendee before submitting.'));
    }
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if (!$this->webinarNode) {
      return;
    }
    if (!static::userCanSubmit($this->currentUser(), $this->webinarNode)) {
      $this->messenger()->addError($this->t('Sorry, no existing webinar results were found for this webinar.'));
      return;
    }
    $webinarId = trim((string) ($this->webinarNode->get('field_webinar_id')->value ?? ''));
    if ($webinarId === '') {
      $this->messenger()->addError($this->t('Missing webinar ID.'));
      return;
    }

    $metadata = [
      'webinar_key' => $webinarId,
      'webinar_title' => $this->webinarNode->label(),
      'batch_source' => 'manual',
    ];
    $batch = $this->batchStorage->createBatch($metadata);
    if ($batch->hasField('field_group_manager')) {
      $batch->set('field_group_manager', ['target_id' => (int) $this->currentUser()->id()]);
      $batch->save();
    }
    $attendees = $this->loadAttendees();
    if (!empty($attendees)) {
      $webinarKey = trim((string) ($this->webinarNode->get('field_webinar_key')->value ?? ''));
      $identifiers = array_values(array_filter(array_unique([$webinarId, $webinarKey])));
      $minutes = $this->findQuizResultMinutes((int) $this->currentUser()->id(), $identifiers) ?? 0;
      foreach ($attendees as &$attendee) {
        $attendee['minutes_in_session'] = $minutes;
        $attendee['score'] = $minutes;
        $attendee['attended'] = $minutes > 0 ? 1 : 0;
      }
      unset($attendee);
      $this->batchStorage->addAttendees((int) $batch->id(), $attendees);
    }
    $this->storeSubmittedAttendees($attendees, (int) $this->webinarNode->id());
    $this->clearAttendees();

    $form_state->setRedirect('go_to_webinar.add_attendance_confirmation');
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

  protected function loadSubmittedAttendees(): array {
    $store = $this->tempStoreFactory->get('go_to_webinar.add_attendance');
    $attendees = $store->get($this->tempStoreKey() . ':submitted');
    return is_array($attendees) ? $attendees : [];
  }

  protected function storeSubmittedAttendees(array $attendees, int $webinarId): void {
    $store = $this->tempStoreFactory->get('go_to_webinar.add_attendance');
    $store->set($this->tempStoreKey() . ':submitted', $attendees);
    $store->set($this->tempStoreKey() . ':submitted_meta', [
      'webinar_id' => $webinarId,
      'timestamp' => \Drupal::time()->getRequestTime(),
    ]);
    $store->set(sprintf('add_attendance:%d:last_submission', (int) $this->currentUser()->id()), $this->tempStoreKey());
  }

  public static function isWithinSubmissionWindow(NodeInterface $node): bool {
    $hours = (int) \Drupal::config('txc_rba_utilities.settings')->get('group_manager_hours');
    if ($hours <= 0) {
      return FALSE;
    }
    $end = static::resolveWebinarEndTimestamp($node);
    if (!$end) {
      return TRUE;
    }
    $now = \Drupal::time()->getRequestTime();
    return $now <= ($end + ($hours * 3600));
  }

  protected static function resolveWebinarEndTimestamp(NodeInterface $node): ?int {
    $start = NULL;
    if (function_exists('go_to_webinar_extract_start_timestamp')) {
      [$ts] = go_to_webinar_extract_start_timestamp($node);
      $start = $ts ?: NULL;
    }
    if (!$start && $node->hasField('field_event_date') && !$node->get('field_event_date')->isEmpty()) {
      $item = $node->get('field_event_date')->first();
      if ($item) {
        $v = $item->getValue();
        $cand = $v['value'] ?? $v['start_value'] ?? $v['date'] ?? NULL;
        if ($cand) {
          $start = is_numeric($cand) ? (int) $cand : strtotime($cand);
        }
      }
    }
    if (!$start) {
      return NULL;
    }
    $duration = NULL;
    if ($node->hasField('field_duration_minutes') && !$node->get('field_duration_minutes')->isEmpty()) {
      $duration = (int) $node->get('field_duration_minutes')->value;
    }
    if ($duration === NULL && $node->hasField('field_duration') && !$node->get('field_duration')->isEmpty()) {
      $duration = (int) $node->get('field_duration')->value;
    }
    if ($duration === NULL && $node->hasField('field_required_time_in_session') && !$node->get('field_required_time_in_session')->isEmpty()) {
      $duration = (int) $node->get('field_required_time_in_session')->value;
    }
    if ($duration !== NULL && $duration > 0) {
      return $start + ($duration * 60);
    }
    if ($node->hasField('field_event_date') && !$node->get('field_event_date')->isEmpty()) {
      $item = $node->get('field_event_date')->first();
      if ($item) {
        $v = $item->getValue();
        $end = $v['value2'] ?? $v['end_value'] ?? NULL;
        if ($end) {
          $endTs = is_numeric($end) ? (int) $end : strtotime($end);
          if ($endTs) {
            return $endTs;
          }
        }
      }
    }
    return NULL;
  }

  protected function saveAttendees(array $attendees): void {
    $store = $this->tempStoreFactory->get('go_to_webinar.add_attendance');
    $store->set($this->tempStoreKey(), $attendees);
  }

  protected function clearAttendees(): void {
    $store = $this->tempStoreFactory->get('go_to_webinar.add_attendance');
    $store->delete($this->tempStoreKey());
  }

  protected function findQuizResultMinutes(int $uid, array $identifiers): ?int {
    if (empty($identifiers)) {
      return NULL;
    }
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
    $bundleKey = \Drupal::entityTypeManager()->getDefinition('quiz_result')->getKey('bundle');
    foreach (['field_webinar_key', 'field_webinar_id'] as $fieldName) {
      $bundles = $bundlesByField[$fieldName];
      if (empty($bundles)) {
        continue;
      }
      $query = \Drupal::entityQuery('quiz_result')
        ->accessCheck(FALSE)
        ->condition('uid', $uid)
        ->condition($fieldName, $identifiers, 'IN')
        ->range(0, 1);
      if ($bundleKey) {
        $query->condition($bundleKey, $bundles, 'IN');
      }
      $resultIds = $query->execute();
      if (!empty($resultIds)) {
        $storage = \Drupal::entityTypeManager()->getStorage('quiz_result');
        $result = $storage->load(reset($resultIds));
        if ($result && $result->hasField('score')) {
          $value = $result->get('score')->value;
          if ($value !== NULL && $value !== '') {
            return (int) $value;
          }
        }
      }
    }

    return NULL;
  }

  public function addAttendee(array $attendee): void {
    $attendees = $this->loadAttendees();
    $attendees[] = [
      'first_name' => trim((string) ($attendee['first_name'] ?? '')),
      'last_name' => trim((string) ($attendee['last_name'] ?? '')),
      'email' => strtolower(trim((string) ($attendee['email'] ?? ''))),
    ];
    $this->saveAttendees($attendees);
  }

}
