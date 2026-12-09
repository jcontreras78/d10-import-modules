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
 * Confirmation form to add a batch to the cron import queue.
 */
class BatchAddQueueForm extends ConfirmFormBase {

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
    return 'go_to_webinar_batch_add_queue_form';
  }

  public static function access(AccountInterface $account): AccessResultInterface {
    $roles = $account->getRoles();
    $allowed = in_array('administrator', $roles, TRUE) || in_array('staff', $roles, TRUE);
    return $allowed ? AccessResult::allowed() : AccessResult::forbidden();
  }

  public function getQuestion() {
    return $this->t('Add this batch to the cron import queue?');
  }

  public function getDescription() {
    return $this->t('This will queue the batch for automatic import during the next cron run.');
  }

  public function getConfirmText() {
    return $this->t('Add to queue');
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
        $batch->set('field_batch_status', 'queued');
        $batch->set('field_batch_error', NULL);
        $batch->save();
      }
      \Drupal::queue('go_to_webinar_batch_import')->createItem([
        'batch_id' => $this->batchId,
      ]);
      $this->messenger()->addStatus($this->t('Batch added to queue.'));
      $this->batchStorage->logBatchEvent($this->batchId, 'batch_queued', sprintf('User [%d] queued batch for cron import.', (int) \Drupal::currentUser()->id()), []);
    }
    catch (\Throwable $e) {
      $this->messenger()->addError($this->t('Failed to add to queue: @message', ['@message' => $e->getMessage()]));
    }
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

  protected function getBatchIdentifier(): string {
    $batch = $this->batchStorage->loadBatch($this->batchId ?? 0);
    return (string) ($batch ? $batch->id() : $this->batchId);
  }

}
