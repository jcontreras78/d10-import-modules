<?php

namespace Drupal\txc_csv_imports\Commands;

use Drush\Commands\DrushCommands;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\field\Entity\FieldConfig;
use Drupal\profile\Entity\ProfileType;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Output\ConsoleOutput;
use Drupal\layout_builder\LayoutBuilderEnabledInterface;
use Drupal\Core\Entity\RevisionableInterface;

/**
 * A Drush command to import users from CSV files.
 */
class TxcImportUsersCommands extends DrushCommands {

  /**
   * Import statistics.
   */
  protected $imported = 0;
  protected $skipped = 0;
  protected $errors = 0;
  protected $updated = 0;
  protected $loggedMissingUsers = [];
  protected array $skippedCounts = [];
  /**
   * Path to the missing users CSV log.
   */
  protected $missingUsersPath = DRUPAL_ROOT . '/../D7_exports/users/missing_users.csv';
  /**
   * Array of existing user IDs in the database.
   */
  protected $existingUserIds = [];
  /**
   * Aggregate of error reasons => counts.
   */
  protected array $errorReasons = [];




  /**
   * Import users from CSV files.
   *
   * @command txc-import:users
   * @alias txc-import-users
   * @option no-update Prevent updating existing records.
   * @option force-update Force update existing records even if no changes are detected.
   * @option update-init-only Only backfill the users_field_data.init column; insert full users if missing.
   * @option continue Resume the import process from the last processed record.
   */
  public function importUsers(array $options = ['no-update' => FALSE, 'force-update' => FALSE, 'continue' => FALSE, 'update-init-only' => FALSE]) {

    $output = new ConsoleOutput();
    $this->skippedCounts = [];

    // No quiz check for users import.

    // Setup txc_import_progress table if needed
    $schema = \Drupal::database()->schema();
    if (!$schema->tableExists('txc_import_progress')) {
      $schema->createTable('txc_import_progress', [
        'fields' => [
          'id' => ['type' => 'serial', 'not null' => TRUE],
          'csv_file' => ['type' => 'varchar', 'length' => 255, 'not null' => TRUE],
          'import_type' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
          'profile_id' => ['type' => 'varchar', 'length' => 255, 'not null' => TRUE],
        ],
        'primary key' => ['id'],
      ]);
    }

    $continue = $options['continue'];
    $updateInitOnly = !empty($options['update-init-only']);
    $lastProcessed = NULL;
    $lastFile = NULL;

    // Delete missing users logs if not continuing (fresh start)
    if (!$continue) {
      if (file_exists($this->missingUsersPath)) {
        unlink($this->missingUsersPath);
      }
    }

    if ($continue) {
      $query = \Drupal::database()->select('txc_import_progress', 'p')
        ->fields('p', ['csv_file', 'import_type', 'profile_id'])
        ->condition('id', 1)
        ->execute();

      $result = $query->fetchAssoc();

      if (!empty($result)) {
        // Optionally check import_type
        if ($result['import_type'] === 'users') {
          $lastFile = $result['csv_file'];
          $lastProcessed = $result['profile_id'];
          $output->writeln("\n<info> --> Continuing from last file: {$lastFile}</info>");
          $output->writeln("<info> --> Continuing from last profile ID: {$lastProcessed}</info>\n");
        }
      }
    }

    declare(ticks=1);
    pcntl_signal(SIGINT, function () {
      \Drupal::logger('txc_csv_imports')->notice("Import process terminated by user. Saving progress...");
      exit(1);
    });

    $errorsDir = DRUPAL_ROOT . '/../D7_exports/validation_errors/';
    $errorRecords = $this->loadErrorRecords($errorsDir);
    $noUpdate = $options['no-update'];
    $forceUpdate = $options['force-update'];

    $directory = DRUPAL_ROOT . "/../D7_exports/users/";
    if (!is_dir($directory)) {
      $output->writeln("<error>Directory not found: $directory</error>");
      return;
    }

    // Only one users CSV file is expected.
    $file = $directory . "d7_users_export.csv";
    if (!file_exists($file)) {
      $output->writeln("<error>No user CSV file found at: $file</error>");
      return;
    }

    // Retrieve all existing user IDs before processing for optimal efficiency.
    $this->existingUserIds = $this->getExistingUserIds();

    // Progress bar for the one file
    $totalRows = $this->countCsvRows($file);
    $fileProgress = new ProgressBar($output, $totalRows);
    $fileProgress->setFormat("Processing File [%bar%] %percent%% (%current%/%max%)");
    $fileProgress->start();

    $this->processUserCsvFile($file, $errorRecords, $fileProgress, $noUpdate, $forceUpdate, $continue, $lastProcessed, $updateInitOnly);

    $fileProgress->finish();
    $output->writeln("\n<info>User Import Summary:</info>");
    $totalProcessed = $this->imported + $this->updated + $this->skipped;
    $combinedProcessed = $this->imported + $this->updated;
    $output->writeln("<info>✔ Total processed: {$totalProcessed}</info>");
    $output->writeln("<info>✔ New & Updated records: {$combinedProcessed}</info>");
    $output->writeln("<info>✔ New records: {$this->imported}</info>");
    $output->writeln("<info>✔ Updated records: {$this->updated}</info>");
    $output->writeln("<comment>⚠ Skipped: {$this->skipped}</comment>");
    $output->writeln("<error>❌ Errors: {$this->errors}</error>");
    $this->printSkipSummary($output);
    if ($this->errors > 0 && !empty($this->errorReasons)) {
      $output->writeln("<error>Error breakdown:</error>");
      foreach ($this->errorReasons as $reason => $count) {
        $output->writeln(sprintf(' - %d × %s', $count, $reason));
      }
    }
  }

