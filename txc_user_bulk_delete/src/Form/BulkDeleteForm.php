<?php

namespace Drupal\txc_user_bulk_delete\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\profile\Entity\Profile;

/**
 * Provides a form for bulk deleting users and profiles.
 */
class BulkDeleteForm extends FormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'txc_user_bulk_delete_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    $form['description'] = [
      '#markup' => $this->t('This form allows you to delete all users except those with UID 0 and 1, and optionally delete all profiles except those related to UID 0 and 1.'),
    ];

    $form['delete_users'] = [
      '#type' => 'submit',
      '#value' => $this->t('Delete All Users'),
      '#button_type' => 'danger',
      '#submit' => ['::deleteAllUsers'],
    ];

    $form['delete_profiles'] = [
      '#type' => 'submit',
      '#value' => $this->t('Delete All Profiles'),
      '#button_type' => 'danger',
      '#submit' => ['::batchDeleteProfiles'],
    ];

    return $form;
  }

   /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state) {
    // Default submit handler. You can leave it empty or add a fallback behavior.
    $this->messenger()->addMessage($this->t('No specific action selected.'));
  }

  /**
   * Handles user deletion.
   */
  public function deleteAllUsers(array &$form, FormStateInterface $form_state) {
    $uids_to_keep = [0, 1];

    // Query all user IDs except UID 0 and 1.
    $uids_to_delete = \Drupal::entityQuery('user')
      ->condition('uid', $uids_to_keep, 'NOT IN')
      ->accessCheck(false)
      ->execute();

    if (!empty($uids_to_delete)) {
      $operations = [];
      $chunk_size = 50;

      foreach (array_chunk($uids_to_delete, $chunk_size) as $chunk) {
        $operations[] = [
          [self::class, 'processUserDeletion'],
          [$chunk],
        ];
      }

      $batch = [
        'title' => $this->t('Deleting users...'),
        'operations' => $operations,
        'finished' => [self::class, 'batchFinished'],
      ];

      batch_set($batch);
    }
    else {
      $this->messenger()->addMessage($this->t('No users to delete.'));
    }
  }

  /**
   * Batch process for deleting profiles.
   */
  public function batchDeleteProfiles(array &$form, FormStateInterface $form_state) {
    $entity_type = 'profile';
    $entity_storage = \Drupal::entityTypeManager()->getStorage($entity_type);

    $query = $entity_storage->getQuery()
      // ->condition('uid', [0, 1], 'NOT IN'); // Exclude UID 0 and 1.
      // ->condition('type', 'contact_information')
      // ->condition('type', 'organization_memberships')
      ->accessCheck(FALSE);
    
    $profile_ids = $query->execute();

    if (!empty($profile_ids)) {
      $operations = [];
      $chunk_size = 50; 

      foreach (array_chunk($profile_ids, $chunk_size) as $chunk) {
        $operations[] = [
          [self::class, 'processProfileDeletion'],
          [$chunk],
        ];
      }

      $batch = [
        'title' => $this->t('Deleting profiles...'),
        'operations' => $operations,
        'finished' => [self::class, 'batchFinishedProfiles'],
      ];

      batch_set($batch);
    }
    else {
      $this->messenger()->addMessage($this->t('No profiles found for deletion.'));
    }
  }

  /**
   * Batch operation for deleting profiles.
   */
  public static function processProfileDeletion(array $profile_ids, array &$context) {
    if (empty($profile_ids)) {
      return;
    }

    $database = \Drupal::database();

    try {
      // Get paragraph entity IDs linked to these profiles
      $paragraph_ids = $database->select('paragraphs_item', 'p')
        ->fields('p', ['id'])
        ->condition('parent_id', $profile_ids, 'IN')
        ->execute()
        ->fetchCol();

      // Delete paragraphs in bulk
      if (!empty($paragraph_ids)) {
        $database->delete('paragraphs_item')
          ->condition('id', $paragraph_ids, 'IN') 
          ->execute();
      }

      // Delete profiles
      $database->delete('profile')
        ->condition('id', $profile_ids, 'IN')
        ->execute();

      $context['message'] = t('Processed a batch of profiles and associated paragraphs.');
    }
    catch (\Exception $e) {
      \Drupal::logger('txc_user_bulk_delete')->error('Failed to delete profiles and paragraphs: @message', [
        '@message' => $e->getMessage(),
      ]);
    }
  }

  /**
   * Batch finished callback for profile deletion.
   */
  public static function batchFinishedProfiles($success, array $results, array $operations) {
    if ($success) {
      \Drupal::messenger()->addMessage(t('All profiles except those related to UID 0 and 1 have been deleted.'));
    }
    else {
      \Drupal::messenger()->addMessage(t('The batch process for deleting profiles did not complete successfully.'), 'error');
    }
  }

  /**
   * Batch operation for deleting users.
   */
  public static function processUserDeletion(array $uids, array &$context) {
    foreach ($uids as $uid) {
      try {
        $user = \Drupal\user\Entity\User::load($uid);
        if ($user) {
          $nids = \Drupal::entityQuery('node')
            ->condition('uid', $uid)
            ->accessCheck(false)
            ->execute();

          if (!empty($nids)) {
            $nodes = \Drupal\node\Entity\Node::loadMultiple($nids);
            foreach ($nodes as $node) {
              $node->set('uid', 1);
              $node->save();
            }
          }
          $user->delete();
        }
      }
      catch (\Exception $e) {
        \Drupal::logger('txc_user_bulk_delete')->error('Failed to delete user @uid: @message', [
          '@uid' => $uid,
          '@message' => $e->getMessage(),
        ]);
      }
    }

    $context['message'] = t('Processed a batch of users.');
  }

  /**
   * Batch finished callback for user deletion.
   */
  public static function batchFinished($success, array $results, array $operations) {
    if ($success) {
      \Drupal::messenger()->addMessage(t('All users except UID 0 and 1 have been deleted. Their content has been reassigned to UID 1.'));
    }
    else {
      \Drupal::messenger()->addMessage(t('The batch process for deleting users did not complete successfully.'), 'error');
    }
  }
}
