<?php

namespace Drupal\txc_csv_imports\Commands;

use Drush\Commands\DrushCommands;
use Drupal\Core\Database\Database;
use Drupal\Core\Entity\EntityFieldManager;
use Drupal\txc_csv_imports\Helper\TxcImportHelper;


/**
 * Drush commands for importing profiles from CSV.
 */
class TxcImportCommands extends DrushCommands {

  /**
   * Get import status for contact information profiles.
   *
   * @command txc-import:status
   * @aliases txc-import-status
   * @param string $profile_type
   *   The profile type to check (e.g., contact-info).
   * @usage drush txc-import:status contact-info
   *   Shows import status for contact information profiles.
   */
  public function importStatus($profile_type = NULL ) {

    // If no profile type is provided, prompt the user to choose one.
    if (!$profile_type) {
      $choices = ['contact-info', 'memberships', 'quiz-results', 'users'];
      $selected = $this->io()->choice('Please select a profile type', $choices, 'contact-info');
      // Convert numeric selection to option text.
      if (is_numeric($selected)) {
        $profile_type = $choices[(int) $selected];
      }
      else {
        $profile_type = $selected;
      }
    }

    // Get the database connection.
    $database = \Drupal::database();

    if ($profile_type == 'contact-info') {


      try {
        // Get the total count of profiles of type 'contact_information'
        $total_profiles = $database->select('profile', 'p')
          ->condition('p.type', 'contact_information')
          ->countQuery()
          ->execute()
          ->fetchField();

        // Get profiles with 'field_d7_profile_id' set
        $imported_profiles = 0;
        if ($database->schema()->tableExists('profile__field_d7_profile_id')) {
          $imported_profiles = $database->select('profile__field_d7_profile_id', 'pf')
            ->condition('pf.bundle', 'contact_information')
            ->condition('pf.field_d7_profile_id_value', NULL, 'IS NOT NULL')
            ->countQuery()
            ->execute()
            ->fetchField();
        }

        // Get total rows from CSV files
        $csv_directory = DRUPAL_ROOT . '/../d7_contact_profiles';
        $files = \Drupal::service('file_system')->scanDirectory($csv_directory, '/.*\.csv$/');

        $total_csv_rows = 0;
        foreach ($files as $file) {
          $handle = fopen($file->uri, 'r');
          $row_count = 0;
          while (fgetcsv($handle, 0, ';', '"')) {
            $row_count++;
          }
          fclose($handle);

          // Subtract header row if applicable
          $total_csv_rows += max(0, $row_count - 1);
        }

        // Calculate how many profiles are missing
        $remaining_profiles = max(0, $total_csv_rows - $imported_profiles);

        // Ensure numeric values
        $total_profiles = (int) $total_profiles;
        $imported_profiles = (int) $imported_profiles;
        $total_csv_rows = (int) $total_csv_rows;
        $remaining_profiles = (int) $remaining_profiles;

        // Output results
        $output = [
          ['Metric', 'Count'],
          ['Total Profiles (contact_information)', $total_profiles],
          ['Imported Profiles (with D7 ID)', $imported_profiles],
          ['Total Profiles in CSV Files', $total_csv_rows],
          ['Remaining Profiles to Import', $remaining_profiles],
        ];

        $this->output()->writeln('');
        $this->output()->writeln('<info>Import Status for Contact Information Profiles</info>');
        $this->output()->writeln(str_repeat('-', 50));
        foreach ($output as $row) {
          $this->output()->writeln(str_pad($row[0], 40) . ' | ' . $row[1]);
        }
        $this->output()->writeln(str_repeat('-', 50));

        $this->logger()->success("Import status check completed.");
      } catch (\Exception $e) {
        $this->logger()->error("Database error: " . $e->getMessage());
      }
      return;
    }

    if ($profile_type === 'memberships' || $profile_type === 'memeberships') {

      // Memberships status (Drupal profile bundle: organization_memberships).
      $total_profiles = $database->select('profile', 'p')
        ->condition('p.type', 'organization_memberships')
        ->countQuery()
        ->execute()
        ->fetchField();

      $imported_profiles = 0;

      if ($database->schema()->tableExists('profile')) {
        $imported_profiles = $database->select('profile', 'p')
          ->condition('p.type', 'organization_memberships')
          ->condition('p.profile_id', '', '!=')
          ->countQuery()
          ->execute()
          ->fetchField();
      }

      // Use the memberships CSV export directory.
      $csv_directory = DRUPAL_ROOT . '/../D7_exports/organization-memberships';
      $files = \Drupal::service('file_system')->scanDirectory($csv_directory, '/.*\.csv$/');

      $total_csv_rows = 0;
      foreach ($files as $file) {
        $handle = fopen($file->uri, 'r');
        $row_count = 0;
        while (fgetcsv($handle, 0, ';', '"')) {
          $row_count++;
        }
        fclose($handle);
        // Subtract header row.
        $total_csv_rows += max(0, $row_count - 1);
      }

      $remaining_profiles = max(0, $total_csv_rows - $imported_profiles);

      $output = [
        ['Metric', 'Count'],
        ['Total Profiles (organization_memberships)', $total_profiles],
        ['Imported Profiles (with D7 ID)', $imported_profiles],
        ['Total Profiles in CSV Files', $total_csv_rows],
        ['Remaining Profiles to Import', $remaining_profiles],
      ];

      $this->output()->writeln('');
      $this->output()->writeln('<info>Import Status for Organization Membership Profiles</info>');
      $this->output()->writeln(str_repeat('-', 50));
      foreach ($output as $row) {
        $this->output()->writeln(str_pad($row[0], 50) . ' | ' . $row[1]);
      }
      $this->output()->writeln(str_repeat('-', 50));
      $this->logger()->success("Import status check completed.");
      return;
    }

    if ($profile_type === 'quiz-results') {
      // Quiz results status.
      $total_results = $database->select('quiz_result', 'qr')
        ->countQuery()
        ->execute()
        ->fetchField();

      // Count CSV rows.
      $csv_directory = DRUPAL_ROOT . '/../D7_exports/quiz-results';
      $files = \Drupal::service('file_system')->scanDirectory($csv_directory, '/d7_quiz_results_batch_.*\.csv$/');
      $total_csv_rows = 0;
      foreach ($files as $file) {
        $handle = fopen($file->uri, 'r');
        $row_count = 0;
        while (fgetcsv($handle, 0, ';', '"')) {
          $row_count++;
        }
        fclose($handle);
        $total_csv_rows += max(0, $row_count - 1);
      }

      $remaining = max(0, $total_csv_rows - $total_results);

      $output = [
        ['Metric', 'Count'],
        ['Total Quiz Results', $total_results],
        ['Total Rows in CSV', $total_csv_rows],
        ['Remaining to Import', $remaining],
      ];

      $this->output()->writeln('');
      $this->output()->writeln('<info>Import Status for Quiz Results</info>');
      $this->output()->writeln(str_repeat('-', 50));
      foreach ($output as $row) {
        $this->output()->writeln(str_pad($row[0], 40) . ' | ' . $row[1]);
      }
      $this->output()->writeln(str_repeat('-', 50));
      $this->logger()->success("Quiz results status check completed.");
      return;
    }

    if ($profile_type === 'users') {
      // 1. Count total users in users_field_data
      $total_users = $database->select('users_field_data', 'u')
        ->countQuery()
        ->execute()
        ->fetchField();

      // 2. Load and count rows from ../D7_exports/users/d7_users_export.csv
      $csv_file = DRUPAL_ROOT . '/../D7_exports/users/d7_users_export.csv';
      $csv_rows = 0;
      if (file_exists($csv_file)) {
        $handle = fopen($csv_file, 'r');
        // Assume ; delimiter, skip header
        if ($handle !== FALSE) {
          $header = fgetcsv($handle, 0, ';');
          while (fgetcsv($handle, 0, ';')) {
            $csv_rows++;
          }
          fclose($handle);
        }
      }

      // 3. Subtract to compute remaining users
      $remaining_users = max(0, $csv_rows - $total_users);

      // 4. Print all three metrics with aligned labels
      $this->output()->writeln('');
      $this->output()->writeln('<info>Import Status for Users</info>');
      $this->output()->writeln(str_repeat('-', 50));
      $this->output()->writeln(str_pad('Total Users in System', 36) . ' | ' . $total_users);
      $this->output()->writeln(str_pad('Total Users in CSV File', 36) . ' | ' . $csv_rows);
      $this->output()->writeln(str_pad('Remaining Users to Import', 36) . ' | ' . $remaining_users);
      $this->output()->writeln(str_repeat('-', 50));
      $this->logger()->success("Users import status check completed.");
      return;
    }

    $valid_types = "'contact-info', 'memberships', 'quiz-results', 'users'";
    $this->logger()->error("Invalid profile type: $profile_type. Valid options are: $valid_types.");
    return;
  }

