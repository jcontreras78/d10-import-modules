<?php

namespace Drupal\txc_csv_imports\Commands;

use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\profile\Entity\Profile;
use Drush\Commands\DrushCommands;
use Symfony\Component\Console\Helper\ProgressBar;

/**
 * Backfills notification option profiles for users.
 */
class TxcUpdateUserNotificationCommands extends DrushCommands {

  protected const PROFILE_TYPE = 'notification_options';

  protected const REQUIRED_NOTIFICATION_TERMS = [
    'Certificates Of Completion',
    'Webinar Registrations',
    'Important Notices',
    'Promotions',
    'Event Registrations & Reminders',
  ];

  /**
   * Constructs the command service.
   */
  public function __construct(
    protected Connection $database,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct();
  }

  /**
   * Ensure users have notification profiles with required terms enabled.
   *
   * Existing profiles are preserved and merged with the required notification
   * term references. Missing profiles are created.
   *
   * @command txc-import:update-user-notification
   * @aliases txc-update-user-notification
   * @option dry-run Show planned changes without saving profiles.
   */
  public function updateUserNotification(array $options = ['dry-run' => FALSE]): void {
    $termMap = $this->loadRequiredTerms();
    $stats = $this->collectStats($termMap);

    $this->output()->writeln('<info>Notification profile backfill</info>');
    $this->io()->table(
      ['Metric', 'Count'],
      [
        ['Active users', $stats['active_users']],
        ['Users with notification profile', $stats['users_with_profile']],
        ['Users missing notification profile', $stats['users_missing_profile']],
        ['Profiles missing required terms', $stats['profiles_missing_terms']],
        ['Profiles already compliant', $stats['profiles_compliant']],
      ]
    );

    $termRows = [];
    foreach ($termMap as $name => $tid) {
      $termRows[] = [$name, $tid];
    }
    $this->output()->writeln('');
    $this->output()->writeln('<info>Required notification terms</info>');
    $this->io()->table(['Term', 'Tid'], $termRows);

    if (!empty($options['dry-run'])) {
      $this->logger()->success('Dry run complete. No profiles were changed.');
      return;
    }

    $result = $this->applyChanges($termMap);

    $this->output()->writeln('');
    $this->output()->writeln('<info>Update results</info>');
    $this->io()->table(
      ['Action', 'Count'],
      [
        ['Profiles created', $result['profiles_created']],
        ['Existing profiles updated', $result['profiles_updated']],
        ['Profiles already compliant', $result['profiles_unchanged']],
      ]
    );

    $this->logger()->success('Notification profiles updated successfully.');
  }

  /**
   * Loads the required taxonomy term IDs by name.
   */
  protected function loadRequiredTerms(): array {
    $storage = $this->entityTypeManager->getStorage('taxonomy_term');
    $termMap = [];

    foreach (self::REQUIRED_NOTIFICATION_TERMS as $name) {
      $terms = $storage->loadByProperties([
        'vid' => 'notification_types',
        'name' => $name,
      ]);
      $term = reset($terms);
      if (!$term) {
        throw new \RuntimeException(sprintf('Required notification term "%s" was not found.', $name));
      }
      $termMap[$name] = (int) $term->id();
    }

    return $termMap;
  }

  /**
   * Collects dry-run statistics.
   */
  protected function collectStats(array $termMap): array {
    $activeUsers = (int) $this->database->select('users_field_data', 'u')
      ->condition('u.uid', 0, '>')
      ->condition('u.status', 1)
      ->countQuery()
      ->execute()
      ->fetchField();

    $profilesByUser = $this->loadNotificationProfilesByUser();
    $requiredTids = array_values($termMap);
    $usersMissingProfile = $this->loadUsersMissingProfiles();
    $profilesMissingTerms = $this->loadProfilesMissingRequiredTerms($profilesByUser, $requiredTids);
    $usersWithProfile = count($profilesByUser);
    $profilesCompliant = $usersWithProfile - count($profilesMissingTerms);

    return [
      'active_users' => $activeUsers,
      'users_with_profile' => $usersWithProfile,
      'users_missing_profile' => count($usersMissingProfile),
      'profiles_missing_terms' => count($profilesMissingTerms),
      'profiles_compliant' => $profilesCompliant,
    ];
  }

