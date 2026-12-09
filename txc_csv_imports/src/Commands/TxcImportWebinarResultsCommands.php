<?php

namespace Drupal\txc_csv_imports\Commands;

use Drupal\quiz\Entity\Quiz;

/**
 * Drush command for importing webinar quiz results from CSV files.
 */
class TxcImportWebinarResultsCommands extends TxcImportQuizResultsCommands {

  /**
   * Override to prevent Drush from registering quiz-results on the webinar class.
   *
   * Intentionally no @command annotation here.
   */
  public function importQuizResults(array $options = ['no-update' => FALSE, 'force-update' => FALSE, 'continue' => FALSE, 'check-quizes' => FALSE, 'skip-report' => FALSE, 'clean-orphans-only' => FALSE]) {
    return parent::importQuizResults($options);
  }

  /**
   * Webinar imports use their own directories and CSV structure.
   */
  protected string $importDirectory = DRUPAL_ROOT . '/../D7_exports/webinar-results/';
  protected string $skippedLogsDirectory = DRUPAL_ROOT . '/../D7_exports/webinar-results-skipped/';
  protected string $importType = 'webinar-results';
  protected string $filePattern = 'd7_webinar_results_*.csv';
  protected array $csvHeaders = [
    'result_id',
    'quiz_id',
    'quiz_revision_id',
    'type',
    'user_id',
    'score',
    'is_evaluated',
    'is_invalid',
    'released',
    'attempt',
    'time_start',
    'time_end',
    'attended',
    'entry_type',
    'batch_date',
    'group_manager',
    'registration_time',
    'uploaded',
    'webinar_poll_question_ids',
    'webinar_poll_answer_ids',
    'webinar_survey_question_ids',
    'webinar_survey_answer_ids',
    'webinar_user_question_ids',
    'webinar_user_answer_ids',
    'webinar_batch_id',
    'webinar_key',
  ];

  /**
   * Import webinar-only quiz results from CSV files.
   *
   * @command txc-import:webinar-results
   * @alias txc-import-webinar-results
   * @option no-update Prevent updating existing records.
   * @option force-update Force update existing records even if no changes are detected.
   * @option continue Resume the import process from the last processed record.
   * @option check-quizes Just check webinars referenced in CSVs and log their admin links.
   * @option check-conflicts Report D7 IDs that already exist as non-webinar_result types.
   * @option clean-orphans-only Clean orphaned quiz_result field rows and exit.
   * @option skip-report Only gather skip statistics without importing data.
   */
  public function importWebinarResults(array $options = ['no-update' => FALSE, 'force-update' => FALSE, 'continue' => FALSE, 'check-quizes' => FALSE, 'check-conflicts' => FALSE, 'clean-orphans-only' => FALSE, 'skip-report' => FALSE]) {
    return $this->executeQuizImport($options);
  }

  /**
   * Process only webinar_result quiz types.
   */
  protected function shouldProcessQuizType(?string $typeKey, ?string $typeLabel): bool {
    if ($typeKey === 'webinar_result') {
      return TRUE;
    }

    $this->skipped++;
    $label = $typeLabel ?: ($typeKey ?? 'unknown');
    $reason = "Skipping quiz type '{$label}' (webinar importer handles webinar_result only)";
    $this->printRowStatus('skipped', $reason);
    return FALSE;
  }

  /**
   * Webinar CSV rows need a few derived fields.
   */
  protected function normalizeCsvRow(array $row): ?array {
    $data = parent::normalizeCsvRow($row);
    if ($data === NULL) {
      return NULL;
    }
    $data['quiz_title'] = $data['quiz_title'] ?? '';
    $data['type_label'] = $data['type_label'] ?? 'Webinar Result';
    return $data;
  }

  protected function getExpectedResultTypeKey(): ?string {
    return 'webinar_result';
  }

  protected function cleanupOrphanD7IdFields(): bool {
    return TRUE;
  }

  /**
   * Webinar imports should not skip results when the user account is missing.
   */
  protected function allowMissingUserEntities(): bool {
    return TRUE;
  }

  protected function createMissingUsers(): bool {
    return TRUE;
  }

  protected function allowMissingQuizEntities(): bool {
    return TRUE;
  }

  protected function allowMissingStartTime(): bool {
    return TRUE;
  }

  protected function requireCompletionTime(): bool {
    return FALSE;
  }

  protected function enforceAttendanceScoreRules(): bool {
    return TRUE;
  }

  protected function shouldCreateMissingQuizEntities(): bool {
    return TRUE;
  }

  protected function createPlaceholderQuizEntity($oldQuizId, ?string $quizTitle, string $typeKey): ?\Drupal\Core\Entity\RevisionableInterface {
    if (!$oldQuizId) {
      return NULL;
    }
    $label = $quizTitle ?: "D7_missing_webinar_quiz_import_holder_{$oldQuizId}";
    $quiz = Quiz::create([
      'type' => 'webinar_presentation_quiz',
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

  protected function getResultLabelSingular(): string {
    return 'webinar result';
  }

  protected function getResultLabelPlural(): string {
    return 'webinar results';
  }

  protected function getResultMachineLabel(): string {
    return 'webinar_result';
  }

  protected function getResultTypeFilter(): ?string {
    return 'webinar_result';
  }

  /**
   * Ensure webinar quiz nodes exist for legacy IDs.
   */
  protected function getQuizIdForOldId($oldQuizId) {
    $quizId = parent::getQuizIdForOldId($oldQuizId);
    if ($quizId || !$oldQuizId) {
      return $quizId;
    }
    $quiz = $this->createPlaceholderQuizEntity($oldQuizId, NULL, 'webinar_result');
    if ($quiz instanceof \Drupal\Core\Entity\RevisionableInterface) {
      $quizId = (int) $quiz->id();
      $this->quizIdCache[$oldQuizId] = $quizId;
      $this->logger()->notice('Created webinar quiz @qid for legacy ID @old.', ['@qid' => $quizId, '@old' => $oldQuizId]);
      return $quizId;
    }
    return NULL;
  }

}