  /**
   * Processes a single user CSV file with a progress bar.
   */
  private function processUserCsvFile($filepath, $errorRecords, $fileProgress, $noUpdate, $forceUpdate, $continue, $lastProcessed, bool $updateInitOnly = FALSE) {
    $output = new ConsoleOutput();
    $handle = fopen($filepath, "r");
    if ($handle === FALSE) {
      $output->writeln("<error>Failed to open file: $filepath</error>");
      return;
    }
    // Prepare skipped log path (per import file)
    $fileName = basename($filepath);
    $skippedDirectory = DRUPAL_ROOT . '/../D7_exports/skipped/users';
    if (!is_dir($skippedDirectory)) {
      mkdir($skippedDirectory, 0775, TRUE);
    }
    $skippedLogPath = $skippedDirectory . '/' . $fileName . '.skipped.csv';
    if (!$continue && file_exists($skippedLogPath)) {
      unlink($skippedLogPath);
    }

    // Define headers for user CSV
    // Assume: uid, name, mail, status, created, changed, etc.
    $headers = fgetcsv($handle, 0, ";");
    if (!$headers) {
      $output->writeln("<error>CSV file missing header row: $filepath</error>");
      fclose($handle);
      return;
    }

    $skipRows = ($continue && $lastProcessed !== NULL);
    $counter = 0;

    while (($row = fgetcsv($handle, 0, ";")) !== FALSE) {
      $data = array_combine($headers, $row);
      $profileId = $data['uid'] ?? NULL;
      if ($skipRows) {
        if ($profileId !== $lastProcessed) {
          $fileProgress->advance();
          continue;
        } else {
          $this->printRowStatus('info', "Resuming processing at UID: $profileId");
          $skipRows = FALSE;
        }
      }
      $counter++;
      if ($counter > 500) {
        $counter = 0;
        if ($profileId) {
          \Drupal::database()->merge('txc_import_progress')
            ->key(['id' => 1])
            ->fields([
              'csv_file' => $filepath,
              'import_type' => 'users',
              'profile_id' => $profileId,
            ])
            ->execute();
        }
      }
      $this->processUserRow($data, $errorRecords, $noUpdate, $forceUpdate, $skippedLogPath, $updateInitOnly);
      $fileProgress->advance();
    }
    fclose($handle);
  }