  /**
   * Clears and drops the txc_import_progress table.
   *
   * @command txc-import:progress-clear
   * @aliases txc-import-progress-clear
   */
  public function clearImportProgress() {
    $schema = \Drupal::database()->schema();
    if ($schema->tableExists('txc_import_progress')) {
      $schema->dropTable('txc_import_progress');
      $this->logger()->success('Dropped txc_import_progress table.');
    }
    else {
      $this->logger()->warning('txc_import_progress table does not exist.');
    }
  }

  /*
   * Removes all quiz results and resets the auto-increment.
   * Command disabled intentionally; annotation removed to prevent registration.
   */
  public function clearQuizResults() {
    // Disabled for safety. Original implementation retained below for reference.
    $this->logger()->warning('The quiz results clear command has been disabled for safety.');

    /*
    $connection = \Drupal::database();
    $schema = $connection->schema();
    $tables = [
      'quiz_result',
      'quiz_result__field_attended',
      'quiz_result__field_certificate_sent_',
      'quiz_result__field_d7_quiz_result_id',
      'quiz_result__field_entry_type',
      'quiz_result__field_group_manager',
      'quiz_result__field_interest_level',
      'quiz_result__field_registration_time',
      'quiz_result__field_uploaded_by',
      'quiz_result__field_webinar_attendance_batch',
      'quiz_result__field_webinar_attendance_batch_d',
      'quiz_result__field_webinar_key',
      'quiz_result__field_webinar_poll_answer',
      'quiz_result__field_webinar_poll_question',
      'quiz_result__field_webinar_survey_answer',
      'quiz_result__field_webinar_survey_question',
      'quiz_result__field_webinar_user_answer',
      'quiz_result__field_webinar_user_question',
      'quiz_result__quiz_id',
      'quiz_result_answer',
      'quiz_result_answer__long_answer',
      'quiz_result_answer__matching_user_answer',
      'quiz_result_answer__multichoice_answer',
      'quiz_result_answer__short_answer',
      'quiz_result_answer__truefalse_answer',
    ];
    $autoIncrementTables = ['quiz_result', 'quiz_result_answer'];
    foreach ($tables as $table) {
      if ($schema->tableExists($table)) {
        $connection->truncate($table)->execute();
        $this->logger()->notice("Cleared table: {$table}");
        if (in_array($table, $autoIncrementTables, TRUE)) {
          $connection->query("ALTER TABLE {$table} AUTO_INCREMENT = 1");
        }
      }
      else {
        $this->logger()->warning("Table does not exist: {$table}");
      }
    }
    $this->logger()->success('Cleared all quiz result related tables and reset sequence.');
    */
  }

  /**
   * Example method showing safe handling of quiz_result entity before saving revision.
   * This is where the requested guards should be placed.
   */
  // protected function saveQuizResultRevision($quiz_result) {
  //   if ($quiz_result instanceof \Drupal\quiz\Entity\QuizResult && $quiz_result->get('qid')->isEmpty()) {
  //     $this->logger()->warning("QuizResult {$quiz_result->id()} has no linked quiz (qid). Skipping revision creation.");
  //     return;
  //   }

  //   $quiz = $quiz_result->getQuiz();
  //   if (!$quiz || !$quiz instanceof \Drupal\Core\Entity\RevisionableInterface) {
  //     $this->logger()->warning("Invalid or missing quiz entity for QuizResult {$quiz_result->id()}. Skipping revision step.");
  //     return;
  //   }

  //   // Proceed with revision creation safely here.
  //   // For example:
  //   // $revision_id = $quiz_result->getRevisionId();
  //   // ... additional logic ...
  // }

}
