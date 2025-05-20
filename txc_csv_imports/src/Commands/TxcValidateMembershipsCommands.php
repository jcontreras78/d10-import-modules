<?php

namespace Drupal\txc_csv_imports\Commands;

use Drush\Commands\DrushCommands;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Output\ConsoleOutput;
use League\Csv\Writer;
use SplTempFileObject;
use Drupal\Core\Database\Database;

/**
 * A Drush command to validate organization memberships before import.
 */
class TxcValidateMembershipsCommands extends DrushCommands {

  /**
   * @command txc-validate:memberships
   * @alias txc-validate-memberships
   */
  public function validateMemberships() {

    declare(ticks=1);

    pcntl_signal(SIGINT, function () {
      exit("\nProcess canceled by user.\n");
    });
    pcntl_signal(SIGTERM, function () {
      exit("\nProcess terminated.\n");
    });
    $directory = DRUPAL_ROOT . "/../D7_exports/organization-memberships/";

    // Define the error directory
    $errorDirectory = DRUPAL_ROOT . "/../D7_exports/validation_errors/";

    // Remove old error files before starting validation
    if (is_dir($errorDirectory)) {
      $oldErrorFiles = glob($errorDirectory . "*.csv");
      foreach ($oldErrorFiles as $file) {
        unlink($file);
      }
    }

    if (!is_dir($directory)) {
      $this->output()->writeln("<error>Directory not found: $directory</error>");
      return;
    }

    $files = glob($directory . "d7_organization_memberships_*.csv");

    if (empty($files)) {
      $this->output()->writeln("<error>No CSV files found in directory.</error>");
      return;
    }

    $totalFiles = count($files);
    $output = new ConsoleOutput();
    $overallProgress = new ProgressBar($output, $totalFiles);
    $overallProgress->setFormat("Validating files [%bar%] %percent%% (%current%/%max%)");
    $overallProgress->start();

    foreach ($files as $file) {
      pcntl_signal_dispatch(); // Check for termination request
      $this->validateCsvFile($file);
      $overallProgress->advance();
    }

    $overallProgress->finish();
    $output->writeln("\n<info>Validation complete.</info>");
  }

  /**
   * Fetches dynamic field validation rules from the database.
   */
  private function getFieldValidationRules() {
    $fieldValidationRules = [];
    $fields = [
      'field_aia_member_number',
      'field_aibd_member_number',
      'field_asla_member_number',
      'field_aspe_member_number',
      'field_clarb_member_number',
      'field_csla_member_number',
      'field_gbci_member_number',
      'field_idcec_member_number',
      'field_rcep_member_number',
      'field_state_member_number',
    ];

    $entityFieldManager = \Drupal::service('entity_field.manager');
    // $bundleInfo = \Drupal::service('entity_type.bundle.info')->getBundleInfo('profile');
    $relevantBundles = ['organization_memberships'];
    foreach ($relevantBundles as $bundle) {
      $fieldDefinitions = $entityFieldManager->getFieldDefinitions('profile', $bundle);

      foreach ($fields as $field) {
        if (isset($fieldDefinitions[$field])) {
          $definition = $fieldDefinitions[$field];
          $maxLength = $definition->getSetting('max_length') ?? NULL;

          $rule = [
            'type' => $definition->getType(),
            'length' => $maxLength, // Always use Drupal's field settings
          ];

          if ($maxLength !== NULL) {
            $rule['max_length'] = $maxLength;
          }

          if ($rule['type'] === 'integer') {
            // Use database column definition to determine numeric limits.
            $table = 'profile__' . $field;
            $column = $field . '_value';
            $limits = $this->getIntegerColumnLimits($field);
            if ($limits) {
              $rule['min'] = $limits['min'];
              $rule['max'] = $limits['max'];
            } else {
              // Fallback to default 32-bit integer range.
              $rule['min'] = -2147483648;
              $rule['max'] = 2147483647;
            }
          }

          $fieldValidationRules[$field] = $rule;
        } else {
          $message = "Field definition missing for: {$field} in bundle: {$bundle}";
          // \Drupal::logger('txc_csv_imports')->warning($message);
          $this->output()->writeln("\033[31m$message\033[0m");
          $fieldValidationRules[$field] = [
            'type' => 'varchar',
            'length' => 255,
          ];
        }
      }
    }

    return $fieldValidationRules;
  }

