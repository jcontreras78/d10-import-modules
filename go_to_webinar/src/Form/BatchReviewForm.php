<?php

namespace Drupal\go_to_webinar\Form;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Render\Markup;
use Drupal\Component\Utility\Html;
use Drupal\Core\Render\RendererInterface;
use Drupal\Core\TempStore\PrivateTempStoreFactory;
use Drupal\Core\Url;
use Drupal\go_to_webinar\Services\WebinarBatchStorage;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Review form for webinar attendance batches with bulk operations.
 */
class BatchReviewForm extends FormBase {

  /**
   * Toggle to display the Approve & import UI and sensitive bulk actions.
   * Set to TRUE to show the approval/import button and import/delete bulk ops.
   */
  protected const DISPLAY_APPROVAL_IMPORT = TRUE;

  /**
   * Toggle a per-attendee debug row in the listing.
   * When TRUE, an extra row is rendered under each attendee with
   * timing/calculation details for troubleshooting.
   */
  protected const DEBUG_ATTENDEE_ROWS = TRUE;

  protected WebinarBatchStorage $batchStorage;
  protected EntityTypeManagerInterface $entityTypeManager;
  protected PrivateTempStoreFactory $tempStoreFactory;
  protected RendererInterface $renderer;

  protected ?NodeInterface $batchNode = NULL;
  protected int $dataColumnCount = 0;

  public function __construct(WebinarBatchStorage $batchStorage, EntityTypeManagerInterface $entityTypeManager, PrivateTempStoreFactory $tempStoreFactory, RendererInterface $renderer) {
    $this->batchStorage = $batchStorage;
    $this->entityTypeManager = $entityTypeManager;
    $this->tempStoreFactory = $tempStoreFactory;
    $this->renderer = $renderer;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('go_to_webinar.batch_storage'),
      $container->get('entity_type.manager'),
      $container->get('tempstore.private'),
      $container->get('renderer')
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'go_to_webinar_batch_review_form';
  }

  /**
   * Title callback.
   */
  public static function title(?int $batch = NULL): string {
    if ($batch === NULL || $batch === 0) {
      // Fallback title when route arguments are not present (e.g., breadcrumbs
      // resolving parent paths during unrelated routes like delete forms).
      return (string) \Drupal::translation()->translate('Webinar batch');
    }
    $record = static::loadBatchByIdStatic($batch);
    if (!$record) {
      throw new NotFoundHttpException();
    }
    return (string) \Drupal::translation()->translate('Webinar batch @label', ['@label' => $record->label()]);
  }

