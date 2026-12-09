<?php

namespace Drupal\go_to_webinar\Controller;

use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Provides custom user autocomplete labels for attendee assignment.
 */
class UserAutocompleteController extends ControllerBase {

  protected EntityTypeManagerInterface $userEntityTypeManager;

  public function __construct(EntityTypeManagerInterface $entityTypeManager) {
    $this->userEntityTypeManager = $entityTypeManager;
  }

  public static function create(ContainerInterface $container) {
    return new static(
      $container->get('entity_type.manager')
    );
  }

  public function handle(Request $request): JsonResponse {
    $input = trim((string) $request->query->get('q', ''));
    if ($input === '') {
      return new JsonResponse([]);
    }

    $query = $this->userEntityTypeManager->getStorage('user')->getQuery();
    $query->accessCheck(TRUE);
    $query->condition('status', 1);
    $or = $query->orConditionGroup()
      ->condition('name', $input, 'CONTAINS')
      ->condition('mail', $input, 'CONTAINS');
    if (ctype_digit($input)) {
      $or->condition('uid', (int) $input);
    }
    $query->condition($or);
    $query->range(0, 10);
    $query->sort('uid', 'DESC');

    $uids = $query->execute();
    if (empty($uids)) {
      return new JsonResponse([]);
    }

    $users = $this->userEntityTypeManager->getStorage('user')->loadMultiple($uids);
    $matches = [];
    foreach ($users as $user) {
      $uid = (int) $user->id();
      $name = function_exists('go_to_webinar_get_user_name_parts')
        ? go_to_webinar_get_user_name_parts($user)
        : ['first' => '', 'last' => ''];
      $displayName = trim($name['first'] . ' ' . $name['last']);
      if ($displayName === '') {
        $displayName = $user->getDisplayName() ?: $user->getAccountName();
      }
      $email = $user->getEmail() ?? '';
      $label = $displayName . ' | uid ' . $uid . ' | ' . $email;
      $matches[] = [
        'value' => $label . ' (' . $uid . ')',
        'label' => $label,
      ];
    }

    return new JsonResponse($matches);
  }

}
