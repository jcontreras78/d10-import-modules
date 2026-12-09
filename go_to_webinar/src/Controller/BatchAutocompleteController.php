<?php

namespace Drupal\go_to_webinar\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\go_to_webinar\Services\WebinarBatchStorage;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\DependencyInjection\ContainerInterface;

class BatchAutocompleteController extends ControllerBase {

  protected WebinarBatchStorage $batchStorage;

  public function __construct(WebinarBatchStorage $batchStorage) {
    $this->batchStorage = $batchStorage;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('go_to_webinar.batch_storage')
    );
  }

  public function handle(Request $request): JsonResponse {
    $matches = [];
    $input = trim((string) $request->query->get('q', ''));
    if ($input === '') {
      return new JsonResponse($matches);
    }

    $storage = $this->entityTypeManager()->getStorage('node');
    $bundles = ['webinar_presentation', 'manufacturer_webinar'];
    $nids = [];

    if (ctype_digit($input)) {
      $connection = \Drupal::database();
      $query = $connection->select('node_field_data', 'n')
        ->fields('n', ['nid'])
        ->condition('n.type', $bundles, 'IN');
      $query->where('CAST(n.nid AS CHAR) LIKE :nid_prefix', [':nid_prefix' => $input . '%']);
      $query->orderBy('n.nid', 'ASC');
      $query->range(0, 10);
      $nids = $query->execute()->fetchCol();
    }

    if (empty($nids)) {
      $query = $storage->getQuery()
        ->condition('type', $bundles, 'IN')
        ->accessCheck(TRUE);
      $group = $query->orConditionGroup()
        ->condition('title', $input, 'CONTAINS')
        ->condition('field_webinar_id', $input, 'CONTAINS');
      $query->condition($group);
      $query->sort('field_event_date.value', 'ASC');
      $query->range(0, 10);
      $nids = $query->execute();
    }
    if (empty($nids)) {
      return new JsonResponse($matches);
    }

    $nodes = $storage->loadMultiple($nids);
    foreach ($nodes as $node) {
      $nid = (string) $node->id();
      $webinarId = trim((string) ($node->get('field_webinar_id')->value ?? ''));
      $label = $node->label();
      $label = preg_replace('/\s*\[[^\]]+\]\s*$/', '', $label);

      $dateSuffix = '';
      if (function_exists('go_to_webinar_extract_start_timestamp')) {
        [$timestamp, $timezone] = go_to_webinar_extract_start_timestamp($node);
        if (!empty($timestamp)) {
          $dateSuffix = \Drupal::service('date.formatter')->format((int) $timestamp, 'webinar_start_date_only', '', $timezone ?: NULL);
        }
      }
      if ($dateSuffix !== '') {
        $label .= ' - ' . $dateSuffix;
      }
      $parts = [
        'NID:' . $nid,
        $webinarId !== '' ? $webinarId : '-',
        $label,
      ];
      $text = trim(implode(' | ', $parts));
      $matches[] = [
        'value' => $nid,
        'label' => $text,
      ];
    }

    return new JsonResponse($matches);
  }

}