  /**
   * Validates a CSV file.
   */
  private function validateCsvFile($filepath) {
    $output = new ConsoleOutput();
    $handle = fopen($filepath, "r");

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

    $totalRows = (int) trim(shell_exec("wc -l < " . escapeshellarg($filepath))) - 1;
    $fileProgress = new ProgressBar($output, $totalRows);
    $fileProgress->setFormat("Validating: <info>" . basename($filepath) . "</info> [%bar%] %percent%% (%current%/%max%)");
    $fileProgress->start();

    // Prepare CSV writers for each field with errors
    $errorWriters = [];
    foreach (array_keys($this->getFieldValidationRules()) as $field) {
      $errorWriters[$field] = Writer::createFromFileObject(new SplTempFileObject());
      $errorWriters[$field]->setDelimiter(';');
      $errorWriters[$field]->setNewline("\n");
    }

    rewind($handle);
    fgetcsv($handle, 0, ";"); // Skip headers

    // Retrieve field validation rules once for the entire file
    $rules = $this->getFieldValidationRules();

    while (($row = fgetcsv($handle, 0, ";")) !== FALSE) {
      pcntl_signal_dispatch(); // Check for termination request
      $data = array_combine($headers, $row);
      if ($data === FALSE) {
        $output->writeln("<error>Skipping invalid row in file: " . basename($filepath) . "</error>");
        continue;
      }
      $this->validateRow($data, $rules, $errorWriters, basename($filepath));
      $fileProgress->advance();
    }

    $fileProgress->finish();
    fclose($handle);

    // Write errors to CSV files.
    foreach ($errorWriters as $field => $writer) {
      $errorFilePath = DRUPAL_ROOT . "/../D7_exports/validation_errors/{$field}_errors.csv";

      // Ensure the error directory exists.
      if (!is_dir(dirname($errorFilePath))) {
        mkdir(dirname($errorFilePath), 0777, TRUE);
      }

      // Write header if the file doesn't exist.
      if (!file_exists($errorFilePath)) {
        file_put_contents(
          $errorFilePath,
          implode(';', ['Profile ID', 'Field', 'Type', 'Limit', 'Invalid Value', 'Error Reason', 'Source CSV File']) . PHP_EOL,
          LOCK_EX
        );
      }

      // Append error content if available.
      $errorContent = $writer->getContent();
      if (!empty($errorContent)) {
        file_put_contents($errorFilePath, $errorContent, FILE_APPEND | LOCK_EX);
      }
    }
  }

  /**
   * Validates a single row.
   */
  private function validateRow(array $data, array $rules, array &$errorWriters, $sourceFileName) {
    $profileId = $data['PID'] ?? 'Unknown';
    static $loggedErrors = [];

    // Map CSV column names to their corresponding Drupal fields.
    $csvToDrupalFieldMap = [
      'AIA_Member_Number' => 'field_aia_member_number',
      'AIBD_Member_Number' => 'field_aibd_member_number',
      'ASLA_Member_Number' => 'field_asla_member_number',
      'ASPE_Member_Number' => 'field_aspe_member_number',
      'CLARB_Member_Number' => 'field_clarb_member_number',
      'CSLA_Member_Number' => 'field_csla_member_number',
      'GBCI_Member_Number' => 'field_gbci_member_number',
      'IDCEC_Member_Number' => 'field_idcec_member_number',
      'RCEP_Member_Number' => 'field_rcep_member_number',
      'State_Member_Number' => 'field_state_member_number',
    ];

    foreach ($csvToDrupalFieldMap as $csvColumn => $drupalField) {
      if (!array_key_exists($csvColumn, $data)) {
        $this->output()->writeln("<error>Skipping validation: Column missing in CSV: {$csvColumn}</error>");
        continue;
      }

      // Special handling for state membership numbers
      if ($drupalField === 'field_state_member_number' && !empty($data[$csvColumn])) {
        $state_members = explode(',', $data[$csvColumn]);
        $state_members = array_map('trim', $state_members);
        $state_members = array_filter($state_members);

        foreach ($state_members as $state) {
          if ($rules[$drupalField]['length'] !== NULL && mb_strlen($state) > $rules[$drupalField]['length']) {
            $errorReason = "Exceeds max length ({$rules[$drupalField]['length']} chars)";
            $errorWriters[$drupalField]->insertOne([
              $profileId,
              $drupalField,
              $rules[$drupalField]['type'] ?? 'N/A',  // Add Type
              $rules[$drupalField]['length'] ?? 'N/A', // Add Limit
              $state,
              $errorReason,
              $sourceFileName
            ]);
          }
        }
        continue;
      }

      $rawValue = trim($data[$csvColumn]);
      if ($rawValue === '') {
        continue; // Skip empty values
      }

      // $value = trim($rawValue);
      // if ($value == "843E82F815" ) {
      //   $this->output()->writeln("<error>DEBUG: '{$value}' in field '{$drupalField}' (Profile ID: {$profileId})</error>");
      //   $value = $this->preprocessValue($rawValue, $rules[$drupalField]['type']);
      //   $this->output()->writeln("<error>DEBUG: '{$value}' in field '{$drupalField}' (Profile ID: {$profileId})</error>");
      // }

      // Preprocess the value; if preprocessing fails (returns NULL) for a non-empty value, keep the raw value.
      $value = $this->preprocessValue($rawValue, $rules[$drupalField]['type']);

      if ($value === NULL) {
        $value = $rawValue;
      }

      $rule = $rules[$drupalField];
      $errorReason = '';

      if ($rule['type'] === 'int' || $rule['type'] === 'integer') {
        $min = $rule['min'] ?? PHP_INT_MIN;
        $max = $rule['max'] ?? PHP_INT_MAX;

        // Ensure the value is purely numeric with no letters
        if (preg_match('/[^0-9-]/', $value)) {
          $errorReason = "Invalid integer format: Contains non-numeric characters";

          // Print to terminal for debugging
          // $this->output()->writeln("<error>Invalid integer detected: '{$value}' in field '{$drupalField}' (Profile ID: {$profileId})</error>");
        } else {
          $numericValue = (float)$value;
          if ($numericValue > $max || $numericValue < $min) {
            $errorReason = "Value out of range (allowed: {$min} to {$max})";
          }
        }

        // Ensure errors are logged only once per unique issue
        if (!empty($errorReason)) {
          $errorKey = md5("{$profileId}-{$drupalField}-{$value}-{$errorReason}-{$sourceFileName}");

          if (!isset($loggedErrors[$errorKey])) {
            $errorWriters[$drupalField]->insertOne([
              $profileId,
              $drupalField,
              $rules[$drupalField]['type'] ?? 'N/A',
              $rules[$drupalField]['length'] ?? 'N/A',
              $value,
              $errorReason,
              $sourceFileName
            ]);
            $loggedErrors[$errorKey] = true;
          }
        }
      } else {

      // Validate varchar length
      // if ($rule['type'] === 'varchar' && $rule['length'] !== NULL && mb_strlen($value) > $rule['length']) {
        if ( $rule['length'] !== NULL && mb_strlen($value) > $rule['length']) {
          $errorReason = "Exceeds max length ({$rule['length']} chars)";
        }

      }

      // If there's an error, log it in the CSV file
      if (!empty($errorReason)) {

        $errorKey = md5("{$profileId}-{$drupalField}-{$value}-{$errorReason}-{$sourceFileName}");

        if (!isset($loggedErrors[$errorKey])) {
          $errorWriters[$drupalField]->insertOne([
            $profileId,
            $drupalField,
            $rules[$drupalField]['type'] ?? 'N/A',
            $rules[$drupalField]['length'] ?? 'N/A',
            $value,
            $errorReason,
            $sourceFileName
          ]);

          $loggedErrors[$errorKey] = true;
        }
      }
    }
  }

