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
  /**
   * Path to the missing users CSV log.
   */
  protected $missingUsersPath = DRUPAL_ROOT . '/../D7_exports/users/missing_users.csv';
  /**
   * Array of existing user IDs in the database.
   */
  protected $existingUserIds = [];




  /**
   * Import users from CSV files.
   *
   * @command txc-import:users
   * @alias txc-import-users
   * @option no-update Prevent updating existing records.
   * @option force-update Force update existing records even if no changes are detected.
   * @option continue Resume the import process from the last processed record.
   */
  public function importUsers(array $options = ['no-update' => FALSE, 'force-update' => FALSE, 'continue' => FALSE]) {

    $output = new ConsoleOutput();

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
    } else {
      $fields = $schema->fieldNames('txc_import_progress');
      $required_fields = [
        'csv_file' => ['type' => 'varchar', 'length' => 255, 'not null' => TRUE],
        'import_type' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
        'profile_id' => ['type' => 'varchar', 'length' => 255, 'not null' => TRUE],
      ];
      \Drupal::logger('txc_csv_imports')->notice('Existing fields in txc_import_progress: ' . implode(', ', $fields));

      foreach ($required_fields as $field_name => $spec) {
        if (!in_array($field_name, $fields) && is_array($spec)) {
          try {
            $schema->addField('txc_import_progress', $field_name, $spec);
            \Drupal::logger('txc_csv_imports')->notice("Added missing column '$field_name' to table 'txc_import_progress'.");
          } catch (\Exception $e) {
            // \Drupal::logger('txc_csv_imports')->error("Could not add column '$field_name': " . $e->getMessage());
          }
        }
      }
    }

    $continue = $options['continue'];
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

    $errorRecords = $this->loadErrorRecords(DRUPAL_ROOT . '/../D7_exports/validation_errors/');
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
    // Always load existing user IDs regardless of --no-update.
    $this->existingUserIds = $this->getExistingUserIds();

    // Progress bar for the one file
    $totalRows = $this->countCsvRows($file);
    $fileProgress = new ProgressBar($output, $totalRows);
    $fileProgress->setFormat("Processing File [%bar%] %percent%% (%current%/%max%)");
    $fileProgress->start();

    $this->processUserCsvFile($file, $errorRecords, $fileProgress, $noUpdate, $forceUpdate, $continue, $lastProcessed);

    $fileProgress->finish();
    $output->writeln("\n<info>User Import Summary:</info>");
    $output->writeln("<info>✔ Imported: {$this->imported}</info>");
    $output->writeln("<comment>⚠ Skipped: {$this->skipped}</comment>");
    $output->writeln("<error>❌ Errors: {$this->errors}</error>");
  }

  /**
   * Processes a single user CSV file with a progress bar.
   */
  private function processUserCsvFile($filepath, $errorRecords, $fileProgress, $noUpdate, $forceUpdate, $continue, $lastProcessed) {
    $output = new ConsoleOutput();
    $handle = fopen($filepath, "r");
    if ($handle === FALSE) {
      $output->writeln("<error>Failed to open file: $filepath</error>");
      return;
    }
    // Prepare skipped log path (per import file)
    $fileName = basename($filepath);
    $skippedLogPath = DRUPAL_ROOT . '/../D7_exports/users/' . $fileName . '.skipped.csv';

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
      $this->processUserRow($data, $errorRecords, $noUpdate, $forceUpdate, $skippedLogPath);
      $fileProgress->advance();
    }
    fclose($handle);
  }

  /**
   * Processes each row of the user CSV and creates user entities.
   * Only basic skeleton; adjust fields as needed.
   */
  private function processUserRow(array $data, $errorRecords, $noUpdate, $forceUpdate, $skippedLogPath = null) {
    // Extract user fields, use 'email' instead of 'mail'
    $uid = $data['uid'] ?? NULL;
    $name = $data['name'] ?? '';
    $email = $data['email'] ?? '';
    $status = isset($data['status']) ? (int) $data['status'] : 1;
    $created = isset($data['created']) ? strtotime($data['created']) ?: time() : time();
    $changed = isset($data['changed']) ? strtotime($data['changed']) ?: time() : time();
    $password = $data['password'] ?? NULL;

    // Validate required fields
    if (!$uid || !$name || !$email) {
      $this->skipped++;
      $reason = 'Missing required user data';
      $this->printRowStatus('skipped', $reason);
      $this->logMissingUser($uid, $reason);
      return;
    }

    // Check if user already exists using loaded IDs for consistency.
    $user_exists = in_array($uid, $this->existingUserIds);

    if ($user_exists && $noUpdate) {
      $this->skipped++;
      $reason = "User exists and --no-update is set.";
      $this->printRowStatus('skipped', $reason);
      $this->logMissingUser($uid, $reason);
      return;
    }

    // Insert or update user record, store hashed password in 'pass'
    try {
      if ($user_exists) {
        $update_fields = [
          'name' => $name,
          'mail' => $email,
          'status' => $status,
          'created' => $created,
          'changed' => $changed,
          'langcode' => 'en',
        ];
        if ($password) {
          $update_fields['pass'] = $password;
        }
        \Drupal::database()->update('users_field_data')
          ->fields($update_fields)
          ->condition('uid', $uid)
          ->execute();
        $this->updated++;
        $this->printRowStatus('updated', "Updated user UID {$uid} ({$name})");
      } else {
        $insert_fields = [
          'uid' => $uid, // preserve original user ID
          'name' => $name,
          'mail' => $email,
          'status' => $status,
          'created' => $created,
          'changed' => $changed,
          'langcode' => 'en',
        ];
        // Add 'access' field: use $data['access'] if present, else $changed
        $insert_fields['access'] = isset($data['access']) ? (strtotime($data['access']) ?: $changed) : $changed;
        // Add default_langcode field set to 1
        $insert_fields['default_langcode'] = 1;
        if ($password) {
          $insert_fields['pass'] = $password;
        }
        \Drupal::database()->insert('users_field_data')
          ->fields($insert_fields)
          ->execute();
        $this->imported++;
        $this->printRowStatus('new', "Imported user UID {$uid} ({$name})");
      }
    } catch (\Exception $e) {
      $this->errors++;
      $reason = "Error importing user UID {$uid}: {$e->getMessage()}";
      $this->printRowStatus('skipped', $reason);
      $this->logMissingUser($uid, $reason);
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
        // Insert new value
        \Drupal::database()->insert($table)
          ->fields([
            'bundle' => $bundle,
            'deleted' => 0,
            'entity_id' => $uid,
            'revision_id' => 0,
            'langcode' => $langcode,
            'delta' => 0,
            $field . '_value' => $value,
          ])
          ->execute();
      }
    } catch (\Exception $e) {
      $this->errors++;
      $reason = "Error updating custom fields for user UID {$uid}: {$e->getMessage()}";
      $this->printRowStatus('skipped', $reason);
      $this->logMissingUser($uid, $reason);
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
      // Remove any existing roles for this user
      if (\Drupal::database()->schema()->tableExists('user__roles')) {
        \Drupal::database()->delete('user__roles')
          ->condition('entity_id', $uid)
          ->execute();
        // Insert new roles
        $delta = 0;
        foreach ($roles as $role_id) {
          \Drupal::database()->insert('user__roles')
            ->fields([
              'entity_id' => $uid,
              'roles_target_id' => $role_id,
              'bundle' => 'user',
              'langcode' => 'en',
              'delta' => $delta++,
            ])
            ->execute();
        }
      }
    } catch (\Exception $e) {
      $this->errors++;
      $reason = "Error updating roles for user UID {$uid}: {$e->getMessage()}";
      $this->printRowStatus('skipped', $reason);
      $this->logMissingUser($uid, $reason);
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


  private function loadErrorRecords($errorDirectory) {
    $errors = [];

    $output = new ConsoleOutput();

    if (!is_dir($errorDirectory)) {
      \Drupal::logger('txc_csv_imports')->warning("Error directory not found: $errorDirectory");
      $output->writeln("<error>Error directory not found: $errorDirectory </error>");
      return $errors;
    }

    $errorFiles = glob($errorDirectory . '*.csv');
    if (empty($errorFiles)) {
      \Drupal::logger('txc_csv_imports')->warning("No error CSV files found in: $errorDirectory");
      $output->writeln("<error>No error CSV files found in: $errorDirectory</error>");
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
