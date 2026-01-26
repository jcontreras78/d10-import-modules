<?php

namespace Drupal\go_to_webinar\Controller;

use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Html;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\go_to_webinar\Services\WebinarBatchStorage;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

class ManageAttendanceController extends ControllerBase {

  protected WebinarBatchStorage $batchStorage;
  protected DateFormatterInterface $dateFormatter;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container) {
    $instance = parent::create($container);
    $instance->batchStorage = $container->get('go_to_webinar.batch_storage');
    $instance->dateFormatter = $container->get('date.formatter');
    return $instance;
  }

  /**
   * Render the batch overview.
   */
  public function manage(): array {
    $request = \Drupal::request();
    $sort = $request->query->get('sort', 'uploaded');
    $direction = strtolower($request->query->get('direction', 'desc')) === 'asc' ? 'ASC' : 'DESC';
    $bundle = WebinarBatchStorage::BUNDLE;
    // Build field knowledge from the current target bundle; we also include
    // legacy bundle records in the listing, but per-row rendering checks
    // node->hasField() so we stay safe.
    $fieldDefs = \Drupal::service('entity_field.manager')->getFieldDefinitions('node', $bundle);
    $hasWebinarKey = isset($fieldDefs['field_webinar_key']);
    $hasBatchStatus = isset($fieldDefs['field_batch_status']);
    $sortMap = [
      'batch' => 'title',
      'uploaded' => 'created',
    ];
    if ($hasWebinarKey) {
      $sortMap['webinar_key'] = 'field_webinar_key.value';
    }
    if ($hasBatchStatus) {
      $sortMap['status'] = 'field_batch_status.value';
    }
    if (!isset($sortMap[$sort])) {
      $sort = 'uploaded';
    }

    $storage = $this->entityTypeManager()->getStorage('node');
    $query = $storage->getQuery()
      ->condition('type', $bundle)
      ->accessCheck(TRUE);
    $query->sort($sortMap[$sort], $direction);
    $nids = $query->execute();

    $rows = [];
    if ($nids) {
      $nodes = $storage->loadMultiple($nids);
      foreach ($nodes as $node) {
        $label = $node->label();
        $created = $this->dateFormatter->format($node->getCreatedTime(), 'custom', 'M j, Y g:i A');
        $statusValue = 'pending';
        if ($hasBatchStatus && $node->hasField('field_batch_status') && !$node->get('field_batch_status')->isEmpty()) {
          $statusValue = strtolower((string) $node->get('field_batch_status')->value);
        }
        $rowClasses = ['go-to-webinar-row'];
        if ($statusValue === 'pending') {
          $rowClasses[] = 'go-to-webinar-row-pending';
        }
        elseif ($statusValue === 'imported') {
          $rowClasses[] = 'go-to-webinar-row-imported';
        }
        elseif ($statusValue === 'error') {
          $rowClasses[] = 'go-to-webinar-row-error';
        }
        $statusMap = [
          'pending' => $this->t('Pending'),
          'ready' => $this->t('Ready'),
          'imported' => $this->t('Imported'),
          'error' => $this->t('Error'),
          'in_review' => $this->t('Partially imported'),
        ];
        $statusDisplay = $statusMap[$statusValue] ?? ucfirst($statusValue);
        $statusCell = $statusDisplay;
        if ($statusValue === 'error') {
          $errorLink = Link::fromTextAndUrl($statusDisplay, Url::fromRoute('go_to_webinar.batch_error_log', ['node' => $node->id()], [
            'attributes' => [
              'class' => ['use-ajax', 'go-to-webinar-error-log-link'],
              'data-dialog-type' => 'modal',
              'data-dialog-options' => Json::encode(['width' => 600]),
            ],
          ]))->toString();
          $statusCell = ['data' => ['#markup' => $errorLink]];
        }
        else {
          $statusCell = $statusDisplay;
        }
        $webinarKey = '';
        if ($hasWebinarKey && $node->hasField('field_webinar_key') && !$node->get('field_webinar_key')->isEmpty()) {
          $webinarKey = (string) $node->get('field_webinar_key')->value;
        }
        $identifier = $webinarKey !== '' ? $webinarKey : (string) $node->id();
        $operations = [
          '#type' => 'operations',
          '#links' => [
            'view' => [
              'title' => $this->t('View batch'),
              'url' => Url::fromRoute('go_to_webinar.manage_attendance_batch', ['webinar_id' => $identifier]),
            ],
            'delete' => [
              'title' => $this->t('Delete batch'),
              'url' => Url::fromRoute('go_to_webinar.batch_delete_form', ['batch' => (int) $node->id()]),
            ],
          ],
        ];
        $rows[] = [
          'data' => [
            $hasWebinarKey && $node->hasField('field_webinar_key') ? ($node->get('field_webinar_key')->value ?? $this->t('n/a')) : $this->t('n/a'),
            $label,
            $created,
            $node->hasField('field_registered_total') ? ($node->get('field_registered_total')->value ?? $this->t('n/a')) : $this->t('n/a'),
            $node->hasField('field_attended_total') ? ($node->get('field_attended_total')->value ?? $this->t('n/a')) : $this->t('n/a'),
            $statusCell,
            ['data' => $operations],
          ],
          'class' => $rowClasses,
        ];
      }
    }

    $header = [
      $this->buildSortHeader('webinar_key', $this->t('Webinar ID'), $sort, $direction),
      $this->buildSortHeader('batch', $this->t('Batch'), $sort, $direction),
      $this->buildSortHeader('uploaded', $this->t('Uploaded'), $sort, $direction),
      $this->t('Registered'),
      $this->t('Attended'),
      $this->buildSortHeader('status', $this->t('Status'), $sort, $direction),
      $this->t('Operations'),
    ];

    return [
      '#type' => 'table',
      '#header' => $header,
      '#rows' => $rows,
      '#attributes' => ['class' => ['go-to-webinar-batch-table']],
      '#empty' => $this->t('No webinar attendance batches have been imported yet.'),
      '#attached' => [
        'library' => [
          'go_to_webinar/batch_review',
          'core/drupal.dialog.ajax',
        ],
      ],
    ];
  }

  /**
   * Build sortable header link for batch overview.
   */
  protected function buildSortHeader(string $key, $label, string $currentSort, string $direction): array {
    $isActive = ($currentSort === $key);
    $nextDirection = ($isActive && strtolower($direction) === 'asc') ? 'desc' : 'asc';
    $query = ['sort' => $key, 'direction' => $nextDirection];
    $url = Url::fromRoute('go_to_webinar.manage_attendance', [], ['query' => $query]);
    $text = $label;
    if ($isActive) {
      $text = $this->t('@label @arrow', [
        '@label' => $label,
        '@arrow' => strtolower($direction) === 'asc' ? '↑' : '↓',
      ]);
    }
    return [
      'data' => Link::fromTextAndUrl($text, $url)->toString(),
      'class' => $isActive ? ['is-active'] : [],
    ];
  }

  /**
   * AJAX dialog displaying batch error log contents.
   */
  public function errorLog(NodeInterface $node): array {
    if ($node->bundle() !== WebinarBatchStorage::BUNDLE) {
      throw new NotFoundHttpException();
    }
    $errors = trim((string) ($node->get('field_batch_error')->value ?? ''));
    if ($errors === '') {
      $errors = $this->t('No errors have been recorded for this batch.');
    }
    $markup = nl2br(Html::escape($errors));

    return [
      '#type' => 'container',
      '#title' => $this->t('Errors for @label', ['@label' => $node->label()]),
      '#attributes' => ['class' => ['go-to-webinar-error-log-dialog']],
      'log' => [
        '#markup' => $markup,
      ],
    ];
  }

  /**
   * Delete confirmation dialog for a batch and its attendees.
   */
  public function deleteBatchConfirm(int $batch): array {
    $node = $this->batchStorage->loadBatch($batch);
    if (!$node) {
      throw new NotFoundHttpException();
    }

    $form = [
      '#type' => 'container',
      '#attributes' => ['class' => ['go-to-webinar-batch-delete-dialog']],
      'message' => [
        '#markup' => $this->t('Deleting batch <strong>@label</strong> will remove all staged attendee records. This action cannot be undone.', ['@label' => $node->label()]),
      ],
      'actions' => [
        '#type' => 'container',
        '#attributes' => ['class' => ['go-to-webinar-batch-delete-actions']],
        'confirm' => [
          '#type' => 'submit',
          '#value' => $this->t('Confirm delete'),
          '#submit' => ['::submitBatchDelete'],
          '#ajax' => [
            'callback' => '::closeAndRefresh',
          ],
        ],
        'cancel' => [
          '#type' => 'link',
          '#title' => $this->t('Cancel'),
          '#url' => Url::fromRoute('<current>'),
          '#attributes' => ['class' => ['button']],
        ],
      ],
    ];
    return $form;
  }

  public function submitBatchDelete(array &$form, FormStateInterface $form_state) {
    $response = new AjaxResponse();
    $response->addCommand(new CloseModalDialogCommand());
    $response->addCommand(new ReloadCommand());
    return $response;
  }

}