  /**
   * Retrieves integer column limits from the database definition.
   *
   * @param string $fieldName
   *   The field name (e.g., "field_aia_member_number").
   *
   * @return array|null
   *   An associative array with keys "min" and "max", or NULL if not retrievable.
   */
  private function getIntegerColumnLimits($fieldName) {
    try {
      // Retrieve field storage definitions from Drupal.
      $fieldStorage = \Drupal::service('entity_field.manager')->getFieldStorageDefinitions('profile');

      if (!isset($fieldStorage[$fieldName])) {
        \Drupal::logger('txc_csv_imports')->error("Field storage definition not found for: $fieldName");
        return NULL;
      }

      $fieldDefinition = $fieldStorage[$fieldName];
      $settings = $fieldDefinition->getSettings();

      // First, check if 'min' and 'max' are explicitly set in the field configuration.
      $min = $settings['min'] ?? NULL;
      $max = $settings['max'] ?? NULL;

      // If min and max are missing, fallback to size-based integer limits.
      if ($min === NULL || $max === NULL) {
        $size = $settings['size'] ?? 'normal';

        $limits = [
          'tiny' => ['min' => -128, 'max' => 127],
          'small' => ['min' => -32768, 'max' => 32767],
          'medium' => ['min' => -8388608, 'max' => 8388607],
          'normal' => ['min' => -2147483648, 'max' => 2147483647],
          'big' => ['min' => -9223372036854775808, 'max' => 9223372036854775807],
        ];

        $min = $min ?? $limits[$size]['min'];
        $max = $max ?? $limits[$size]['max'];
      }

      return ['min' => $min, 'max' => $max];
    } catch (\Exception $e) {
      \Drupal::logger('txc_csv_imports')->error("Failed to retrieve field limits for $fieldName: " . $e->getMessage());
    }
    return NULL;
  }

  /**
   * Preprocess CSV values before validation.
   */
  private function preprocessValue($value, $type) {
    // Remove surrounding whitespace
    $value = trim($value);

    // Convert known "empty" representations to NULL
    if (empty($value) || in_array(strtolower($value), ['n/a', 'none', '--', 'null'], true)) {
      return NULL;
    }

    // Convert non-numeric characters in integer fields for both 'int' and 'integer' types
    if ($type === 'int' || $type === 'integer') {
      // Remove spaces and dashes except leading minus sign
      $cleaned = preg_replace('/(?!^-)[\s-]/', '', $value);

      // ✅ Keep non-numeric characters in the value
      return $cleaned;
    }

    // For other types, just return the cleaned value
    return $value;
  }
}
