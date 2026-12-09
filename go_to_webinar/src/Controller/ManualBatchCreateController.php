<?php

namespace Drupal\go_to_webinar\Controller;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\go_to_webinar\Form\AddAttendanceForm;
use Drupal\go_to_webinar\Services\WebinarBatchStorage;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

class ManualBatchCreateController extends ControllerBase {

  protected WebinarBatchStorage $batchStorage;

  public function __construct(WebinarBatchStorage $batchStorage) {
    $this->batchStorage = $batchStorage;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('go_to_webinar.batch_storage')
    );
  }

  public static function access(AccountInterface $account, int $node_id): AccessResult {
    if (!$account->isAuthenticated()) {
      return AccessResult::forbidden()->addCacheContexts(['user']);
    }

    $node = \Drupal::entityTypeManager()->getStorage('node')->load($node_id);
    if (!$node instanceof NodeInterface || !in_array($node->bundle(), ['webinar_presentation', 'manufacturer_webinar'], TRUE)) {
      return AccessResult::forbidden()->addCacheContexts(['user', 'url.path'])->addCacheTags(['node_list']);
    }

    return AccessResult::allowedIf(AddAttendanceForm::userCanSubmit($account, $node))
      ->addCacheContexts(['user', 'user.roles'])
      ->addCacheableDependency($node);
  }

  public function createFromPresentation(int $node_id): array|RedirectResponse {
    $node = $this->entityTypeManager()->getStorage('node')->load($node_id);
    if (!$node instanceof NodeInterface || !in_array($node->bundle(), ['webinar_presentation', 'manufacturer_webinar'], TRUE)) {
      return [
        '#markup' => $this->t('Please select a valid webinar node ID.'),
      ];
    }
    if (!AddAttendanceForm::userCanSubmit($this->currentUser(), $node)) {
      return [
        '#markup' => $this->t('Sorry, no existing webinar results were found for this webinar.'),
      ];
    }

    $webinarKey = $this->normalizeWebinarKey((string) ($node->get('field_webinar_id')->value ?? ''), (string) $node->id());
    $metadata = [
      'webinar_key' => $webinarKey,
      'webinar_id' => $webinarKey,
      'webinar_title' => $node->label(),
      'batch_source' => 'manual',
    ];
    $batch = $this->batchStorage->createBatch($metadata);
    if ($batch->hasField('field_group_manager')) {
      $batch->set('field_group_manager', ['target_id' => (int) $this->currentUser()->id()]);
      $batch->save();
    }

    return new RedirectResponse(Url::fromRoute('go_to_webinar.manage_attendance_batch', [
      'batch' => (int) $batch->id(),
    ])->toString());
  }

  protected function normalizeWebinarKey(string $value, string $fallbackId): string {
    $value = trim($value);
    if ($value === '') {
      return $fallbackId;
    }
    if (strpos($value, '|') !== FALSE) {
      $parts = array_map('trim', explode('|', $value));
      $value = !empty($parts[1]) ? $parts[1] : ($parts[0] ?? $value);
    }
    if (preg_match('/\bNID\s*:\s*(\d+)/i', $value, $matches)) {
      $value = $matches[1];
    }
    return $value !== '' ? $value : $fallbackId;
  }

}
