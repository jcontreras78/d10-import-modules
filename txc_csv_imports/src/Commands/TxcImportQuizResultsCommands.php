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
 * A Drush command to import quiz results from CSV files.
 */
class TxcImportQuizResultsCommands extends DrushCommands {

  /**
   * Track which missing quizzes have already been logged.
   */
  protected $loggedMissingQuizzes = [];
  protected $missingQuizzesPath = DRUPAL_ROOT . '/../D7_exports/quiz-results-skipped/missing-quizes.csv';
  protected $missingUsersPath = DRUPAL_ROOT . '/../D7_exports/quiz-results-skipped/missing_users.csv';
  /**
   * Track which missing quiz types have already been logged.
   */
  protected $loggedMissingQuizTypes = [];
  protected $missingQuizTypesPath = DRUPAL_ROOT . '/../D7_exports/quiz-results-skipped/missing_quiz_types.csv';

  /**
   * Cache of available quiz types.
   */
  protected $availableQuizTypes = [];

  /**
   * Import statistics.
   */
  protected $imported = 0;
  protected $skipped = 0;
  protected $errors = 0;
  protected $updated = 0;
  protected $existingResults = [];
  protected $loggedMissingUsers = [];

  /**
   * Bundles we have already disabled layout builder for.
   *
   * @var string[]
   */
  protected $bundlesChecked = [];

