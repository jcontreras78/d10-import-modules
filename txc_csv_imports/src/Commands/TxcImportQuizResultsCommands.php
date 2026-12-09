<?php

namespace Drupal\txc_csv_imports\Commands;

use Drush\Commands\DrushCommands;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\RevisionableInterface;
use Drupal\quiz\Entity\Quiz;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\layout_builder\LayoutBuilderEnabledInterface;
use Drupal\profile\Entity\ProfileType;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Console\Output\ConsoleSectionOutput;

/**
 * A Drush command to import quiz results from CSV files.
 */
class TxcImportQuizResultsCommands extends DrushCommands {
  protected LoggerInterface $defaultLogger;
  protected Connection $database;
  protected EntityFieldManagerInterface $entityFieldManager;

  public function __construct(LoggerInterface $default_logger, Connection $database, EntityFieldManagerInterface $entity_field_manager) {
    parent::__construct();
    $this->defaultLogger = $default_logger;
    $this->database = $database;
    $this->entityFieldManager = $entity_field_manager;
  }

  /**
   * Track which missing quizzes have already been logged.
   */
  protected $loggedMissingQuizzes = [];
  /**
   * Track which missing quiz types have already been logged.
   */
  protected $loggedMissingQuizTypes = [];

  /**
   * Cache of available quiz types.
   */
  protected $availableQuizTypes = [];

  /**
   * Import directories and metadata.
   */
  protected string $importDirectory = DRUPAL_ROOT . '/../D7_exports/quiz-results/';
  protected string $skippedLogsDirectory = DRUPAL_ROOT . '/../D7_exports/quiz-results-skipped/';
  protected string $importType = 'quiz-results';
  protected array $csvHeaders = [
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
    'attempt',
    'attended',
    'created',
    'changed',
    'released',
  ];
  protected string $filePattern = 'd7_quiz_results_batch_*.csv';

  /**
   * Import statistics.
   */
  protected $imported = 0;
  protected $skipped = 0;
  protected $errors = 0;
  protected $updated = 0;
  protected $existingResults = [];
  protected $loggedMissingUsers = [];
  protected $stopRequested = FALSE;
  protected $consoleOutput;
  protected $skipReasons = [];
  protected $skipReportMode = FALSE;
  protected $startTime = 0.0;
  protected $userExistenceCache = [];
  protected $quizIdCache = [];
  protected $quizRevisionCache = [];
  protected array $createdUsers = [];
  protected ?ProgressBar $activeProgressBar = NULL;
  protected ?ProgressBar $overallProgressBar = NULL;
  protected ?ConsoleSectionOutput $messageSection = NULL;
  protected ?ConsoleSectionOutput $overallSection = NULL;
  protected ?ConsoleSectionOutput $fileSection = NULL;
  protected string $currentStatusText = '';
  protected array $typeStats = [];

  /**
   * Bundles we have already disabled layout builder for.
   *
   * @var string[]
   */
  protected $bundlesChecked = [];

  /**
   * Base label helpers for result-centric messaging.
   */
  protected function getResultLabelSingular(): string {
    return 'quiz result';
  }

  protected function getResultLabelPlural(): string {
    return 'quiz results';
  }

  protected function getResultMachineLabel(): string {
    return 'quiz_result';
  }

  /**
   * Expected quiz_result bundle for this importer (if any).
   */
  protected function getExpectedResultTypeKey(): ?string {
    return NULL;
  }

  protected function formatResultLabel(bool $plural = FALSE, bool $capitalized = FALSE): string {
    $label = $plural ? $this->getResultLabelPlural() : $this->getResultLabelSingular();
    return $capitalized ? ucfirst($label) : $label;
  }

  /**
   * Allow subclasses to scope orphan cleanup by quiz_result bundle.
   */
  protected function getResultTypeFilter(): ?string {
    return NULL;
  }

  /**
   * Ensure the field_d7_quiz_result_id field exists on quiz_result.
   */
  protected function ensureD7QuizResultField() {
    $this->io()->writeln('<comment>Ensuring D7 ' . $this->formatResultLabel() . ' tracking field exists...</comment>');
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
    $instancesCreated = FALSE;
    foreach ($bundles as $bundle) {
      if (!\Drupal\field\Entity\FieldConfig::loadByName($entity_type, $bundle->id(), $field_name)) {
        \Drupal\field\Entity\FieldConfig::create([
          'field_name' => $field_name,
          'entity_type' => $entity_type,
          'bundle' => $bundle->id(),
          'label' => 'Old D7 Quiz Result ID',
          'required' => FALSE,
        ])->save();
        $instancesCreated = TRUE;
      }
    }

    if (!$instancesCreated) {
      $this->io()->writeln('<comment>All ' . $this->getResultMachineLabel() . ' bundles already have the D7 ID field.</comment>');
    }
  }

