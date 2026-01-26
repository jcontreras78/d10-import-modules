<?php

namespace Drupal\go_to_webinar\Form;

use Drupal\Component\Serialization\Json;
use Drupal\Core\Entity\EntityTypeManagerInterface;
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
  protected const DISPLAY_APPROVAL_IMPORT = FALSE;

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
  public static function title(?string $webinar_id = NULL): string {
    if ($webinar_id === NULL || $webinar_id === '') {
      // Fallback title when route arguments are not present (e.g., breadcrumbs
      // resolving parent paths during unrelated routes like delete forms).
      return (string) \Drupal::translation()->translate('Webinar batch');
    }
    $record = static::loadBatchByIdentifierStatic($webinar_id);
    if (!$record) {
      throw new NotFoundHttpException();
    }
    return (string) \Drupal::translation()->translate('Webinar batch @label', ['@label' => $record->label()]);
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, string $webinar_id = NULL) {
    $this->batchNode = $this->loadBatchByIdentifier($webinar_id);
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
      $sort = 'status';
      $direction = 'asc';
    }
    else {
      $direction = strtolower($direction) === 'desc' ? 'desc' : 'asc';
    }
    $allowedSorts = ['status', 'attendee', 'email', 'minutes', 'updated'];
    if (!in_array($sort, $allowedSorts, TRUE)) {
      $sort = 'status';
    }

    $attendees = array_values($attendees);
    $forceStatusGrouping = $isDefaultSort && ($sort === 'status');
    usort($attendees, function ($a, $b) use ($sort, $direction, $forceStatusGrouping) {
      return $this->compareAttendees($a, $b, $sort, $direction, $forceStatusGrouping);
    });

    $readyCount = 0;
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
      $webinarKey = $this->batchNode->get('field_webinar_key')->value ?? '';
      if (!empty($webinarKey)) {
        $presentation = \Drupal::service('go_to_webinar.batch_storage')->loadPresentationByWebinarId($webinarKey);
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
    $summaryItems = [
      [$this->t('Webinar ID'), $this->batchNode->get('field_webinar_key')->value ?? $this->t('n/a')],
      [$this->t('Node ID'), (int) $this->batchNode->id()],
      [$this->t('Registered'), $this->batchNode->get('field_registered_total')->value ?? $this->t('n/a')],
      [$this->t('Attended (minutes > 0)'), $attendedCount],
      [$this->t('Attendees (excl. staff)'), count($nonStaff)],
      [$this->t('Start time'), $startTimeFormatted],
      [$this->t('Duration'), $durationFormatted],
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
    if (self::DISPLAY_APPROVAL_IMPORT) {
      $approveLink = Link::fromTextAndUrl($this->t('Approve & import batch'), Url::fromRoute('go_to_webinar.approve_batch', ['batch' => (int) $this->batchNode->id()]))->toRenderable();
      $approveLink['#attributes']['class'][] = 'button';
      $approveLink['#attributes']['class'][] = 'button--primary';
      $form['actions']['approve'] = $approveLink;
    }
    if ($readyCount === 0) {
      $form['actions']['notice'] = [
        '#type' => 'container',
        '#attributes' => ['class' => ['go-to-webinar-approve-disabled', 'messages', 'messages--warning']],
        'text' => [
          '#markup' => $this->t('No attendees are marked Ready. Importing now will attempt quiz results for all rows, creating Drupal users as needed.'),
        ],
      ];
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

    $identifier = $this->batchNode->get('field_webinar_key')->value ?? (string) $this->batchNode->id();
    $form['batch_id'] = ['#type' => 'value', '#value' => (int) $this->batchNode->id()];
    $form['batch_label'] = ['#type' => 'value', '#value' => $identifier];

    $form['bulk_top'] = $this->buildBulkActions('top');
    $header = [
      'status' => $this->buildSortHeader('status', $this->t('Status'), $sort, $direction, $identifier),
      'nid' => $this->t('NID'),
      'attendee' => $this->buildSortHeader('attendee', $this->t('Attendee'), $sort, $direction, $identifier),
      'email' => $this->buildSortHeader('email', $this->t('Email'), $sort, $direction, $identifier),
      'rating' => $this->t('GoTo rating'),
      'attended' => $this->t('Attended'),
      'minutes' => $this->buildSortHeader('minutes', $this->t('Minutes'), $sort, $direction, $identifier),
      'updated' => $this->buildSortHeader('updated', $this->t('Last updated'), $sort, $direction, $identifier),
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
      'remove_quiz_results' => $this->t('Remove quiz results & reset status'),
      'import_selected_results' => $this->t('Update or import selected as quiz results'),
    ];
    if (!self::DISPLAY_APPROVAL_IMPORT) {
      // Hide import/delete/update from bulk actions.
      unset($options['remove_quiz_results'], $options['import_selected_results']);
    }
    return $options;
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
          $userCell = $user->getEmail();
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
      $actionsRender = [
        '#type' => 'container',
        '#attributes' => ['class' => ['go-to-webinar-row-actions']],
        'operations' => [
          '#type' => 'operations',
          '#links' => [
            'edit' => [
              'title' => $this->t('Edit attendee'),
              'url' => Url::fromRoute('go_to_webinar.batch_attendee_edit', ['batch' => (int) $this->batchNode->id(), 'attendee' => $attendee['id']]),
              'attributes' => [
                'class' => ['use-ajax'],
                'data-dialog-type' => 'modal',
                'data-dialog-options' => Json::encode(['width' => 700]),
              ],
            ],
            'assign' => [
              'title' => $this->t('Assign user'),
              'url' => $assignUrl,
              'attributes' => $assignUrl->getOptions()['attributes'] ?? [],
            ],
            'create' => [
              'title' => $this->t('Create user'),
              'url' => $createUrl,
              'attributes' => $createUrl->getOptions()['attributes'] ?? [],
            ],
          ],
        ],
      ];

      $statusMarkup = Markup::create($this->renderer->render($statusRender));
      $userMarkup = $this->buildUserLink($attendee['user_uid']) ?: $userCell;
      $actionsMarkup = Markup::create($this->renderer->render($actionsRender));

      $row = [
        'status' => $statusMarkup,
        'nid' => $attendee['id'],
        'attendee' => trim($attendee['first_name'] . ' ' . $attendee['last_name']),
        'email' => $attendee['email'],
        'rating' => !empty($attendee['interest_rating']) ? $attendee['interest_rating'] : $this->t('n/a'),
        'attended' => !empty($attendee['minutes_in_session']) ? '✓' : '',
        'minutes' => $attendee['minutes_in_session'],
        'updated' => $attendee['updated'],
        'user' => $userMarkup,
        'actions' => $actionsMarkup,
      ];
      $row['#attributes']['class'] = array_merge(['go-to-webinar-row'], $rowClasses);
      $options[$attendee['id']] = $row;

      // Optional debug row directly beneath each attendee.
      if (self::DEBUG_ATTENDEE_ROWS) {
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

  protected function buildSortHeader(string $key, $label, string $currentSort, string $direction, string $identifier): array {
    $isActive = ($currentSort === $key);
    $nextDirection = ($isActive && $direction === 'asc') ? 'desc' : 'asc';
    $query = ['sort' => $key, 'direction' => $nextDirection];
    $url = Url::fromRoute('go_to_webinar.manage_attendance_batch', ['webinar_id' => $identifier], ['query' => $query]);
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
      $key = $this->batchNode->get('field_webinar_key')->value ?? '';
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
        'colspan' => $this->dataColumnCount,
      ],
      '#attributes' => ['class' => ['go-to-webinar-row', 'go-to-webinar-row-debug']],
    ];
  }

  protected function loadBatchByIdentifier(string $identifier): ?NodeInterface {
    if ($identifier === NULL || $identifier === '') {
      return NULL;
    }
    $storage = $this->entityTypeManager->getStorage('node');
    $query = $storage->getQuery()
      ->condition('type', WebinarBatchStorage::BUNDLE)
      ->condition('field_webinar_key', $identifier)
      ->accessCheck(TRUE)
      ->range(0, 1);
    $nids = $query->execute();
    if (!empty($nids)) {
      $nid = reset($nids);
      return $storage->load($nid);
    }
    if (is_numeric($identifier)) {
      return $this->batchStorage->loadBatch((int) $identifier);
    }
    return NULL;
  }

  protected static function loadBatchByIdentifierStatic(string $identifier): ?NodeInterface {
    if ($identifier === NULL || $identifier === '') {
      return NULL;
    }
    $entityTypeManager = \Drupal::entityTypeManager();
    $storage = $entityTypeManager->getStorage('node');
    $query = $storage->getQuery()
      ->condition('type', WebinarBatchStorage::BUNDLE)
      ->condition('field_webinar_key', $identifier)
      ->accessCheck(TRUE)
      ->range(0, 1);
    $nids = $query->execute();
    if (!empty($nids)) {
      $nid = reset($nids);
      return $storage->load($nid);
    }
    if (is_numeric($identifier)) {
      return \Drupal::service('go_to_webinar.batch_storage')->loadBatch((int) $identifier);
    }
    return NULL;
  }

}
