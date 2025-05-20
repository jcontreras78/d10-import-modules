<?php

namespace Drupal\txc_csv_imports\Commands;

use Drush\Commands\DrushCommands;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\field\Entity\FieldConfig;
use Drupal\profile\Entity\ProfileType;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Output\ConsoleOutput;

/**
 * A Drush command to import organization memberships from CSV files.
 */
class TxcImportMembershipsCommands extends DrushCommands {

  /**
   * @var EntityTypeManagerInterface
   */
  protected $entityTypeManager;

  /**
   * Import statistics.
   */
  protected $imported = 0;
  protected $skipped = 0;
  protected $errors = 0;
  protected $updated = 0;
  protected $existingProfiles = [];

  /**
   * Constructor for dependency injection.
   */
  public function __construct(EntityTypeManagerInterface $entityTypeManager) {
    $this->entityTypeManager = $entityTypeManager;
  }

  /**
   * Import organization memberships from CSV files.
   *
   * @command txc-import:memberships
   * @alias txc-import-memberships
   * @option no-update Prevent updating existing records.
   * @option force-update Force update existing records even if no changes are detected.
   * @option continue Resume the import process from the last processed record.
   */
  public function importMemberships(array $options = ['no-update' => FALSE, 'force-update' => FALSE, 'continue' => FALSE]) {

    $output = new ConsoleOutput();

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

    // Ensure required fields exist before import
    $this->ensureFieldsAssigned();

    $continue = $options['continue'];
    $lastProcessed = NULL;
    $lastFile = NULL;

    if ($continue) {
      $query = \Drupal::database()->select('txc_import_progress', 'p')
        ->fields('p', ['csv_file', 'import_type', 'profile_id'])
        ->condition('id', 1)
        ->execute();

      $result = $query->fetchAssoc(); // ✅ Now $query is properly defined

      if (!empty($result)) {
        $lastFile = $result['csv_file'];
        $lastProcessed = $result['profile_id'];
        $output->writeln("\n<info> --> Continuing from last file: {$lastFile}</info>");
        $output->writeln("<info> --> Continuing from last profile ID: {$lastProcessed}</info>\n");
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

    $directory = DRUPAL_ROOT . "/../D7_exports/organization-memberships/";

    if (!is_dir($directory)) {
      $output->writeln("<error>Directory not found: $directory</error>");
      return;
    }

    // Get all CSV files
    $files = glob($directory . "d7_organization_memberships_*.csv");
    sort($files, SORT_NATURAL);

    // Initialize resume variables if --continue is set
    $skipFile = ($continue && $lastFile !== NULL);
    // $skipRows = ($continue && $lastProcessed !== NULL);

    if (empty($files)) {
      $output->writeln("<error>No CSV files found in directory.</error>");
      return;
    }

    // Overall progress bar
    $totalFiles = count($files);
    // $processedFiles = 0;

    // If continuing, determine how many files were already processed
    // if ($continue && $lastFile) {
    //     foreach ($files as $index => $file) {
    //         if (basename($file) === basename($lastFile)) {
    //             $processedFiles = $index;
    //             break;
    //         }
    //     }
    // }

    $overallProgress = new ProgressBar($output, $totalFiles);
    $overallProgress->setFormat("Overall Progress [%bar%] %percent%% (%current%/%max%)");
    $overallProgress->start();

    foreach ($files as $file) {


      if ($continue && $skipFile && basename($file) !== basename($lastFile)) {
        // $this->printRowStatus('info', "Skipping file: " . basename($file) . " (resuming from " . basename($lastFile) . ")");
        $output->write("\033[3A");
        $overallProgress->advance();
        continue;
      } else {
        if ($continue) {
          $this->printRowStatus('info', "Resuming on file: " . basename($file));
          $continue = FALSE;
        }
        $skipFile = FALSE;
      }


      if (function_exists('pcntl_signal_dispatch')) {
        pcntl_signal_dispatch();
      }

      // ✅ Print filename before progress bar updates
      $output->writeln("\n\n\r\003[kProcessing file: " . basename($file) . "\n");
      // $output->writeln("\n\nProcessing file: " . basename($file) );

      // ✅ Create per-file progress bar
      $totalRows = $this->countCsvRows($file);
      $fileProgress = new ProgressBar($output, $totalRows);
      // $fileProgress->setFormat("\033[FProcessing File [%bar%] %percent%% (%current%/%max%) \n");
      $fileProgress->setFormat("Processing File [%bar%] %percent%% (%current%/%max%)");
      $fileProgress->start();

      // ✅ Use the correct function instead of duplicating logic
      $this->processCsvFile($file, $errorRecords, $fileProgress, $noUpdate, $forceUpdate, $continue, $lastProcessed);

      // ✅ Move the cursor to the start of the previous line to avoid extra spacing
      $output->write("\033[3A");
      $overallProgress->advance(); // ✅ Advance progress for each file, skipped or not

    }

    $overallProgress->finish();
    $output->writeln("\n<info>All files processed.</info>");

    // Print final statistics
    $output->writeln("\n<info>Import Summary:</info>");
    $output->writeln("<info>✔ Imported: {$this->imported}</info>");
    $output->writeln("<comment>⚠ Skipped: {$this->skipped}</comment>");
    $output->writeln("<error>❌ Errors: {$this->errors}</error>");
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
   * Ensures all required fields exist and are correctly assigned to the profile type.
   */
  protected function ensureFieldsAssigned() {
    $entity_type = 'profile';
    $bundle = 'organization_memberships';

    $fields_to_check = [
      'field_mem_d7_profile_id' => 'bigint',
      // 'field_aia_member_number' => 'bigint',
      // 'field_aibd_member_number' => 'string',
      // 'field_asla_member_number' => 'bigint',
      // 'field_aspe_member_number' => 'string',
      // 'field_clarb_member_number' => 'bigint',
      // 'field_csla_member_number' => 'bigint',
      // 'field_gbci_member_number' => 'bigint',
      // 'field_idcec_member_number' => 'string',
      // 'field_rcep_member_number' => 'string',
      // 'field_state_member_number' => 'string',
    ];

    if (!ProfileType::load($bundle)) {
      \Drupal::logger('txc_csv_imports')->warning("Profile type '$bundle' does not exist.");
      return;
    }

    $fieldsUpdated = false;

    foreach ($fields_to_check as $field_name => $expected_type) {
      // Load field config
      $field_config = FieldConfig::loadByName($entity_type, $bundle, $field_name);
      $field_storage = FieldStorageConfig::load("$entity_type.$field_name");

      // ✅ If field exists but is NOT assigned to the bundle, delete it.
      if ($field_config && $field_config->getTargetBundle() !== $bundle) {
        \Drupal::logger('txc_csv_imports')->warning("Field '$field_name' is assigned to the wrong bundle. Deleting and re-creating...");
        $field_config->delete();
        $field_config = NULL;
        $fieldsUpdated = true;
      }

      // ✅ If storage exists but not the config, delete storage and recreate.
      if (!$field_config && $field_storage) {
        \Drupal::logger('txc_csv_imports')->warning("Field '$field_name' exists in storage but is NOT assigned to '$bundle'. Recreating...");
        $field_storage->delete();
        $field_storage = NULL;
        $fieldsUpdated = true;
      }

      // ✅ Create field if missing.
      if (!$field_config || !$field_storage) {
        \Drupal::logger('txc_csv_imports')->notice("Creating field '$field_name' and assigning to '$bundle'.");
        $this->createField($entity_type, $bundle, $field_name, $expected_type);
        $fieldsUpdated = true;
      }

      // ✅ Ensure the database column type matches.
      foreach (["profile__$field_name", "profile_revision__$field_name"] as $table) {
        if ($this->updateDatabaseColumnTypeIfIncorrect($table, "{$field_name}_value", $expected_type)) {
          $fieldsUpdated = true;
        }
      }
    }

    if ($fieldsUpdated) {
      // \Drupal::logger('txc_csv_imports')->notice("Field assignments updated. Flushing caches...");
      \Drupal::service('cache_tags.invalidator')->invalidateTags(['config', 'rendered']);
      sleep(2); // Allow time for changes to take effect
    } else {
      \Drupal::logger('txc_csv_imports')->info("All fields are correctly assigned to '$bundle'.");
    }
  }



  /**
   * Ensures the field is assigned to the correct bundle and has the correct storage settings.
   */
  // private function updateDrupalFieldStorageIfIncorrect($entity_type, $field_name, $expected_type) {
  //   $field_storage = FieldStorageConfig::load("$entity_type.$field_name");

  //   if (!$field_storage) {
  //     \Drupal::logger('txc_csv_imports')->warning("Field storage missing for '$field_name', creating it.");
  //     $this->createField($entity_type, 'organization_memberships', $field_name, $expected_type);
  //     return true;
  //   }

  //   $field_config = FieldConfig::loadByName($entity_type, 'organization_memberships', $field_name);
  //   if (!$field_config) {
  //     \Drupal::logger('txc_csv_imports')->warning("Field '$field_name' exists but is NOT assigned to 'organization_memberships'. Reassigning...");

  //     FieldConfig::create([
  //       'field_name' => $field_name,
  //       'entity_type' => $entity_type,
  //       'bundle' => 'organization_memberships',
  //       'label' => ucfirst(str_replace('_', ' ', $field_name)),
  //       'description' => 'Automatically assigned.',
  //       'required' => FALSE,
  //       'settings' => [],
  //     ])->save();

  //     return true;
  //   }

  //   return false;
  // }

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
   * Processes a single CSV file with a progress bar.
   */
  private function processCsvFile($filepath, $errorRecords, $fileProgress, $noUpdate, $forceUpdate, $continue, $lastProcessed) {

    $output = new ConsoleOutput();
    $handle = fopen($filepath, "r");

    // $output->writeln("\n ------- Processing file: $filepath ------- \n");

    if ($handle === FALSE) {
      $output->writeln("<error>Failed to open file: $filepath</error>");
      return;
    }

    // Read headers
    $headers = fgetcsv($handle, 0, ";");
    if ($headers === FALSE) {
      fclose($handle);
      $output->writeln("<error>Failed to read headers from file: $filepath</error>");
      return;
    }

    // Collect all profile IDs from CSV
    $profileIdsInCsv = [];
    while (($row = fgetcsv($handle, 0, ";")) !== FALSE) {
      $data = array_combine($headers, $row);
      if (!empty($data['PID'])) {
        $profileIdsInCsv[] = trim($data['PID']);
      }
    }

    // Remove duplicates
    $profileIdsInCsv = array_unique($profileIdsInCsv);

    // Query only the IDs that exist in the CSV file
    $this->fetchExistingProfiles($profileIdsInCsv);

    // Rewind file to start processing rows
    rewind($handle);
    fgetcsv($handle, 0, ";"); // Skip headers again

    $skipRows = ($continue && $lastProcessed !== NULL);
    $counter = 0; // Initialize counter

    while (($row = fgetcsv($handle, 0, ";")) !== FALSE) {

      $data = array_combine($headers, $row);
      $profileId = $data['PID'] ?? NULL;

      if ($skipRows) {
        if ($profileId !== $lastProcessed) {
          $fileProgress->advance();
          continue;
        } else {
          $this->printRowStatus('info', "Resuming processing at Profile ID: $profileId");
          $skipRows = FALSE; // ✅ Stop skipping once we find the last processed record
        }
      }

      $counter++;

      // ✅ Stop any running cron jobs before processing the row
      // $this->stopRunningCrons();

      // ✅ Process only every 500th record
      if ($counter > 500) {
        $counter = 0;
        // ✅ Save progress before processing each record
        if ($profileId) {
          \Drupal::database()->merge('txc_import_progress')
            ->key(['id' => 1]) // Ensures only one row exists
            ->fields([
              'csv_file' => $filepath,
              'import_type' => 'memberships',
              'profile_id' => $profileId,
            ])
            ->execute();
        }
      }
      $this->processRow($data, $errorRecords, $noUpdate, $forceUpdate);
      $fileProgress->advance();
    }

    fclose($handle);
  }

  /**
   * Fetches existing profile IDs in bulk from the database.
   */
  private function fetchExistingProfiles(array $profileIdsInCsv) {

    $this->existingProfiles = [];
    $existingProfiles = [];

    if (empty($profileIdsInCsv)) {
      return;
    }

    $query = \Drupal::database()->select('profile__field_mem_d7_profile_id', 'f');
    $query->join('profile', 'p', 'p.profile_id = f.entity_id');
    $query->fields('f', ['field_mem_d7_profile_id_value']);
    $query->condition('p.type', 'organization_memberships');
    $query->condition('f.field_mem_d7_profile_id_value', $profileIdsInCsv, 'IN');
    $result = $query->execute()->fetchCol();

    $existingProfiles = array_flip($result);
    $this->existingProfiles = $existingProfiles; // Convert to quick lookup array

    return $existingProfiles;
  }

  /**
   * Processes each row of the CSV and creates or updates memberships.
   */
  private function processRow(array $data, $errorRecords, $noUpdate, $forceUpdate) {

    $profileId = $data['PID'] ?? NULL;
    // if (!$profileId) return;
    $output = new ConsoleOutput();

    $d7_id = $data['PID'] ?? NULL;
    $user_id = $data['UID'] ?? NULL;
    $profile = false;


    if (!$d7_id || !$user_id) {
      $this->skipped++;
      $this->printRowStatus('skipped', "Missing D7 ID ($d7_id) or User ID ($user_id), on profile  $profileId");
      return;
    }

    // Compare existing profile fields with new data
    $fieldMappings = [
      'field_aia_member_number' => 'AIA_Member_Number',
      'field_aibd_member_number' => 'AIBD_Member_Number',
      'field_asla_member_number' => 'ASLA_Member_Number',
      'field_aspe_member_number' => 'ASPE_Member_Number',
      'field_clarb_member_number' => 'CLARB_Member_Number',
      'field_csla_member_number' => 'CSLA_Member_Number',
      'field_gbci_member_number' => 'GBCI_Member_Number',
      'field_idcec_member_number' => 'IDCEC_Member_Number',
      'field_rcep_member_number' => 'RCEP_Member_Number',
      'field_state_member_number' => 'State_Member_Number'
    ];

    $erroredFields = [];

    if (isset($this->existingProfiles[$profileId])) {


      // ✅ Skip if profile exists and --no-update is set
      if ($noUpdate) {
        $this->skipped++;
        $this->printRowStatus('skipped', " -no-update on profile  $profileId");
        return;
      }

      // ✅ Ensure the user exists
      $user = \Drupal\user\Entity\User::load($user_id);
      if (!$user) {
        \Drupal::logger('txc_csv_imports')->error("Skipping Update row: User with UID $user_id does not exist, on profile  $profileId");
        $this->printRowStatus('skipped', " - Update, no user for User ID ($user_id) , on profile  $profileId");
        $this->skipped++;
        return;
      }

      // ✅ Stop any running cron jobs before processing the row
      // $this->stopRunningCrons();

      // -- Loda stored profile for updating:
      // $profile = \Drupal::entityTypeManager()->getStorage('profile')->load($profileId);
      $profile_storage = \Drupal::entityTypeManager()->getStorage('profile');
      $profiles = $profile_storage->loadByProperties([
        'field_mem_d7_profile_id' => $profileId,
        'type' => 'organization_memberships'
      ]);
      $profile = reset($profiles); // Get the first matching profile

      // Map CSV fields to profile fields with trim()
      $erroredFields = isset($errorRecords[$profileId]) ? $errorRecords[$profileId] : [];

      // ✅ If the profile exists, check if an update is needed
      if ($profile && !$forceUpdate) {

        $changesDetected = false;

        foreach ($fieldMappings as $profileField => $csvField) {

          // $output->writeln( $erroredFields );

          if (!in_array($profileField, $erroredFields)) {
            // Special Handling for `field_state_member_number` (Multi-value Field)
            if ($profileField == 'field_state_member_number') {
              $newValue = isset($data[$csvField]) && trim($data[$csvField]) !== '' ? array_values(array_filter(array_map('trim', explode(',', trim($data[$csvField]))))) : [];
              $existingStateMembers = $profile->get('field_state_member_number')->getValue();
              $existingStateMembers = array_map(fn($item) => trim($item['value']), $existingStateMembers);

              if (array_diff($newValue, $existingStateMembers) || array_diff($existingStateMembers, $newValue)) {
                $changesDetected = true;
                // $old = print_r($existingStateMembers, 1);
                // $new = print_r($newValue, 1);
                // $raw = $data[$csvField];
                // $output->writeln("\n");
                // $output->writeln("<error>Updating profile {$profileId}, change detected.</error>");
                // $output->writeln("<info>-- change on field  {$csvField}, old value: {$old} vs new {$new}, raw value \"{$raw}\"</info>");
                break;
              }
              continue;
            }

            $newValue = isset($data[$csvField]) ? $this->cleanValue($data[$csvField]) : NULL;
            $existingValue = $profile->get($profileField)->getValue()[0]['value'] ?? NULL;

            if ($existingValue != $newValue) {
              $changesDetected = true;
              // $old = print_r($existingValue, 1);
              // $raw = $data[$csvField];
              // $output->writeln("\n");
              // $output->writeln("<error>Updating profile {$profileId}, change detected.</error>");
              // $output->writeln("<info>change on field  {$csvField}, old value: {$old} vs new {$newValue}, raw value: \"{$raw}\"</info>");
              break;
            }
          }
        }

        // ✅ Skip updating if no changes are detected
        if ($changesDetected === false) {
          $this->skipped++;
          return;
        }
      }
    }


    // ✅ Ensure `$profile` is properly initialized before calling setValidationRequired()
    if (!$profile) {

      // ✅ Ensure the user exists
      $user = \Drupal\user\Entity\User::load($user_id);
      if (!$user) {
        \Drupal::logger('txc_csv_imports')->error("Skipping Creating New profile for row: User with UID $user_id does not exist, on profile  $profileId");
        $this->printRowStatus('skipped', " - Update, no user for User ID ($user_id) , on profile  $profileId");
        $this->skipped++;
        return;
      }

      $erroredFields = isset($errorRecords[$profileId]) ? $errorRecords[$profileId] : [];

      $profile = \Drupal\profile\Entity\Profile::create([
        'type' => 'organization_memberships',
        'uid' => $user_id,
        // 'profile_id' => $profileId, // <<<- DONT SET ID <<<  JC.
      ]);

      if ($profile) {
        $this->printRowStatus('new', "Creating new profile for Profile ID: $profileId");
      }
    }

    $created_date = strtotime($data['Created_Date'] ?? 'now');
    $updated_date = strtotime($data['Last_Updated'] ?? 'now');

    $profile->setValidationRequired(FALSE);
    $profile->setNewRevision(FALSE);
    $profile->set('created', $created_date);
    $profile->set('changed', $updated_date);
    $profile->set('field_mem_d7_profile_id', $profileId);

    foreach ($fieldMappings as $profileField => $csvField) {

      if (!in_array($profileField, $erroredFields)) {

        if ($profileField == 'field_state_member_number' && !empty($data[$csvField])) {
          $state_members = explode(',', $data[$csvField]); // Split by comma
          $state_members = array_map('trim', $state_members); // Trim spaces
          $state_members = array_filter($state_members); // Remove empty values
          $profile->set($profileField, $state_members);
          continue;
        }

        $cleanedValue = isset($data[$csvField]) ? $this->cleanValue($data[$csvField]) : NULL;
        $profile->set($profileField, (isset($data[$csvField]) && $cleanedValue !== NULL) ? trim($cleanedValue) : NULL);
      }
    }

    $profile->save();

    if (isset($this->existingProfiles[$profileId])) {
      $this->printRowStatus('updated');
      $this->updated++;
    } else {
      $this->printRowStatus('new');
      $this->imported++;
    }
  }

  /** Cleans a value by removing unwanted spaces and dashes while keeping the leading minus sign.
   * Returns NULL for invalid values like "---", "none", "n/a", "null", or just "-".
   */
  private function cleanValue($value) {
    // Trim the value first
    $value = trim($value);

    // Remove spaces and dashes except the leading minus sign
    $value = preg_replace('/(?!^-)[\s-]/', '', $value);

    // Convert known "empty" representations to NULL
    if ($value === '' || $value === '-' || $value === '---' || in_array(strtolower($value), ['none', 'n/a', 'null', '---', '--'], true)) {
      return NULL;
    }

    $cleaned = $value;

    // If the result is empty after cleaning, return NULL
    return $cleaned === '' ? NULL : $cleaned;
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

    switch ($status) {
      case 'new':
        $color = "\033[32m"; // Green
        $statusText = "New record created";
        break;
      case 'updated':
        $color = "\033[33m"; // Orange
        $statusText = "Record updated";
        break;
      case 'skipped':
        $color = "\033[31m"; // Red
        $statusText = "Skipped record";
        break;
      case 'info':
        $color = "\033[34m"; // Blue
        $statusText = "Info";
        break;
      default:
        $color = "\033[0m"; // Reset color
        $statusText = "Unknown status";
        break;
    }

    if ($message) {
      $statusText .= ", reason: $message";
    }

    // Print message in the terminal on the second line after "Overall"
    // $output->writeln("\033[999B\033[2A\033[K" . $color . $statusText . "\033[0m");
    // $this->output()->writeln( "\033[2F\033[K" .$color . $statusText . "\033[0m");
    // $this->output()->writeln(  "\033[2A\r\033[K" .$color . $statusText . "\033[0m");
    $this->output()->writeln("\033[1A\r\033[K" . $color . $statusText . "\033[0m");
  }

}