  /**
   * Applies profile creations and term merges.
   */
  protected function applyChanges(array $termMap): array {
    $profileStorage = $this->entityTypeManager->getStorage('profile');
    $userStorage = $this->entityTypeManager->getStorage('user');
    $requiredTids = array_values($termMap);
    $profilesByUser = $this->loadNotificationProfilesByUser();
    $usersMissingProfile = $this->loadUsersMissingProfiles();
    $profilesMissingTerms = $this->loadProfilesMissingRequiredTerms($profilesByUser, $requiredTids);
    $usersMissingProfileLookup = array_fill_keys($usersMissingProfile, TRUE);
    $userIds = array_values(array_unique(array_merge(
      $usersMissingProfile,
      array_keys($profilesMissingTerms)
    )));

    $profilesCreated = 0;
    $profilesUpdated = 0;
    $profilesUnchanged = count($profilesByUser) - count($profilesMissingTerms);

    $this->output()->writeln('');
    $this->output()->writeln('<info>Processing affected users...</info>');
    $progress = new ProgressBar($this->output(), count($userIds));
    $progress->setFormat(' %current%/%max% [%bar%] %percent:3s%%');
    $progress->start();

    foreach ($userIds as $userId) {
      if (isset($usersMissingProfileLookup[$userId])) {
        $user = $userStorage->load($userId);
        if (!$user) {
          $progress->advance();
          continue;
        }
        $profile = Profile::create([
          'type' => self::PROFILE_TYPE,
          'uid' => $userId,
          'status' => 1,
          'is_default' => 1,
          'field_notifications' => array_map(fn (int $tid) => ['target_id' => $tid], $requiredTids),
        ]);
        $profile->save();
        $profilesCreated++;
        $progress->advance();
        continue;
      }

      if (!isset($profilesMissingTerms[$userId])) {
        $progress->advance();
        continue;
      }

      $profile = $profileStorage->load($profilesMissingTerms[$userId]['profile_id']);
      if (!$profile) {
        $progress->advance();
        continue;
      }

      $currentTids = $profilesMissingTerms[$userId]['current_tids'];
      $mergedTids = array_values(array_unique(array_merge($currentTids, $requiredTids)));
      $profile->set('field_notifications', array_map(
        static fn (int $tid) => ['target_id' => $tid],
        $mergedTids
      ));
      $profile->save();
      $profilesUpdated++;
      $progress->advance();
    }

    $progress->finish();
    $this->output()->writeln('');

    return [
      'profiles_created' => $profilesCreated,
      'profiles_updated' => $profilesUpdated,
      'profiles_unchanged' => $profilesUnchanged,
    ];
  }

  /**
   * Loads current term references by profile ID.
   */
  protected function loadProfileTerms(array $profileIds): array {
    if (!$profileIds) {
      return [];
    }

    $result = $this->database->select('profile__field_notifications', 'f')
      ->fields('f', ['entity_id', 'field_notifications_target_id'])
      ->condition('f.entity_id', $profileIds, 'IN')
      ->condition('f.deleted', 0)
      ->execute();

    $terms = [];
    foreach ($result as $row) {
      $terms[(int) $row->entity_id][] = (int) $row->field_notifications_target_id;
    }

    return $terms;
  }

  /**
   * Loads existing notification profiles keyed by user ID.
   */
  protected function loadNotificationProfilesByUser(): array {
    return $this->database->select('profile', 'p')
      ->fields('p', ['uid', 'profile_id'])
      ->condition('p.type', self::PROFILE_TYPE)
      ->execute()
      ->fetchAllKeyed();
  }

  /**
   * Loads active users missing a notification profile.
   */
  protected function loadUsersMissingProfiles(): array {
    $query = $this->database->select('users_field_data', 'u');
    $query->leftJoin('profile', 'p', "p.uid = u.uid AND p.type = '" . self::PROFILE_TYPE . "'");

    return $query
      ->fields('u', ['uid'])
      ->condition('u.uid', 0, '>')
      ->condition('u.status', 1)
      ->isNull('p.profile_id')
      ->execute()
      ->fetchCol();
  }

  /**
   * Loads existing profiles missing one or more required notification terms.
   */
  protected function loadProfilesMissingRequiredTerms(array $profilesByUser, array $requiredTids): array {
    if (!$profilesByUser) {
      return [];
    }

    $profileTerms = $this->loadProfileTerms(array_values($profilesByUser));
    $profilesMissingTerms = [];

    foreach ($profilesByUser as $userId => $profileId) {
      $currentTids = $profileTerms[$profileId] ?? [];
      $missingTids = array_diff($requiredTids, $currentTids);
      if (!$missingTids) {
        continue;
      }

      $profilesMissingTerms[(int) $userId] = [
        'profile_id' => (int) $profileId,
        'current_tids' => array_values(array_unique($currentTids)),
      ];
    }

    return $profilesMissingTerms;
  }

}
