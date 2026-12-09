<?php

namespace Drupal\go_to_webinar\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Url;
use Drupal\go_to_webinar\Services\WebinarBatchStorage;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;

class ManageAttendanceReimportController extends ControllerBase {

  protected WebinarBatchStorage $batchStorage;

  public function __construct(WebinarBatchStorage $batchStorage) {
    $this->batchStorage = $batchStorage;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('go_to_webinar.batch_storage')
    );
  }

  public function handle(NodeInterface $node): array|RedirectResponse {
    $entity = $node;
    if (!in_array($entity->bundle(), ['webinar_presentation', 'manufacturer_webinar'], TRUE)) {
      return $this->missingWebinarResponse();
    }

    $webinarId = trim((string) ($entity->get('field_webinar_id')->value ?? ''));
    if ($webinarId === '') {
      return $this->missingWebinarResponse();
    }

    if (!$this->hasQuizResultForWebinar($webinarId)) {
      return [
        '#markup' => $this->t('Sorry, no existing webinar results were found for this webinar.'),
      ];
    }

    $metadata = [
      'webinar_key' => $webinarId,
      'webinar_title' => $entity->label(),
      'batch_source' => 'manual',
    ];
    $batch = $this->batchStorage->createBatch($metadata);

    return new RedirectResponse(Url::fromRoute('go_to_webinar.manage_attendance_batch', [
      'batch' => (int) $batch->id(),
    ])->toString());
  }

  protected function missingWebinarResponse(): array {
    return [
      '#markup' => $this->t('Sorry, No existing webinar. please contant a ronblank adinistrator'),
    ];
  }

  protected function hasQuizResultForWebinar(string $webinarId): bool {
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
    $bundleKey = $this->entityTypeManager()->getDefinition('quiz_result')->getKey('bundle');
    foreach (['field_webinar_key', 'field_webinar_id'] as $fieldName) {
      $bundles = $bundlesByField[$fieldName];
      if (empty($bundles)) {
        continue;
      }
      $query = $this->entityTypeManager()
        ->getStorage('quiz_result')
        ->getQuery()
        ->accessCheck(FALSE)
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

}
