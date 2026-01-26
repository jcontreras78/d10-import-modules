<?php

namespace Drupal\txc_csv_imports\Commands;

use Drush\Commands\DrushCommands;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\Core\Database\Database;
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
  protected $memberFieldLengthLimits = [
    'field_aibd_member_number' => 12,
    'field_idcec_member_number' => 12,
  ];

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
   * @option fix-state-values Only update malformed state membership values when the CSV contains valid numbers.
   * @option report Generate a CSV report of malformed state membership entries already stored in Drupal (no import).
   */
  public function importMemberships(array $options = ['no-update' => FALSE, 'force-update' => FALSE, 'continue' => FALSE, 'fix-state-values' => FALSE, 'report' => FALSE]) {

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

    // Ensure required fields exist before import.
    $this->ensureFieldsAssigned();
    $bigIntFields = [
      'field_gbci_member_number',
      'field_aia_member_number',
    ];
    foreach ($bigIntFields as $bigIntField) {
      $this->ensureFieldBigInt($bigIntField);
    }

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

    $validationDir = $this->getMembershipValidationDir();
    if (!empty($options['report'])) {
      $csvStateValues = $this->loadCsvStateValues();
      $this->generateMalformedStateReport($validationDir, $output, $csvStateValues);
      $this->generateMemberNumberLengthReport($validationDir, $output);
      $this->generateAibdMemberNumberReport($validationDir, $output);
      return;
    }

    $this->resetDirectory($validationDir);
    $errorRecords = $this->loadErrorRecords($validationDir);

    $noUpdate = $options['no-update'];
    $forceUpdate = $options['force-update'];
    $fixStateValues = !empty($options['fix-state-values']);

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
      $output->writeln("\n\n\rProcessing file: " . basename($file));
      // $output->writeln("\n\nProcessing file: " . basename($file) );

      // ✅ Create per-file progress bar
      $totalRows = $this->countCsvRows($file);
      $fileProgress = new ProgressBar($output, $totalRows);
      // $fileProgress->setFormat("\033[FProcessing File [%bar%] %percent%% (%current%/%max%) \n");
      $fileProgress->setFormat("Processing File [%bar%] %percent%% (%current%/%max%)");
      $fileProgress->start();

      // ✅ Use the correct function instead of duplicating logic
      $this->processCsvFile($file, $errorRecords, $fileProgress, $noUpdate, $forceUpdate, $continue, $lastProcessed, $fixStateValues);

      // ✅ Move the cursor to the start of the previous line to avoid extra spacing
      $output->write("\033[3A");
      $overallProgress->advance(); // ✅ Advance progress for each file, skipped or not

    }

    $overallProgress->finish();
    $output->writeln("\n<info>All files processed.</info>");

    // Print final statistics
    $totalProcessed = $this->imported + $this->updated + $this->skipped;
    $combinedProcessed = $this->imported + $this->updated;
    $output->writeln("\n<info>Import Summary:</info>");
    $output->writeln("<info>✔ Total processed: {$totalProcessed}</info>");
    $output->writeln("<info>✔ New & Updated records: {$combinedProcessed}</info>");
    $output->writeln("<info>✔ New records: {$this->imported}</info>");
    $output->writeln("<info>✔ Updated records: {$this->updated}</info>");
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
  private function processCsvFile($filepath, $errorRecords, $fileProgress, $noUpdate, $forceUpdate, $continue, $lastProcessed, bool $fixStateValues) {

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
    $skippedDirectory = DRUPAL_ROOT . '/../D7_exports/skipped/organization-memberships';
    $this->ensureDirectory($skippedDirectory);
    $skippedLogPath = $skippedDirectory . '/' . basename($filepath) . '.skipped.csv';
    if (!$continue && file_exists($skippedLogPath)) {
      unlink($skippedLogPath);
    }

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
      $this->processRow($data, $errorRecords, $noUpdate, $forceUpdate, $skippedLogPath, $fixStateValues);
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
  private function processRow(array $data, $errorRecords, $noUpdate, $forceUpdate, string $skippedLogPath, bool $fixStateValues) {
    $profileId = $data['PID'] ?? NULL;
    $d7_id = $data['PID'] ?? NULL;
    $user_id = $data['UID'] ?? NULL;
    $profile = NULL;
    $user = NULL;
    $csvChanged = $this->extractTimestamp($data);
    $profileChanged = NULL;
    $erroredFields = isset($errorRecords[$profileId]) ? $errorRecords[$profileId] : [];
    $stateFixEligible = FALSE;

    if (!$d7_id || !$user_id) {
      $reason = sprintf('Missing required IDs (PID: %s, UID: %s)', $d7_id ?? 'n/a', $user_id ?? 'n/a');
      $this->skipRow($skippedLogPath, $profileId, $user_id, $reason, $data, $csvChanged, $profileChanged);
      return;
    }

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
      'field_state_member_number' => 'State_Member_Number',
    ];
    $stateCsvKey = $fieldMappings['field_state_member_number'];
    $parsedStateFromCsv = $this->parseStateMemberField($data[$stateCsvKey] ?? '');

    $existingStateFieldValues = [];

    if (isset($this->existingProfiles[$profileId])) {
      if ($noUpdate && !$fixStateValues) {
        $reason = sprintf('--no-update set; skipping update for profile %s', $profileId);
        $this->skipRow($skippedLogPath, $profileId, $user_id, $reason, $data, $csvChanged, $profileChanged);
        return;
      }

      $user = \Drupal\user\Entity\User::load($user_id);
      if (!$user) {
        \Drupal::logger('txc_csv_imports')->error("Skipping Update row: User with UID $user_id does not exist, on profile  $profileId");
        $reason = sprintf('Update skipped: user %s not found for profile %s', $user_id, $profileId);
        $this->skipRow($skippedLogPath, $profileId, $user_id, $reason, $data, $csvChanged, $profileChanged);
        return;
      }

      $profile_storage = \Drupal::entityTypeManager()->getStorage('profile');
      $profiles = $profile_storage->loadByProperties([
        'field_mem_d7_profile_id' => $profileId,
        'type' => 'organization_memberships',
      ]);
      $profile = reset($profiles) ?: NULL;
      $profileChanged = $profile ? (int) $profile->getChangedTime() : NULL;

      if ($profile && $fixStateValues && !$profile->isNew()) {
        $existingStateFieldValues = $profile->get('field_state_member_number')->getValue();
        $stateFixEligible = $this->stateFieldIsMalformed($existingStateFieldValues);
        if (!$stateFixEligible && $this->stateValuesNeedUpgrade($existingStateFieldValues, $parsedStateFromCsv['values'])) {
          $stateFixEligible = TRUE;
        }
      }
      $allowStateFix = $fixStateValues && $stateFixEligible;

      if ($noUpdate && !$allowStateFix) {
        $reason = sprintf('--no-update set; skipping update for profile %s', $profileId);
        $this->skipRow($skippedLogPath, $profileId, $user_id, $reason, $data, $csvChanged, $profileChanged);
        return;
      }

      if ($profile && !$forceUpdate) {
        if (!$allowStateFix && $csvChanged !== NULL && $profileChanged !== NULL && $profileChanged > 0 && $profileChanged > $csvChanged) {
          $reason = sprintf(
            'Existing profile newer (%s) than CSV (%s)',
            $this->formatTimestamp($profileChanged),
            $this->formatTimestamp($csvChanged)
          );
          // $this->skipRow($skippedLogPath, $profileId, $user_id, $reason, $data, $csvChanged, $profileChanged);
          return;
        }

        $changesDetected = FALSE;
        foreach ($fieldMappings as $profileField => $csvField) {
          if ($this->fieldStillErrored($profileField, $parsedStateFromCsv, $erroredFields, (string) $profileId)) {
            continue;
          }

          if ($fixStateValues && $profile && !$profile->isNew() && $profileField !== 'field_state_member_number') {
            continue;
          }

          if ($profileField === 'field_state_member_number') {
            $parsed = $parsedStateFromCsv;
            if ($parsed['hadInvalid']) {
              // We'll skip updating this field later, so do not flag as changed.
              continue;
            }
            if ($profile && !$profile->isNew() && $fixStateValues && !$stateFixEligible) {
              continue;
            }
            $newValue = $parsed['values'];
            $existingStateMembers = $profile->get('field_state_member_number')->getValue();
            $existingStateMembers = array_map(fn($item) => trim($item['value']), $existingStateMembers);
            sort($existingStateMembers);
            $sortedNew = $newValue;
            sort($sortedNew);

            if ($sortedNew !== $existingStateMembers) {
              $this->logChangedField($profileId, $profileField, implode(',', $existingStateMembers), implode(',', $newValue));
              $changesDetected = TRUE;
              break;
            }
            continue;
          }

          $rawValue = isset($data[$csvField]) ? (string) $data[$csvField] : NULL;
          $newValue = $this->normalizeSingleValueField($profileField, $rawValue);
          $valueForLimit = ($profileField === 'field_aibd_member_number') ? $rawValue : $newValue;
          if (!$this->fieldValueWithinLimit($profileField, $valueForLimit, (string) $profileId, FALSE, $rawValue)) {
            continue;
          }
          $existingValue = $profile->get($profileField)->getValue()[0]['value'] ?? NULL;

          if ($existingValue != $newValue) {
            $this->logChangedField($profileId, $profileField, (string) $existingValue, (string) $newValue);
            $changesDetected = TRUE;
            break;
          }
        }

        if ($changesDetected === FALSE && !$allowStateFix) {
          $this->printRowStatus('info', sprintf('No changes detected for profile %s', $profileId));
          return;
        }
      }
    }

    if (!$profile) {
      if ($user === NULL) {
        $user = \Drupal\user\Entity\User::load($user_id);
      }
      if (!$user) {
        \Drupal::logger('txc_csv_imports')->error("Skipping Creating New profile for row: User with UID $user_id does not exist, on profile  $profileId");
        $reason = sprintf('Create skipped: user %s not found for profile %s', $user_id, $profileId);
        $this->skipRow($skippedLogPath, $profileId, $user_id, $reason, $data, $csvChanged, $profileChanged);
        return;
      }

      $profile = \Drupal\profile\Entity\Profile::create([
        'type' => 'organization_memberships',
        'uid' => $user_id,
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

    $isNewProfile = $profile->isNew();
    $profileHasChanges = $isNewProfile;

    foreach ($fieldMappings as $profileField => $csvField) {
      if ($this->fieldStillErrored($profileField, $parsedStateFromCsv, $erroredFields, (string) $profileId)) {
        continue;
      }

      if ($fixStateValues && !$profile->isNew() && $profileField !== 'field_state_member_number') {
        continue;
      }

      if ($profileField === 'field_state_member_number') {
        if (!$profile->isNew() && $fixStateValues && !$stateFixEligible) {
          continue;
        }
        $parsedState = $parsedStateFromCsv;
        $rawHasValue = trim($parsedState['raw']) !== '';

        if ($parsedState['hadInvalid']) {
          if ($rawHasValue) {
            $this->logStateFieldIssue($profileId, $parsedState['raw'], 'Invalid state member value');
          }
          if ($this->multiValueChanged($profile, $profileField, [])) {
            $profile->set($profileField, []);
            $profileHasChanges = TRUE;
          }
          continue;
        }

        if (empty($parsedState['values'])) {
          if ($rawHasValue) {
            $this->logStateFieldIssue($profileId, $parsedState['raw'], 'No valid state member values');
          }
          if ($this->multiValueChanged($profile, $profileField, [])) {
            $profile->set($profileField, []);
            $profileHasChanges = TRUE;
          }
          continue;
        }

        if ($this->multiValueChanged($profile, $profileField, $parsedState['values'])) {
          $profile->set($profileField, $parsedState['values']);
          $profileHasChanges = TRUE;
        }
        continue;
      }

      $rawValue = isset($data[$csvField]) ? (string) $data[$csvField] : NULL;
      $normalizedValue = $this->normalizeSingleValueField($profileField, $rawValue);
      $valueForLimit = ($profileField === 'field_aibd_member_number') ? $rawValue : $normalizedValue;
      if (!$this->fieldValueWithinLimit($profileField, $valueForLimit, (string) $profileId, TRUE, $rawValue)) {
        continue;
      }
      if ($this->singleValueChanged($profile, $profileField, $normalizedValue)) {
        $profile->set($profileField, $normalizedValue);
        $profileHasChanges = TRUE;
      }
    }

    if (!$profileHasChanges) {
      $this->printRowStatus('info', sprintf('No changes detected for profile %s', $profileId));
      return;
    }

    $profile->save();

    if (!$isNewProfile) {
      $this->printRowStatus('updated');
      $this->updated++;
    }
    else {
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

  private function normalizeSingleValueField(string $fieldName, ?string $rawValue): ?string {
    if ($rawValue === NULL) {
      return NULL;
    }
    if ($fieldName === 'field_aibd_member_number') {
      return $rawValue === '' ? NULL : $rawValue;
    }
    $cleaned = $this->cleanValue($rawValue);
    if ($cleaned === NULL) {
      return NULL;
    }
    return trim($cleaned);
  }

  private function parseStateMemberField(?string $raw): array {
    $result = [
      'values' => [],
      'hadInvalid' => FALSE,
      'raw' => $raw ?? '',
    ];

    if ($raw === NULL || trim($raw) === '') {
      return $result;
    }

    $normalized = str_replace(['+', ';', '|'], ',', $raw);
    $parts = preg_split('/\s*,\s*/', $normalized);
    if ($parts === FALSE) {
      return $result;
    }

    $parts = array_filter(array_map('trim', $parts));
    foreach ($parts as $part) {
      $statePairs = $this->extractStateNumberPairs($part);
      if (!empty($statePairs)) {
        foreach ($statePairs as $normalizedPair) {
          $result['values'][] = $normalizedPair;
        }
        continue;
      }
      $sanitized = $this->sanitizeStateMemberNumber($part);
      if ($sanitized === NULL) {
        $result['hadInvalid'] = TRUE;
        continue;
      }
      $result['values'][] = $sanitized;
    }

    return $result;
  }

  private function getMembershipValidationDir(): string {
    return DRUPAL_ROOT . '/../D7_exports/membership_validation_errors/';
  }

  /**
   * Loads state membership values from original CSV exports keyed by D7 PID.
   */
  private function loadCsvStateValues(): array {
    $directory = DRUPAL_ROOT . "/../D7_exports/organization-memberships/";
    $values = [];

    if (!is_dir($directory)) {
      return $values;
    }

    $files = glob($directory . "d7_organization_memberships_*.csv");
    if (empty($files)) {
      return $values;
    }
    sort($files, SORT_NATURAL);

    foreach ($files as $file) {
      $handle = fopen($file, 'r');
      if ($handle === FALSE) {
        continue;
      }
      $header = fgetcsv($handle, 0, ';');
      if ($header === FALSE) {
        fclose($handle);
        continue;
      }
      $normalizedHeader = array_map([$this, 'normalizeCsvHeaderKey'], $header);
      $headerCount = count($normalizedHeader);
      while (($row = fgetcsv($handle, 0, ';')) !== FALSE) {
        if (count($row) === 0) {
          continue;
        }
        $rowCount = count($row);
        if ($rowCount < $headerCount) {
          $row = array_pad($row, $headerCount, '');
        }
        elseif ($rowCount > $headerCount) {
          $row = array_slice($row, 0, $headerCount);
        }
        $data = array_combine($normalizedHeader, $row);
        if ($data === FALSE) {
          continue;
        }
        $pid = trim($data['PID'] ?? '');
        if ($pid === '') {
          continue;
        }
        $stateValue = (string) ($data['STATE_MEMBER_NUMBER'] ?? '');
        $values[$pid] = [
          'raw' => $stateValue,
          'parsed' => $this->parseStateMemberField($stateValue),
        ];
      }
      fclose($handle);
    }

    return $values;
  }

  /**
   * Loads raw values for a specific membership column keyed by D7 PID.
   */
  private function loadCsvMembershipColumn(string $column): array {
    $directory = DRUPAL_ROOT . "/../D7_exports/organization-memberships/";
    $values = [];

    if (!is_dir($directory)) {
      return $values;
    }

    $files = glob($directory . "d7_organization_memberships_*.csv");
    if (empty($files)) {
      return $values;
    }
    sort($files, SORT_NATURAL);

    $normalizedColumn = $this->normalizeCsvHeaderKey($column);

    foreach ($files as $file) {
      $handle = fopen($file, 'r');
      if ($handle === FALSE) {
        continue;
      }
      $header = fgetcsv($handle, 0, ';');
      if ($header === FALSE) {
        fclose($handle);
        continue;
      }

      $normalizedHeader = array_map([$this, 'normalizeCsvHeaderKey'], $header);
      $headerCount = count($normalizedHeader);

      while (($row = fgetcsv($handle, 0, ';')) !== FALSE) {
        if (count($row) === 0) {
          continue;
        }
        $rowCount = count($row);
        if ($rowCount < $headerCount) {
          $row = array_pad($row, $headerCount, '');
        }
        elseif ($rowCount > $headerCount) {
          $row = array_slice($row, 0, $headerCount);
        }
        $data = array_combine($normalizedHeader, $row);
        if ($data === FALSE) {
          continue;
        }
        $pid = trim($data['PID'] ?? '');
        if ($pid === '') {
          continue;
        }
        $values[$pid] = (string) ($data[$normalizedColumn] ?? '');
      }
      fclose($handle);
    }

    return $values;
  }

  /**
   * Loads profile IDs keyed by their D7 profile identifiers.
   */
  private function loadMembershipProfilesByD7(): array {
    $map = [];
    $query = \Drupal::database()->select('profile__field_mem_d7_profile_id', 'd7');
    $query->join('profile', 'p', 'p.profile_id = d7.entity_id');
    $query->fields('d7', ['field_mem_d7_profile_id_value']);
    $query->fields('p', ['profile_id']);
    $query->condition('p.type', 'organization_memberships');
    $result = $query->execute();
    foreach ($result as $record) {
      if (!empty($record->field_mem_d7_profile_id_value)) {
        $map[$record->field_mem_d7_profile_id_value] = $record->profile_id;
      }
    }
    return $map;
  }

  /**
   * Generates a CSV report listing malformed state membership values.
   */
  private function generateMalformedStateReport(string $validationDir, ConsoleOutput $output, array $csvStateValues): void {
    $output->writeln('<info>Generating malformed state membership report (no import will be performed)...</info>');

    $database = \Drupal::database();
    $query = $database->select('profile__field_state_member_number', 's');
    $query->join('profile', 'p', 'p.profile_id = s.entity_id');
    $query->leftJoin('profile__field_mem_d7_profile_id', 'd7', 'd7.entity_id = p.profile_id');
    $query->addField('p', 'profile_id');
    $query->addField('d7', 'field_mem_d7_profile_id_value', 'd7_pid');
    $query->fields('s', ['delta', 'field_state_member_number_value']);
    $query->condition('p.type', 'organization_memberships');

    $profileIdsByD7 = $this->loadMembershipProfilesByD7();
    $dbValuesByD7 = [];
    $malformedRows = [];

    $countQuery = clone $query;
    $totalRows = (int) $countQuery->countQuery()->execute()->fetchField();

    $progress = new ProgressBar($output, $totalRows);
    $progress->setFormat("Report Progress [%bar%] %percent%% (%current%/%max%)");
    $progress->start();

    $result = $query->execute();
    foreach ($result as $record) {
      $d7Id = (string) ($record->d7_pid ?? '');
      $dbValue = (string) ($record->field_state_member_number_value ?? '');
      $dbTrimmed = trim($dbValue);
      $dbNormalized = $dbTrimmed === '' ? NULL : $this->normalizeStoredStateValue($dbValue);

      if ($d7Id !== '') {
        if (!isset($dbValuesByD7[$d7Id])) {
          $dbValuesByD7[$d7Id] = [
            'profile_id' => $record->profile_id,
            'entries' => [],
          ];
        }
        $dbValuesByD7[$d7Id]['entries'][] = [
          'delta' => $record->delta,
          'normalized' => $dbNormalized,
        ];
      }

      $csvInfo = $csvStateValues[$d7Id] ?? [
        'raw' => '',
        'parsed' => ['values' => [], 'hadInvalid' => FALSE, 'raw' => ''],
      ];
      $csvRaw = (string) ($csvInfo['raw'] ?? '');
      $csvParsed = $csvInfo['parsed'] ?? ['values' => [], 'hadInvalid' => FALSE, 'raw' => $csvRaw];
      $csvHasValue = trim($csvRaw) !== '';
      $csvValues = array_values(array_unique($csvParsed['values'] ?? []));

      [$isValid, $reason] = $this->evaluateStoredStateValue($dbValue);
      $additionalReasons = [];

      if ($csvParsed['hadInvalid'] && $csvHasValue) {
        $additionalReasons[] = 'CSV contains invalid state member values';
      }
      if ($dbTrimmed !== '' && !$csvHasValue) {
        $additionalReasons[] = 'Database value exists but CSV empty';
      }
      if ($dbNormalized !== NULL && $csvHasValue && !empty($csvValues) && !in_array($dbNormalized, $csvValues, TRUE)) {
        $additionalReasons[] = 'Database value not present in CSV';
      }

      if (!$isValid || !empty($additionalReasons)) {
        $fullReason = $reason;
        if (!empty($additionalReasons)) {
          $fullReason = trim($fullReason . ($fullReason !== '' ? '; ' : '') . implode('; ', $additionalReasons));
        }
        $malformedRows[] = [
          'profile_id' => $record->profile_id,
          'd7_profile_id' => $d7Id,
          'delta' => $record->delta,
          'db_value' => $dbValue,
          'csv_value' => $csvRaw,
          'reason' => $fullReason,
        ];
      }

      $progress->advance();
    }

    $progress->finish();
    $output->writeln('');

    foreach ($csvStateValues as $d7Pid => $csvInfo) {
      $csvRaw = (string) ($csvInfo['raw'] ?? '');
      $csvTrimmed = trim($csvRaw);
      if ($csvTrimmed === '') {
        continue;
      }
      $parsed = $csvInfo['parsed'] ?? ['values' => [], 'hadInvalid' => FALSE, 'raw' => $csvRaw];
      $csvValues = array_values(array_unique($parsed['values'] ?? []));
      $dbEntry = $dbValuesByD7[$d7Pid]['entries'] ?? [];
      $profileId = $dbValuesByD7[$d7Pid]['profile_id'] ?? ($profileIdsByD7[$d7Pid] ?? '');

      if (empty($csvValues) && $parsed['hadInvalid']) {
        $malformedRows[] = [
          'profile_id' => $profileId,
          'd7_profile_id' => $d7Pid,
          'delta' => '',
          'db_value' => '',
          'csv_value' => $csvRaw,
          'reason' => 'CSV contains invalid state member values',
        ];
        continue;
      }

      $dbNormalizedSet = [];
      foreach ($dbEntry as $entry) {
        if (!empty($entry['normalized'])) {
          $dbNormalizedSet[$entry['normalized']] = TRUE;
        }
      }

      foreach ($csvValues as $normalizedValue) {
        if ($normalizedValue === '') {
          continue;
        }
        if (!isset($dbNormalizedSet[$normalizedValue])) {
          $malformedRows[] = [
            'profile_id' => $profileId,
            'd7_profile_id' => $d7Pid,
            'delta' => '',
            'db_value' => '',
            'csv_value' => $normalizedValue,
            'reason' => 'CSV value missing from database',
          ];
        }
      }
    }

    $reportPath = $validationDir . 'membership_state_malformed_report.csv';
    if (!$this->ensureDirectory($validationDir)) {
      $output->writeln("<error>Unable to create membership validation directory: $validationDir</error>");
      return;
    }

    $handle = fopen($reportPath, 'w');
    if ($handle === FALSE) {
      $output->writeln("<error>Unable to open report for writing: $reportPath</error>");
      return;
    }

    $groupedRows = $this->groupReportRows($malformedRows);
    fputcsv($handle, ['profile_id', 'd7_profile_id', 'database_value', 'csv_value', 'reason'], ';');
    foreach ($groupedRows as $row) {
      fputcsv($handle, [
        $row['profile_id'],
        $row['d7_profile_id'],
        $row['db_value'],
        $row['csv_value'],
        $row['reason'],
      ], ';');
    }
    fclose($handle);

    if (empty($malformedRows)) {
      $output->writeln("<info>No malformed state membership values were found. Empty report written to $reportPath</info>");
    }
    else {
      $output->writeln("<info>Malformed state membership report written to $reportPath (" . count($malformedRows) . " rows)</info>");
    }
  }

  /**
   * Generates a CSV report for membership number fields that exceed their length limits.
   */
  private function generateMemberNumberLengthReport(string $validationDir, ConsoleOutput $output): void {
    $output->writeln('<info>Generating member number length report...</info>');
    $database = \Drupal::database();
    $schema = $database->schema();
    $rows = [];

    foreach ($this->memberFieldLengthLimits as $fieldName => $limit) {
      $table = "profile__{$fieldName}";
      if (!$schema->tableExists($table)) {
        continue;
      }

      $valueColumn = "{$fieldName}_value";
      $query = $database->select($table, 'f');
      $query->join('profile', 'p', 'p.profile_id = f.entity_id');
      $query->leftJoin('profile__field_mem_d7_profile_id', 'd7', 'd7.entity_id = p.profile_id');
      $query->condition('p.type', 'organization_memberships');
      $query->fields('p', ['profile_id']);
      $query->addField('d7', 'field_mem_d7_profile_id_value', 'd7_pid');
      $query->addField('f', 'delta');
      $query->addField('f', $valueColumn, 'field_value');

      $result = $query->execute();
      foreach ($result as $record) {
        $value = (string) ($record->field_value ?? '');
        $trimmed = trim($value);
        if ($trimmed === '') {
          continue;
        }
        $length = strlen($trimmed);
        if ($length <= $limit) {
          continue;
        }

        $rows[] = [
          'profile_id' => $record->profile_id,
          'd7_profile_id' => (string) ($record->d7_pid ?? ''),
          'field' => $fieldName,
          'delta' => $record->delta,
          'value' => $value,
          'length' => $length,
          'limit' => $limit,
        ];
      }
    }

    $reportPath = $validationDir . 'membership_member_number_length_report.csv';
    if (!$this->ensureDirectory($validationDir)) {
      $output->writeln("<error>Unable to create membership validation directory: $validationDir</error>");
      return;
    }

    $handle = fopen($reportPath, 'w');
    if ($handle === FALSE) {
      $output->writeln("<error>Unable to open length report for writing: $reportPath</error>");
      return;
    }

    fputcsv($handle, ['profile_id', 'd7_profile_id', 'field', 'delta', 'value', 'length', 'limit'], ';');
    foreach ($rows as $row) {
      fputcsv($handle, [
        $row['profile_id'],
        $row['d7_profile_id'],
        $row['field'],
        $row['delta'],
        $row['value'],
        $row['length'],
        $row['limit'],
      ], ';');
    }
    fclose($handle);

    if (empty($rows)) {
      $output->writeln("<info>No membership number length issues detected. Empty report written to $reportPath</info>");
    }
    else {
      $output->writeln("<info>Membership number length report written to $reportPath (" . count($rows) . " rows)</info>");
    }
  }

  /**
   * Generates a CSV report comparing CSV vs DB for the AIBD member number field.
   */
  private function generateAibdMemberNumberReport(string $validationDir, ConsoleOutput $output): void {
    $output->writeln('<info>Generating AIBD member number report...</info>');
    $csvValues = $this->loadCsvMembershipColumn('AIBD_Member_Number');
    $profileIdsByD7 = $this->loadMembershipProfilesByD7();
    $database = \Drupal::database();
    $limit = $this->memberFieldLengthLimits['field_aibd_member_number'] ?? NULL;

    $query = $database->select('profile__field_aibd_member_number', 'f');
    $query->join('profile', 'p', 'p.profile_id = f.entity_id');
    $query->leftJoin('profile__field_mem_d7_profile_id', 'd7', 'd7.entity_id = p.profile_id');
    $query->condition('p.type', 'organization_memberships');
    $query->fields('p', ['profile_id']);
    $query->addField('d7', 'field_mem_d7_profile_id_value', 'd7_pid');
    $query->addField('f', 'delta');
    $query->addField('f', 'field_aibd_member_number_value', 'field_value');

    $rows = [];
    $result = $query->execute();
    foreach ($result as $record) {
      $d7Id = (string) ($record->d7_pid ?? '');
      $dbValue = trim((string) ($record->field_value ?? ''));
      $csvValue = trim((string) ($csvValues[$d7Id] ?? ''));
      $reasons = [];

      if ($dbValue === '' && $csvValue === '') {
        continue;
      }
      if ($dbValue === '' && $csvValue !== '') {
        $reasons[] = 'Database empty but CSV has value';
      }
      if ($dbValue !== '' && $csvValue === '') {
        $reasons[] = 'CSV empty but database has value';
      }
      if ($dbValue !== '' && $csvValue !== '' && $dbValue !== $csvValue) {
        $reasons[] = 'Database value differs from CSV';
      }
      if ($limit !== NULL) {
        if ($dbValue !== '' && strlen($dbValue) > $limit) {
          $reasons[] = sprintf('Database value exceeds %d characters', $limit);
        }
        if ($csvValue !== '' && strlen($csvValue) > $limit) {
          $reasons[] = sprintf('CSV value exceeds %d characters', $limit);
        }
      }

      if (!empty($reasons)) {
        $rows[] = [
          'profile_id' => $record->profile_id,
          'd7_profile_id' => $d7Id,
          'db_value' => $dbValue,
          'csv_value' => $csvValue,
          'reason' => implode('; ', $reasons),
        ];
      }

      if ($d7Id !== '') {
        unset($csvValues[$d7Id]);
      }
    }

    foreach ($csvValues as $d7Id => $csvRaw) {
      $csvTrimmed = trim((string) $csvRaw);
      if ($csvTrimmed === '') {
        continue;
      }
      $profileId = $profileIdsByD7[$d7Id] ?? '';
      $reasons = ['CSV value missing from database'];
      if ($limit !== NULL && strlen($csvTrimmed) > $limit) {
        $reasons[] = sprintf('CSV value exceeds %d characters', $limit);
      }
      $rows[] = [
        'profile_id' => $profileId,
        'd7_profile_id' => $d7Id,
        'db_value' => '',
        'csv_value' => $csvTrimmed,
        'reason' => implode('; ', $reasons),
      ];
    }

    $reportPath = $validationDir . 'membership_aibd_member_number_report.csv';
    if (!$this->ensureDirectory($validationDir)) {
      $output->writeln("<error>Unable to create membership validation directory: $validationDir</error>");
      return;
    }
    $handle = fopen($reportPath, 'w');
    if ($handle === FALSE) {
      $output->writeln("<error>Unable to open AIBD report for writing: $reportPath</error>");
      return;
    }

    fputcsv($handle, ['profile_id', 'd7_profile_id', 'database_value', 'csv_value', 'reason'], ';');
    foreach ($rows as $row) {
      fputcsv($handle, [
        $row['profile_id'],
        $row['d7_profile_id'],
        $row['db_value'],
        $row['csv_value'],
        $row['reason'],
      ], ';');
    }
    fclose($handle);

    if (empty($rows)) {
      $output->writeln("<info>No AIBD member number issues detected. Empty report written to $reportPath</info>");
    }
    else {
      $output->writeln("<info>AIBD member number report written to $reportPath (" . count($rows) . " rows)</info>");
    }
  }

  /**
   * Normalizes CSV header keys to uppercase snake case.
   */
  private function normalizeCsvHeaderKey(?string $value): string {
    $value = (string) $value;
    $value = preg_replace('/[^A-Za-z0-9]+/', '_', trim($value));
    $value = trim($value, '_');
    return strtoupper($value);
  }

  /**
   * Groups multiple report rows per profile into a single comma-separated entry.
   */
  private function groupReportRows(array $rows): array {
    $grouped = [];

    foreach ($rows as $row) {
      $key = $row['profile_id'] . '|' . $row['d7_profile_id'] . '|' . ($row['reason'] ?? '');
      if (!isset($grouped[$key])) {
        $grouped[$key] = [
          'profile_id' => $row['profile_id'],
          'd7_profile_id' => $row['d7_profile_id'],
          'reason' => $row['reason'],
          'db_values' => [],
          'csv_values' => [],
        ];
      }
      if ($row['db_value'] !== '') {
        $grouped[$key]['db_values'][] = $row['db_value'];
      }
      if ($row['csv_value'] !== '') {
        $grouped[$key]['csv_values'][] = $row['csv_value'];
      }
    }

    return array_map(static function ($item) {
      $item['db_value'] = implode(', ', array_unique($item['db_values']));
      $item['csv_value'] = implode(', ', array_unique($item['csv_values']));
      unset($item['db_values'], $item['csv_values']);
      return $item;
    }, $grouped);
  }

  private function loadErrorRecords($errorDirectory) {
    $errors = [];

    $output = new ConsoleOutput();

    if (!is_dir($errorDirectory)) {
      if (!$this->ensureDirectory($errorDirectory)) {
        \Drupal::logger('txc_csv_imports')->error("Unable to create validation directory: $errorDirectory");
        $output->writeln("<error>Unable to create validation directory: $errorDirectory</error>");
        return $errors;
      }
      \Drupal::logger('txc_csv_imports')->warning("Error directory not found: $errorDirectory. Directory was created but no files exist yet.");
      $output->writeln("<error>Error directory not found: $errorDirectory. Created the directory; no validation files to load.</error>");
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

  /**
   * Extracts the numeric portion of a state membership value.
   */
  protected function sanitizeStateMemberNumber(string $value): ?string {
    $value = trim($value);
    if ($value === '') {
      return NULL;
    }

    $normalizedStateValue = $this->normalizeStoredStateValue($value);
    if ($normalizedStateValue !== NULL) {
      return $normalizedStateValue;
    }

    if (preg_match_all('/\d+/', $value, $matches)) {
      $validCandidates = [];
      foreach ($matches[0] as $candidate) {
        $normalizedCandidate = $this->normalizeStoredStateValue($candidate);
        if ($normalizedCandidate !== NULL) {
          $validCandidates[] = $normalizedCandidate;
        }
      }
      if (count($validCandidates) === 1) {
        return reset($validCandidates);
      }
    }

    return NULL;
  }

  private function stateFieldIsMalformed(array $existingStateValues): bool {
    foreach ($existingStateValues as $item) {
      $raw = isset($item['value']) ? trim($item['value']) : '';
      if ($raw === '') {
        return TRUE;
      }
      if ($this->normalizeStoredStateValue($raw) === NULL) {
        return TRUE;
      }
    }
    return FALSE;
  }

  private function stateValuesNeedUpgrade(array $existingStateValues, array $parsedValues): bool {
    if (empty($parsedValues)) {
      return FALSE;
    }

    $parsedNormalized = [];
    foreach ($parsedValues as $value) {
      if (is_array($value)) {
        $value = $value['value'] ?? '';
      }
      $trimmed = strtoupper(trim((string) $value));
      if ($trimmed !== '') {
        $parsedNormalized[] = $trimmed;
      }
    }

    if (empty($parsedNormalized) || !$this->listHasStatePrefix($parsedNormalized)) {
      return FALSE;
    }

    $existingNormalized = [];
    foreach ($existingStateValues as $item) {
      $raw = isset($item['value']) ? trim($item['value']) : '';
      if ($raw === '') {
        continue;
      }
      $normalized = $this->normalizeStoredStateValue($raw);
      if ($normalized === NULL) {
        return TRUE;
      }
      $existingNormalized[] = $normalized;
      if (!$this->valueHasStatePrefix($normalized)) {
        return TRUE;
      }
    }

    sort($parsedNormalized, SORT_NATURAL);
    sort($existingNormalized, SORT_NATURAL);

    return $parsedNormalized !== $existingNormalized;
  }

  private function listHasStatePrefix(array $values): bool {
    foreach ($values as $value) {
      if (is_array($value)) {
        $value = $value['value'] ?? '';
      }
      if ($this->valueHasStatePrefix((string) $value)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  private function valueHasStatePrefix(string $value): bool {
    $value = trim($value);
    if ($value === '') {
      return FALSE;
    }
    $aliasMap = $this->getStateAliasMap();
    $normalized = strtoupper($value);
    if (preg_match('/^([A-Z]{2,3})-/', $normalized)) {
      return TRUE;
    }
    $firstToken = strtoupper(strtok($normalized, '- '));
    if ($firstToken !== FALSE && isset($aliasMap[$this->normalizeAliasKey($firstToken)])) {
      return TRUE;
    }
    return FALSE;
  }

  private function retainValidStateMemberValues($profile, string $fieldName): void {
    $existing = $profile->get($fieldName)->getValue();
    $valid = [];
    foreach ($existing as $item) {
      $normalized = $this->normalizeStoredStateValue($item['value'] ?? NULL);
      if ($normalized !== NULL) {
        $valid[] = ['value' => $normalized];
      }
    }
    $profile->set($fieldName, $valid);
  }

  private function normalizeStoredStateValue(?string $value): ?string {
    if ($value === NULL) {
      return NULL;
    }
    $value = trim($value);
    if ($value === '') {
      return NULL;
    }

    $numericCandidate = preg_replace('/\s+/', '', $value);
    if ($numericCandidate !== '' && ctype_digit($numericCandidate)) {
      $length = strlen($numericCandidate);
      if ($length >= 4 && $length <= 12) {
        return $numericCandidate;
      }
      return NULL;
    }

    $normalized = strtoupper($value);
    $normalized = str_replace(['.', '#'], '-', $normalized);
    $normalized = preg_replace('/[^A-Z0-9\-]/', '', $normalized);
    $normalized = preg_replace('/-+/', '-', $normalized);
    $normalized = trim($normalized, '-');
    if ($normalized === '') {
      return NULL;
    }
    if (preg_match('/^[A-Z]{2,3}(?:-[A-Z0-9]+)+$/', $normalized)) {
      return $normalized;
    }

    return NULL;
  }

  private function skipRow(?string $skippedLogPath, ?string $profileId, ?string $userId, string $reason, array $row, ?int $csvChanged, ?int $profileChanged, bool $record = TRUE): void {
    $this->skipped++;
    $this->printRowStatus('skipped', $reason);
    if ($record && $skippedLogPath) {
      $this->logSkippedMembership($skippedLogPath, $profileId, $userId, $reason, $csvChanged, $profileChanged, $row);
    }
  }

  private function logSkippedMembership(string $path, ?string $profileId, ?string $userId, string $reason, ?int $csvChanged, ?int $profileChanged, array $row): void {
    $this->ensureDirectory(dirname($path));

    $isNew = !file_exists($path);
    $handle = fopen($path, 'a');
    if ($handle === FALSE) {
      return;
    }

    if ($isNew) {
      fputcsv($handle, ['pid', 'uid', 'reason', 'csv_last_updated', 'profile_changed', 'raw_row'], ';');
    }

    $payload = json_encode($row);
    if ($payload === FALSE) {
      $payload = '';
    }

    fputcsv($handle, [
      $profileId ?? '',
      $userId ?? '',
      $reason,
      $this->formatTimestamp($csvChanged),
      $this->formatTimestamp($profileChanged),
      $payload,
    ], ';');

    fclose($handle);
  }

  private function ensureDirectory(string $directory): bool {
    if (is_dir($directory)) {
      return TRUE;
    }
    return mkdir($directory, 0775, TRUE);
  }

  private function resetDirectory(string $directory): void {
    if (is_dir($directory)) {
      $files = glob($directory . '/*');
      if ($files !== FALSE) {
        foreach ($files as $file) {
          if (is_file($file)) {
            unlink($file);
          }
        }
      }
    }
    else {
      $this->ensureDirectory($directory);
    }
  }

  private function logChangedField(string $profileId, string $fieldName, string $existingValue, string $csvValue): void {
    $path = $this->getMembershipValidationDir() . 'membership_validation_errors_changed_fields.csv';
    $this->writeValidationRow($path, ['profile_id', 'field', 'existing_value', 'csv_value'], [
      $profileId,
      $fieldName,
      $existingValue,
      $csvValue,
    ]);
  }

  /**
   * Determines whether a field should continue to be skipped due to past errors.
   */
  private function fieldStillErrored(string $profileField, array $parsedStateFromCsv, array &$erroredFields, string $profileId): bool {
    if (!in_array($profileField, $erroredFields, TRUE)) {
      return FALSE;
    }

    if ($profileField === 'field_state_member_number') {
      $stateFieldValid = !$parsedStateFromCsv['hadInvalid'] && !empty($parsedStateFromCsv['values']);
      if ($stateFieldValid) {
        $this->printRowStatus('info', sprintf('State member number for profile %s previously errored but validates now. Retrying import.', $profileId));
        $erroredFields = array_values(array_filter($erroredFields, fn($field) => $field !== $profileField));
      }
      return FALSE;
    }

    return TRUE;
  }

  /**
   * Determines if a multi-value field would change.
   */
  private function multiValueChanged($profile, string $fieldName, array $newValues): bool {
    $current = array_map(static fn($item) => $item['value'] ?? NULL, $profile->get($fieldName)->getValue());
    $normalizedNew = array_map(static fn($value) => is_array($value) ? ($value['value'] ?? NULL) : $value, $newValues);
    return $current !== $normalizedNew;
  }

  /**
   * Determines if a single-value field would change.
   */
  private function singleValueChanged($profile, string $fieldName, $newValue): bool {
    $currentValue = $profile->get($fieldName)->getValue()[0]['value'] ?? NULL;
    return $currentValue !== $newValue;
  }

  /**
   * Extracts normalized state/value pairs from mixed strings like "CA 23470 CT 4513".
   */
  private function extractStateNumberPairs(string $value): array {
    $pairs = [];
    $prepared = $this->prepareStateValue($value);
    $statePattern = $this->getStateAliasPattern();
    if (!$statePattern) {
      return $pairs;
    }

    if (!preg_match_all('/\b(' . $statePattern . ')\b/iu', $prepared, $matches, PREG_OFFSET_CAPTURE)) {
      return $pairs;
    }

    $matchCount = count($matches[0]);
    $aliasMap = $this->getStateAliasMap();
    $length = strlen($prepared);

    for ($i = 0; $i < $matchCount; $i++) {
      $rawToken = $matches[0][$i][0];
      $tokenStart = $matches[0][$i][1];
      $tokenLength = strlen($rawToken);
      $segmentStart = $tokenStart + $tokenLength;
      $segmentEnd = ($i + 1 < $matchCount) ? $matches[0][$i + 1][1] : $length;
      $segment = substr($prepared, $segmentStart, $segmentEnd - $segmentStart);

      $state = $this->normalizeStateAlias($rawToken, $aliasMap);
      if ($state === NULL) {
        continue;
      }

      $license = $this->extractLicenseValue($segment);
      if ($license === NULL) {
        continue;
      }

      $pairs[] = $state . '-' . $license;
    }

    return $pairs;
  }

  /**
   * Adds helpful spacing and separators before parsing state aliases.
   */
  private function prepareStateValue(string $value): string {
    $normalized = str_replace(['|'], ' ', $value);
    $normalized = preg_replace('/\b([A-Z]{2})(\d{3,})\b/', '$1 $2', $normalized ?? '');
    $normalized = preg_replace('/[\/&]+/', ' / ', $normalized);
    return $normalized;
  }

  /**
   * Attempts to extract the first license number from the provided text slice.
   */
  private function extractLicenseValue(string $segment): ?string {
    $segment = trim($segment);
    if ($segment === '') {
      return NULL;
    }

    $prepared = strtoupper($segment);
    $prepared = str_replace(['&', '/', '\\', '(', ')'], ' ', $prepared);
    $prepared = preg_replace('/\b(LIC|LICENSE|NUMBER|NO\.?|NBR\.?|REG(?:ISTRATION)?|STATE|LICENSED|LICENCE)\b/', ' ', $prepared);
    $prepared = preg_replace('/\s+/', ' ', $prepared);
    $prepared = trim($prepared);
    if ($prepared === '') {
      return NULL;
    }

    $components = [];
    $foundDigits = FALSE;
    $tokens = preg_split('/\s+/', $prepared);
    if ($tokens === FALSE) {
      $tokens = [$prepared];
    }

    foreach ($tokens as $token) {
      $token = trim($token, ",.;");
      if ($token === '') {
        continue;
      }

      $pieces = $this->splitLicenseTokenPieces($token);
      foreach ($pieces as $piece) {
        if ($piece === '' || $this->shouldSkipLicensePiece($piece)) {
          continue;
        }
        $components[] = $piece;
        if ($this->pieceContainsDigits($piece)) {
          $foundDigits = TRUE;
        }
      }

      if ($foundDigits && !$this->pieceContainsDigits($token)) {
        break;
      }
    }

    if (!$this->componentsContainDigits($components) || !$this->licenseComponentsValid($components)) {
      return NULL;
    }

    $normalized = implode('-', $components);
    $normalized = preg_replace('/-+/', '-', $normalized);
    $normalized = trim($normalized, '-');
    return $normalized === '' ? NULL : $normalized;
  }

  /**
   * Splits a token into normalized license parts (letters/numbers).
   */
  private function splitLicenseTokenPieces(string $token): array {
    $token = strtoupper($token);
    $token = str_replace(['#', ':'], ' ', $token);
    $token = str_replace(['.', '-'], ' ', $token);
    $token = preg_replace('/\s+/', ' ', $token);
    $token = trim($token);
    if ($token === '') {
      return [];
    }

    $pieces = [];
    $parts = preg_split('/\s+/', $token);
    if ($parts === FALSE) {
      $parts = [$token];
    }

    foreach ($parts as $part) {
      if ($part === '') {
        continue;
      }
      if ($this->isAlphaNumericMixed($part)) {
        $pieces[] = strtoupper($part);
        continue;
      }
      if (ctype_alpha($part)) {
        $alphaPieces = $this->splitAlphaLicensePiece($part);
        if (empty($alphaPieces)) {
          continue;
        }
        foreach ($alphaPieces as $alphaPiece) {
          if ($alphaPiece !== '') {
            $pieces[] = $alphaPiece;
          }
        }
        continue;
      }
      if (ctype_digit($part)) {
        $pieces[] = $part;
      }
    }

    return $pieces;
  }

  /**
   * Splits alpha-only tokens into meaningful prefix pieces.
   */
  private function splitAlphaLicensePiece(string $token): array {
    $token = strtoupper($token);
    if ($token === '') {
      return [];
    }

    if (strlen($token) === 1) {
      return [$token];
    }

    $prefixes = $this->getLicensePrefixTokens();
    $pieces = $this->decomposeAlphaToken($token, $prefixes);
    if ($pieces === NULL) {
      return [];
    }
    return $pieces;
  }

  /**
   * Attempts to break a token entirely into known prefixes.
   */
  private function decomposeAlphaToken(string $token, array $prefixes): ?array {
    if ($token === '') {
      return [];
    }

    foreach ($prefixes as $prefix) {
      if (str_starts_with($token, $prefix)) {
        $remaining = substr($token, strlen($prefix));
        if ($remaining === '') {
          return [$prefix];
        }
        $nextPieces = $this->decomposeAlphaToken($remaining, $prefixes);
        if ($nextPieces !== NULL) {
          return array_merge([$prefix], $nextPieces);
        }
      }
    }

    return NULL;
  }

  /**
   * License prefixes that should be preserved as separate components.
   */
  private function getLicensePrefixTokens(): array {
    return [
      'ARC',
      'AR',
      'ARI',
      'PE',
      'PEN',
      'RA',
      'LA',
      'ID',
      'PP',
      'AELC',
      'CLARB',
      'ASLA',
      'AIA',
      'C',
    ];
  }

  /**
   * Validates that alpha components stay within the 3-character limit.
   */
  private function licenseComponentsValid(array $components): bool {
    foreach ($components as $component) {
      if ($component === '') {
        continue;
      }
      if (!preg_match('/\d/', $component) && strlen($component) > 4) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Determines if a token mixes letters and digits without separators.
   */
  private function isAlphaNumericMixed(string $token): bool {
    return preg_match('/[A-Z]/', $token) && preg_match('/\d/', $token) && !preg_match('/[^A-Z0-9]/', $token);
  }

  /**
   * Determines whether a license component should be skipped entirely.
   */
  private function shouldSkipLicensePiece(string $piece): bool {
    $normalized = strtoupper($piece);
    $skip = [
      'STATE',
      'ST',
      'LICENSE',
      'LIC',
      'NO',
      'NUMBER',
      'NBR',
      'REG',
      'REGISTRATION',
    ];
    return in_array($normalized, $skip, TRUE);
  }

  /**
   * Determines if a piece has at least one numeric digit.
   */
  private function pieceContainsDigits(string $piece): bool {
    return (bool) preg_match('/\d/', $piece);
  }

  /**
   * Ensures at least one digit exists in the result.
   */
  private function componentsContainDigits(array $components): bool {
    foreach ($components as $component) {
      if ($this->pieceContainsDigits($component)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Returns a regex pattern that matches any configured state alias.
   */
  private function getStateAliasPattern(): string {
    static $pattern = '';
    if ($pattern !== '') {
      return $pattern;
    }

    $aliases = [];
    foreach ($this->getStateAliasDefinitions() as $items) {
      foreach ($items as $alias) {
        $escaped = preg_quote($alias, '/');
        $escaped = preg_replace('/\s+/', '\\s+', $escaped);
        $aliases[] = $escaped;
      }
    }
    if (empty($aliases)) {
      return '';
    }

    usort($aliases, fn($a, $b) => strlen($b) <=> strlen($a));
    $pattern = '(?:' . implode('|', array_unique($aliases)) . ')';
    return $pattern;
  }

  /**
   * Builds a lookup of normalized alias => state abbreviation.
   */
  private function getStateAliasMap(): array {
    static $map = [];
    if (!empty($map)) {
      return $map;
    }

    foreach ($this->getStateAliasDefinitions() as $abbr => $aliases) {
      foreach ($aliases as $alias) {
        $map[$this->normalizeAliasKey($alias)] = $abbr;
      }
    }

    return $map;
  }

  /**
   * Normalizes a matched alias string to find the canonical state abbreviation.
   */
  private function normalizeStateAlias(string $raw, array $aliasMap): ?string {
    $key = $this->normalizeAliasKey($raw);
    return $aliasMap[$key] ?? NULL;
  }

  /**
   * Normalizes alias keys by stripping non-alphanumeric characters.
   */
  private function normalizeAliasKey(string $alias): string {
    $alias = strtoupper($alias);
    $alias = preg_replace('/[^A-Z0-9]/', '', $alias);
    return $alias ?? '';
  }

  /**
   * Returns the master list of state alias definitions.
   */
  private function getStateAliasDefinitions(): array {
    return [
      'AL' => ['AL', 'ALABAMA', 'ALA'],
      'AK' => ['AK', 'ALASKA'],
      'AZ' => ['AZ', 'ARIZONA'],
      'AR' => ['AR', 'ARKANSAS'],
      'CA' => ['CA', 'CALIFORNIA'],
      'CO' => ['CO', 'COLORADO'],
      'CT' => ['CT', 'CONNECTICUT'],
      'DC' => ['DC', 'DISTRICT OF COLUMBIA', 'DISTRICT OF COLUMBIA (DC)', 'DISTRICT OF COLUMBIA.', 'D C', 'D.C.'],
      'DE' => ['DE', 'DELAWARE'],
      'FL' => ['FL', 'FLORIDA'],
      'GA' => ['GA', 'GEORGIA'],
      'HI' => ['HI', 'HAWAII'],
      'ID' => ['ID', 'IDAHO'],
      'IL' => ['IL', 'ILLINOIS'],
      'IN' => ['IN', 'INDIANA'],
      'IA' => ['IA', 'IOWA'],
      'KS' => ['KS', 'KANSAS'],
      'KY' => ['KY', 'KENTUCKY'],
      'LA' => ['LA', 'LOUISIANA'],
      'ME' => ['ME', 'MAINE'],
      'MD' => ['MD', 'MARYLAND'],
      'MA' => ['MA', 'MASSACHUSETTS'],
      'MI' => ['MI', 'MICHIGAN'],
      'MN' => ['MN', 'MINNESOTA'],
      'MS' => ['MS', 'MISSISSIPPI'],
      'MO' => ['MO', 'MISSOURI'],
      'MT' => ['MT', 'MONTANA'],
      'NE' => ['NE', 'NEBRASKA'],
      'NV' => ['NV', 'NEVADA'],
      'NH' => ['NH', 'NEW HAMPSHIRE'],
      'NJ' => ['NJ', 'NEW JERSEY', 'NJPE'],
      'NM' => ['NM', 'NEW MEXICO'],
      'NY' => ['NY', 'NEW YORK', 'NYS'],
      'NC' => ['NC', 'NORTH CAROLINA', 'NCBLA'],
      'ND' => ['ND', 'NORTH DAKOTA'],
      'OH' => ['OH', 'OHIO'],
      'OK' => ['OK', 'OKLAHOMA'],
      'OR' => ['OR', 'OREGON'],
      'PA' => ['PA', 'PENNSYLVANIA'],
      'RI' => ['RI', 'RHODE ISLAND'],
      'SC' => ['SC', 'SOUTH CAROLINA'],
      'SD' => ['SD', 'SOUTH DAKOTA'],
      'TN' => ['TN', 'TENNESSEE'],
      'TX' => ['TX', 'TEXAS'],
      'UT' => ['UT', 'UTAH'],
      'VT' => ['VT', 'VERMONT'],
      'VA' => ['VA', 'VIRGINIA'],
      'WA' => ['WA', 'WASHINGTON'],
      'WV' => ['WV', 'WEST VIRGINIA'],
      'WI' => ['WI', 'WISCONSIN', 'WISC'],
      'WY' => ['WY', 'WYOMING'],
    ];
  }

  private function fieldValueWithinLimit(string $fieldName, ?string $value, string $profileId, bool $logIssue = TRUE, ?string $rawValue = NULL): bool {
    if ($value === NULL || $value === '') {
      return TRUE;
    }
    $limit = $this->memberFieldLengthLimits[$fieldName] ?? NULL;
    if ($limit === NULL) {
      return TRUE;
    }

    $length = strlen($value);
    if ($length <= $limit) {
      return TRUE;
    }

    if ($logIssue) {
      $logRaw = $rawValue ?? $value;
      $reason = sprintf('Value length %d exceeds limit of %d', $length, $limit);
      $this->logMemberFieldIssue($profileId, $fieldName, (string) $logRaw, $value, $length, $limit, $reason);
      $this->printRowStatus('info', sprintf('Skipping %s for profile %s because value exceeds %d characters', $fieldName, $profileId, $limit));
    }

    return FALSE;
  }

  private function logMemberFieldIssue(string $profileId, string $fieldName, string $rawValue, string $normalizedValue, int $length, int $limit, string $reason): void {
    $path = $this->getMembershipValidationDir() . 'membership_validation_errors_member_number.csv';
    $this->writeValidationRow($path, ['profile_id', 'field', 'raw_value', 'normalized_value', 'length', 'limit', 'error'], [
      $profileId,
      $fieldName,
      $rawValue,
      $normalizedValue,
      $length,
      $limit,
      $reason,
    ]);
  }

  private function logStateFieldIssue(string $profileId, string $rawValue, string $reason): void {
    $path = $this->getMembershipValidationDir() . 'membership_validation_errors_state_fields.csv';
    $this->writeValidationRow($path, ['profile_id', 'raw_value', 'reason'], [
      $profileId,
      $rawValue,
      $reason,
    ]);
  }

  private function writeValidationRow(string $path, array $headers, array $row): void {
    $dir = dirname($path);
    if (!$this->ensureDirectory($dir)) {
      return;
    }
    $isNew = !file_exists($path);
    $handle = fopen($path, 'a');
    if ($handle === FALSE) {
      return;
    }
    if ($isNew) {
      fputcsv($handle, $headers, ';');
    }
    fputcsv($handle, $row, ';');
    fclose($handle);
  }

  private function formatTimestamp(?int $timestamp): string {
    if (!$timestamp) {
      return 'n/a';
    }

    return gmdate('Y-m-d H:i:s', $timestamp);
  }

  /**
   * Extract a timestamp from the CSV row, if available.
   */
  protected function extractTimestamp(array $row): ?int {
    $candidateKeys = [
      'last_updated',
      'last updated',
      'lastupdated',
      'updated',
      'updated_at',
      'modified',
      'modified_at',
      'changed',
    ];

    foreach ($row as $key => $value) {
      $normalized = strtolower(trim((string) $key));
      if (in_array($normalized, $candidateKeys, TRUE)) {
        $timestamp = strtotime(trim((string) $value));
        if ($timestamp !== FALSE) {
          return $timestamp;
        }
      }
    }

    return NULL;
  }

  /**
   * Evaluates whether a stored state membership value matches the normalized format.
   *
   * @return array{0: bool, 1: string}
   *   TRUE when valid, otherwise FALSE with a human-readable reason.
   */
  private function evaluateStoredStateValue(?string $value): array {
    if ($value === NULL) {
      return [FALSE, 'Value is NULL'];
    }
    $trimmed = trim($value);
    if ($trimmed === '') {
      return [FALSE, 'Value is empty'];
    }
    if (preg_match('/[a-z]/', $trimmed)) {
      return [FALSE, 'Contains lowercase characters'];
    }

    $normalized = $this->normalizeStoredStateValue($trimmed);
    if ($normalized === NULL) {
      return [FALSE, 'Does not match normalized state member format'];
    }

    return [TRUE, ''];
  }

  /**
   * Ensure an integer field uses bigint storage.
   */
  protected function ensureFieldBigInt(string $fieldName): void {
    $connection = Database::getConnection();
    $driver = $connection->driver();

    $tables = [
      "profile__{$fieldName}",
      "profile_revision__{$fieldName}",
    ];

    foreach ($tables as $table) {
      $column = "{$fieldName}_value";
      if (!$connection->schema()->tableExists($table) || !$connection->schema()->fieldExists($table, $column)) {
        continue;
      }

      $tableName = $connection->prefixTables('{' . $table . '}');
      $definition = $connection->query("SHOW COLUMNS FROM {$tableName} LIKE :column", [':column' => $column])->fetchAssoc();
      $type = strtolower($definition['Type'] ?? '');
      if (strpos($type, 'bigint') !== FALSE) {
        continue;
      }

      try {
        switch ($driver) {
          case 'mysql':
          case 'mysqli':
            $connection->query("ALTER TABLE {$tableName} CHANGE {$column} {$column} BIGINT NULL DEFAULT NULL");
            break;

          case 'pgsql':
            $connection->query("ALTER TABLE {$tableName} ALTER COLUMN {$column} TYPE BIGINT");
            $connection->query("ALTER TABLE {$tableName} ALTER COLUMN {$column} DROP DEFAULT");
            break;

          default:
            throw new \RuntimeException("Unsupported database driver '{$driver}' for field resize.");
        }
      }
      catch (\Exception $e) {
        throw new \RuntimeException("Unable to alter {$table}.{$column} to BIGINT: {$e->getMessage()}");
      }
    }

    $configName = "field.storage.profile.$fieldName";
    $activeStorage = \Drupal::service('config.storage');
    $configData = $activeStorage->read($configName) ?: [];
    $configData['settings']['size'] = 'big';
    $activeStorage->write($configName, $configData);

    $syncStorage = \Drupal::service('config.storage.sync');
    if ($syncStorage->exists($configName)) {
      $syncData = $syncStorage->read($configName) ?: [];
      $syncData['settings']['size'] = 'big';
      $syncStorage->write($configName, $syncData);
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