  /**
   * Processes each row of the user CSV and creates user entities.
   * Only basic skeleton; adjust fields as needed.
   */
  private function processUserRow(array $data, $errorRecords, $noUpdate, $forceUpdate, $skippedLogPath = null, bool $updateInitOnly = FALSE) {
    // Extract user fields, use 'email' instead of 'mail'
    $uid = $data['uid'] ?? NULL;
    $name = $data['name'] ?? '';
    $email = $data['email'] ?? ($data['mail'] ?? '');
    $status = isset($data['status']) ? (int) $data['status'] : 1;
    $created = isset($data['created']) ? strtotime($data['created']) ?: time() : time();
    $changed = isset($data['changed']) ? strtotime($data['changed']) ?: time() : time();
    $password = $data['password'] ?? NULL;

    // Validate required fields
    if (!$uid || !$name || !$email) {
      $reason = 'Missing required user data';
      $this->recordSkip($uid, $reason);
      $this->logMissingUser($uid, $reason);
      return;
    }

    // Check if user already exists using loaded IDs for consistency.
    $user_exists = in_array($uid, $this->existingUserIds);

    if ($updateInitOnly) {
      if ($user_exists) {
        $initUpdated = $this->updateUserInitField($uid, $email);
        if ($initUpdated) {
          $this->printRowStatus('updated', "Init field updated for UID {$uid}");
          $this->updated++;
        }
        else {
          $this->printRowStatus('skipped', "Init already populated for UID {$uid}");
          $this->skipped++;
        }
        return;
      }
      // If user does not exist we proceed with normal creation below.
    }

    if ($user_exists && $noUpdate) {
      $reason = "User exists and --no-update is set.";
      $this->recordSkip($uid, $reason);
      $this->logMissingUser($uid, $reason);
      return;
    }

    $access = isset($data['access']) ? (strtotime($data['access']) ?: $changed) : $changed;

    // Insert or update user record, store hashed password in 'pass'.
    try {
      if ($user_exists) {
        if (!$forceUpdate) {
          $existingChanged = $this->getExistingUserChanged($uid);
          if ($existingChanged !== NULL && $changed < $existingChanged) {
            $csvHuman = $this->formatTimestamp($changed);
            $dbHuman = $this->formatTimestamp($existingChanged);
            $reason = sprintf('CSV changed %s is older than existing %s', $csvHuman, $dbHuman);
            $this->recordSkip($uid, $reason, 'CSV timestamp older than database');
            if ($skippedLogPath) {
              $this->logSkippedUser($skippedLogPath, $uid, 'CSV timestamp older than database', $changed, $existingChanged);
            }
            return;
          }
        }

        $base_update = [
          'name' => $name,
          'mail' => $email,
          'status' => $status,
          'changed' => $changed,
          'access' => $access,
          'login' => $access,
          'init' => $email,
        ];
        if ($password) {
          $base_update['pass'] = $password;
        }
        $base_update = $this->filterBaseUserFields($base_update);
        $base_rows = 1;
        if (!empty($base_update)) {
          $base_rows = \Drupal::database()->update('users')
            ->fields($base_update)
            ->condition('uid', $uid)
            ->execute();
        }

    if ($base_rows === 0) {
      try {
        $this->insertBaseUserRow($uid, $name, $email, $status, $created, $changed, $access, $password);
      }
      catch (\Throwable $t) {
        \Drupal::logger('txc_csv_imports')->error('Failed to insert base users row for UID @uid: @error', [
          '@uid' => $uid,
          '@error' => $t->getMessage(),
        ]);
        // Record but do not throw.
        $this->recordError($uid, "Unable to create base user row: {$t->getMessage()}");
        return;
      }
    }

        $update_fields = [
          'name' => $name,
          'mail' => $email,
          'init' => $email,
          'status' => $status,
          'created' => $created,
          'changed' => $changed,
          'langcode' => 'en',
          'access' => $access,
        ];
        if ($password) {
          $update_fields['pass'] = $password;
        }
        \Drupal::database()->update('users_field_data')
          ->fields($update_fields)
          ->condition('uid', $uid)
          ->execute();
        $this->updated++;
      }
      else {
        $this->insertBaseUserRow($uid, $name, $email, $status, $created, $changed, $access, $password);
        $this->existingUserIds[] = (int) $uid;

        $insert_fields = [
          'uid' => $uid,
          'name' => $name,
          'mail' => $email,
          'init' => $email,
          'status' => $status,
          'created' => $created,
          'changed' => $changed,
          'langcode' => 'en',
          'access' => $access,
          'default_langcode' => 1,
        ];
        if ($password) {
          $insert_fields['pass'] = $password;
        }
        \Drupal::database()->insert('users_field_data')
          ->fields($insert_fields)
          ->execute();
        $this->imported++;
      }
    }
    catch (\Exception $e) {
      $reason = "Error importing user UID {$uid}: {$e->getMessage()}";
      $this->recordError($uid, $reason);
      return;
    }

    // Add/update custom fields: field_old_uid, field_old_email, field_old_uname
    try {
      // Only proceed if the user row insert/update succeeded
      $bundle = 'user';
      $entity_type = 'user';
      $langcode = 'en';
      $custom_fields = [
        'field_old_uid' => $uid,
        'field_old_email' => $email,
        'field_old_uname' => $name,
      ];
      foreach ($custom_fields as $field => $value) {
        $table = "user__{$field}";
        if (!\Drupal::database()->schema()->tableExists($table)) {
          continue;
        }
        // Remove old value if any
        \Drupal::database()->delete($table)
          ->condition('entity_id', $uid)
          ->execute();
        // Insert new value if not empty.
        if ($value !== NULL && $value !== '') {
          $fields = [
            'bundle' => $bundle,
            'entity_id' => $uid,
            'langcode' => $langcode,
            'delta' => 0,
          ];
          $fields[$field . '_value'] = $value;
          $schema = \Drupal::database()->schema();
          if ($schema->fieldExists($table, 'deleted')) {
            $fields['deleted'] = 0;
          }
          if ($schema->fieldExists($table, 'revision_id')) {
            $fields['revision_id'] = 0;
          }

          \Drupal::database()->insert($table)
            ->fields($fields)
            ->execute();
        }
      }
    } catch (\Exception $e) {
      $reason = "Error updating custom fields for user UID {$uid}: {$e->getMessage()}";
      $this->recordError($uid, $reason);
      return;
    }

    // --- BEGIN: Role assignment logic ---
    try {
      $roles_string = $data['roles'] ?? '';
      $roles = [];
      if (!empty($roles_string)) {
        $roles_raw = explode(',', $roles_string);
        foreach ($roles_raw as $role) {
          $role = trim($role);
          if ($role !== '') {
            $roles[] = $role;
          }
        }
      }
      // Normalize, validate, and de-duplicate roles.
      // 1) Drop roles that should never be explicitly stored for users.
      $roles = array_filter($roles, function($r) {
        $r = trim($r);
        return $r !== '';
      });
      // 2) Validate against existing role IDs in the system.
      $role_storage = \Drupal::entityTypeManager()->getStorage('user_role');
      $existing_roles = $role_storage->loadMultiple();
      $valid_role_ids = array_keys($existing_roles);
      $roles = array_values(array_unique(array_filter($roles, function($r) use ($valid_role_ids) {
        return in_array($r, $valid_role_ids, true);
      })));
      if (empty($roles)) {
        // No valid explicit roles to assign; skip insertion loop.
        // (Core will still treat users as authenticated.)
        goto roles_done;
      }
      // Remove any existing roles for this user
      if (\Drupal::database()->schema()->tableExists('user__roles')) {
        \Drupal::database()->delete('user__roles')
          ->condition('entity_id', $uid)
          ->execute();
        // Insert new roles
        $delta = 0;
        $schema = \Drupal::database()->schema();
        $hasDeleted   = $schema->fieldExists('user__roles', 'deleted');
        $hasRevision  = $schema->fieldExists('user__roles', 'revision_id');
        foreach ($roles as $role_id) {
          $fields = [
            'entity_id' => $uid,
            'roles_target_id' => $role_id,
            'bundle' => 'user',
            'langcode' => 'en',
            'delta' => $delta++,
          ];
          if ($hasDeleted) {
            $fields['deleted'] = 0;
          }
          if ($hasRevision) {
            $fields['revision_id'] = 0;
          }

          try {
            \Drupal::database()->insert('user__roles')->fields($fields)->execute();
          }
          catch (\Exception $e) {
            // If we assumed revision_id or deleted exist but they do not, retry without them.
            $msg = $e->getMessage();
            $retryFields = $fields;
            $changed = false;
            if (strpos($msg, 'Unknown column') !== FALSE || strpos($msg, 'no column named') !== FALSE) {
              if (isset($retryFields['revision_id'])) { unset($retryFields['revision_id']); $changed = true; }
              if (isset($retryFields['deleted'])) { unset($retryFields['deleted']); $changed = true; }
            }
            // If the DB complains that revision_id has no default, force add it.
            if (strpos($msg, "doesn't have a default value") !== FALSE && !isset($retryFields['revision_id'])) {
              $retryFields['revision_id'] = 0; $changed = true;
            }
            if ($changed) {
              \Drupal::database()->insert('user__roles')->fields($retryFields)->execute();
            }
            else {
              throw $e; // rethrow if not a schema mismatch we can correct
            }
          }
        }
      }
roles_done:
    } catch (\Exception $e) {
      $reason = "Error updating roles for user UID {$uid}: {$e->getMessage()}";
      $this->recordError($uid, $reason);
      return;
    }
    // --- END: Role assignment logic ---
  }

