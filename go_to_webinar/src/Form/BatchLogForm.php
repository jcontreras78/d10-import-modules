<?php

namespace Drupal\go_to_webinar\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Link;
use Drupal\Core\Url;
use Drupal\go_to_webinar\Services\WebinarBatchStorage;
use Drupal\Core\Datetime\DateFormatterInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Displays batch history logs in a modal.
 */
class BatchLogForm extends FormBase {

  protected WebinarBatchStorage $batchStorage;
  protected DateFormatterInterface $dateFormatter;

  public function __construct(WebinarBatchStorage $batchStorage, DateFormatterInterface $dateFormatter) {
    $this->batchStorage = $batchStorage;
    $this->dateFormatter = $dateFormatter;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('go_to_webinar.batch_storage'),
      $container->get('date.formatter')
    );
  }

  public function getFormId(): string {
    return 'go_to_webinar_batch_log_form';
  }

  public function buildForm(array $form, FormStateInterface $form_state, int $batch = NULL): array {
    $node = $this->batchStorage->loadBatch($batch);
    if (!$node) {
      throw new NotFoundHttpException();
    }

    $connection = \Drupal::database();
    $rows = $connection->select('go_to_webinar_batch_log', 'l')
      ->fields('l', ['id', 'uid', 'action', 'message', 'context', 'created'])
      ->condition('batch_id', (int) $node->id())
      ->orderBy('created', 'DESC')
      ->execute()
      ->fetchAllAssoc('id', \PDO::FETCH_ASSOC);

    $accountStorage = \Drupal::entityTypeManager()->getStorage('user');
    $tableRows = [];
    foreach ($rows as $row) {
      $userLabel = $this->t('System');
      $uid = (int) ($row['uid'] ?? 0);
      if ($uid) {
        $user = $accountStorage->load($uid);
        if ($user) {
          $userLabel = Link::fromTextAndUrl($user->getDisplayName(), $user->toUrl())->toString();
        }
      }
      $context = '';
      if (!empty($row['context'])) {
        $decoded = json_decode((string) $row['context'], TRUE);
        if (is_array($decoded) && !empty($decoded)) {
          $context = json_encode($decoded, JSON_PRETTY_PRINT);
        }
      }
      $tableRows[] = [
        'data' => [
          $this->dateFormatter->format((int) $row['created'], 'custom', 'M j, Y g:i A'),
          $userLabel,
          $row['action'],
          $row['message'] ?: '',
          $context ? ['data' => ['#markup' => '<pre>' . htmlspecialchars($context, ENT_QUOTES, 'UTF-8') . '</pre>']] : '',
        ],
      ];
    }

    $form['log_table'] = [
      '#type' => 'table',
      '#header' => [
        $this->t('Date'),
        $this->t('User'),
        $this->t('Action'),
        $this->t('Message'),
        $this->t('Context'),
      ],
      '#rows' => $tableRows,
      '#empty' => $this->t('No history logged yet.'),
      '#attributes' => [
        'class' => ['go-to-webinar-batch-table', 'go-to-webinar-batch-log-table'],
        'style' => 'font-size: 14px;',
      ],
    ];

    $form['close'] = [
      '#type' => 'actions',
      'cancel' => [
        '#type' => 'link',
        '#title' => $this->t('Close'),
        '#url' => Url::fromRoute('go_to_webinar.manage_attendance_batch', ['batch' => (int) $node->id()]),
        '#attributes' => [
          'class' => ['button'],
        ],
      ],
    ];

    return $form;
  }

  public function submitForm(array &$form, FormStateInterface $form_state): void {
    // No submit actions.
  }

}