  /**
   * Ensure the field_d7_quiz_result_id field exists on quiz_result.
   */
  protected function ensureD7QuizResultField() {
    $entity_type = 'quiz_result';
    $field_name = 'field_d7_quiz_result_id';
    // Create storage if missing.
    if (!\Drupal\field\Entity\FieldStorageConfig::load("$entity_type.$field_name")) {
      \Drupal\field\Entity\FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => $entity_type,
        'type' => 'integer',
        'settings' => ['unsigned' => TRUE],
        'cardinality' => 1,
        'translatable' => FALSE,
      ])->save();
    }
    // Create instance on the bundle if missing (apply to all bundles).
    $bundles = \Drupal::entityTypeManager()->getStorage('quiz_result_type')->loadMultiple();
    foreach ($bundles as $bundle) {
      if (!\Drupal\field\Entity\FieldConfig::loadByName($entity_type, $bundle->id(), $field_name)) {
        \Drupal\field\Entity\FieldConfig::create([
          'field_name' => $field_name,
          'entity_type' => $entity_type,
          'bundle' => $bundle->id(),
          'label' => 'Old D7 Quiz Result ID',
          'required' => FALSE,
        ])->save();
      }
    }
  }


  /**
   * Import quiz results from CSV files.
   *
   * @command txc-import:quiz-results
   * @alias txc-import-quiz-results
   * @option no-update Prevent updating existing records.
   * @option force-update Force update existing records even if no changes are detected.
   * @option continue Resume the import process from the last processed record.
   * @option check-quizes Just check quizzes referenced in CSVs and log their admin links.
   */
  public function importQuizResults(array $options = ['no-update' => FALSE, 'force-update' => FALSE, 'continue' => FALSE, 'check-quizes' => FALSE]) {

    $output = new ConsoleOutput();

    $checkQuizzes = $options['check-quizes'] ?? FALSE;

    // Temporary fix for VBO undefined $entity bug.
    if (\Drupal::moduleHandler()->moduleExists('views_bulk_operations')) {
      $vbo_view_data = \Drupal::service('views_bulk_operations.data');
      if (method_exists($vbo_view_data, 'getEntityDefault')) {
        try {
          $reflection = new \ReflectionClass($vbo_view_data);
          $method = $reflection->getMethod('getEntityDefault');
          $file = $method->getFileName();
          $line = $method->getStartLine();
          // Simple runtime patch: monkey patch getEntityDefault if needed.
          if (file_exists($file)) {
            $contents = file_get_contents($file);
            if (strpos($contents, '$entity->id()') !== false && strpos($contents, 'isset($entity)') === false) {
              \Drupal::logger('txc_csv_imports')->warning('VBO getEntityDefault may need a patch to avoid undefined $entity.');
            }
          }
        } catch (\Exception $e) {
          \Drupal::logger('txc_csv_imports')->error('Reflection failed for VBO patch check: ' . $e->getMessage());
        }
      }
    }

    // Make sure our “old D7 quiz result ID” field is in place.
    $this->ensureQuizRevisionsExist();
    $this->ensureD7QuizResultField();
    $this->ensureQuizIdField();

    // Cache all available quiz types.
    $this->availableQuizTypes = array_keys(\Drupal::entityTypeManager()->getStorage('quiz_result_type')->loadMultiple());

    // Remove any orphaned quiz_result records pointing to non-existent quizzes.
    \Drupal::logger('txc_csv_imports')->notice('Cleaning up orphaned quiz_result records...');
    \Drupal::database()->query("
      DELETE qr
      FROM {quiz_result} qr
      LEFT JOIN {quiz} q ON q.qid = qr.qid
      WHERE q.qid IS NULL
    ");

    // Fix quiz_results that reference missing or null users.
    // \Drupal::logger('txc_csv_imports')->notice('Assigning user ID 1 to quiz_result entries with missing or invalid users...');
    $uids = \Drupal::database()->select('users_field_data', 'u')
      ->fields('u', ['uid'])
      ->execute()
      ->fetchCol();
    \Drupal::database()->update('quiz_result')
      ->fields(['uid' => 1])
      ->isNull('uid')
      ->execute();
    if (!empty($uids)) {
      \Drupal::database()->update('quiz_result')
        ->fields(['uid' => 1])
        ->condition('uid', $uids, 'NOT IN')
        ->execute();
    }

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
            \Drupal::logger('txc_csv_imports')->error("Could not add column '$field_name': " . $e->getMessage());
          }
        }
      }
    }

    // Ensure required fields exist before import
    // $this->ensureFieldsAssigned();

    $continue = $options['continue'];
    $lastProcessed = NULL;
    $lastFile = NULL;

    // Delete missing users/quizzes logs if not continuing (fresh start)
    if (!$continue) {
      if (file_exists($this->missingUsersPath)) {
        unlink($this->missingUsersPath);
      }
      if (file_exists($this->missingQuizzesPath)) {
        unlink($this->missingQuizzesPath);
      }
      if (file_exists($this->missingQuizTypesPath)) {
        unlink($this->missingQuizTypesPath);
      }
    }

    // Manage skipped log files before processing CSVs
    $skippedLogsDir = DRUPAL_ROOT . '/../D7_exports/quiz-results-skipped/';
    if (is_dir($skippedLogsDir)) {
      $skippedLogFiles = glob($skippedLogsDir . '*.csv');
      if (!$continue) {
        // Delete all skipped logs to start fresh
        foreach ($skippedLogFiles as $logFile) {
          unlink($logFile);
        }
      } else if ($continue && $lastFile) {
        // Remove skipped logs for files that come after the last processed file
        foreach ($skippedLogFiles as $logFile) {
          if (basename($logFile) > basename($lastFile)) {
            unlink($logFile);
          }
        }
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
        if ($result['import_type'] === 'quiz-results') {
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

    $directory = DRUPAL_ROOT . "/../D7_exports/quiz-results/";

    if (!is_dir($directory)) {
      $output->writeln("<error>Directory not found: $directory</error>");
      return;
    }

    // Get all CSV files
    $files = glob($directory . "d7_quiz_results_batch_*.csv");
    sort($files, SORT_NATURAL);

    // Check for just checking quizzes referenced in the CSVs.
    if ($checkQuizzes) {
      foreach ($files as $file) {
        $output->writeln("<info>Checking quizzes in file: " . basename($file) . "</info>");
        $handle = fopen($file, "r");
        if ($handle !== FALSE) {
          $headers = [
            'result_id', 'quiz_id', 'quiz_title', 'user_id', 'score',
            'is_evaluated', 'type', 'type_label', 'time_start', 'time_end',
          ];
          fgetcsv($handle, 0, ";"); // Skip header
          while (($row = fgetcsv($handle, 0, ";")) !== FALSE) {
            $data = array_combine($headers, $row);
            $oldQuizId = $data['quiz_id'] ?? NULL;
            if ($oldQuizId) {
              $matches = \Drupal::entityTypeManager()
                ->getStorage('quiz')
                ->loadByProperties(['field_old_website_content_id' => $oldQuizId]);
              if (!empty($matches)) {
                $quiz = reset($matches);
                $edit_url = \Drupal::service('url_generator')->generateFromRoute('entity.quiz.edit_form', ['quiz' => $quiz->id()], ['absolute' => TRUE]);
                \Drupal::logger('txc_csv_imports')->notice("Quiz ID {$quiz->id()} for old ID {$oldQuizId} found. Edit: $edit_url");
                $output->writeln("✔ Quiz {$quiz->id()} found. Edit URL: $edit_url");
              } else {
                \Drupal::logger('txc_csv_imports')->warning("Quiz not found for old ID {$oldQuizId}");
                $output->writeln("⚠ Quiz not found for old ID {$oldQuizId}");
              }
            }
          }
          fclose($handle);
        }
      }
      return;
    }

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
      $output->writeln("\n\n\r\003 Processing file: " . basename($file) . "\n");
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
    $output->writeln("\n<info>Quiz Results Import Summary:</info>");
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

  // /**
  //  * Creates a field if it does not exist.
  //  */
  // private function createField($entity_type, $bundle, $field_name, $type) {
  //   $field_storage_type = ($type === 'bigint' || $type === 'decimal') ? 'integer' : 'string';
  //   $field_storage_settings = ($type === 'bigint') ? ['size' => 'big'] : ['max_length' => 32];

  //   if (!FieldStorageConfig::load("$entity_type.$field_name")) {
  //     FieldStorageConfig::create([
  //       'field_name' => $field_name,
  //       'entity_type' => $entity_type,
  //       'type' => $field_storage_type,
  //       'settings' => $field_storage_settings,
  //       'cardinality' => ($field_name === 'field_state_member_number') ? -1 : 1,
  //       'translatable' => FALSE,
  //       'locked' => FALSE,
  //     ])->save();
  //   }

  //   if (!FieldConfig::loadByName($entity_type, $bundle, $field_name)) {
  //     FieldConfig::create([
  //       'field_name' => $field_name,
  //       'entity_type' => $entity_type,
  //       'bundle' => $bundle,
  //       'label' => ucfirst(str_replace('_', ' ', $field_name)),
  //       'description' => 'Automatically created field.',
  //       'required' => FALSE,
  //       'settings' => [],
  //     ])->save();
  //   }

  //   \Drupal::logger('txc_csv_imports')->notice("Field '$field_name' created and assigned to '$bundle'.");
  // }

  /**
   * Updates a database column's type **ONLY IF it's incorrect**.
   */
  // private function updateDatabaseColumnTypeIfIncorrect($table, $column, $expected_type) {

  //   $output = new ConsoleOutput();

  //   $mapping = [
  //     'bigint' => 'BIGINT(30)',
  //     'string' => 'VARCHAR(255)',
  //     'decimal' => 'DECIMAL(10,2)',
  //   ];

  //   try {
  //     // Check current column type.
  //     $query = \Drupal::database()->query("
  //       SELECT DATA_TYPE, CHARACTER_MAXIMUM_LENGTH
  //       FROM information_schema.columns
  //       WHERE table_name = :table AND COLUMN_NAME = :column
  //     ", [
  //       ':table' => $table,
  //       ':column' => $column,
  //     ]);

  //     $result = $query->fetchAssoc();

  //     if (!$result) {
  //       \Drupal::logger('txc_csv_imports')->warning("Column '$column' does not exist in table '$table'.");
  //       $output->writeln("<comment>Column '$column' does not exist in table '$table'.</comment>");
  //       return false;
  //     }

  //     $current_type = strtolower($result['DATA_TYPE']);
  //     $current_length = $result['CHARACTER_MAXIMUM_LENGTH'];

  //     // Only update if incorrect
  //     $shouldUpdate = false;
  //     $newType = '';

  //     if ($expected_type === 'bigint' && $current_type !== 'bigint') {
  //       $shouldUpdate = true;
  //       $newType = 'BIGINT(30)';
  //     } elseif ($expected_type === 'string' && ($current_type !== 'varchar' || $current_length < 255)) {
  //       $shouldUpdate = true;
  //       $newType = 'VARCHAR(255)';
  //     } elseif ($expected_type === 'decimal' && $current_type !== 'decimal') {
  //       $shouldUpdate = true;
  //       $newType = 'DECIMAL(10,2)';
  //     }

  //     if ($shouldUpdate) {
  //       // \Drupal::logger('txc_csv_imports')->notice("Updating field '$column' in table '$table' from $current_type($current_length) to $newType.");
  //       $output->writeln("<info>Updating field '$column' in table '$table' from $current_type($current_length) to $newType.</info>");
  //       \Drupal::database()->query("ALTER TABLE $table MODIFY COLUMN $column $newType");
  //       return true;
  //     }
  //   } catch (\Exception $e) {
  //     \Drupal::logger('txc_csv_imports')->error("Failed to update database column '$column' in table '$table': " . $e->getMessage());
  //     $output->writeln("<error>Failed to update database column '$column' in table '$table': " . $e->getMessage() . "</error>");
  //   }

  //   return false;
  // }

  /**
   * Processes a single CSV file with a progress bar.
   */
  private function processCsvFile($filepath, $errorRecords, $fileProgress, $noUpdate, $forceUpdate, $continue, $lastProcessed) {

    $output = new ConsoleOutput();
    $handle = fopen($filepath, "r");

    if ($handle === FALSE) {
      $output->writeln("<error>Failed to open file: $filepath</error>");
      return;
    }

    // Prepare skipped log path (per import file)
    $fileName = basename($filepath);
    $skippedLogPath = DRUPAL_ROOT . '/../D7_exports/quiz-results-skipped/' . $fileName;

    // Define headers for quiz results CSV
    $headers = [
      'result_id',
      'quiz_id',
      'quiz_title',
      'user_id',
      'score',
      'is_evaluated',
      'type',
      'type_label',
      'time_start',
      'time_end',
    ];

    // Collect all result IDs from CSV for lookup.
    $resultIdsInCsv = [];
    rewind($handle);
    // Skip header row.
    fgetcsv($handle, 0, ";");
    while (($tempRow = fgetcsv($handle, 0, ";")) !== FALSE) {
      $tempData = array_combine($headers, $tempRow);
      if (!empty($tempData['result_id'])) {
        $resultIdsInCsv[] = (int) $tempData['result_id'];
      }
    }
    // Fetch any existing quiz_result IDs.
    $this->existingResults = $this->fetchExistingResults($resultIdsInCsv);

    // Rewind handle to start processing rows again.
    rewind($handle);
    fgetcsv($handle, 0, ";"); // skip header

    $skipRows = ($continue && $lastProcessed !== NULL);
    $counter = 0; // Initialize counter

    while (($row = fgetcsv($handle, 0, ";")) !== FALSE) {

      $data = array_combine($headers, $row);
      // Extract quiz type values
      $typeKey   = $data['type'] ?? NULL;
      $typeLabel = $data['type_label'] ?? NULL;

      $profileId = $data['result_id'] ?? NULL;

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

      // ✅ Process only every 500th record
      if ($counter > 500) {
        $counter = 0;
        // ✅ Save progress before processing each record
        if ($profileId) {
          \Drupal::database()->merge('txc_import_progress')
            ->key(['id' => 1]) // Ensures only one row exists
            ->fields([
              'csv_file' => $filepath,
              'import_type' => 'quiz-results',
              'profile_id' => $profileId,
            ])
            ->execute();
        }
      }
      // Pass full row data including result_id, plus skippedLogPath
      $this->processRow($data + ['type_key' => $typeKey, 'type_label' => $typeLabel], $errorRecords, $noUpdate, $forceUpdate, $skippedLogPath);
      $fileProgress->advance();
    }

    fclose($handle);
  }

  /**
   * Fetches existing quiz result IDs in bulk from the database.
   */
  private function fetchExistingResults(array $resultIdsInCsv) {
    $existing = [];
    if (empty($resultIdsInCsv)) {
      return $existing;
    }

    // Query existing QuizResult result_ids
    $query = \Drupal::database()->select('quiz_result', 'qr');
    $query->fields('qr', ['result_id']);
    $query->condition('qr.result_id', $resultIdsInCsv, 'IN');
    $fetched = $query->execute()->fetchCol();

    // Flip for quick lookup
    return array_flip($fetched);
  }

  /**
   * Processes each row of the CSV and creates quiz_result entities.
   */
  private function processRow(array $data, $errorRecords, $noUpdate, $forceUpdate, $skippedLogPath = null) {
    // Extract quiz type values first.
    $typeKey     = $data['type_key'] ?? NULL;
    $typeLabel   = $data['type_label'] ?? NULL;

    // Normalize legacy_result to quiz_result and skip webinar_result entirely
    if ($typeKey === 'legacy_result') {
      $typeKey = 'quiz_result';
    }

    if ($typeKey === 'webinar_result') {
      $this->skipped++;
      $reason = "Skipping import for quiz type 'webinar_result'";
      $this->printRowStatus('skipped', $reason);
      $this->logMissingQuizType($typeKey, $typeLabel ?? '');
      return;
    }
    
    $oldQuizId   = $data['quiz_id'] ?? NULL;
    $quizTitle   = $data['quiz_title'] ?? '';
    $userId      = $data['user_id'] ?? NULL;
    $score       = isset($data['score']) ? (int) $data['score'] : NULL;
    $evaluated   = isset($data['is_evaluated']) ? (bool) $data['is_evaluated'] : FALSE;
    $timeStart   = isset($data['time_start']) ? strtotime($data['time_start']) : NULL;
    $timeEnd     = isset($data['time_end']) ? strtotime($data['time_end']) : NULL;
    $resultId    = isset($data['result_id']) ? (int) $data['result_id'] : NULL;

    // Validate required fields: quiz type key.
    if (!$typeKey) {
      $this->skipped++;
      $reason = 'Missing quiz type key';
      $this->printRowStatus('skipped', $reason);
      $this->logMissingQuizType($typeKey, $typeLabel ?? '');
      return;
    }

    // Check if quiz type exists
    if (!in_array($typeKey, $this->availableQuizTypes)) {
      $this->skipped++;
      $reason = "Quiz type '{$typeKey}' does not exist.";
      $this->printRowStatus('skipped', $reason);
      $this->logMissingQuizType($typeKey, $typeLabel ?? '');
      return;
    }

    // After passing quiz type checks, try to find the Quiz entity by its D7 content ID.
    $matches = \Drupal::entityTypeManager()->getStorage('quiz')->loadByProperties(['field_old_website_content_id' => $oldQuizId]);

    if (empty($matches)) {
      $this->skipped++;
      $reason = "Quiz entity not found for D7 ID {$oldQuizId}";
      $this->printRowStatus('skipped', $reason);
      $this->logMissingQuiz($oldQuizId, $quizTitle, $typeKey);
      return;
    }

    $quizEntity = reset($matches);

    try {
      if (!$quizEntity instanceof \Drupal\Core\Entity\RevisionableInterface) {
        throw new \Exception('Quiz entity is not revisionable.');
      }
      // Additional validation: make sure the QuizResult will not break views.
      // Prevent fatal error when getOwner() returns null.
      if (!$userId || !is_numeric($userId) || $userId == 0) {
        $this->skipped++;
        $reason = "Invalid or missing user ID.";
        $this->printRowStatus('skipped', $reason);
        $this->logMissingUser($userId, $reason);
        return;
      }
      // Direct DB check for user existence (faster and safer than loading entity).
      $user_exists = \Drupal::database()->select('users_field_data', 'u')
        ->fields('u', ['uid'])
        ->condition('uid', $userId)
        ->range(0, 1)
        ->execute()
        ->fetchField();

      if (!$user_exists) {
        $this->skipped++;
        $reason = "User ID {$userId} not found in DB.";
        $this->printRowStatus('skipped', $reason);
        $this->logMissingUser($userId, $reason);
        return;
      }
      $quizId = $quizEntity->id();
    } catch (\Exception $e) {
      $this->skipped++;
      $reason = "Found quiz by old ID {$oldQuizId} but failed to load a valid revisionable quiz entity. Reason: {$e->getMessage()}";
      $this->printRowStatus('skipped', $reason);
      $this->logMissingQuiz($oldQuizId, $quizTitle, $typeKey);
      return;
    }

    if (!$userId || !$quizId || $score === NULL || $timeStart === NULL) {
      $this->skipped++;
      $reason = 'Missing required quiz_result data';
      $this->printRowStatus('skipped', $reason);
      $this->logMissingUser($userId, $reason);
      return;
    }

    // Direct DB write instead of entity API.
    // Handle --no-update for existing records.
    if (isset($this->existingResults[$resultId]) && $noUpdate) {
      $this->skipped++;
      $reason = "Record exists and --no-update is set.";
      $this->printRowStatus('skipped', $reason);
      $this->logMissingUser($userId, $reason);
      return;
    }

    // Generate a new UUID and current timestamp.
    $uuid = \Drupal::service('uuid')->generate();
    $now = \Drupal::time()->getRequestTime();

    $quizStorage = \Drupal::entityTypeManager()->getStorage('quiz');
    $revisions = \Drupal::database()->select('quiz_revision', 'qr')
      ->fields('qr', ['vid'])
      ->condition('qid', $quizEntity->id())
      ->orderBy('vid', 'ASC')
      ->execute()
      ->fetchCol();
    if (empty($revisions)) {
      $this->skipped++;
      $reason = "No quiz revisions found for quiz ID {$quizEntity->id()} (old ID {$oldQuizId})";
      $this->printRowStatus('skipped', $reason);
      $this->logMissingQuiz($oldQuizId, $quizTitle, $typeKey);
      return;
    }
    $latestRevisionId = end($revisions);

    // Assemble base fields for quiz_result table.
    $base_fields = [
      'uuid'         => $uuid,
      'type'         => $typeKey,
      'uid'          => $userId,
      'qid'          => $quizId,
      'vid'          => $latestRevisionId,
      'time_start'   => $timeStart,
      'time_end'     => $timeEnd,
      'released'     => 1,
      'score'        => $score,
      'is_invalid'   => 0,
      'is_evaluated' => $evaluated ? 1 : 0,
      'attempt'      => $data['attempt'] ?? 1,
      'created'      => $now,
      'changed'      => $now,
    ];

    // Step 1: Insert or update the quiz_result row (without worrying about vid yet).
    $vid = 0;

    if (isset($this->existingResults[$resultId])) {
      \Drupal::database()->update('quiz_result')
        ->fields($base_fields)
        ->condition('result_id', $resultId)
        ->execute();
      $status = 'updated';
      $this->updated++;
      $this->printRowStatus('updated', "Updated quiz_result ID {$resultId} for quiz ID {$quizId} (old quiz ID {$oldQuizId})");
    } else {
      $resultId = \Drupal::database()->insert('quiz_result')
        ->fields($base_fields)
        ->execute();
      $status = 'new';
      $this->imported++;
      $this->printRowStatus('new', "Imported quiz_result ID {$resultId} for quiz ID {$quizId} (old quiz ID {$oldQuizId})");
    }

    // Store the D7 quiz result ID in our custom field.
    if (\Drupal::database()->schema()->tableExists('quiz_result__field_d7_quiz_result_id')) {
      // Delete any old value.
      \Drupal::database()->delete('quiz_result__field_d7_quiz_result_id')
        ->condition('entity_id', $resultId)
        ->execute();
      // Insert the new D7 ID.
      \Drupal::database()->insert('quiz_result__field_d7_quiz_result_id')
        ->fields([
          'bundle'                             => $data['type_key'],
          'deleted'                            => 0,
          'entity_id'                          => $resultId,
          'revision_id'                        => 0,
          'langcode'                           => 'en',
          'delta'                              => 0,
          'field_d7_quiz_result_id_value'      => $oldQuizId,
        ])->execute();
    }

    // Insert quiz_id entity reference as a revisioned reference.
    if (\Drupal::database()->schema()->tableExists('quiz_result__quiz_id')) {
      // Remove existing reference if present.
      \Drupal::database()->delete('quiz_result__quiz_id')
        ->condition('entity_id', $resultId)
        ->execute();

      // Insert new quiz_id reference.
      \Drupal::database()->insert('quiz_result__quiz_id')
        ->fields([
          'bundle' => $typeKey,
          'deleted' => 0,
          'entity_id' => $resultId,
          'revision_id' => 0,
          'langcode' => 'en',
          'delta' => 0,
          'quiz_id_target_id' => $quizId,
        ])
        ->execute();
    }

    // Print status for this row (already printed above for new/updated).
  }


  /**
   * Log missing quiz (only once per quiz ID) to a dedicated CSV.
   */
  private function logMissingQuiz($quizId, $quizTitle = '', $quizType = '') {
    if (in_array($quizId, $this->loggedMissingQuizzes)) {
      return;
    }
    $this->loggedMissingQuizzes[] = $quizId;
    $path = $this->missingQuizzesPath;
    $dir = dirname($path);
    if (!is_dir($dir)) {
      mkdir($dir, 0775, TRUE);
    }
    $is_new_file = !file_exists($path);
    $handle = fopen($path, 'a');
    if ($handle !== FALSE) {
      if ($is_new_file) {
        fputcsv($handle, ['Old Quiz ID', 'Type', 'Title'], ';');
      }
      fputcsv($handle, [$quizId, $quizType, $quizTitle], ';');
      fclose($handle);
    }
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


  /**
   * Log missing quiz type (only once per type key) to a dedicated CSV.
   */
  private function logMissingQuizType($typeKey, $typeLabel = '') {
    if (in_array($typeKey, $this->loggedMissingQuizTypes)) {
      return;
    }
    $this->loggedMissingQuizTypes[] = $typeKey;
    $path = $this->missingQuizTypesPath;
    $dir = dirname($path);
    if (!is_dir($dir)) {
      mkdir($dir, 0775, TRUE);
    }
    $is_new_file = !file_exists($path);
    $handle = fopen($path, 'a');
    if ($handle !== FALSE) {
      if ($is_new_file) {
        fputcsv($handle, ['Missing Quiz Type Key', 'Type Label'], ';');
      }
      fputcsv($handle, [$typeKey, $typeLabel], ';');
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
        $color = "\033[34m"; // Blue
        $statusText = "Info";
        break;
      default:
        $color = "\033[0m";
        $statusText = "Unknown status";
        break;
    }

    if ($message) {
      $statusText .= ", reason: $message";
    }

    // Move up one line (assume progress bar is second-to-last line)
    $output->write("\033[1A"); // Move cursor up
    $output->write("\033[2K"); // Clear the line
    $output->writeln($color . $statusText . "\033[0m");
  }

  /**
   * Ensure the quiz_id field exists on quiz_result entity.
   */
  protected function ensureQuizIdField() {
    $entity_type = 'quiz_result';
    $field_name = 'quiz_id';

    // Create field storage if missing.
    if (!\Drupal\field\Entity\FieldStorageConfig::load("$entity_type.$field_name")) {
      \Drupal\field\Entity\FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => $entity_type,
        'type' => 'entity_reference',
        'settings' => [
          'target_type' => 'quiz',
        ],
        'cardinality' => 1,
        'translatable' => FALSE,
      ])->save();
    }

    // Create field instance for all bundles.
    $bundles = \Drupal::entityTypeManager()->getStorage('quiz_result_type')->loadMultiple();
    foreach ($bundles as $bundle) {
      if (!\Drupal\field\Entity\FieldConfig::loadByName($entity_type, $bundle->id(), $field_name)) {
        \Drupal\field\Entity\FieldConfig::create([
          'field_name' => $field_name,
          'entity_type' => $entity_type,
          'bundle' => $bundle->id(),
          'label' => 'Referenced Quiz',
          'required' => FALSE,
          'settings' => [
            'handler' => 'default',
            'handler_settings' => [],
          ],
        ])->save();
      }
    }
  }

  /**
   * Ensure all quizzes have at least one revision.
   */
  protected function ensureQuizRevisionsExist() {
    /** @var \Drupal\Core\Entity\RevisionableStorageInterface $quizStorage */
    $quizStorage = \Drupal::entityTypeManager()->getStorage('quiz');
    $quizzes = $quizStorage->loadMultiple();

    if (empty($quizzes)) {
      echo " --- NO QUIZES LODED ----";
      die();
    }

    foreach ($quizzes as $quiz) {
      if ($quiz instanceof RevisionableInterface) {
        // Query if any revision exists for this quiz ID.
        $existing_revisions = \Drupal::database()->select('quiz_revision', 'qr')
          ->fields('qr', ['vid'])
          ->condition('qid', $quiz->id())
          ->range(0, 1)
          ->execute()
          ->fetchCol();
        if (empty($existing_revisions)) {
          $quiz->setNewRevision(TRUE);
          $quiz->save();
          \Drupal::logger('txc_csv_imports')->notice("Created missing revision for quiz ID {$quiz->id()}.");
        }
      }
    }
  }
}