  /**
   * Retrieves all existing user IDs from the users_field_data table.
   *
   * @return array
   *   Array of user IDs.
   */
  private function getExistingUserIds() {
    $ids = [];
    $result = \Drupal::database()->select('users_field_data', 'u')
      ->fields('u', ['uid'])
      ->execute();
    foreach ($result as $record) {
      $ids[] = $record->uid;
    }
    return $ids;
  }

  /**
   * Checks for running cron jobs and stops them if found.
   */
  public function stopRunningCrons() {
    $runningCrons = shell_exec("ps aux | grep '[d]rush cron'");
    $output = new ConsoleOutput();
    if (!empty($runningCrons)) {
      $output->writeln("<comment>Stopping running cron jobs...</comment>");
      shell_exec("pkill -f 'drush cron'");
      shell_exec("vendor/bin/drush queue:delete system_cron");
      shell_exec("vendor/bin/ config-set system.cron last_run 0 --yes");
      $output->writeln("<info>All cron jobs stopped.</info>");
    }
  }

  /**
   * Checks if a field exists for a given entity type and bundle.
   */
  protected function doesFieldExist($entity_type, $bundle, $field_name) {
    try {
      $field_definitions = \Drupal::service('entity_field.manager')->getFieldDefinitions($entity_type, $bundle);
      return isset($field_definitions[$field_name]);
    } catch (\Exception $e) {
      return FALSE;
    }
  }

