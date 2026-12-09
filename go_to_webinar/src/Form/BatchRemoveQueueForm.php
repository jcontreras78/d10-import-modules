<?php

namespace Drupal\go_to_webinar\Form;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\go_to_webinar\Services\WebinarBatchStorage;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Confirmation form to remove a batch from the cron import queue.
 */
class BatchRemoveQueueForm extends ConfirmFormBase {

  protected WebinarBatchStorage $batchStorage;
  protected int $batchId;

  public function __construct(WebinarBatchStorage $batchStorage) {
    $this->batchStorage = $batchStorage;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('go_to_webinar.batch_storage')
    );
  }

  public function getFormId() {
    return 'go_to_webinar_batch_remove_queue_form';
  }

  public static function access(AccountInterface $account): AccessResultInterface {
    $roles = $account->getRoles();
    $allowed = in_array('administrator', $roles, TRUE) || in_array('staff', $roles, TRUE);
    return $allowed ? AccessResult::allowed() : AccessResult::forbidden();
  }

  public function getQuestion() {
    return $this->t('Remove this batch from the cron import queue?');
  }

  public function getDescription() {
    return $this->t('This will prevent automatic import on the next cron run.');
  }

  public function getConfirmText() {
    return $this->t('Remove from queue');
  }

  public function getCancelUrl() {
    return Url::fromRoute('go_to_webinar.manage_attendance_batch', ['batch' => $this->getBatchIdentifier()]);
  }

  public function buildForm(array $form, FormStateInterface $form_state, int $batch = NULL) {
    $node = $this->batchStorage->loadBatch($batch);
    if (!$node) {
      throw new NotFoundHttpException();
    }
    $this->batchId = (int) $node->id();
    return parent::buildForm($form, $form_state);
  }

  public function submitForm(array &$form, FormStateInterface $form_state) {
    try {
      $batch = $this->batchStorage->loadBatch($this->batchId);
      if ($batch) {
        $batch->set('field_batch_status', 'pending');
        $batch->save();
      }
      // Remove pending items for this batch from the queue.
      $queue = \Drupal::queue('go_to_webinar_batch_import');
      $remaining = [];
      while ($item = $queue->claimItem()) {
        $data = $item->data ?? [];
        if ((int) ($data['batch_id'] ?? 0) !== $this->batchId) {
          $remaining[] = $data;
        }
        $queue->deleteItem($item);
      }
      foreach ($remaining as $data) {
        $queue->createItem($data);
      }
      $this->messenger()->addStatus($this->t('Removed batch from queue.'));
      $this->batchStorage->logBatchEvent($this->batchId, 'batch_dequeued', sprintf('User [%d] removed batch from queue.', (int) \Drupal::currentUser()->id()), []);
    }
    catch (\Throwable $e) {
      $this->messenger()->addError($this->t('Failed to remove from queue: @message', ['@message' => $e->getMessage()]));
    }
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

  protected function getBatchIdentifier(): string {
    $batch = $this->batchStorage->loadBatch($this->batchId ?? 0);
    return (string) ($batch ? $batch->id() : $this->batchId);
  }

}