  /**
   * Determines whether the current quiz type should be processed.
   * Child classes can override for custom behavior.
   */
  protected function shouldProcessQuizType(?string $typeKey, ?string $typeLabel): bool {
    if ($typeKey === 'webinar_result') {
      $this->skipped++;
      $reason = "Skipping import for quiz type 'webinar_result' (run txc-import:webinar-results)";
      $this->recordSkipReason($reason);
      $this->printRowStatus('skipped', $reason);
      $this->incrementTypeStat($typeKey, 'skipped');
      $this->logMissingQuizType($typeKey, $typeLabel ?? '');
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Allow subclasses to override base directories / metadata.
   */
  protected function getImportDirectory(): string {
    return $this->importDirectory;
  }

  protected function getSkippedLogsDirectory(): string {
    return $this->skippedLogsDirectory;
  }

  protected function getImportType(): string {
    return $this->importType;
  }

  protected function getMissingQuizzesPath(): string {
    return $this->getSkippedLogsDirectory() . 'missing-quizes.csv';
  }

  protected function getMissingUsersPath(): string {
    return $this->getSkippedLogsDirectory() . 'missing_users.csv';
  }

  protected function getMissingQuizTypesPath(): string {
    return $this->getSkippedLogsDirectory() . 'missing_quiz_types.csv';
  }

  protected function getSkipSummaryPath(): string {
    return $this->getSkippedLogsDirectory() . 'skip_summary.csv';
  }

  protected function getCsvHeaders(): array {
    return $this->csvHeaders;
  }

  protected function getImportFilePattern(): string {
    return $this->filePattern;
  }

  protected function allowMissingQuizEntities(): bool {
    return !empty($this->createMissingQuizzesFromOption);
  }

  protected function shouldCreateMissingQuizEntities(): bool {
    return !empty($this->createMissingQuizzesFromOption);
  }

  protected function createPlaceholderQuizEntity($oldQuizId, ?string $quizTitle, string $typeKey): ?RevisionableInterface {
    if (!$oldQuizId) {
      return NULL;
    }

    $quizTypeStorage = \Drupal::entityTypeManager()->getStorage('quiz_type');
    $quizTypes = $quizTypeStorage->loadMultiple();
    if (empty($quizTypes)) {
      $this->logger()->error('Cannot create placeholder quiz for legacy ID @old: no quiz bundles are available.', ['@old' => $oldQuizId]);
      return NULL;
    }

    $bundle = array_key_exists('quiz', $quizTypes) ? 'quiz' : (string) array_key_first($quizTypes);
    $label = $quizTitle ?: "D7_missing_quiz_import_holder_{$oldQuizId}";

    $quiz = Quiz::create([
      'type' => $bundle,
      'title' => $label,
    ]);
    $quiz->setUnpublished();
    if ($quiz->hasField('status')) {
      $quiz->set('status', 0);
    }
    if ($quiz->hasField('field_old_website_content_id')) {
      $quiz->set('field_old_website_content_id', $oldQuizId);
    }
    $quiz->save();

    return $quiz;
  }

  protected function createMissingUsers(): bool {
    return FALSE;
  }

  protected function allowMissingStartTime(): bool {
    return TRUE;
  }

  protected function getMissingDataLogPath(): string {
    return $this->getSkippedLogsDirectory() . 'skipped-missing-data.csv';
  }

  /**
   * Normalize a raw CSV row into an associative array using configured headers.
   */
  protected function normalizeCsvRow(array $row): ?array {
    $headers = $this->getCsvHeaders();
    if (count($row) < count($headers)) {
      $row = array_pad($row, count($headers), '');
    }
    return array_combine($headers, array_slice($row, 0, count($headers))) ?: NULL;
  }

  /**
   * Whether the importer should skip results when the referenced user is missing.
   */
  protected function allowMissingUserEntities(): bool {
    return FALSE;
  }

  /**
   * Whether a completion timestamp is mandatory for the current importer.
   */
  protected function requireCompletionTime(): bool {
    return FALSE;
  }

  /**
   * Whether we should attempt to reuse the original D7 result IDs.
   */
  protected function shouldPreserveLegacyResultIds(): bool {
    return FALSE;
  }

  /**
   * Whether attendance/score rules should be enforced (webinar imports only).
   */
  protected function enforceAttendanceScoreRules(): bool {
    return FALSE;
  }

  /**
   * Whether missing quiz entities should be auto-created during import.
   */
  protected bool $createMissingQuizzesFromOption = FALSE;


  /**
   * Import quiz results from CSV files.
   *
   * @command txc-import:quiz-results
   * @alias txc-import-quiz-results
   * @option no-update Prevent updating existing records.
   * @option force-update Force update existing records even if no changes are detected.
   * @option continue Resume the import process from the last processed record.
   * @option check-quizes Just check quizzes referenced in CSVs and log their admin links.
   * @option skip-report Only gather skip statistics without importing data.
   * @option create-missing-quizzes Create placeholder quiz entities when referenced quizzes are missing.
   */
  public function importQuizResults(array $options = ['no-update' => FALSE, 'force-update' => FALSE, 'continue' => FALSE, 'check-quizes' => FALSE, 'skip-report' => FALSE, 'clean-orphans-only' => FALSE, 'create-missing-quizzes' => FALSE]) {
    $this->webinarOnly = FALSE;
    $this->allowWebinar = FALSE;
    return $this->executeQuizImport($options);
  }

  /**
   * Shared implementation for quiz-result style imports.
   */
  protected function executeQuizImport(array $options) {
    $this->consoleOutput = new ConsoleOutput();
    $output = $this->consoleOutput;
    $this->createMissingQuizzesFromOption = !empty($options['create-missing-quizzes']);

    $this->overallProgressBar = NULL;
    $this->activeProgressBar = NULL;
    $this->currentStatusText = '';
    $this->typeStats = [];
    $this->messageSection = $output->section();
    $this->overallSection = $output->section();
    $this->fileSection = $output->section();

    if ($this->messageSection instanceof ConsoleSectionOutput) {
      $this->messageSection->overwrite('');
    }

    $checkQuizzes = $options['check-quizes'] ?? FALSE;
    $checkConflicts = !empty($options['check-conflicts']);

    $importDirectory = $this->getImportDirectory();
    $this->io()->writeln(sprintf('<info>Processing %s from directory: %s</info>', $this->formatResultLabel(TRUE), $importDirectory));

    $this->skipReasons = [];
    $this->skipReportMode = !empty($options['skip-report']) || $checkConflicts;
    $this->startTime = microtime(TRUE);
    $this->userExistenceCache = [];
    $this->quizIdCache = [];
    $this->quizRevisionCache = [];
    $this->existingResults = [];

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
    if (!$this->skipReportMode) {
      $this->ensureQuizRevisionsExist();
      $this->ensureD7QuizResultField();
      $this->ensureQuizIdField();

      if ($this->cleanupOrphanD7IdFields()) {
        $this->deleteOrphanQuizResultFieldRows();
        if (!empty($options['clean-orphans-only'])) {
          return;
        }
      }

      // Remove orphaned quiz_result records only after confirmation.
      $connection = \Drupal::database();
      $this->io()->writeln('<comment>Checking for orphaned ' . $this->formatResultLabel(TRUE) . '...</comment>');
      $typeFilter = $this->getResultTypeFilter();
      $sampleQuery = "
        SELECT qr.result_id, qr.qid
        FROM {quiz_result} qr
        LEFT JOIN {quiz} q ON q.qid = qr.qid
        WHERE q.qid IS NULL
      ";
      $deleteQuery = "
        DELETE qr
        FROM {quiz_result} qr
        LEFT JOIN {quiz} q ON q.qid = qr.qid
        WHERE q.qid IS NULL
      ";
      $queryArgs = [];
      if ($typeFilter !== NULL) {
        $sampleQuery .= " AND qr.type = :type_filter";
        $deleteQuery .= " AND qr.type = :type_filter";
        $queryArgs[':type_filter'] = $typeFilter;
      }
      $sampleQuery .= " LIMIT 10";

      $orphanSample = $connection->query($sampleQuery, $queryArgs)->fetchAll();
      if (!empty($orphanSample)) {
        $sampleIds = array_map(static function ($row) {
          return $row->result_id;
        }, $orphanSample);
        $sampleList = implode(', ', $sampleIds);
        $suffix = count($orphanSample) === 10 ? '...' : '';
        $this->io()->writeln("<comment>Detected orphaned {$this->getResultMachineLabel()} rows (sample IDs: {$sampleList}{$suffix}).</comment>");
        $confirm = $this->io()->confirm('Delete all orphaned ' . $this->getResultMachineLabel() . ' rows now? This may take a while.');
        if ($confirm) {
          $connection->query($deleteQuery, $queryArgs);
          \Drupal::logger('txc_csv_imports')->notice('Deleted orphaned ' . $this->getResultMachineLabel() . ' records.');
        }
        else {
          \Drupal::logger('txc_csv_imports')->notice('Skipped deleting orphaned ' . $this->getResultMachineLabel() . ' records.');
        }
      }
      else {
        $this->io()->writeln('<comment>No orphaned ' . $this->getResultMachineLabel() . ' rows detected.</comment>');
      }

      $this->io()->writeln('<comment>Normalizing ' . $this->getResultMachineLabel() . ' user references...</comment>');
      \Drupal::database()->update('quiz_result')
        ->fields(['uid' => 1])
        ->condition('uid', NULL, 'IS NULL')
        ->execute();
      \Drupal::database()->query("
        UPDATE {quiz_result} qr
        LEFT JOIN {users_field_data} u ON qr.uid = u.uid
        SET qr.uid = 1
        WHERE qr.uid IS NOT NULL AND u.uid IS NULL
      ");
      $this->io()->writeln('<comment>Finished normalizing ' . $this->getResultMachineLabel() . ' user references.</comment>');
      $this->io()->writeln('');
    }

    // Cache all available quiz types.
    $this->availableQuizTypes = array_keys(\Drupal::entityTypeManager()->getStorage('quiz_result_type')->loadMultiple());

    if (!$this->skipReportMode) {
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
        $required_fields = [
          'csv_file' => ['type' => 'varchar', 'length' => 255, 'not null' => TRUE],
          'import_type' => ['type' => 'varchar', 'length' => 64, 'not null' => TRUE],
          'profile_id' => ['type' => 'varchar', 'length' => 255, 'not null' => TRUE],
        ];

        foreach ($required_fields as $field_name => $spec) {
          if (!$schema->fieldExists('txc_import_progress', $field_name) && is_array($spec)) {
            try {
              $schema->addField('txc_import_progress', $field_name, $spec);
              \Drupal::logger('txc_csv_imports')->notice("Added missing column '$field_name' to table 'txc_import_progress'.");
            } catch (\Exception $e) {
              \Drupal::logger('txc_csv_imports')->error("Could not add column '$field_name': " . $e->getMessage());
            }
          }
        }
      }
    }

    if ($this->skipReportMode && empty($options['no-update'])) {
      $this->existingResults = [];
    }
    else {
      $this->ensureExistingResultsMap();
    }

    $continue = $options['continue'];
    $lastProcessed = NULL;
    $lastFile = NULL;

    // Ensure directories we depend on exist.
    if (!$this->ensureDirectoryExists($importDirectory)) {
      $output->writeln("<error>Unable to prepare import directory: {$importDirectory}</error>");
      return;
    }

    $skippedLogsDir = $this->getSkippedLogsDirectory();
    if (!$this->ensureDirectoryExists($skippedLogsDir)) {
      $output->writeln("<error>Unable to prepare skipped logs directory: {$skippedLogsDir}</error>");
      return;
    }

    $validationErrorsDir = DRUPAL_ROOT . '/../D7_exports/quiz_results_import_validation_errors/';
    $this->ensureDirectoryExists($validationErrorsDir);

    // Delete missing users/quizzes logs if not continuing (fresh start)
    if (!$continue) {
      if (file_exists($this->getMissingUsersPath())) {
        unlink($this->getMissingUsersPath());
      }
      if (file_exists($this->getMissingQuizzesPath())) {
        unlink($this->getMissingQuizzesPath());
      }
      if (file_exists($this->getMissingQuizTypesPath())) {
        unlink($this->getMissingQuizTypesPath());
      }
      if (file_exists($this->getSkipSummaryPath())) {
        unlink($this->getSkipSummaryPath());
      }
      if (is_dir($validationErrorsDir)) {
        foreach (glob(rtrim($validationErrorsDir, '\/\\') . '/*.csv') as $errorFile) {
          unlink($errorFile);
        }
      }
    }

    // Manage skipped log files before processing CSVs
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

    $schema = \Drupal::database()->schema();

    if ($continue && $schema->tableExists('txc_import_progress')) {
      $query = \Drupal::database()->select('txc_import_progress', 'p')
        ->fields('p', ['csv_file', 'import_type', 'profile_id'])
        ->condition('id', 1)
        ->execute();

      $result = $query->fetchAssoc();

      if (!empty($result)) {
        // Optionally check import_type
        if ($result['import_type'] === $this->getImportType()) {
          $lastFile = $result['csv_file'];
          $lastProcessed = $result['profile_id'];
          $output->writeln("\n<info> --> Continuing from last file: {$lastFile}</info>");
          $output->writeln("<info> --> Continuing from last profile ID: {$lastProcessed}</info>\n");
        }
      }
    }
    elseif ($continue && !$schema->tableExists('txc_import_progress')) {
      $output->writeln('<comment>Progress table not found; skipping resume logic.</comment>');
    }

    if (function_exists('pcntl_signal')) {
      if (function_exists('pcntl_async_signals')) {
        pcntl_async_signals(TRUE);
      }
      pcntl_signal(SIGINT, [$this, 'requestStop']);
      pcntl_signal(SIGTERM, [$this, 'requestStop']);
    }

    $errorRecords = $this->loadErrorRecords($validationErrorsDir);

    $noUpdate = $options['no-update'];
    $forceUpdate = $options['force-update'];

    // Get all CSV files
    $files = glob($importDirectory . $this->getImportFilePattern());
    sort($files, SORT_NATURAL);

    // Check for just checking quizzes referenced in the CSVs.
    if ($checkQuizzes) {
      $missingQuizzes = [];
      foreach ($files as $file) {
        $output->writeln("<info>Checking quizzes in file: " . basename($file) . "</info>");
        $handle = fopen($file, "r");
        if ($handle !== FALSE) {
          fgetcsv($handle, 0, ";"); // Skip header
          while (($row = fgetcsv($handle, 0, ";")) !== FALSE) {
            $data = $this->normalizeCsvRow($row);
            if (empty($data)) {
              continue;
            }
            $oldQuizId = $data['quiz_id'] ?? NULL;
            if ($oldQuizId) {
              $matches = \Drupal::entityTypeManager()
                ->getStorage('quiz')
                ->loadByProperties(['field_old_website_content_id' => $oldQuizId]);
              if (!empty($matches)) {
                continue;
              }
              $missingQuizzes[$oldQuizId] = TRUE;
            }
          }
          fclose($handle);
        }
      }
      $missingPath = $this->getSkippedLogsDirectory() . 'missing_quizes_report.csv';
      $this->ensureDirectoryExists($this->getSkippedLogsDirectory());
      $handle = fopen($missingPath, 'w');
      if ($handle !== FALSE) {
        fputcsv($handle, ['old_quiz_id']);
        foreach (array_keys($missingQuizzes) as $oldQuizId) {
          fputcsv($handle, [$oldQuizId]);
        }
        fclose($handle);
        $output->writeln("<comment>Missing quiz report written to {$missingPath}</comment>");
      }
      else {
        $output->writeln('<comment>Unable to write missing quiz report.</comment>');
      }
      return;
    }

    if ($checkConflicts) {
      $this->checkImportConflicts($files);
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

    $overallOutput = $this->overallSection instanceof ConsoleSectionOutput ? $this->overallSection : $output;
    $this->overallProgressBar = new ProgressBar($overallOutput, $totalFiles);
    $this->overallProgressBar->setFormat("Overall Progress [%bar%] %percent%% (%current%/%max%)");
    $this->overallProgressBar->start();

    foreach ($files as $file) {
      if ($this->stopRequested) {
        break;
      }

      if ($continue && $skipFile && basename($file) !== basename($lastFile)) {
        // $this->printRowStatus('info', "Skipping file: " . basename($file) . " (resuming from " . basename($lastFile) . ")");
        if ($this->overallProgressBar instanceof ProgressBar) {
          $this->overallProgressBar->advance();
        }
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

      if ($this->stopRequested) {
        break;
      }

      // ✅ Print filename before progress bar updates
      $this->printRowStatus('info', 'Processing file: ' . basename($file));

      // ✅ Create per-file progress bar
      $totalRows = $this->countCsvRows($file);
      if ($this->fileSection instanceof ConsoleSectionOutput) {
        $this->fileSection->clear(1);
      }
      $fileOutput = $this->fileSection instanceof ConsoleSectionOutput ? $this->fileSection : $output;
      $fileProgress = new ProgressBar($fileOutput, $totalRows);
      // $fileProgress->setFormat("\033[FProcessing File [%bar%] %percent%% (%current%/%max%) \n");
      $fileProgress->setFormat("Processing File [%bar%] %percent%% (%current%/%max%) %message%");
      $fileProgress->start();

      $previousProgressBar = $this->activeProgressBar;
      $this->activeProgressBar = $fileProgress;

      // ✅ Use the correct function instead of duplicating logic
      $this->processCsvFile($file, $errorRecords, $fileProgress, $noUpdate, $forceUpdate, $continue, $lastProcessed);

      if ($this->stopRequested) {
        $this->activeProgressBar = $previousProgressBar;
        break;
      }

      // ✅ Move the cursor to the start of the previous line to avoid extra spacing
      if ($this->overallProgressBar instanceof ProgressBar) {
        $this->overallProgressBar->advance();
      }

      $this->activeProgressBar = $previousProgressBar;
    }

    if ($this->overallProgressBar instanceof ProgressBar) {
      $this->overallProgressBar->finish();
      $this->overallProgressBar = NULL;
    }

    if ($this->fileSection instanceof ConsoleSectionOutput) {
      $this->fileSection->clear(1);
    }

    $this->writeSkipSummary();

    $endTime = microtime(TRUE);
    $this->renderTimingSummary($output, $endTime);

    if ($this->stopRequested) {
      $output->writeln("\n<comment>Import halted by user request. Progress saved.</comment>");
      return;
    }

    if ($this->skipReportMode) {
      $output->writeln("\n<info>Skip report complete.</info>");
      $this->printFinalStatistics($output);
      $this->printTypeBreakdown($output);
      $this->printSkipBreakdown($output);
      if (!empty($this->skipReasons)) {
        $output->writeln("Summary saved to: {$this->getSkipSummaryPath()}");
      }
      return;
    }

    $output->writeln("\n<info>All files processed.</info>");

    // Print final statistics
    $output->writeln("\n<info>Quiz Results Import Summary:</info>");
    $this->printFinalStatistics($output);
    $this->printTypeBreakdown($output);
    $this->printSkipBreakdown($output);
    $this->printCreatedUserSummary($output);
  }

  /**
   * Whether to remove orphaned quiz_result field rows before import.
   */
  protected function cleanupOrphanD7IdFields(): bool {
    return FALSE;
  }

  /**
   * Remove orphaned quiz_result field rows across all quiz_result__* tables.
   */
  protected function deleteOrphanQuizResultFieldRows(): void {
    $connection = \Drupal::database();
    $schema = $connection->schema();
    $tables = $schema->findTables('quiz_result__%');

    if (empty($tables)) {
      return;
    }

    $totalOrphans = 0;
    $samples = [];
    $counts = [];

    foreach ($tables as $table) {
      if (!$schema->fieldExists($table, 'entity_id')) {
        continue;
      }
      $count = (int) $connection->query(
        "SELECT COUNT(*) FROM {$table} t LEFT JOIN {quiz_result} qr ON qr.result_id = t.entity_id WHERE qr.result_id IS NULL"
      )->fetchField();
      if ($count > 0) {
        $counts[$table] = $count;
        $totalOrphans += $count;
        $sample = $connection->query(
          "SELECT t.entity_id FROM {$table} t LEFT JOIN {quiz_result} qr ON qr.result_id = t.entity_id WHERE qr.result_id IS NULL LIMIT 5"
        )->fetchCol();
        if (!empty($sample)) {
          $samples[$table] = $sample;
        }
      }
    }

    if ($totalOrphans === 0) {
      $this->io()->writeln('<comment>No orphaned quiz_result field rows detected.</comment>');
      return;
    }

    $this->io()->writeln("<comment>Detected {$totalOrphans} orphaned quiz_result field rows across quiz_result__* tables.</comment>");
    foreach ($samples as $table => $ids) {
      $this->io()->writeln("<comment>Sample {$table} entity IDs: " . implode(', ', $ids) . "...</comment>");
    }

    $confirm = $this->io()->confirm('Delete orphaned quiz_result field rows (all quiz_result__* tables) now?');
    if (!$confirm) {
      \Drupal::logger('txc_csv_imports')->notice('Skipped deleting orphaned quiz_result field rows.');
      return;
    }

    foreach ($tables as $table) {
      if (!$schema->fieldExists($table, 'entity_id')) {
        continue;
      }
      $connection->query(
        "DELETE t FROM {$table} t LEFT JOIN {quiz_result} qr ON qr.result_id = t.entity_id WHERE qr.result_id IS NULL"
      );
    }
    $this->io()->writeln('<comment>Deleted orphaned quiz_result field rows per table:</comment>');
    foreach ($counts as $table => $count) {
      $this->io()->writeln("<comment> - {$table}: {$count}</comment>");
    }
    $this->io()->writeln("<comment>Total deleted: {$totalOrphans}</comment>");
    \Drupal::logger('txc_csv_imports')->notice('Deleted orphaned quiz_result field rows.');
  }

  /**
   * Report D7 IDs in CSVs that are already mapped to other quiz_result types.
   */
  protected function checkImportConflicts(array $files): void {
    $expectedType = $this->getExpectedResultTypeKey();
    if (empty($expectedType)) {
      $this->io()->writeln('<error>Conflict check is not configured for this importer.</error>');
      return;
    }

    if (empty($files)) {
      $this->io()->writeln('<error>No CSV files found in directory.</error>');
      return;
    }

    $this->io()->writeln('<comment>Scanning CSV files for D7 result IDs...</comment>');
    $csvIds = [];
    $csvRowsById = [];
    foreach ($files as $file) {
      $handle = fopen($file, 'r');
      if ($handle === FALSE) {
        $this->io()->writeln('<error>Unable to read file: ' . basename($file) . '</error>');
        continue;
      }
      fgetcsv($handle, 0, ';'); // Skip header
      while (($row = fgetcsv($handle, 0, ';')) !== FALSE) {
        $data = $this->normalizeCsvRow($row);
        if (empty($data)) {
          continue;
        }
        $id = $data['result_id'] ?? NULL;
        if ($id !== NULL && $id !== '') {
          $key = (string) $id;
          $csvIds[$key] = TRUE;
          if (!isset($csvRowsById[$key])) {
            $csvRowsById[$key] = $data;
          }
        }
      }
      fclose($handle);
    }

    if (empty($csvIds)) {
      $this->io()->writeln('<comment>No result IDs found in CSV files.</comment>');
      return;
    }

    $this->io()->writeln('<comment>Checking for existing records with non-' . $expectedType . ' types...</comment>');
    $conflictsByType = [];
    $conflictRows = [];
    $missingCount = 0;
    $missingRows = [];
    $totalIds = count($csvIds);
    $idList = array_keys($csvIds);
    $chunkSize = 1000;

    for ($offset = 0; $offset < $totalIds; $offset += $chunkSize) {
      $chunk = array_slice($idList, $offset, $chunkSize);
      if (empty($chunk)) {
        continue;
      }

      $found = [];
      $query = $this->database->select('quiz_result__field_d7_quiz_result_id', 'fd7');
      $query->fields('fd7', ['entity_id', 'field_d7_quiz_result_id_value']);
      $query->join('quiz_result', 'qr', 'qr.result_id = fd7.entity_id');
      $query->fields('qr', ['type']);
      $query->condition('fd7.field_d7_quiz_result_id_value', $chunk, 'IN');
      $query = $query->execute();

      foreach ($query as $row) {
        $d7Id = (string) $row->field_d7_quiz_result_id_value;
        $found[$d7Id] = TRUE;
        if ($row->type !== $expectedType) {
          $conflictsByType[$row->type] = ($conflictsByType[$row->type] ?? 0) + 1;
          $conflictRows[] = [$d7Id, (string) $row->type, (string) $row->entity_id];
        }
      }

      $missingIds = array_diff($chunk, array_keys($found));
      if (!empty($missingIds)) {
        $missingCount += count($missingIds);
        foreach ($missingIds as $missingId) {
          $missingRows[] = [(string) $missingId];
        }
      }
    }

    $conflictCount = array_sum($conflictsByType);
    $this->io()->writeln('');
    $this->io()->writeln("<info>Conflict Check Summary</info>");
    $this->io()->writeln("Total D7 IDs in CSVs: {$totalIds}");
    $this->io()->writeln("Missing in DB: {$missingCount}");
    $this->io()->writeln("Conflicts (non-{$expectedType}): {$conflictCount}");
    if (!empty($conflictsByType)) {
      $this->io()->writeln('By type:');
      foreach ($conflictsByType as $type => $count) {
        $this->io()->writeln(" - {$type}: {$count}");
      }
    }

    if (!empty($conflictRows)) {
      $logPath = $this->getSkippedLogsDirectory() . 'import_conflicts.csv';
      $this->ensureDirectoryExists($this->getSkippedLogsDirectory());
      $handle = fopen($logPath, 'w');
      if ($handle !== FALSE) {
        fputcsv($handle, ['d7_result_id', 'existing_type', 'entity_id']);
        foreach ($conflictRows as $row) {
          fputcsv($handle, $row);
        }
        fclose($handle);
        $this->io()->writeln("<comment>Wrote conflicts to {$logPath}</comment>");
      }
      else {
        $this->io()->writeln('<comment>Unable to write conflicts log.</comment>');
      }
    }

    if (!empty($missingRows)) {
      $missingPath = $this->getSkippedLogsDirectory() . 'missing_d7_ids.csv';
      $this->ensureDirectoryExists($this->getSkippedLogsDirectory());
      $handle = fopen($missingPath, 'w');
      if ($handle !== FALSE) {
        fputcsv($handle, ['d7_result_id', 'reason']);
        foreach ($missingRows as $row) {
          $d7Id = $row[0] ?? '';
          $data = $d7Id !== '' && isset($csvRowsById[$d7Id]) ? $csvRowsById[$d7Id] : [];
          $reason = $this->determineMissingIdReason($data);
          fputcsv($handle, [$d7Id, $reason]);
        }
        fclose($handle);
        $this->io()->writeln("<comment>Wrote missing IDs to {$missingPath}</comment>");
      }
      else {
        $this->io()->writeln('<comment>Unable to write missing IDs log.</comment>');
      }
    }
  }

  /**
   * Infer a skip reason for a missing D7 ID based on CSV data and rules.
   */
  protected function determineMissingIdReason(array $data): string {
    if (empty($data)) {
      return 'Row not found in CSV data.';
    }

    $expectedType = $this->getExpectedResultTypeKey();
    $typeKey = $data['type'] ?? NULL;
    $typeLabel = $data['type_label'] ?? NULL;

    if ($typeKey === 'legacy_result') {
      $typeKey = 'quiz_result';
    }

    if (!$typeKey) {
      return 'Missing quiz type key.';
    }

    if ($expectedType && $typeKey !== $expectedType) {
      $label = $typeLabel ?: $typeKey;
      return "Skipping quiz type '{$label}' (expected {$expectedType}).";
    }

    if (!empty($this->availableQuizTypes) && !in_array($typeKey, $this->availableQuizTypes, TRUE)) {
      return "Quiz type '{$typeKey}' does not exist.";
    }

    $scoreRaw = $data['score'] ?? NULL;
    $score = is_numeric($scoreRaw) ? (int) round($scoreRaw) : NULL;
    if ($score === NULL) {
      return 'Missing required quiz_result data (score).';
    }

    $timeStart = $this->parseTimestamp($data['time_start'] ?? NULL);
    if ($timeStart === NULL && !$this->allowMissingStartTime()) {
      return 'Missing required quiz_result data (time_start).';
    }

    $timeEnd = $this->parseTimestamp($data['time_end'] ?? NULL);
    if ($timeEnd === NULL && $this->requireCompletionTime()) {
      return 'Skipped result because completion date is missing.';
    }

    $oldQuizId = $data['quiz_id'] ?? NULL;
    $quizId = $this->getQuizIdForOldId($oldQuizId);
    if ($quizId && !$this->quizHasRevisions($quizId)) {
      return "No quiz revisions found for quiz ID {$quizId} (old ID {$oldQuizId}).";
    }

    return 'No skip reason detected.';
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
    $skippedLogPath = $this->getSkippedLogsDirectory() . $fileName;

    if (!$this->skipReportMode || !empty($this->existingResults)) {
      // Map already prepared when needed.
    }
    else {
      $this->ensureExistingResultsMap();
    }

    // Skip header row.
    fgetcsv($handle, 0, ";");

    $skipRows = ($continue && $lastProcessed !== NULL);
    $counter = 0; // Initialize counter
    $lastProcessedIdLocal = $lastProcessed;

    while (($row = fgetcsv($handle, 0, ";")) !== FALSE) {
      if ($this->stopRequested) {
        break;
      }

      if (function_exists('pcntl_signal_dispatch')) {
        pcntl_signal_dispatch();
        if ($this->stopRequested) {
          break;
        }
      }

      $data = $this->normalizeCsvRow($row);
      if (empty($data)) {
        $fileProgress->advance();
        continue;
      }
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
          $this->saveProgressState($filepath, $profileId);
        }
      }
      // Pass full row data including result_id, plus skippedLogPath
      $this->processRow($data + [
        'type_key' => $typeKey,
        'type_label' => $typeLabel,
        'source_file' => basename($filepath),
      ], $errorRecords, $noUpdate, $forceUpdate, $skippedLogPath);
      if ($profileId) {
        $lastProcessedIdLocal = $profileId;
      }
      $fileProgress->advance();

      if ($this->stopRequested) {
        if ($lastProcessedIdLocal) {
          $this->saveProgressState($filepath, $lastProcessedIdLocal);
        }
        break;
      }
    }

    fclose($handle);

    if ($this->stopRequested && $lastProcessedIdLocal) {
      $this->saveProgressState($filepath, $lastProcessedIdLocal);
    }
  }

  /**
   * Load all existing quiz result mappings keyed by legacy D7 result ID.
   */
  private function ensureExistingResultsMap() {
    if (!empty($this->existingResults)) {
      return;
    }

    $this->io()->writeln('<comment>Indexing existing ' . $this->getResultMachineLabel() . ' records for fast lookups...</comment>');
    $connection = \Drupal::database();
    $schema = $connection->schema();
    $existing = [];
    $indexedCount = 0;
    $total = 0;
    $progressStarted = FALSE;

    if ($schema->tableExists('quiz_result__field_d7_quiz_result_id')) {
      $total = (int) $connection->select('quiz_result__field_d7_quiz_result_id')
        ->countQuery()
        ->execute()
        ->fetchField();
      if ($total > 0) {
        $this->io()->progressStart($total);
        $progressStarted = TRUE;
      }
      $query = $connection->select('quiz_result__field_d7_quiz_result_id', 'fd7')
        ->fields('fd7', ['entity_id', 'field_d7_quiz_result_id_value'])
        ->execute();
      foreach ($query as $row) {
        if (!$row) {
          continue;
        }
        $d7Id = isset($row->field_d7_quiz_result_id_value) ? (int) $row->field_d7_quiz_result_id_value : NULL;
        $entityId = isset($row->entity_id) ? (int) $row->entity_id : NULL;
        if ($d7Id !== NULL && $entityId !== NULL) {
          $existing[$d7Id] = $entityId;
        }
        $indexedCount++;
        if ($progressStarted) {
          $this->io()->progressAdvance();
        }
      }
    }
    else {
      $total = (int) $connection->select('quiz_result')
        ->countQuery()
        ->execute()
        ->fetchField();
      if ($total > 0) {
        $this->io()->progressStart($total);
        $progressStarted = TRUE;
      }
      $query = $connection->select('quiz_result', 'qr')
        ->fields('qr', ['result_id'])
        ->execute();
      foreach ($query as $value) {
        if (!isset($value->result_id)) {
          continue;
        }
        $id = (int) $value->result_id;
        $existing[$id] = $id;
        $indexedCount++;
        if ($progressStarted) {
          $this->io()->progressAdvance();
        }
      }
    }

    if ($progressStarted) {
      $this->io()->progressFinish();
    }
    $this->existingResults = $existing;
    $this->io()->writeln('<comment>Finished indexing existing ' . $this->getResultMachineLabel() . ' records (' . $indexedCount . ' entries).</comment>');
    $this->io()->writeln('');
  }

  /**
   * Persist import progress for resume support.
   */
  private function saveProgressState($csvFile, $profileId) {
    if ($this->skipReportMode) {
      return;
    }

    if (empty($csvFile) || $profileId === NULL || $profileId === '') {
      return;
    }

    \Drupal::database()->merge('txc_import_progress')
      ->key(['id' => 1])
      ->fields([
        'csv_file' => $csvFile,
        'import_type' => $this->getImportType(),
        'profile_id' => $profileId,
      ])
      ->execute();
  }

  /**
   * Signal handler to request a graceful stop.
   */
  public function requestStop($signal) {
    if ($this->stopRequested) {
      return;
    }

    $this->stopRequested = TRUE;
    \Drupal::logger('txc_csv_imports')->notice($this->formatResultLabel(TRUE, TRUE) . " import received signal {$signal}; stopping gracefully.");

    if ($this->consoleOutput instanceof ConsoleOutput) {
      $this->consoleOutput->writeln("\n<comment>Signal {$signal} received. Finishing current record before stopping...</comment>");
    }
  }

  /**
   * Track the reason for a skipped record.
   */
  private function recordSkipReason($reason) {
    if (!is_string($reason) || trim($reason) === '') {
      $reason = 'Unspecified reason';
    }
    $reason = trim($reason);

    if (!isset($this->skipReasons[$reason])) {
      $this->skipReasons[$reason] = 0;
    }
    $this->skipReasons[$reason]++;
  }

  private function incrementTypeStat($typeKey, string $category) {
    if (!is_string($typeKey) || $typeKey === '') {
      return;
    }

    if (!isset($this->typeStats[$typeKey])) {
      $this->typeStats[$typeKey] = [
        'new' => 0,
        'updated' => 0,
        'skipped' => 0,
      ];
    }

    if (!isset($this->typeStats[$typeKey][$category])) {
      $this->typeStats[$typeKey][$category] = 0;
    }

    $this->typeStats[$typeKey][$category]++;
  }

  /**
   * Persist skip summary to disk.
  */
  private function writeSkipSummary() {
    if (empty($this->skipReasons)) {
      if (file_exists($this->getSkipSummaryPath())) {
        unlink($this->getSkipSummaryPath());
      }
      return;
    }

    $dir = dirname($this->getSkipSummaryPath());
    if (!is_dir($dir)) {
      mkdir($dir, 0775, TRUE);
    }

    $handle = fopen($this->getSkipSummaryPath(), 'w');
    if ($handle === FALSE) {
      \Drupal::logger('txc_csv_imports')->warning('Unable to write skip summary CSV.');
      return;
    }

    fputcsv($handle, ['Reason', 'Count'], ';');
    foreach ($this->skipReasons as $reason => $count) {
      fputcsv($handle, [$reason, $count], ';');
    }
    fclose($handle);
  }

  /**
   * Render execution timing details to the console.
   */
  private function renderTimingSummary(ConsoleOutput $output, $endTimestamp) {
    if (empty($this->startTime)) {
      return;
    }

    $start = $this->formatTimestamp($this->startTime);
    $end = $this->formatTimestamp($endTimestamp);
    $duration = $this->formatDuration($endTimestamp - $this->startTime);

    $output->writeln("Started: {$start}");
    $output->writeln("Finished: {$end}");
    $output->writeln("Duration: {$duration}");
  }

  private function printFinalStatistics(ConsoleOutput $output) {
    $totalProcessed = $this->imported + $this->updated + $this->skipped;
    $combinedProcessed = $this->imported + $this->updated;
    $output->writeln("<info>✔ Total processed: {$totalProcessed}</info>");
    $output->writeln("<info>✔ New & Updated records: {$combinedProcessed}</info>");
    $output->writeln("<info>✔ New records: {$this->imported}</info>");
    $output->writeln("<info>✔ Updated records: {$this->updated}</info>");
    $output->writeln("<comment>⚠ Skipped: {$this->skipped}</comment>");
    $output->writeln("<error>❌ Errors: {$this->errors}</error>");
  }

  private function printTypeBreakdown(ConsoleOutput $output) {
    if (empty($this->typeStats)) {
      return;
    }

    $output->writeln("\nBy Result Type:");
    foreach ($this->typeStats as $typeKey => $stats) {
      $new = $stats['new'] ?? 0;
      $updated = $stats['updated'] ?? 0;
      $skipped = $stats['skipped'] ?? 0;
      $output->writeln(" - {$typeKey}: {$new} new / {$updated} updated / {$skipped} skipped");
    }
  }

  private function printSkipBreakdown(ConsoleOutput $output) {
    if (empty($this->skipReasons)) {
      $output->writeln('No skipped records detected.');
      return;
    }

    $output->writeln('\nSkip Reasons:');
    foreach ($this->skipReasons as $reason => $count) {
      $output->writeln(" - {$count} × {$reason}");
    }
  }

  private function printCreatedUserSummary(ConsoleOutput $output) {
    if (empty($this->createdUsers)) {
      return;
    }

    $count = count($this->createdUsers);
    $output->writeln("\n<info>Placeholder users created: {$count}</info>");
    if ($count <= 10) {
      $output->writeln('UIDs: ' . implode(', ', array_keys($this->createdUsers)));
    }
  }

  private function formatTimestamp($timestamp) {
    if (empty($timestamp)) {
      return 'N/A';
    }
    $date = new \DateTime('@' . (int) $timestamp);
    $date->setTimezone(new \DateTimeZone(date_default_timezone_get()));
    return $date->format('Y-m-d H:i:s');
  }

  private function formatDuration($seconds) {
    if ($seconds < 0) {
      $seconds = 0;
    }
    $seconds = (int) round($seconds);
    $hours = floor($seconds / 3600);
    $minutes = floor(($seconds % 3600) / 60);
    $remaining = $seconds % 60;
    return sprintf('%02d:%02d:%02d', $hours, $minutes, $remaining);
  }

  protected function getQuizIdForOldId($oldQuizId) {
    if (!$oldQuizId) {
      return NULL;
    }
    if (array_key_exists($oldQuizId, $this->quizIdCache)) {
      return $this->quizIdCache[$oldQuizId];
    }

    $matches = \Drupal::entityTypeManager()->getStorage('quiz')->loadByProperties(['field_old_website_content_id' => $oldQuizId]);
    $quiz = !empty($matches) ? reset($matches) : NULL;
    $quizId = $quiz ? $quiz->id() : NULL;
    $this->quizIdCache[$oldQuizId] = $quizId;
    return $quizId;
  }

  private function userExistsById($userId) {
    if (!$userId || !is_numeric($userId)) {
      return FALSE;
    }
    if (array_key_exists($userId, $this->userExistenceCache)) {
      return $this->userExistenceCache[$userId];
    }

    $exists = \Drupal::database()->select('users_field_data', 'u')
      ->fields('u', ['uid'])
      ->condition('uid', $userId)
      ->range(0, 1)
      ->execute()
      ->fetchField();
    $this->userExistenceCache[$userId] = (bool) $exists;
    return $this->userExistenceCache[$userId];
  }

  /**
   * Create a placeholder user account when required.
   */
  protected function ensureUserExists(int $userId): bool {
    if ($this->userExistsById($userId)) {
      return TRUE;
    }

    $email = "inactive-user+{$userId}@ronblank-placeholder.net"; // -- previously @amail.com (for old imported records)
    $name = "inactive-user-{$userId}@ronblank-placeholder.net";
    $password = \Drupal::service('password_generator')->generate(16);
    $placeholderTimestamp = strtotime('2025-01-02 00:00:00');

    try {
      $user = \Drupal\user\Entity\User::create([
        'uid' => $userId,
        'name' => $name,
        'mail' => $email,
        'status' => 0,
        'pass' => $password,
        'created' => $placeholderTimestamp,
        'changed' => $placeholderTimestamp,
      ]);
      $user->enforceIsNew(TRUE);
      $user->save();
      $this->userExistenceCache[$userId] = TRUE;
      return TRUE;
    }
    catch (\Exception $e) {
      \Drupal::logger('txc_csv_imports')->error("Unable to create placeholder user {$userId}: {$e->getMessage()}");
      return FALSE;
    }
  }

  private function quizHasRevisions($quizId) {
    if (!$quizId) {
      return FALSE;
    }
    if (array_key_exists($quizId, $this->quizRevisionCache)) {
      return $this->quizRevisionCache[$quizId];
    }

    $exists = \Drupal::database()->select('quiz_revision', 'qr')
      ->fields('qr', ['vid'])
      ->condition('qid', $quizId)
      ->range(0, 1)
      ->execute()
      ->fetchField();

    $this->quizRevisionCache[$quizId] = (bool) $exists;
    return $this->quizRevisionCache[$quizId];
  }

  /**
   * Processes each row of the CSV and creates quiz_result entities.
   */
  private function processRow(array $data, $errorRecords, $noUpdate, $forceUpdate, $skippedLogPath = null) {
    // Extract quiz type values first.
    $typeKey     = $data['type_key'] ?? NULL;
    $typeLabel   = $data['type_label'] ?? NULL;

    // Normalize legacy_result to quiz_result and optionally skip webinar_result entirely.
    if ($typeKey === 'legacy_result') {
      $typeKey = 'quiz_result';
    }

    if (!$this->shouldProcessQuizType($typeKey, $typeLabel)) {
      return;
    }

    $data['type_key'] = $typeKey;

    $oldQuizId = $data['quiz_id'] ?? NULL;
    $quizTitle = $data['quiz_title'] ?? '';

    $userIdRaw = $data['user_id'] ?? NULL;
    $userId = is_numeric($userIdRaw) ? (int) $userIdRaw : NULL;
    if ($userId === 0) {
      $userId = 1;
    }

    $scoreRaw = $data['score'] ?? NULL;
    $score = is_numeric($scoreRaw) ? (int) round($scoreRaw) : NULL;

    $evaluatedRaw = $this->normalizeBoolean($data['is_evaluated'] ?? NULL);

    $timeStart = $this->parseTimestamp($data['time_start'] ?? NULL);
    $timeEnd = $this->parseTimestamp($data['time_end'] ?? NULL);

    if ($timeEnd === NULL && $this->requireCompletionTime()) {
      $reason = 'Skipped result because completion date is missing.';
      $this->skipped++;
      $this->recordSkipReason($reason);
      $this->printRowStatus('skipped', $reason);
      $this->incrementTypeStat($typeKey, 'skipped');
      if (!empty($userId)) {
        $this->logMissingUser($userId, $reason);
      }
      $this->logMissingDataRow($data, $reason, ['time_end']);
      return;
    }

    $attemptRaw = $data['attempt'] ?? NULL;
    $attempt = is_numeric($attemptRaw) ? (int) $attemptRaw : NULL;

    $releasedRaw = $this->normalizeBoolean($data['released'] ?? NULL);

    $attended = $this->normalizeBoolean($data['attended'] ?? NULL);
    if ($this->enforceAttendanceScoreRules()) {
      if ($attended === NULL && $score !== NULL && $score > 0) {
        $attended = 1;
      }
      if ($attended === 0) {
        $score = 0;
      }
      if ($timeEnd === $timeStart) {
        $attended = 0;
      }
    }

    $entryTypeId = $this->normalizeIntegerValue($data['entry_type'] ?? NULL);
    $batchDate = $this->normalizeStringValue($data['batch_date'] ?? NULL);
    $groupManagerId = $this->normalizeIntegerValue($data['group_manager'] ?? NULL);
    $registrationTimeString = $this->normalizeStringValue($data['registration_time'] ?? NULL);
    $uploadedById = $this->normalizeIntegerValue($data['uploaded'] ?? NULL);
    $webinarBatchId = $this->normalizeIntegerValue($data['webinar_batch_id'] ?? NULL);
    $webinarKey = $this->normalizeStringValue($data['webinar_key'] ?? NULL);

    $d7ResultId = isset($data['result_id']) ? (int) $data['result_id'] : NULL;
    $isInvalidRaw = $this->normalizeBoolean($data['is_invalid'] ?? NULL);

    $existingEntityId = ($d7ResultId !== NULL && isset($this->existingResults[$d7ResultId])) ? (int) $this->existingResults[$d7ResultId] : NULL;
    if (!$existingEntityId && $this->shouldPreserveLegacyResultIds() && $d7ResultId !== NULL) {
      $existingEntityId = \Drupal::database()->select('quiz_result', 'qr')
        ->fields('qr', ['result_id'])
        ->condition('result_id', $d7ResultId)
        ->range(0, 1)
        ->execute()
        ->fetchField() ?: NULL;
      if ($existingEntityId) {
        $existingEntityId = (int) $existingEntityId;
        $this->existingResults[$d7ResultId] = $existingEntityId;
      }
    }

    if ($existingEntityId && $noUpdate) {
      $this->skipped++;
      $reason = "Record exists and --no-update is set.";
      $this->recordSkipReason($reason);
      $this->printRowStatus('skipped', $reason);
      $this->incrementTypeStat($typeKey, 'skipped');
      $this->logMissingUser($userId, $reason);
      return;
    }

    $existingRow = [];
    if ($existingEntityId) {
      $existingRow = $this->loadQuizResultRow($existingEntityId);
    }

    if ($score === NULL && isset($existingRow['score'])) {
      $score = (int) $existingRow['score'];
    }
    if ($score === NULL) {
      $score = 0;
    }

    if ($timeStart === NULL && isset($existingRow['time_start'])) {
      $timeStart = (int) $existingRow['time_start'];
    }

    if ($timeEnd === NULL && $this->allowMissingStartTime()) {
      $timeEnd = $timeStart;
    }

    $isInvalid = ($isInvalidRaw !== NULL) ? $isInvalidRaw : (isset($existingRow['is_invalid']) ? (int) $existingRow['is_invalid'] : 0);

    $uuid = !empty($existingRow['uuid']) ? $existingRow['uuid'] : \Drupal::service('uuid')->generate();
    $now = \Drupal::time()->getRequestTime();

    if ($attempt === NULL) {
      $attempt = isset($existingRow['attempt']) ? (int) $existingRow['attempt'] : 1;
    }

    $released = ($releasedRaw !== NULL) ? $releasedRaw : (isset($existingRow['released']) ? (int) $existingRow['released'] : 0);
    $evaluated = ($evaluatedRaw !== NULL) ? $evaluatedRaw : (isset($existingRow['is_evaluated']) ? (int) $existingRow['is_evaluated'] : 0);

    $created = $this->parseTimestamp($data['created'] ?? NULL);
    if ($created === NULL) {
      if (!empty($existingRow['created'])) {
        $created = (int) $existingRow['created'];
      }
      else {
        $created = $timeStart ?? $now;
      }
    }

    $changed = $this->parseTimestamp($data['changed'] ?? NULL);
    if ($changed === NULL) {
      if (!empty($existingRow['changed'])) {
        $changed = (int) $existingRow['changed'];
      }
      else {
        $changed = $created;
      }
    }

    // Validate required fields: quiz type key.
    if (!$typeKey) {
      $this->skipped++;
      $reason = 'Missing quiz type key';
      $this->recordSkipReason($reason);
      $this->printRowStatus('skipped', $reason);
      $this->incrementTypeStat($typeKey, 'skipped');
      $this->logMissingQuizType($typeKey, $typeLabel ?? '');
      return;
    }

    // Check if quiz type exists
    if (!in_array($typeKey, $this->availableQuizTypes)) {
      $this->skipped++;
      $reason = "Quiz type '{$typeKey}' does not exist.";
      $this->recordSkipReason($reason);
      $this->printRowStatus('skipped', $reason);
      $this->incrementTypeStat($typeKey, 'skipped');
      $this->logMissingQuizType($typeKey, $typeLabel ?? '');
      return;
    }

    // After passing quiz type checks, try to find (or create) the Quiz entity by its D7 content ID.
    $quizEntity = NULL;
    $quizId = NULL;
    $quizLoadError = NULL;

    if ($this->skipReportMode) {
      $quizId = $this->getQuizIdForOldId($oldQuizId);
      if ($quizId === NULL) {
        if ($this->allowMissingQuizEntities()) {
          $quizLoadError = "Quiz entity not found for D7 ID {$oldQuizId}";
          if ($this->shouldCreateMissingQuizEntities()) {
            $placeholderQuiz = $this->createPlaceholderQuizEntity($oldQuizId, $quizTitle, $typeKey);
            if ($placeholderQuiz instanceof RevisionableInterface) {
              $quizEntity = $placeholderQuiz;
              $quizId = $placeholderQuiz->id();
              $this->quizIdCache[$oldQuizId] = $quizId;
              $quizLoadError = NULL;
              $this->printRowStatus('info', "Created placeholder quiz {$quizId} for legacy quiz ID {$oldQuizId}.");
            }
          }
          if ($quizId === NULL) {
            $this->logMissingDataRow($data, $quizLoadError, ['quiz_id']);
          }
        }
        else {
          $this->skipped++;
          $reason = "Quiz entity not found for D7 ID {$oldQuizId}";
          $this->recordSkipReason($reason);
          $this->printRowStatus('skipped', $reason);
          $this->incrementTypeStat($typeKey, 'skipped');
          $this->logMissingQuiz($oldQuizId, $quizTitle, $typeKey);
          return;
        }
      }
    }
    else {
      try {
        $matches = \Drupal::entityTypeManager()->getStorage('quiz')->loadByProperties(['field_old_website_content_id' => $oldQuizId]);
        if (!empty($matches)) {
          $quizEntity = reset($matches);
        }
        else {
          $quizEntity = \Drupal::entityTypeManager()->getStorage('quiz')->load($oldQuizId);
        }

        if ($quizEntity instanceof \Drupal\Core\Entity\RevisionableInterface) {
          $quizId = $quizEntity->id();
        }
        else {
          if ($this->allowMissingQuizEntities()) {
            $quizLoadError = "Quiz entity not found for D7 ID {$oldQuizId}";
            $quizEntity = NULL;
            $quizId = NULL;
          }
          else {
            throw new \Exception('Quiz entity is not revisionable or missing.');
          }
        }
      }
      catch (\Exception $e) {
        if ($this->allowMissingQuizEntities()) {
          $quizLoadError = "Found quiz by old ID {$oldQuizId} but failed to load a valid revisionable quiz entity. Reason: {$e->getMessage()}";
          $quizEntity = NULL;
          $quizId = NULL;
        }
        else {
          $this->skipped++;
          $reason = "Found quiz by old ID {$oldQuizId} but failed to load a valid revisionable quiz entity. Reason: {$e->getMessage()}";
          $this->recordSkipReason($reason);
          $this->printRowStatus('skipped', $reason);
          $this->incrementTypeStat($typeKey, 'skipped');
          $this->logMissingQuiz($oldQuizId, $quizTitle, $typeKey);
          return;
        }
      }

      if (!$quizEntity && $this->allowMissingQuizEntities()) {
        if ($this->shouldCreateMissingQuizEntities()) {
          $placeholderQuiz = $this->createPlaceholderQuizEntity($oldQuizId, $quizTitle, $typeKey);
          if ($placeholderQuiz instanceof RevisionableInterface) {
            $quizEntity = $placeholderQuiz;
            $quizId = $placeholderQuiz->id();
            $this->quizIdCache[$oldQuizId] = $quizId;
            $quizLoadError = NULL;
            $this->printRowStatus('info', "Created placeholder quiz {$quizId} for legacy quiz ID {$oldQuizId}.");
          }
        }

        if (!$quizEntity) {
          $reason = $quizLoadError ?: "Quiz entity not found for D7 ID {$oldQuizId}";
          $this->logMissingDataRow($data, $reason, ['quiz_id']);
          $quizId = 0;
        }
      }
    }

    if ($userId === NULL) {
      if ($this->allowMissingUserEntities()) {
        $rawUserId = $data['user_id'] ?? 'NULL';
        $reason = "Missing user ID in source data (value: '{$rawUserId}').";
        $this->logMissingDataRow($data, $reason, ['user_id']);
        $userId = 0;
      }
      else {
        $this->skipped++;
        $rawUserId = $data['user_id'] ?? 'NULL';
        $reason = "Invalid or missing user ID. ID: '" . $rawUserId . "'";
        $this->recordSkipReason($reason);
        $this->printRowStatus('skipped', $reason);
        $this->incrementTypeStat($typeKey, 'skipped');
        $this->logMissingUser($userId, $reason);
        return;
      }
    }

    $userExists = TRUE;
    if ($this->skipReportMode) {
      $userExists = $this->userExistsById($userId);
    }
    else {
      $user_exists = \Drupal::database()->select('users_field_data', 'u')
        ->fields('u', ['uid'])
        ->condition('uid', $userId)
        ->range(0, 1)
        ->execute()
        ->fetchField();
      $userExists = (bool) $user_exists;
    }

    if (!$userExists) {
      $reason = "User ID {$userId} not found in DB.";
      if ($this->createMissingUsers() && $userId !== NULL) {
        if ($this->ensureUserExists($userId)) {
          $this->createdUsers[$userId] = TRUE;
          $this->printRowStatus('info', "Created placeholder user {$userId} for " . $this->formatResultLabel() . " {$d7ResultId}");
        }
        else {
          $this->skipped++;
          $this->recordSkipReason($reason);
          $this->printRowStatus('skipped', $reason);
          $this->incrementTypeStat($typeKey, 'skipped');
          $this->logMissingUser($userId, $reason);
          return;
        }
      }
      elseif ($this->allowMissingUserEntities()) {
        $this->logMissingUser($userId, $reason);
        $this->printRowStatus('info', "{$reason} Importing anyway.");
      }
      else {
        $this->skipped++;
        $this->recordSkipReason($reason);
        $this->printRowStatus('skipped', $reason);
        $this->incrementTypeStat($typeKey, 'skipped');
        $this->logMissingUser($userId, $reason);
        return;
      }
    }

    $missingFields = [];
    if ($userId === NULL) {
      $missingFields[] = 'user_id';
    }
    if ($quizId === NULL && !$this->allowMissingQuizEntities()) {
      $missingFields[] = 'quiz_id';
    }
    if ($score === NULL) {
      $missingFields[] = 'score';
    }
    if ($timeStart === NULL && !$this->allowMissingStartTime()) {
      $missingFields[] = 'time_start';
    }

    if (!empty($missingFields)) {
      $this->skipped++;
      $reason = 'Missing required ' . $this->getResultMachineLabel() . ' data';
      $this->recordSkipReason($reason);
      $this->printRowStatus('skipped', $reason);
      $this->incrementTypeStat($typeKey, 'skipped');
      $this->logMissingUser($userId, $reason);
      $this->logMissingDataRow($data, $reason, $missingFields);
      return;
    }

    if ($this->skipReportMode) {
      if ($quizId && !$this->quizHasRevisions($quizId)) {
        $this->skipped++;
        $reason = "No quiz revisions found for quiz ID {$quizId} (old ID {$oldQuizId})";
        $this->recordSkipReason($reason);
        $this->printRowStatus('skipped', $reason);
        $this->incrementTypeStat($typeKey, 'skipped');
        $this->logMissingQuiz($oldQuizId, $quizTitle, $typeKey);
        return;
      }
      $latestRevisionId = 0;
    }
    else {
      if ($quizEntity && $quizId) {
        $revisions = \Drupal::database()->select('quiz_revision', 'qr')
          ->fields('qr', ['vid'])
          ->condition('qid', $quizEntity->id())
          ->orderBy('vid', 'ASC')
          ->execute()
          ->fetchCol();
        if (empty($revisions)) {
          $this->skipped++;
          $reason = "No quiz revisions found for quiz ID {$quizEntity->id()} (old ID {$oldQuizId})";
          $this->recordSkipReason($reason);
          $this->printRowStatus('skipped', $reason);
          $this->incrementTypeStat($typeKey, 'skipped');
          $this->logMissingQuiz($oldQuizId, $quizTitle, $typeKey);
          return;
        }
        $latestRevisionId = end($revisions);
      }
      else {
        $latestRevisionId = 0;
      }
    }

    // Assemble base fields for quiz_result table.
    $base_fields = [
      'uuid'         => $uuid,
      'type'         => $typeKey,
      'uid'          => $userId ?? 0,
      'qid'          => $quizId ?? 0,
      'vid'          => $latestRevisionId,
      'time_start'   => $timeStart,
      'time_end'     => $timeEnd,
      'released'     => $released,
      'score'        => $score,
      'is_invalid'   => $isInvalid,
      'is_evaluated' => $evaluated,
      'attempt'      => $attempt,
      'created'      => $created,
      'changed'      => $changed,
    ];

    $fieldComparisons = [
      ['table' => 'quiz_result__field_attended', 'column' => 'field_attended_value', 'value' => $attended],
      ['table' => 'quiz_result__field_entry_type', 'column' => 'field_entry_type_target_id', 'value' => $entryTypeId],
      ['table' => 'quiz_result__field_event_attendance_batch', 'column' => 'field_event_attendance_batch_target_id', 'value' => $webinarBatchId],
      ['table' => 'quiz_result__field_event_attendance_batch_dat', 'column' => 'field_event_attendance_batch_dat_value', 'value' => $batchDate],
      ['table' => 'quiz_result__field_webinar_attendance_batch_d', 'column' => 'field_webinar_attendance_batch_d_value', 'value' => $batchDate],
      ['table' => 'quiz_result__field_group_manager', 'column' => 'field_group_manager_target_id', 'value' => $groupManagerId],
      ['table' => 'quiz_result__field_registration_time', 'column' => 'field_registration_time_value', 'value' => $registrationTimeString],
      ['table' => 'quiz_result__field_uploaded_by', 'column' => 'field_uploaded_by_target_id', 'value' => $uploadedById],
      ['table' => 'quiz_result__field_webinar_key', 'column' => 'field_webinar_key_value', 'value' => $webinarKey],
      ['table' => 'quiz_result__quiz_id', 'column' => 'quiz_id_target_id', 'value' => $quizId],
    ];

    if ($existingEntityId && !$forceUpdate) {
      $baseChanged = $this->hasBaseFieldDifferences($base_fields, $existingRow);
      $fieldChanged = $this->hasFieldDifferences($fieldComparisons, $existingEntityId);
      if (!$baseChanged && !$fieldChanged) {
        $this->printRowStatus('info', $this->formatResultLabel(FALSE, TRUE) . " {$existingEntityId} unchanged; skipping update.");
        return;
      }
    }

    if ($this->skipReportMode) {
      return;
    }

    // Step 1: Insert or update the quiz_result row (without worrying about vid yet).
    $vid = 0;

    if ($existingEntityId) {
      $resultId = $existingEntityId;
      \Drupal::database()->update('quiz_result')
        ->fields($base_fields)
        ->condition('result_id', $existingEntityId)
        ->execute();
      $status = 'updated';
      $this->updated++;
      $this->incrementTypeStat($typeKey, 'updated');
      $this->printRowStatus('updated', 'Updated ' . $this->getResultMachineLabel() . " ID {$existingEntityId} for quiz ID {$quizId} (old quiz ID {$oldQuizId})");
    } else {
      $insertFields = $base_fields;
      if ($this->shouldPreserveLegacyResultIds() && $d7ResultId !== NULL) {
        $insertFields['result_id'] = $d7ResultId;
      }
      $resultId = \Drupal::database()->insert('quiz_result')
        ->fields($insertFields)
        ->execute();
      $status = 'new';
      $this->imported++;
      $this->incrementTypeStat($typeKey, 'new');
      $this->printRowStatus('new', 'Imported ' . $this->getResultMachineLabel() . " ID {$resultId} for quiz ID {$quizId} (old quiz ID {$oldQuizId})");
      if ($d7ResultId !== NULL) {
        $this->existingResults[$d7ResultId] = $resultId;
      }
    }

    // Store the D7 quiz result ID in our custom field.
    if ($d7ResultId !== NULL && \Drupal::database()->schema()->tableExists('quiz_result__field_d7_quiz_result_id')) {
      // Delete any old value.
      \Drupal::database()->delete('quiz_result__field_d7_quiz_result_id')
        ->condition('entity_id', $resultId)
        ->execute();
      // Insert the new D7 ID.
      \Drupal::database()->insert('quiz_result__field_d7_quiz_result_id')
        ->fields([
          'bundle'                             => $typeKey,
          'deleted'                            => 0,
          'entity_id'                          => $resultId,
          'revision_id'                        => 0,
          'langcode'                           => 'en',
          'delta'                              => 0,
          'field_d7_quiz_result_id_value'      => $d7ResultId,
        ])->execute();
    }

    if (\Drupal::database()->schema()->tableExists('quiz_result__field_attended')) {
      \Drupal::database()->delete('quiz_result__field_attended')
        ->condition('entity_id', $resultId)
        ->execute();

      if ($attended !== NULL) {
        \Drupal::database()->insert('quiz_result__field_attended')
          ->fields([
            'bundle' => $typeKey,
            'deleted' => 0,
            'entity_id' => $resultId,
            'revision_id' => 0,
            'langcode' => 'en',
            'delta' => 0,
            'field_attended_value' => $attended,
          ])
          ->execute();
      }
    }

    $this->writeSingleValueField('quiz_result__field_entry_type', 'field_entry_type_target_id', $entryTypeId, $typeKey, $resultId);
    $this->writeSingleValueField('quiz_result__field_event_attendance_batch', 'field_event_attendance_batch_target_id', $webinarBatchId, $typeKey, $resultId);
    $this->writeSingleValueField('quiz_result__field_event_attendance_batch_dat', 'field_event_attendance_batch_dat_value', $batchDate, $typeKey, $resultId);
    $this->writeSingleValueField('quiz_result__field_webinar_attendance_batch_d', 'field_webinar_attendance_batch_d_value', $batchDate, $typeKey, $resultId);
    $this->writeSingleValueField('quiz_result__field_group_manager', 'field_group_manager_target_id', $groupManagerId, $typeKey, $resultId);
    $this->writeSingleValueField('quiz_result__field_registration_time', 'field_registration_time_value', $registrationTimeString, $typeKey, $resultId);
    $this->writeSingleValueField('quiz_result__field_uploaded_by', 'field_uploaded_by_target_id', $uploadedById, $typeKey, $resultId);
    $this->writeSingleValueField('quiz_result__field_webinar_key', 'field_webinar_key_value', $webinarKey, $typeKey, $resultId);

    // Insert quiz_id entity reference as a revisioned reference.
    if (\Drupal::database()->schema()->tableExists('quiz_result__quiz_id') && $quizId) {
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
   * Normalize CSV boolean-like values to 0/1 or NULL.
   */
  private function normalizeBoolean($value) {
    if ($value === NULL) {
      return NULL;
    }

    if (is_bool($value)) {
      return $value ? 1 : 0;
    }

    if (is_int($value) || is_float($value)) {
      return ((int) $value) !== 0 ? 1 : 0;
    }

    if (is_string($value)) {
      $value = trim($value);
      if ($value === '') {
        return NULL;
      }
      if (is_numeric($value)) {
        return ((int) $value) !== 0 ? 1 : 0;
      }
      $valueLower = strtolower($value);
      if (in_array($valueLower, ['yes', 'y', 'true', 't', 'on'], TRUE)) {
        return 1;
      }
      if (in_array($valueLower, ['no', 'n', 'false', 'f', 'off'], TRUE)) {
        return 0;
      }
    }

    return !empty($value) ? 1 : 0;
  }

  /**
   * Normalize a scalar value into an integer or NULL.
   */
  private function normalizeIntegerValue($value) {
    if ($value === NULL || $value === '') {
      return NULL;
    }

    if (is_int($value)) {
      return $value;
    }

    if (is_numeric($value)) {
      return (int) $value;
    }

    if (is_string($value)) {
      $value = trim($value);
      if ($value === '') {
        return NULL;
      }
      if (is_numeric($value)) {
        return (int) $value;
      }
    }

    return NULL;
  }

  /**
   * Normalize a string-ish scalar, trimming whitespace and converting blanks to NULL.
   */
  private function normalizeStringValue($value) {
    if ($value === NULL) {
      return NULL;
    }

    if (is_scalar($value)) {
      $value = trim((string) $value);
      return $value === '' ? NULL : $value;
    }

    return NULL;
  }

  /**
   * Convert a date string or numeric value to a UNIX timestamp.
   */
  private function parseTimestamp($value) {
    if ($value === NULL) {
      return NULL;
    }

    if ($value instanceof \DateTimeInterface) {
      return $value->getTimestamp();
    }

    if (is_int($value)) {
      return $value;
    }

    if (is_numeric($value)) {
      return (int) $value;
    }

    if (is_string($value)) {
      $value = trim($value);
      if ($value === '') {
        return NULL;
      }
      if (is_numeric($value)) {
        return (int) $value;
      }
      $timestamp = strtotime($value);
      if ($timestamp !== FALSE) {
        return $timestamp;
      }
    }

    return NULL;
  }


  /**
   * Ensure a directory exists, creating it if necessary.
   */
  private function ensureDirectoryExists($directory) {
    if (empty($directory)) {
      return FALSE;
    }

    if (is_dir($directory)) {
      return TRUE;
    }

    if (@mkdir($directory, 0775, TRUE) || is_dir($directory)) {
      return TRUE;
    }

    \Drupal::logger('txc_csv_imports')->error("Failed to create directory: {$directory}");
    return FALSE;
  }

  /**
   * Load the base quiz_result row for reuse during updates.
   */
  private function loadQuizResultRow($resultId) {
    if (!$resultId) {
      return [];
    }

    $query = \Drupal::database()->select('quiz_result', 'qr');
    $query->fields('qr');
    $query->condition('result_id', $resultId);
    $row = $query->execute()->fetchAssoc();

    return $row ?: [];
  }

  private function hasBaseFieldDifferences(array $baseFields, array $existingRow): bool {
    foreach ($baseFields as $key => $value) {
      $existing = $existingRow[$key] ?? NULL;
      if (!$this->valuesEqual($value, $existing)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  private function hasFieldDifferences(array $fieldComparisons, int $entityId): bool {
    foreach ($fieldComparisons as $comparison) {
      $existing = $this->loadSingleValueFieldValue($comparison['table'], $comparison['column'], $entityId);
      if (!$this->valuesEqual($comparison['value'], $existing)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  private function loadSingleValueFieldValue(string $table, string $column, int $entityId) {
    $schema = \Drupal::database()->schema();
    if (!$schema->tableExists($table)) {
      return NULL;
    }
    return \Drupal::database()->select($table, 't')
      ->fields('t', [$column])
      ->condition('entity_id', $entityId)
      ->range(0, 1)
      ->execute()
      ->fetchField();
  }

  private function valuesEqual($newValue, $existingValue): bool {
    return $this->normalizeComparisonValue($newValue) === $this->normalizeComparisonValue($existingValue);
  }

  private function normalizeComparisonValue($value) {
    if ($value === NULL) {
      return NULL;
    }
    if (is_bool($value)) {
      return $value ? '1' : '0';
    }
    if (is_int($value) || is_float($value)) {
      return (string) $value;
    }
    $string = trim((string) $value);
    return $string === '' ? NULL : $string;
  }

  /**
   * Helper to replace a single-value field storage row.
   */
  private function writeSingleValueField(string $table, string $column, $value, string $bundle, int $entityId): void {
    $schema = \Drupal::database()->schema();
    if (!$schema->tableExists($table)) {
      return;
    }

    \Drupal::database()->delete($table)
      ->condition('entity_id', $entityId)
      ->execute();

    if ($value === NULL || (is_string($value) && $value === '')) {
      return;
    }

    \Drupal::database()->insert($table)
      ->fields([
        'bundle' => $bundle,
        'deleted' => 0,
        'entity_id' => $entityId,
        'revision_id' => 0,
        'langcode' => 'en',
        'delta' => 0,
        $column => $value,
      ])
      ->execute();
  }

  /**
   * Record missing data details for later review.
   */
  protected function logMissingDataRow(array $data, string $reason, array $missingFields = []): void {
    $path = $this->getMissingDataLogPath();
    $dir = dirname($path);
    if (!is_dir($dir)) {
      mkdir($dir, 0775, TRUE);
    }
    $is_new_file = !file_exists($path);
    $handle = fopen($path, 'a');
    if ($handle === FALSE) {
      return;
    }
    if ($is_new_file) {
      fputcsv($handle, ['Source File', 'Result ID', 'Quiz ID', 'User ID', 'Missing Fields', 'Reason'], ';');
    }

    $row = [
      $data['source_file'] ?? '',
      $data['result_id'] ?? '',
      $data['quiz_id'] ?? '',
      $data['user_id'] ?? '',
      empty($missingFields) ? '' : implode(',', $missingFields),
      $reason,
    ];
    fputcsv($handle, $row, ';');
    fclose($handle);
  }


  /**
   * Log missing quiz (only once per quiz ID) to a dedicated CSV.
   */
  private function logMissingQuiz($quizId, $quizTitle = '', $quizType = '') {
    if (in_array($quizId, $this->loggedMissingQuizzes)) {
      return;
    }
    $this->loggedMissingQuizzes[] = $quizId;
    $path = $this->getMissingQuizzesPath();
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
    if (!$this->shouldRecordMissingUser($reason)) {
      return;
    }

    if (in_array($userId, $this->loggedMissingUsers)) {
      return;
    }
    $this->loggedMissingUsers[] = $userId;
  
    $path = $this->getMissingUsersPath();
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
   * Determine whether the skip reason represents a missing user scenario.
   */
  private function shouldRecordMissingUser($reason) {
    if (empty($reason)) {
      return FALSE;
    }
    $reason_lower = strtolower($reason);
    if (strpos($reason_lower, 'user id') === FALSE) {
      return FALSE;
    }
    foreach (['not found', 'missing', 'invalid'] as $keyword) {
      if (strpos($reason_lower, $keyword) !== FALSE) {
        return TRUE;
      }
    }
    return FALSE;
  }


  /**
   * Log missing quiz type (only once per type key) to a dedicated CSV.
   */
  private function logMissingQuizType($typeKey, $typeLabel = '') {
    if (in_array($typeKey, $this->loggedMissingQuizTypes)) {
      return;
    }
    $this->loggedMissingQuizTypes[] = $typeKey;
    $path = $this->getMissingQuizTypesPath();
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
      return $errors;
    }

    $errorFiles = glob($errorDirectory . '*.csv');
    if (empty($errorFiles)) {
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
    $output = $this->consoleOutput instanceof ConsoleOutput ? $this->consoleOutput : new ConsoleOutput();
    if (!$this->messageSection && $output instanceof ConsoleOutput) {
      $this->messageSection = $output->section();
    }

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
        $color = "\033[37m"; // White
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

    $formatted = $color . $statusText . "\033[0m";

    if ($this->messageSection instanceof ConsoleSectionOutput) {
      if ($formatted !== $this->currentStatusText) {
        $this->messageSection->overwrite($formatted);
        $this->currentStatusText = $formatted;
      }
      return;
    }

    if ($this->activeProgressBar instanceof ProgressBar) {
      $progress = $this->activeProgressBar;
      $progress->setMessage($formatted);
      $progress->display();
      return;
    }

    $output->write("\033[1A");
    $output->write("\033[2K");
    $output->writeln($formatted);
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
