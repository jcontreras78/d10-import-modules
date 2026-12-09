<?php

namespace Drupal\go_to_webinar\Plugin\EntityReferenceSelection;

use Drupal\Core\Entity\Plugin\EntityReferenceSelection\DefaultSelection;

/**
 * Provides a custom user selection handler with rich labels.
 *
 * @EntityReferenceSelection(
 *   id = "go_to_webinar_user",
 *   label = @Translation("GoTo Webinar user selection"),
 *   group = "go_to_webinar",
 *   entity_types = {"user"},
 *   weight = 0
 * )
 */
class GoToWebinarUserSelection extends DefaultSelection {

  /**
   * {@inheritdoc}
   */
  public function getReferenceableEntities($match = NULL, $match_operator = 'CONTAINS', $limit = 0): array {
    $query = $this->entityTypeManager->getStorage('user')->getQuery();
    $query->accessCheck(TRUE);
    $query->condition('status', 1);
    if ($limit > 0) {
      $query->range(0, $limit);
    }
    if ($match !== NULL && $match !== '') {
      $or = $query->orConditionGroup()
        ->condition('name', $match, $match_operator)
        ->condition('mail', $match, $match_operator);
      if (ctype_digit((string) $match)) {
        $or->condition('uid', (int) $match);
      }
      $query->condition($or);
    }
    $query->sort('uid', 'DESC');

    $uids = $query->execute();
    if (empty($uids)) {
      return [];
    }

    $users = $this->entityTypeManager->getStorage('user')->loadMultiple($uids);
    $entities = ['user' => []];
    foreach ($users as $uid => $user) {
      $name = function_exists('go_to_webinar_get_user_name_parts')
        ? go_to_webinar_get_user_name_parts($user)
        : ['first' => '', 'last' => ''];
      $displayName = trim($name['first'] . ' ' . $name['last']);
      if ($displayName === '') {
        $displayName = $user->getDisplayName() ?: $user->getAccountName();
      }
      $email = $user->getEmail() ?? '';
      $label = $displayName . ' | uid ' . $uid . ' | ' . $email;
      $entities['user'][$uid] = $label . ' (' . $uid . ')';
    }

    return $entities;
  }

}