  /**
   * Custom access callback for batch review page.
   */
  public static function access(AccountInterface $account, ?int $batch = NULL): AccessResult {
    if ($batch === NULL || $batch === 0) {
      return AccessResult::forbidden()->addCacheContexts(['user.roles']);
    }
    $roles = $account->getRoles();
    if (in_array('administrator', $roles, TRUE) || in_array('staff', $roles, TRUE)) {
      return AccessResult::allowed()->addCacheContexts(['user.roles']);
    }
    $batchNode = static::loadBatchByIdStatic((int) $batch);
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

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, int $batch = NULL) {
    $this->batchNode = $this->loadBatchById($batch);
    if (!$this->batchNode) {
      throw new NotFoundHttpException();
    }

    $attendeeNodes = $this->batchStorage->loadAttendees((int) $this->batchNode->id());
    $attendees = array_map([$this, 'normalizeAttendee'], $attendeeNodes);

    $request = \Drupal::request();
    $sort = $request->query->get('sort');
    $direction = $request->query->get('direction');
    $isDefaultSort = empty($sort);
    if ($isDefaultSort) {
      $sort = 'minutes';
      $direction = 'desc';
    }
    else {
      $direction = strtolower($direction) === 'desc' ? 'desc' : 'asc';
    }
    $allowedSorts = ['status', 'attendee', 'email', 'minutes', 'updated'];
    if (!in_array($sort, $allowedSorts, TRUE)) {
      $sort = 'status';
    }

    $attendees = array_values($attendees);
    usort($attendees, function ($a, $b) use ($sort, $direction, $isDefaultSort) {
      if ($isDefaultSort) {
        return $this->compareDefaultAttendees($a, $b);
      }
      return $this->compareAttendees($a, $b, $sort, $direction);
    });

    $readyCount = 0;
    $totalCount = count($attendees);
    $nonStaff = [];
    $attendedCount = 0;
    foreach ($attendees as $attendee) {
      if (!empty($attendee['user_uid'])) {
        $readyCount++;
      }
      if (strtolower($attendee['role'] ?? '') !== 'staff') {
        $nonStaff[] = $attendee;
      }
      if (!empty($attendee['minutes_in_session'])) {
        $attendedCount++;
      }
    }

    // Prefer the presentation node's event date (field_event_date) for display.
    $startTimeValue = NULL;
    $presentation = NULL;
    if ($this->batchNode->hasField('field_webinar_presentation') && !$this->batchNode->get('field_webinar_presentation')->isEmpty()) {
      $presentation = $this->batchNode->get('field_webinar_presentation')->entity;
    }
    if (!$presentation) {
      $webinarId = $this->batchNode->get('field_webinar_id')->value ?? '';
      if (!empty($webinarId)) {
        $presentation = \Drupal::service('go_to_webinar.batch_storage')->loadPresentationByWebinarId($webinarId);
      }
    }
    if ($presentation instanceof \Drupal\node\NodeInterface) {
      if (function_exists('go_to_webinar_extract_start_timestamp')) {
        [$ts] = go_to_webinar_extract_start_timestamp($presentation);
        $startTimeValue = $ts ?: NULL;
      }
      // As a secondary guard, if helper not available, check common fields.
      if ($startTimeValue === NULL && $presentation->hasField('field_event_date') && !$presentation->get('field_event_date')->isEmpty()) {
        $item = $presentation->get('field_event_date')->first();
        if ($item) {
          $val = $item->getValue();
          $cand = $val['value'] ?? $val['start_value'] ?? $val['date'] ?? NULL;
          if ($cand) {
            $startTimeValue = is_numeric($cand) ? (int) $cand : strtotime($cand);
          }
        }
      }
    }
    // No additional fallback here; uploads now require a presentation.
    // Treat invalid/epoch-ish values as missing.
    if (!$startTimeValue || (int) $startTimeValue < 31536000) {
      $startTimeValue = NULL;
    }
    $dateFormatter = \Drupal::service('date.formatter');
    $startTimeFormatted = $startTimeValue ? $dateFormatter->format($startTimeValue, 'custom', 'M j, Y g:i A T') : $this->t('n/a');
    $durationValue = $this->batchNode->get('field_duration_minutes')->value ?? NULL;
    $durationFormatted = $durationValue !== NULL ? $this->formatPlural((int) $durationValue, '1 minute', '@count minutes') : $this->t('n/a');

    $form['#attached']['library'][] = 'core/drupal.dialog.ajax';
    $form['#attached']['library'][] = 'go_to_webinar/batch_review';

    $webinarTitle = $this->batchNode->get('field_webinar_title')->value ?? $this->t('Untitled');
    $groupManagerDisplay = $this->t('n/a');
    if ($this->batchNode->hasField('field_group_manager') && !$this->batchNode->get('field_group_manager')->isEmpty()) {
      $gm = $this->batchNode->get('field_group_manager')->entity;
      if ($gm) {
        $first = '';
        $last = '';
        if (\Drupal::moduleHandler()->moduleExists('profile')) {
          $profiles = $this->entityTypeManager->getStorage('profile')->loadByProperties([
            'uid' => $gm->id(),
            'type' => 'contact_information',
          ]);
          $profile = $profiles ? reset($profiles) : NULL;
          if ($profile) {
            if ($profile->hasField('field_first_name') && !$profile->get('field_first_name')->isEmpty()) {
              $first = (string) $profile->get('field_first_name')->value;
            }
            if ($profile->hasField('field_last_name') && !$profile->get('field_last_name')->isEmpty()) {
              $last = (string) $profile->get('field_last_name')->value;
            }
          }
        }
        $name = trim($first . ' ' . $last);
        if ($name === '') {
          $name = $gm->getEmail() ?: $gm->getDisplayName();
        }
        $groupManagerDisplay = Link::fromTextAndUrl($name, $gm->toUrl())->toString();
      }
    }
    $summaryItems = [
      [$this->t('Webinar ID'), $this->batchNode->get('field_webinar_id')->value ?? $this->t('n/a')],
      [$this->t('Node ID'), (int) $this->batchNode->id()],
      [$this->t('Group Manager'), $groupManagerDisplay],
      [$this->t('Registered'), $this->batchNode->get('field_registered_total')->value ?? $this->t('n/a')],
      [$this->t('Attended (minutes > 0)'), $attendedCount],
      [$this->t('Attendees (excl. staff)'), count($nonStaff)],
      [$this->t('Start time'), $startTimeFormatted],
      // [$this->t('Duration'), $durationFormatted],
      [$this->t('Rows ready'), $this->t('@ready / @total', ['@ready' => $readyCount, '@total' => count($attendees)])],
    ];

    $summaryRows = [];
    foreach (array_chunk($summaryItems, 3) as $chunk) {
      $row = [];
      foreach ($chunk as $item) {
        $row[] = [
          'data' => [
            '#markup' => Markup::create('<strong>' . $item[0] . ':</strong> ' . $item[1]),
          ],
        ];
      }
      while (count($row) < 3) {
        $row[] = '';
      }
      $summaryRows[] = ['data' => $row];
    }

    $form['actions'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['go-to-webinar-batch-actions']],
    ];
    $batchStatus = '';
    if ($this->batchNode->hasField('field_batch_status') && !$this->batchNode->get('field_batch_status')->isEmpty()) {
      $batchStatus = strtolower((string) $this->batchNode->get('field_batch_status')->value);
    }
    if ($batchStatus === 'queued') {
      $form['actions']['queue_notice'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['messages', 'messages--status']],
        'text' => [
          '#markup' => $this->t('Queued for cron import.'),
        ],
      ];
      $form['actions']['remove_queue'] = [
        '#type' => 'link',
        '#title' => $this->t('Remove from queue'),
        '#url' => Url::fromRoute('go_to_webinar.batch_remove_queue', ['batch' => (int) $this->batchNode->id()]),
        '#attributes' => [
          'class' => ['button', 'button--danger'],
        ],
      ];
    }
    if (self::DISPLAY_APPROVAL_IMPORT && $this->canApproveBatch() && $readyCount === $totalCount && $totalCount > 0 && $batchStatus !== 'imported') {
      if ($batchStatus !== 'queued') {
        $queueLink = Link::fromTextAndUrl($this->t('Add to import queue'), Url::fromRoute('go_to_webinar.batch_add_queue', ['batch' => (int) $this->batchNode->id()]))->toRenderable();
        $queueLink['#attributes']['class'][] = 'button';
        $form['actions']['queue'] = $queueLink;
      }
      $approveLink = Link::fromTextAndUrl($this->t('Run import now'), Url::fromRoute('go_to_webinar.approve_batch', ['batch' => (int) $this->batchNode->id()]))->toRenderable();
      $approveLink['#attributes']['class'][] = 'button';
      $approveLink['#attributes']['class'][] = 'button--primary';
      $form['actions']['approve'] = $approveLink;
    }
    if (self::DISPLAY_APPROVAL_IMPORT && $this->canApproveBatch() && $batchStatus === 'imported') {
      $revertLink = Link::fromTextAndUrl($this->t('Revert quiz results'), Url::fromRoute('go_to_webinar.revert_batch', ['batch' => (int) $this->batchNode->id()]))->toRenderable();
      $revertLink['#attributes']['class'][] = 'button';
      $revertLink['#attributes']['class'][] = 'button--danger';
      $form['actions']['revert'] = $revertLink;
    }

    $form['summary'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['go-to-webinar-summary']],
      'table' => [
        '#type' => 'table',
        '#header' => [],
        '#rows' => $summaryRows,
        '#attributes' => ['class' => ['go-to-webinar-summary-table']],
      ],
    ];

    $batchId = (int) $this->batchNode->id();
    $form['batch_id'] = ['#type' => 'value', '#value' => $batchId];
    $form['batch_label'] = ['#type' => 'value', '#value' => (string) $batchId];

    $form['bulk_top'] = $this->buildBulkActions('top');
    $header = [
      'status' => $this->buildSortHeader('status', $this->t('Status'), $sort, $direction, $batchId),
      // 'nid' => $this->t('AID'),
      'attendee' => $this->buildSortHeader('attendee', $this->t('Attendee'), $sort, $direction, $batchId),
      'email' => $this->buildSortHeader('email', $this->t('Email'), $sort, $direction, $batchId),
      // 'rating' => $this->t('GoTo rating'),
      'attended' => $this->t('Attended'),
      'minutes' => $this->buildSortHeader('minutes', $this->t('Minutes'), $sort, $direction, $batchId),
      'updated' => $this->buildSortHeader('updated', $this->t('Last updated'), $sort, $direction, $batchId),
      'user' => $this->t('User'),
      'actions' => [
        'data' => $this->t('Actions'),
        'class' => ['go-to-webinar-actions-header'],
      ],
    ];
    $this->dataColumnCount = count($header);

    [$options, $rowAttributes] = $this->buildTableOptions($attendees);

    $form['attendees'] = [
      '#type' => 'tableselect',
      '#header' => $header,
      '#options' => $options,
      '#empty' => $this->t('No attendees have been stored for this batch.'),
      '#attributes' => ['class' => ['go-to-webinar-batch-table']],
    ];
    // Row-specific classes are stored directly in the #options entries.

    $form['bulk_bottom'] = $this->buildBulkActions('bottom');

    $batchStatus = '';
    if ($this->batchNode->hasField('field_batch_status') && !$this->batchNode->get('field_batch_status')->isEmpty()) {
      $batchStatus = strtolower((string) $this->batchNode->get('field_batch_status')->value);
    }
    $hasImported = FALSE;
    foreach ($attendees as $attendee) {
      if (!empty($attendee['quiz_result_id']) || strtolower($attendee['status'] ?? '') === 'imported') {
        $hasImported = TRUE;
        break;
      }
    }
    if ($batchStatus !== 'imported' && !$hasImported) {
      $form['delete_batch'] = [
        '#type' => 'container',
        '#attributes' => [
          'class' => ['go-to-webinar-batch-delete'],
          'style' => 'text-align: left;',
        ],
        'link' => [
          '#type' => 'link',
          '#title' => $this->t('Delete batch'),
          '#url' => Url::fromRoute('go_to_webinar.batch_delete_form', ['batch' => (int) $this->batchNode->id()]),
          '#attributes' => ['class' => ['button', 'button--danger']],
        ],
      ];
    }

    $form['view_history'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['go-to-webinar-batch-history'],
        'style' => 'text-align: right;',
      ],
      'link' => [
        '#type' => 'link',
        '#title' => $this->t('View history logs'),
        '#url' => Url::fromRoute('go_to_webinar.batch_log', ['batch' => (int) $this->batchNode->id()]),
        '#attributes' => [
          'class' => ['button', 'use-ajax'],
          'data-dialog-type' => 'modal',
          'data-dialog-options' => Json::encode(['width' => 1100]),
        ],
      ],
    ];

    return $form;
  }

  /**
   * Build the bulk action controls for the given position.
   */
  protected function buildBulkActions(string $position): array {
    $container = [
      '#type' => 'container',
      '#attributes' => ['class' => ['go-to-webinar-bulk-actions', 'go-to-webinar-bulk-actions-' . $position]],
    ];
    $selectName = 'bulk_action_' . $position;
    $submitName = 'apply_' . $position;

    if ($position === 'top') {
      if ($this->canAddAttendees()) {
        $container['add_attendee'] = [
          '#type' => 'link',
          '#title' => $this->t('Add attendee'),
          '#url' => Url::fromRoute('go_to_webinar.batch_attendee_edit', ['batch' => (int) $this->batchNode->id(), 'attendee' => 0]),
          '#attributes' => [
            'class' => ['button', 'use-ajax', 'go-to-webinar-add-attendee'],
            'data-dialog-type' => 'modal',
            'data-dialog-options' => Json::encode(['width' => 700]),
          ],
        ];
      }
    }

    if (!$this->canApproveBatch()) {
      return $container;
    }

    $container[$selectName] = [
      '#type' => 'select',
      '#title' => $this->t('Bulk action'),
      '#title_display' => 'invisible',
      '#options' => $this->getBulkActionOptions(),
      '#empty_option' => $this->t('- Select -'),
    ];
    $container[$submitName] = [
      '#type' => 'submit',
      '#value' => $this->t('Apply'),
      '#name' => $submitName,
      '#button_type' => 'primary',
      '#submit' => ['::submitBulkAction'],
    ];
    return $container;
  }

  /**
   * Submit handler for bulk operations.
   */
  public function submitBulkAction(array &$form, FormStateInterface $form_state): void {
    $trigger = $form_state->getTriggeringElement()['#name'] ?? 'apply_top';
    $actionElement = $trigger === 'apply_bottom' ? 'bulk_action_bottom' : 'bulk_action_top';
    $action = $form_state->getValue($actionElement);
    $selected = array_filter($form_state->getValue('attendees') ?? []);

    if (empty($action)) {
      $form_state->setError($form[$trigger === 'apply_bottom' ? 'bulk_bottom' : 'bulk_top'][$actionElement], $this->t('Select a bulk action.'));
      return;
    }
    if (empty($selected)) {
      $form_state->setError($form['attendees'], $this->t('Select at least one attendee.'));
      return;
    }

    $batchId = (int) $form_state->getValue('batch_id');
    $batchLabel = (string) $form_state->getValue('batch_label');

    switch ($action) {
      case 'auto_create_users':
        $key = $this->storeBulkSelection($selected, $action, $batchId, $batchLabel);
        $form_state->setRedirect('go_to_webinar.batch_attendee_bulk_auto_confirm', ['batch' => $batchId], ['query' => ['key' => $key]]);
        break;

      case 'remove_quiz_results':
        $ids = array_map('intval', array_keys($selected));
        try {
          $summary = $this->batchStorage->resetAttendeeQuizResults($batchId, $ids);
          if ($summary['deleted'] > 0) {
            $this->messenger()->addStatus($this->t('Removed @count quiz results for attendees: @list.', [
              '@count' => $summary['deleted'],
              '@list' => implode(', ', $ids),
            ]));
          }
          if ($summary['missing'] > 0) {
            $this->messenger()->addWarning($this->t('@count attendees had no quiz result to remove.', ['@count' => $summary['missing']]));
          }
          if (!empty($summary['not_imported'])) {
            $this->messenger()->addWarning($this->t('@count attendees were not imported, so their quiz results were left intact.', ['@count' => $summary['not_imported']]));
          }
          $this->messenger()->addStatus($this->t('@count attendee rows reset to Ready: @list.', [
            '@count' => $summary['reset'],
            '@list' => implode(', ', $ids),
          ]));
          $this->batchStorage->logBatchEvent($batchId, 'batch_revert_selected', sprintf('User [%d] reverted quiz results for attendees.', (int) \Drupal::currentUser()->id()), [
            'attendee_ids' => $ids,
            'deleted' => (int) ($summary['deleted'] ?? 0),
            'reset' => (int) ($summary['reset'] ?? 0),
          ]);
        }
        catch (\Throwable $e) {
          $this->messenger()->addError($this->t('Failed to remove quiz results: @message', ['@message' => $e->getMessage()]));
        }
        $form_state->setRebuild(TRUE);
        break;
      case 'import_selected_results':
        $ids = array_map('intval', array_keys($selected));
        try {
          $summary = $this->batchStorage->importSpecificAttendees($batchId, $ids);
          if (!empty($summary['created_ids'])) {
            $this->messenger()->addStatus($this->t('Created quiz results for attendees: @list.', ['@list' => implode(', ', $summary['created_ids'])]));
          }
          if (!empty($summary['updated_ids'])) {
            $this->messenger()->addStatus($this->t('Updated quiz results for attendees: @list.', ['@list' => implode(', ', $summary['updated_ids'])]));
          }
          if ($summary['skipped'] > 0) {
            $this->messenger()->addWarning($this->t('Skipped @count attendees (missing user or status blocked).', ['@count' => $summary['skipped']]));
          }
          $this->batchStorage->logBatchEvent($batchId, 'batch_import_selected', sprintf('User [%d] imported selected attendees.', (int) \Drupal::currentUser()->id()), [
            'attendee_ids' => $ids,
            'created_ids' => $summary['created_ids'] ?? [],
            'updated_ids' => $summary['updated_ids'] ?? [],
            'skipped' => (int) ($summary['skipped'] ?? 0),
          ]);
        }
        catch (\Throwable $e) {
          $this->messenger()->addError($this->t('Failed to import selected attendees: @message', ['@message' => $e->getMessage()]));
        }
        $form_state->setRebuild(TRUE);
        break;

      default:
        $form_state->setError($form['attendees'], $this->t('Unknown bulk action selected.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // No default submit; handled by custom submitters.
  }

  /**
   * Store selected IDs in tempstore for confirmation flow.
   */
  protected function storeBulkSelection(array $ids, string $action, int $batchId, string $batchLabel): string {
    $key = bin2hex(random_bytes(8));
    $this->tempStoreFactory->get('go_to_webinar.bulk')->set($key, [
      'action' => $action,
      'attendee_ids' => array_map('intval', array_keys($ids)),
      'batch_id' => $batchId,
      'batch_label' => $batchLabel,
    ]);
    return $key;
  }

  /**
   * Options for bulk operations.
   */
  protected function getBulkActionOptions(): array {
    $options = [
      'auto_create_users' => $this->t('Auto create users (for unassigned attendees)'),
      'remove_quiz_results' => $this->t('Revert quiz result import'),
      'import_selected_results' => $this->t('Update or import selected as quiz results'),
    ];
    if (!self::DISPLAY_APPROVAL_IMPORT || !$this->canApproveBatch()) {
      // Hide import/delete/update from bulk actions.
      unset($options['remove_quiz_results'], $options['import_selected_results']);
    }
    return $options;
  }

  protected function canApproveBatch(): bool {
    $roles = $this->currentUser()->getRoles();
    return in_array('administrator', $roles, TRUE) || in_array('staff', $roles, TRUE);
  }

  protected function canAddAttendees(): bool {
    if ($this->canApproveBatch()) {
      return TRUE;
    }
    if (!$this->batchNode || !$this->batchNode->hasField('field_batch_source')) {
      return FALSE;
    }
    $source = strtolower((string) $this->batchNode->get('field_batch_source')->value);
    if ($source !== 'manual') {
      return FALSE;
    }
    $webinarId = (string) ($this->batchNode->get('field_webinar_id')->value ?? '');
    if ($webinarId === '') {
      return FALSE;
    }
    return static::hasQuizResultForWebinar($this->currentUser()->id(), $webinarId);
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

  /**
   * Build tableselect option rows.
   */
  protected function buildTableOptions(array $attendees): array {
    $options = [];
    $accountStorage = $this->entityTypeManager->getStorage('user');

    foreach ($attendees as $attendee) {
      $userCell = $this->t('Not matched');
      if (!empty($attendee['user_uid'])) {
        $user = $accountStorage->load($attendee['user_uid']);
        if ($user) {
          $userCell = (string) $user->id();
        }
      }

      $assignUrl = $this->buildBatchLink('go_to_webinar.batch_attendee_assign', (int) $this->batchNode->id(), $attendee['id'])
        ->setOptions([
          'attributes' => [
            'class' => ['use-ajax', 'button', 'button--small'],
            'data-dialog-type' => 'modal',
            'data-dialog-options' => Json::encode(['width' => 600]),
          ],
        ]);
      $createUrl = $this->buildBatchLink('go_to_webinar.batch_attendee_create_user', (int) $this->batchNode->id(), $attendee['id'])
        ->setOptions([
          'attributes' => [
            'class' => ['use-ajax', 'button', 'button--small'],
            'data-dialog-type' => 'modal',
            'data-dialog-options' => Json::encode(['width' => 600]),
          ],
        ]);

      $statusValue = strtolower($attendee['status']);
      $statusText = ucfirst($statusValue);
      $statusClass = ['go-to-webinar-status', 'go-to-webinar-status-' . $statusValue];
      $rowClasses = [];
      if ($statusValue === 'pending') {
        $statusClass[] = 'pending';
        $rowClasses[] = 'go-to-webinar-row-pending';
      }
      elseif ($statusValue === 'imported') {
        $rowClasses[] = 'go-to-webinar-row-imported';
      }

      $statusRender = [
        '#type' => 'html_tag',
        '#tag' => 'span',
        '#value' => $statusText,
        '#attributes' => ['class' => $statusClass],
      ];
      $links = [
        'edit' => [
          'title' => $this->t('Edit attendee'),
          'url' => Url::fromRoute('go_to_webinar.batch_attendee_edit', ['batch' => (int) $this->batchNode->id(), 'attendee' => $attendee['id']]),
          'attributes' => [
            'class' => ['use-ajax'],
            'data-dialog-type' => 'modal',
            'data-dialog-options' => Json::encode(['width' => 700]),
          ],
        ],
      ];
      if ($this->canApproveBatch()) {
        $links['assign'] = [
          'title' => $this->t('Assign user'),
          'url' => $assignUrl,
          'attributes' => $assignUrl->getOptions()['attributes'] ?? [],
        ];
        $links['create'] = [
          'title' => $this->t('Create user'),
          'url' => $createUrl,
          'attributes' => $createUrl->getOptions()['attributes'] ?? [],
        ];
      }
      if (empty($attendee['quiz_result_id'])) {
        $links['delete'] = [
          'title' => $this->t('Delete attendee'),
          'url' => Url::fromRoute('go_to_webinar.batch_attendee_delete', ['batch' => (int) $this->batchNode->id(), 'attendee' => $attendee['id']]),
          'attributes' => [
            'class' => ['use-ajax'],
            'data-dialog-type' => 'modal',
            'data-dialog-options' => Json::encode(['width' => 700]),
          ],
        ];
      }
      $actionsRender = [
        '#type' => 'container',
        '#attributes' => ['class' => ['go-to-webinar-row-actions']],
        'operations' => [
          '#type' => 'operations',
          '#links' => $links,
        ],
      ];

      $statusMarkup = Markup::create($this->renderer->render($statusRender));
      $userMarkup = $userCell;
      $actionsMarkup = Markup::create($this->renderer->render($actionsRender));

      $row = [
        'status' => $statusMarkup,
        // 'nid' => $attendee['id'],
        'attendee' => trim($attendee['first_name'] . ' ' . $attendee['last_name']),
        'email' => $attendee['email'],
        // 'rating' => !empty($attendee['interest_rating']) ? $attendee['interest_rating'] : $this->t('n/a'),
        'attended' => !empty($attendee['minutes_in_session']) ? '✓' : '',
        'minutes' => $attendee['minutes_in_session'],
        'updated' => $attendee['updated'],
        'user' => $userMarkup,
        'actions' => $actionsMarkup,
      ];
      $row['#attributes']['class'] = array_merge(['go-to-webinar-row'], $rowClasses);
      $options[$attendee['id']] = $row;

      // Optional debug row directly beneath each attendee (staff/admin only).
      if (self::DEBUG_ATTENDEE_ROWS && $this->canApproveBatch()) {
        $options['debug_' . $attendee['id']] = $this->buildDebugRow($attendee);
      }
    }

    return [$options, []];
  }

  protected function buildUserLink(?int $uid) {
    if (!$uid) {
      return NULL;
    }
    $account = $this->entityTypeManager->getStorage('user')->load($uid);
    if (!$account) {
      return NULL;
    }
    $link = Link::fromTextAndUrl($account->getEmail(), Url::fromRoute('entity.user.canonical', ['user' => $uid]));
    return Markup::create($link->toString());
  }

  protected function buildBatchLink(string $route, int $batchId, int $attendeeId): Url {
    return Url::fromRoute($route, ['batch' => $batchId, 'attendee' => $attendeeId]);
  }

  protected function buildSortHeader(string $key, $label, string $currentSort, string $direction, int $batchId): array {
    $isActive = ($currentSort === $key);
    $nextDirection = ($isActive && $direction === 'asc') ? 'desc' : 'asc';
    $query = ['sort' => $key, 'direction' => $nextDirection];
    $url = Url::fromRoute('go_to_webinar.manage_attendance_batch', ['batch' => $batchId], ['query' => $query]);
    $text = $label;
    if ($isActive) {
      $text = $this->t('@label @arrow', [
        '@label' => $label,
        '@arrow' => $direction === 'asc' ? '↑' : '↓',
      ]);
    }
    return [
      'data' => Link::fromTextAndUrl($text, $url)->toString(),
      'class' => $isActive ? ['is-active'] : [],
    ];
  }

  protected function sortValue(array $attendee, string $sort) {
    switch ($sort) {
      case 'email':
        return strtolower($attendee['email'] ?? '');

      case 'minutes':
        return (int) ($attendee['minutes_in_session'] ?? 0);

      case 'updated':
        return $attendee['updated_timestamp'] ?? 0;

      case 'attendee':
      case 'status':
      default:
        if ($sort === 'status') {
          $status = strtolower($attendee['status'] ?? '');
          $weight = match ($status) {
            'pending' => 0,
            'ready' => 1,
            'error' => 2,
            'skipped' => 3,
            'imported' => 4,
            default => 5,
          };
          return sprintf('%d_%s', $weight, $status);
        }
        $name = trim(($attendee['last_name'] ?? '') . ' ' . ($attendee['first_name'] ?? ''));
        return strtolower($name);
    }
  }

  protected function compareAttendees(array $a, array $b, string $sort, string $direction, bool $forceStatusGrouping = FALSE): int {
    if ($forceStatusGrouping || $sort === 'status') {
      $statusA = $this->sortValue($a, 'status');
      $statusB = $this->sortValue($b, 'status');
      $statusCompare = $statusA <=> $statusB;
      if ($statusCompare !== 0) {
        return $direction === 'desc' ? -$statusCompare : $statusCompare;
      }
      if ($sort === 'status') {
        return 0;
      }
    }

    $valueA = $this->sortValue($a, $sort);
    $valueB = $this->sortValue($b, $sort);
    if (is_numeric($valueA) && is_numeric($valueB)) {
      $result = $valueA <=> $valueB;
    }
    else {
      $result = strcasecmp((string) $valueA, (string) $valueB);
    }
    if ($result === 0 && $sort !== 'attendee') {
      $fallbackA = $this->sortValue($a, 'attendee');
      $fallbackB = $this->sortValue($b, 'attendee');
      $result = strcasecmp((string) $fallbackA, (string) $fallbackB);
    }

    return $direction === 'desc' ? -$result : $result;
  }

  protected function compareDefaultAttendees(array $a, array $b): int {
    $unassignedA = empty($a['user_uid']) ? 0 : 1;
    $unassignedB = empty($b['user_uid']) ? 0 : 1;
    if ($unassignedA !== $unassignedB) {
      return $unassignedA <=> $unassignedB;
    }

    $creditedA = (!empty($a['quiz_result_id']) || strtolower($a['status'] ?? '') === 'imported') ? 0 : 1;
    $creditedB = (!empty($b['quiz_result_id']) || strtolower($b['status'] ?? '') === 'imported') ? 0 : 1;
    if ($creditedA !== $creditedB) {
      return $creditedA <=> $creditedB;
    }

    $minutesCompare = ((int) ($b['minutes_in_session'] ?? 0)) <=> ((int) ($a['minutes_in_session'] ?? 0));
    if ($minutesCompare !== 0) {
      return $minutesCompare;
    }

    return strcasecmp((string) $this->sortValue($a, 'attendee'), (string) $this->sortValue($b, 'attendee'));
  }

  protected function normalizeAttendee(array $record): array {
    $changed = (int) ($record['changed'] ?? 0);
    $formatted = $changed ? \Drupal::service('date.formatter')->format($changed, 'custom', 'n/j/Y g:i a') : '';
    return [
      'id' => (int) $record['id'],
      'first_name' => $record['first_name'] ?? '',
      'last_name' => $record['last_name'] ?? '',
      'email' => $record['email'] ?? '',
      'minutes_in_session' => (int) ($record['minutes'] ?? 0),
      // Raw timing details for debug display.
      'time_start' => $record['time_start'] ?? NULL,
      'time_end' => $record['time_end'] ?? NULL,
      'registration_time' => $record['registration_time'] ?? NULL,
      'raw_join_leave' => $record['raw_join_leave'] ?? NULL,
      'updated' => $formatted,
      'updated_timestamp' => $changed,
      'score' => (int) ($record['score'] ?? $record['minutes'] ?? 0),
      'interest_rating' => $record['interest_rating'] ?? '',
      'status' => $record['status'] ?? 'pending',
      'user_uid' => $record['user_uid'] ?? NULL,
      'quiz_result_id' => $record['quiz_result_id'] ?? NULL,
      'role' => $record['role'] ?? '',
    ];
  }

  /**
   * Build a single debug row describing minutes calculation for an attendee.
   */
  protected function buildDebugRow(array $attendee): array {
    $dateFormatter = \Drupal::service('date.formatter');

    // Resolve webinar start and its source, preferring presentation.event_date.
    $startFieldSource = 'none';
    $startTimestamp = NULL;
    $sourceBundle = NULL;
    $presentation = NULL;
    if ($this->batchNode->hasField('field_webinar_presentation') && !$this->batchNode->get('field_webinar_presentation')->isEmpty()) {
      $presentation = $this->batchNode->get('field_webinar_presentation')->entity;
    }
    if (!$presentation) {
      $key = $this->batchNode->get('field_webinar_id')->value ?? '';
      if (!empty($key)) {
        $presentation = \Drupal::service('go_to_webinar.batch_storage')->loadPresentationByWebinarId($key);
      }
    }
    if ($presentation instanceof \Drupal\node\NodeInterface) {
      if (function_exists('go_to_webinar_extract_start_timestamp')) {
        [$ts] = go_to_webinar_extract_start_timestamp($presentation);
        if ($ts) {
          $startTimestamp = (int) $ts;
          $startFieldSource = 'field_event_date';
          $sourceBundle = $presentation->bundle();
        }
      }
      if ($startTimestamp === NULL && $presentation->hasField('field_event_date') && !$presentation->get('field_event_date')->isEmpty()) {
        $item = $presentation->get('field_event_date')->first();
        if ($item) {
          $v = $item->getValue();
          $cand = $v['value'] ?? $v['start_value'] ?? $v['date'] ?? NULL;
          if ($cand) {
            $ts = is_numeric($cand) ? (int) $cand : strtotime($cand);
            if ($ts) {
              $startTimestamp = $ts;
              $startFieldSource = 'field_event_date';
              $sourceBundle = $presentation->bundle();
            }
          }
        }
      }
    }
    if ($startTimestamp === NULL && $this->batchNode->hasField('field_actual_start') && !$this->batchNode->get('field_actual_start')->isEmpty()) {
      $startTimestamp = (int) $this->batchNode->get('field_actual_start')->value;
      $startFieldSource = 'field_actual_start';
      $sourceBundle = $this->batchNode->bundle();
    }

    // Use numeric month in the Event Start debug display.
    $startFormatted = $startTimestamp ? $dateFormatter->format($startTimestamp, 'custom', 'n/j/Y g:i A T') : $this->t('n/a');
    $sourceText = $sourceBundle ? ($sourceBundle . '.' . $startFieldSource) : $this->t('n/a');

    // Line 1: Event start with source.
    $line1Html = '<strong>' . $this->t('Event start:') . '</strong> ' . Html::escape((string) $startFormatted) . ' (' . Html::escape((string) $sourceText) . ')';

    // Line 2: Raw Join/Leave from CSV (as imported).
    $raw = trim((string) ($attendee['raw_join_leave'] ?? ''));
    $line2Html = '<strong>' . $this->t('Join/Leave:') . '</strong> ' . Html::escape((string) ($raw !== '' ? $raw : $this->t('n/a')));

    if ($raw === '') {
      $line3Html = '<strong>' . $this->t('Computed minutes:') . '</strong> '
        . Html::escape((string) ($attendee['minutes_in_session'] ?? 0));
    }
    else {
      // Line 3: Computed summary (concise). Determine clamping by comparing the
      // original earliest join (unclamped) to the event start.
      $calculator = \Drupal::service('go_to_webinar.attendance_calculator');
      $unclamped = $calculator->calculate($raw, NULL);
      $originalStart = $unclamped['time_start'] ?? NULL;
      $originalEnd = $unclamped['time_end'] ?? NULL;

      // Prefer stored end/start if present; otherwise fall back to parsed.
      $attStart = !empty($attendee['time_start']) ? (int) $attendee['time_start'] : ($originalStart ?: NULL);
      $attEnd = !empty($attendee['time_end']) ? (int) $attendee['time_end'] : ($originalEnd ?: NULL);
      $attStartFmt = $attStart ? $dateFormatter->format($attStart, 'custom', 'M j, Y g:i A T') : $this->t('n/a');
      $attEndFmt = $attEnd ? $dateFormatter->format($attEnd, 'custom', 'M j, Y g:i A T') : $this->t('n/a');
      // Used start is the clamped max(originalStart, eventStart).
      $usedStart = $originalStart;
      if ($originalStart !== NULL && $startTimestamp !== NULL && $originalStart < $startTimestamp) {
        $usedStart = $startTimestamp;
      }
      $usedStartFmt = $usedStart ? $dateFormatter->format($usedStart, 'custom', 'M j, Y g:i A T') : $this->t('n/a');
      $minutes = 0;
      if ($usedStart !== NULL && $attEnd !== NULL && $attEnd > $usedStart) {
        $minutes = (int) round(($attEnd - $usedStart) / 60);
      }
      $clamped = ($originalStart !== NULL && $startTimestamp !== NULL && $originalStart < $startTimestamp) ? $this->t('yes') : $this->t('no');
      $line3Html = '<strong>' . $this->t('Computed minutes:') . '</strong> '
        . Html::escape((string) $minutes)
        . ' ('
        . $this->t('used start') . ': ' . Html::escape((string) $usedStartFmt) . '; '
        . $this->t('end') . ': ' . Html::escape((string) $attEndFmt) . '; '
        . $this->t('clamped to event start') . ': ' . Html::escape((string) $clamped)
        . ')';
    }

    $markup = Markup::create('<div class="go-to-webinar-debug">'
      . '<div>• ' . $line1Html . '</div>'
      . '<div>• ' . $line2Html . '</div>'
      . '<div>• ' . $line3Html . '</div>'
      . '</div>');

    // Render the debug as a secondary row under the attendee; populate a
    // single visible column to keep layout simple.
    // Provide a single leading cell that spans all data columns. Do not
    // include other column keys to avoid rendering extra empty <td> cells.
    return [
      'status' => [
        'data' => $markup,
        'colspan' => $this->dataColumnCount + 1,
      ],
      '#attributes' => ['class' => ['go-to-webinar-row', 'go-to-webinar-row-debug']],
    ];
  }

  protected function loadBatchById(?int $batchId): ?NodeInterface {
    if (!$batchId) {
      return NULL;
    }
    return $this->batchStorage->loadBatch((int) $batchId);
  }

  protected static function loadBatchByIdStatic(?int $batchId): ?NodeInterface {
    if (!$batchId) {
      return NULL;
    }
    return \Drupal::service('go_to_webinar.batch_storage')->loadBatch((int) $batchId);
  }

}