  /**
   * Creates a field if it does not exist.
   */
  private function createField($entity_type, $bundle, $field_name, $type) {
    $field_storage_type = ($type === 'bigint' || $type === 'decimal') ? 'integer' : 'string';
    $field_storage_settings = ($type === 'bigint') ? ['size' => 'big'] : ['max_length' => 32];

    if (!FieldStorageConfig::load("$entity_type.$field_name")) {
      FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => $entity_type,
        'type' => $field_storage_type,
        'settings' => $field_storage_settings,
        'cardinality' => ($field_name === 'field_state_member_number') ? -1 : 1,
        'translatable' => FALSE,
        'locked' => FALSE,
      ])->save();
    }

    if (!FieldConfig::loadByName($entity_type, $bundle, $field_name)) {
      FieldConfig::create([
        'field_name' => $field_name,
        'entity_type' => $entity_type,
        'bundle' => $bundle,
        'label' => ucfirst(str_replace('_', ' ', $field_name)),
        'description' => 'Automatically created field.',
        'required' => FALSE,
        'settings' => [],
      ])->save();
    }

    \Drupal::logger('txc_csv_imports')->notice("Field '$field_name' created and assigned to '$bundle'.");
  }

  /**
   * Updates a database column's type **ONLY IF it's incorrect**.
   */
  private function updateDatabaseColumnTypeIfIncorrect($table, $column, $expected_type) {

    $output = new ConsoleOutput();

    $mapping = [
      'bigint' => 'BIGINT(30)',
      'string' => 'VARCHAR(255)',
      'decimal' => 'DECIMAL(10,2)',
    ];

    try {
      // Check current column type.
      $query = \Drupal::database()->query("
        SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH
        FROM information_schema.columns
        WHERE table_name = :table AND COLUMN_NAME = :column
      ", [
        ':table' => $table,
        ':column' => $column,
      ]);

      $result = $query->fetchAssoc();

      if (!$result) {
        \Drupal::logger('txc_csv_imports')->warning("Column '$column' does not exist in table '$table'.");
        $output->writeln("<comment>Column '$column' does not exist in table '$table'.</comment>");
        return false;
      }

      $current_type = strtolower($result['DATA_TYPE']);
      $current_length = $result['CHARACTER_MAXIMUM_LENGTH'];

      // Only update if incorrect
      $shouldUpdate = false;
      $newType = '';

      if ($expected_type === 'bigint' && $current_type !== 'bigint') {
        $shouldUpdate = true;
        $newType = 'BIGINT(30)';
      } elseif ($expected_type === 'string' && ($current_type !== 'varchar' || $current_length < 255)) {
        $shouldUpdate = true;
        $newType = 'VARCHAR(255)';
      } elseif ($expected_type === 'decimal' && $current_type !== 'decimal') {
        $shouldUpdate = true;
        $newType = 'DECIMAL(10,2)';
      }

      if ($shouldUpdate) {
        // \Drupal::logger('txc_csv_imports')->notice("Updating field '$column' in table '$table' from $current_type($current_length) to $newType.");
        $output->writeln("<info>Updating field '$column' in table '$table' from $current_type($current_length) to $newType.</info>");
        \Drupal::database()->query("ALTER TABLE $table MODIFY COLUMN $column $newType");
        return true;
      }
    } catch (\Exception $e) {
      \Drupal::logger('txc_csv_imports')->error("Failed to update database column '$column' in table '$table': " . $e->getMessage());
      $output->writeln("<error>Failed to update database column '$column' in table '$table': " . $e->getMessage() . "</error>");
    }

    return false;
  }


  /**
   * Log missing user (or related skip) to a dedicated CSV.
   */
  private function logMissingUser($userId, $reason = '') {
    if (in_array($userId, $this->loggedMissingUsers)) {
      return;
    }
    $this->loggedMissingUsers[] = $userId;
  
    $path = $this->missingUsersPath;
    $dir = dirname($path);
    if (!is_dir($dir)) {
      mkdir($dir, 0775, TRUE);
    }
    $is_new_file = !file_exists($path);
    $handle = fopen($path, 'a');
    if ($handle !== FALSE) {
      if ($is_new_file) {
        fputcsv($handle, ['Missing User ID', 'Reason'], ';');
      }
      fputcsv($handle, [$userId, $reason], ';');
      fclose($handle);
    }
  }

  private function logSkippedUser(string $path, int $uid, string $reason, int $csvChanged, int $dbChanged): void {
    $dir = dirname($path);
    if (!is_dir($dir)) {
      mkdir($dir, 0775, TRUE);
    }

    $is_new_file = !file_exists($path);
    if (($handle = fopen($path, 'a')) === FALSE) {
      return;
    }

    if ($is_new_file) {
      fputcsv($handle, ['uid', 'reason', 'csv_changed', 'db_changed'], ';');
    }

    fputcsv($handle, [
      $uid,
      $reason,
      $this->formatTimestamp($csvChanged),
      $this->formatTimestamp($dbChanged),
    ], ';');

    fclose($handle);
  }

  private function getExistingUserChanged(int $uid): ?int {
    $existing_changed = \Drupal::database()->select('users_field_data', 'u')
      ->fields('u', ['changed'])
      ->condition('uid', $uid)
      ->range(0, 1)
      ->execute()
      ->fetchField();

    if ($existing_changed === FALSE || $existing_changed === NULL) {
      return NULL;
    }

    return (int) $existing_changed;
  }

  private function formatTimestamp(?int $timestamp): string {
    if (!$timestamp) {
      return 'n/a';
    }
    return gmdate('Y-m-d H:i:s', $timestamp);
  }

  private function recordError($userId, string $reason): void {
    $this->errors++;
    $message = trim($reason) ?: 'Unknown error';
    $this->errorReasons[$message] = ($this->errorReasons[$message] ?? 0) + 1;
    $this->printRowStatus('error', $message);
    $this->logMissingUser($userId, $message);
  }

  private function insertBaseUserRow($uid, $name, $email, $status, $created, $changed, $access, ?string $password = NULL): void {
    $fields = [
      'uid' => $uid,
      'uuid' => \Drupal::service('uuid')->generate(),
      'langcode' => 'en',
    ];

    \Drupal::database()->insert('users')
      ->fields($fields)
      ->execute();
  }

  private function updateUserInitField(int $uid, string $email): int {
    if ($email === '') {
      return 0;
    }
    $query = \Drupal::database()->update('users_field_data')
      ->fields(['init' => $email])
      ->condition('uid', $uid)
      ->condition(\Drupal::database()->condition('OR')
        ->condition('init', NULL, 'IS NULL')
        ->condition('init', '', '='));
    return (int) $query->execute();
  }

  protected function filterBaseUserFields(array $fields): array {
    $schema = \Drupal::database()->schema();
    $filtered = [];
    foreach ($fields as $key => $value) {
      if ($schema->fieldExists('users', $key)) {
        $filtered[$key] = $value;
      }
    }
    return $filtered;
  }

  private function loadErrorRecords($errorDirectory) {
    $errors = [];

    $output = new ConsoleOutput();

    if (!is_dir($errorDirectory)) {
      return $errors;
    }

    $errorFiles = glob($errorDirectory . '*.csv');
    if (empty($errorFiles)) {
      \Drupal::logger('txc_csv_imports')->notice("No error CSV files found in: $errorDirectory");
      $output->writeln("<info>No error CSV files found in: $errorDirectory</info>");
      return $errors;
    }

    foreach ($errorFiles as $errorFilePath) {
      if (($handle = fopen($errorFilePath, "r")) !== FALSE) {
        while (($row = fgetcsv($handle, 0, ";")) !== FALSE) {
          if (count($row) < 2) continue; // Skip malformed rows

          $profile_id = trim($row[0]);
          $field_name = trim($row[1]);

          if (!empty($profile_id) && !empty($field_name)) {
            $errors[$profile_id][] = $field_name;
          }
        }
        fclose($handle);
      }
    }

    return $errors;
  }

  private function recordSkip($uid, string $detailReason, ?string $groupKey = NULL): void {
    $this->skipped++;
    $key = $groupKey ?? (trim($detailReason) !== '' ? $detailReason : 'Unspecified reason');
    $this->skippedCounts[$key] = ($this->skippedCounts[$key] ?? 0) + 1;
  }

  private function printSkipSummary(ConsoleOutput $output): void {
    if ($this->skipped === 0) {
      $output->writeln('<comment>No skipped records.</comment>');
      return;
    }

    $output->writeln("\n<comment>Skipped Records:</comment>");
    ksort($this->skippedCounts);
    foreach ($this->skippedCounts as $reason => $count) {
      $output->writeln("  <comment>{$reason}: {$count}</comment>");
    }
  }

  /**
   * Counts the number of CSV rows without loading the entire file into memory.
   * Subtracts one to account for the header row.
   */
  private function countCsvRows($filepath) {
    $linecount = 0;
    if (($handle = fopen($filepath, "r")) !== FALSE) {
      while (fgetcsv($handle, 0, ";") !== FALSE) {
        $linecount++;
      }
      fclose($handle);
    }
    return ($linecount > 0) ? $linecount - 1 : 0;
  }

  protected function printRowStatus(string $status, string $message = '') {
    $output = new ConsoleOutput();
    $clear = true;

    switch ($status) {
      case 'new':
        $color = "\033[32m"; // Green
        $statusText = "New record created";
        break;
      case 'updated':
        $color = "\033[33m"; // Yellow
        $statusText = "Record updated";
        break;
      case 'skipped':
        $color = "\033[31m"; // Red
        $statusText = "Skipped record";
        break;
      case 'error':
        $color = "\033[31m";
        $statusText = "Error";
        break;
      case 'info':
        $clear = false;
        $color = "\033[34m"; // Blue
        $statusText = "Info";
        break;
      default:
        $clear = false;
        $color = "\033[0m";
        $statusText = "Unknown status";
        break;
    }

    if ($message) {
      $statusText .= ", reason: $message";
    }

    // Move up one line (assume progress bar is second-to-last line)
    if ($clear) {
      $output->write("\033[1A"); // Move cursor up
      $output->write("\033[2K"); // Clear the line
    }
    $output->writeln($color . $statusText . "\033[0m");
  }


}
