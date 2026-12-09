<?php

namespace Drupal\txc_csv_imports\Commands;

use Drush\Commands\DrushCommands;
use Drupal\profile\Entity\Profile;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\field\Entity\FieldConfig;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Output\ConsoleOutput;
use Drupal\txc_csv_imports\Helper\TxcImportHelper;
// use Drupal\txc_csv_imports\Commands\TxcImportMembershipsCommands;

/**
 * Drush commands for importing profiles from CSV.
 */
class TxcImportContactInfo extends DrushCommands {

  // protected $membershipCommands;
  protected $output;

  // Declare counters at the beginning of the class.
  protected $createdProfiles = 0;
  protected $updatedProfiles = 0;
  protected $skippedProfiles = 0;
  protected $duplicate = 0;
  protected $removeExtras = 0;
  protected $errorProfiles = 0;
  protected array $skipReasons = [];

  public function __construct() {
    // $this->membershipCommands = new TxcImportMembershipsCommands(\Drupal::service('entity_type.manager'));
    $this->output = new ConsoleOutput();
  }

  /**
   * Import contact information profiles from CSV files.
   *
   * @command txc-import:contact-info
   * @aliases txc-import-contact
   * @option no-update If set, existing profiles will be skipped instead of updated.
   * @option force-update If set, it will update every record, regardless if ther are changes or not..
   * @option continue Resume the import process from the last saved progress.
   * @option remove-extras remove incorrect made profiles.
   * @option fix-caps Fix all-caps first/last names already imported in D10 and exit.
   * @option force-address-update Force-update only the address field from all contact CSV files.
   * @option start-percent Percentage of indexed addresses to skip before updating (default: 0).
   */
  public function importContactInfo(array $options = ['no-update' => FALSE, 'continue' => FALSE, 'force-update' => FALSE, 'remove-extras' => FALSE, 'fix-caps' => FALSE, 'force-address-update' => FALSE, 'start-percent' => NULL]) {

    $noUpdate = $options['no-update']; // Read the flag
    $forceUpdate = $options['force-update'];
    $continue = $options['continue'];
    $lastProcessed = NULL;
    $lastFile = NULL;

    $removeExtras = $options['remove-extras'];
    if ($removeExtras) {
      $this->removeExtraProfiles();
      return;
    }

    if (!empty($options['fix-caps'])) {
      $this->fixAllCapsContactNames();
      return;
    }

    if (!empty($options['force-address-update'])) {
      $startPercent = $options['start-percent'];
      if ($startPercent === NULL || $startPercent === '') {
        $startPercent = $this->io()->ask('Start address update at what percentage?', '0');
      }
      $this->forceAddressUpdate((float) $startPercent);
      return;
    }

    if ($continue) {
      $query = \Drupal::database()->select('txc_import_progress', 'p')
        ->fields('p', ['csv_file', 'profile_id'])
        ->condition('id', 2)
        ->execute();
      $result = $query->fetchAssoc();
      if (!empty($result)) {
        $lastFile = $result['csv_file'];
        $lastProcessed = $result['profile_id'];
      }
    }

    // Ensure script can catch signals
    declare(ticks=1);

    // Handle SIGINT (Ctrl+C) to stop execution cleanly
    pcntl_signal(SIGINT, function () {
      \Drupal::logger('txc_csv_imports')->notice("Import process terminated by user. Saving progress...");
      exit(1);
    });

    // ✅ Ensure required fields exist before importing.
    $this->ensureProfileFieldExists('field_d7_profile_id');
    $this->ensureProfileFieldExists('field_d7_import_file_name');

    // NEW: Initialize or clear duplicate tracking table.
    $this->initDuplicateTable();

    $csv_directory = DRUPAL_ROOT . '/../D7_exports/contact-profiles';

    // Check if the directory exists.
    if (!file_exists($csv_directory) || !is_dir($csv_directory)) {
      $this->logger()->error("The directory '$csv_directory' does not exist.");
      return;
    }

    $csv_files = glob($csv_directory . '/*.csv');
    $total_files = count($csv_files);

    if ($total_files === 0) {
      $this->logger()->error("No CSV files found in '$csv_directory'.");
      return;
    }

    // $this->output->writeln("Found $total_files CSV files. Starting import...");

    // Initialize progress bar.
    $overallProgress = new ProgressBar($this->output(), $total_files);
    $overallProgress->setFormat("Overall Progress [%bar%] %percent%% (%current%/%max%)");
    $overallProgress->setMessage('');
    $overallProgress->start();

    $skipFiles = ($continue && $lastFile !== NULL);

    foreach ($csv_files as $file_path) {
      if ($continue && $skipFiles && basename($file_path) !== basename($lastFile)) {
        $this->logger()->info("Skipping previously processed file: " . basename($file_path));
        $overallProgress->advance();
        continue;
      } else {
        if ($continue) {
          $this->output->writeln("\n\033[35mResuming on file: " . basename($file_path) . "\033[0m\n");
        }
        $skipFiles = FALSE; // Stop skipping once we reach the last processed file
      }

      if ($this->validateCsvFile($file_path)) {
        $this->processCsvFile($file_path, $noUpdate, $forceUpdate, $continue, $lastProcessed);
      } else {
        $this->logger()->error("Invalid CSV format: " . basename($file_path));
      }
      $continue = FALSE;
      $overallProgress->advance();
    }

    $overallProgress->finish();
    $this->logger()->success("\nImport completed!");
    $this->displaySummary();
  }

  /**
   * Re-imports only addresses from all contact-information CSV files.
   */
  protected function forceAddressUpdate(float $startPercent = 0): void {
    $startPercent = max(0, min(100, $startPercent));
    $directory = DRUPAL_ROOT . '/../D7_exports/contact-profiles';
    $files = glob($directory . '/*.csv');
    $updated = 0;
    $unchanged = 0;
    $skipped = 0;
    $indexed = [];

    $total_rows = 0;
    foreach ($files as $file_path) {
      $count_handle = fopen($file_path, 'r');
      if ($count_handle) {
        fgetcsv($count_handle, 0, ';', '"');
        while (fgetcsv($count_handle, 0, ';', '"')) {
          $total_rows++;
        }
        fclose($count_handle);
      }
    }
    $progress = new ProgressBar($this->output(), $total_rows);
    $progress->setFormat('Indexing address IDs [%bar%] %percent%% (%current%/%max%)');
    $progress->start();

    foreach ($files as $file_path) {
      $handle = fopen($file_path, 'r');
      if (!$handle) {
        continue;
      }
      $header = fgetcsv($handle, 0, ';', '"');
      while (($row = fgetcsv($handle, 0, ';', '"')) !== FALSE) {
        $progress->advance();
        if (count($header) !== count($row)) {
          $skipped++;
          continue;
        }
        $data = array_combine($header, $row);
        $profile_id = trim((string) ($data['PID'] ?? ''));
        if ($profile_id === '') {
          $skipped++;
          continue;
        }

        $address_line1 = trim((string) ($data['Address Line 1'] ?? ''));
        $address_line2 = trim((string) ($data['Address Line 2'] ?? ''));
        $city = trim((string) ($data['City'] ?? ''));
        $state = trim((string) ($data['State'] ?? ''));
        $zip = trim((string) ($data['Zip'] ?? ''));
        $country = trim((string) ($data['Country'] ?? ''));
        if (!$this->hasAddressData($address_line1, $address_line2, $city, $state, $zip, $country)) {
          $skipped++;
          continue;
        }

        $normalized_country = $this->normalizeAddressCountry($country, $address_line1, $address_line2, $city, $state, $zip);
        $indexed[$profile_id] = [$address_line1, $address_line2, $city, $state, $zip, $normalized_country];
      }
      fclose($handle);
    }
    $progress->finish();
    $this->output->writeln('');

    $indexedIds = array_keys($indexed);
    $startIndex = (int) floor(count($indexedIds) * ($startPercent / 100));
    if ($startIndex > 0) {
      $this->output->writeln(sprintf('Skipping the first %d of %d addresses (starting at %.2f%%).', $startIndex, count($indexedIds), $startPercent));
      $indexedIds = array_slice($indexedIds, $startIndex);
    }

    $progress = new ProgressBar($this->output(), count($indexedIds));
    $progress->setFormat('Updating addresses [%bar%] %percent%% (%current%/%max%)');
    $progress->start();
    foreach (array_chunk($indexedIds, 250) as $profile_ids) {
      // Batch-load profiles, but compare and save each matched profile individually.
      $profiles = \Drupal::entityTypeManager()->getStorage('profile')->loadMultiple($profile_ids);
      foreach ($profile_ids as $profile_id) {
        $progress->advance();
        $address = $indexed[$profile_id];
        [$address_line1, $address_line2, $city, $state, $zip, $normalized_country] = $address;
        $profile = $profiles[$profile_id] ?? NULL;
        if (!$profile || $profile->bundle() !== 'contact_information' || !$profile->hasField('address')) {
          $skipped++;
          continue;
        }
        $existing = $profile->get('address')->first();
        if ($existing
          && (string) ($existing->address_line1 ?? '') === $address_line1
          && (string) ($existing->address_line2 ?? '') === $address_line2
          && (string) ($existing->locality ?? '') === $city
          && (string) ($existing->administrative_area ?? '') === $state
          && (string) ($existing->postal_code ?? '') === $zip
          && (string) ($existing->country_code ?? '') === $normalized_country) {
          $unchanged++;
          continue;
        }

        $original_changed = $profile->getChangedTime();
        $profile->set('address', [
          'address_line1' => $address_line1,
          'address_line2' => $address_line2,
          'locality' => $city,
          'administrative_area' => $state,
          'postal_code' => $zip,
          'country_code' => $normalized_country,
        ]);
        // Preserve the original updated timestamp; this is a data cleanup only.
        $profile->setChangedTime($original_changed);
        $profile->save();
        $updated++;
      }
    }
    $progress->finish();
    $this->output->writeln('');

    $this->logger()->success(sprintf('Indexed %d IDs. Updated %d addresses. Unchanged %d. Skipped %d rows.', count($indexed), $updated, $unchanged, $skipped));
  }

  /**
   * Process CSV file.
   */
  protected function processCsvFile($file_path, $noUpdate, $forceUpdate, $continue, $lastProcessed) {
    $handle = fopen($file_path, 'r');
    if (!$handle) {
      $this->logger()->error("Failed to open file: " . basename($file_path));
      return;
    }

    $header = fgetcsv($handle, 0, ';', '"');
    if (!$header) {
      fclose($handle);
      return;
    }
    // Prefetch all profile IDs from CSV and pre-load existing profiles.
    $profileIdsInCsv = [];
    $temp_handle = fopen($file_path, 'r');
    if ($temp_handle) {
      fgetcsv($temp_handle, 0, ';', '"'); // Skip header
      while (($row = fgetcsv($temp_handle, 0, ';', '"')) !== FALSE) {
        $data = array_combine($header, $row);
        if (!empty($data['PID'])) {
          $profileIdsInCsv[] = trim($data['PID']);
        } else {
          \Drupal::logger('txc_csv_imports')->error("⚠ Skipping row due to empty PID: " . json_encode($row));
        }
      }
      fclose($temp_handle);
    }

    // Debug: Print count before filtering
    // $this->output->writeln("\n🔍 Total Profile IDs Found (Before Filtering): " . count($profileIdsInCsv));

    // Apply filtering
    $profileIdsInCsv = array_unique(array_filter($profileIdsInCsv));

    // Debug: Print count after filtering
    // $this->output->writeln("\n✅ Total Profile IDs (After Filtering): " . count($profileIdsInCsv));
    // $profileIdsInCsv = array_unique($profileIdsInCsv);
    // $this->output->writeln( print_r($profileIdsInCsv,1));
    // $this->output->writeln( count($profileIdsInCsv));
    // die();
    // if( count($profileIdsInCsv) !== 2500 ) {
    //   $this->output->writeln( "COunt is: " . count($profileIdsInCsv) );
    //   die();
    // }
    $existingProfiles = $this->fetchExistingProfiles($profileIdsInCsv);


    // Count rows for progress tracking.
    $row_count = 0;
    $current_pos = ftell($handle);
    while (fgetcsv($handle, 0, ';', '"') !== FALSE) {
      $row_count++;
    }
    rewind($handle);
    fgetcsv($handle, 0, ';', '"'); // Skip header again.

    // $this->output->writeln("\nProcessing file: " . basename($file_path) . " ($row_count rows)");
    $this->output->writeln("\nProcessing file: " . basename($file_path) . " ($row_count rows)");

    // Initialize row progress bar.
    $fileProgress = new ProgressBar($this->output(), $row_count);
    $fileProgress->setFormat("Processing File [%bar%] %percent%% (%current%/%max%)");
    $fileProgress->start();

    $skipRows = ($continue && $lastProcessed !== NULL);

    static $counter = 0;
    $skippedDirectory = DRUPAL_ROOT . '/../D7_exports/skipped/contact-information';
    $this->ensureDirectory($skippedDirectory);
    $skippedLogPath = $skippedDirectory . '/' . basename($file_path) . '.skipped.csv';
    if (!$continue && file_exists($skippedLogPath)) {
      unlink($skippedLogPath);
    }

    while (($row = fgetcsv($handle, 0, ';', '"')) !== FALSE) {

      $row_data = array_combine($header, $row);
      $profileId = $row_data['PID'] ?? NULL;

      if ($continue && $skipRows && $profileId !== $lastProcessed) {
        continue;
      } else {
        if ($continue) {
          // $this->output->writeln("Continuing from profile ID: " . ($lastProcessed ?? 'None'));
          $this->output->writeln("\n\033[35mResuming on profile ID: " . ($lastProcessed ?? 'None') . "\033[0m\n");
        }
      }

      $skipRows = FALSE;
      $continue = FALSE;

      $counter++;
      if ($counter >= 500) {
        $counter = 0;
        \Drupal::database()->merge('txc_import_progress')
          ->key(['id' => 2])
          ->fields([
            'csv_file' => $file_path,
            'profile_id' => $profileId,
          ])
          ->execute();
      }

      if (count($existingProfiles) == 0) {
        $this->output->writeln("\n\033[35m  >>>>>>>> No Existing profiles on file: " . $file_path . "\033[0m\n");
      }

      $this->processCsvRow($existingProfiles, $row_data, $file_path, $noUpdate, $forceUpdate, $skippedLogPath);
      $fileProgress->advance();
    }

    $existingProfiles = [];
    fclose($handle);
    $fileProgress->finish();
    $this->logger()->success("\nFinished processing " . basename($file_path));
  }



  /**
   * Process an individual CSV row.
   */
  protected function processCsvRow(array $existingProfiles, array $row, $file_path, $noUpdate, $forceUpdate, string $skippedLogPath) {

    // ✅ Stop any running cron jobs before processing the row
    // $this->membershipCommands->stopRunningCrons();

    $profile_id = $row['PID'] ?? '';
    $uid = $row['UID'] ?? '';
    $company_name = $row['company_name'] ?? '';
    $first_name = $this->normalizeAllCapsName((string) ($row['first_name'] ?? ''));
    $last_name = $this->normalizeAllCapsName((string) ($row['last_name'] ?? ''));
    $job_title = $row['Job Title'] ?? '';
    $suffix = $row['Suffix'] ?? '';
    $telephone = $row['Telephone'] ?? '';
    $date_of_birth = $row['Date of Birth'] ?? '';
    $profession = $row['Profession'] ?? '';
    $how_heard = $row['How'] ?? '';
    $firm_projects = $row['Firm Projects'] ?? '';
    $firm_project_others = $row['Firm Project Others'] ?? '';
    $address_line1 = $row['Address Line 1'] ?? '';
    $address_line2 = $row['Address Line 2'] ?? '';
    $city = $row['City'] ?? '';
    $state = $row['State'] ?? '';
    $zip = $row['Zip'] ?? '';
    $country = $row['Country'] ?? '';

    $file_name = basename($file_path);

    $profile = false;
    $profileChanged = NULL;
    $csvChanged = $this->extractTimestamp($row);

    if (empty($profile_id) || empty($uid)) {
      $reason = sprintf('Missing PID or UID (PID: %s, UID: %s)', $profile_id ?: 'N/A', $uid ?: 'N/A');
      $this->skipRow($skippedLogPath, $profile_id, $uid, $reason, $row, $csvChanged, $profileChanged);
      return;
    }

    // $this->output->writeln( print_r($existingProfiles,1));
    // $this->output->writeln( count($existingProfiles));
    // die();

    // 🛑 Check against preloaded profiles.
    if (isset($existingProfiles[$profile_id])) {
      $this->duplicate++;
      if ($noUpdate) {
        $reason = sprintf('--no-update set; skipping update for profile %s', $profile_id);
        $this->skipRow($skippedLogPath, $profile_id, $uid, $reason, $row, $csvChanged, $profileChanged);
        return;
      } else {
        // Load profile for updating.
        $profile_storage = \Drupal::entityTypeManager()->getStorage('profile');
        $profile = $profile_storage->load($profile_id);

        if ($profile && $profile->bundle() !== 'contact_information') {
          $reason = sprintf("Profile ID %s is not type 'contact_information'", $profile_id);
          $this->skipRow($skippedLogPath, $profile_id, $uid, $reason, $row, $csvChanged, $profileChanged);
          return;
        }
      }
    }

    // - If update then check for changes:

    if ($profile && !$forceUpdate) {
      if ($csvChanged !== NULL) {
        $profileChanged = (int) $profile->getChangedTime();
        if ($profileChanged > 0 && $profileChanged > $csvChanged) {
          if (!$this->addressValuesDiffer($profile, $address_line1, $address_line2, $city, $state, $zip, $country)) {
            $reason = sprintf(
              'Existing profile newer (%s) than CSV (%s)',
              $this->formatTimestamp($profileChanged),
              $this->formatTimestamp($csvChanged)
            );
            $this->skipRow($skippedLogPath, $profile_id, $uid, $reason, $row, $csvChanged, $profileChanged);
            return;
          }
        }
      }
      $changesDetected = false;

      // Retrieve field definitions dynamically.
      $field_definitions = \Drupal::service('entity_field.manager')->getFieldDefinitions('profile', 'contact_information');

      foreach ($field_definitions as $field_name => $field_definition) {
        if (!$profile instanceof \Drupal\Core\Entity\FieldableEntityInterface) {
          $this->output->writeln("\nProfile object is not an entity. Profile ID: " . ($profile_id ?? 'N/A') . "\n");
          return;
        }
        if ($profile->hasField($field_name) && isset($row[$field_name])) {
          $new_value = trim($row[$field_name]);
          $existing_value = $profile->get($field_name)->getValue();

          // Handle different field types.
          if ($field_definition->getType() === 'entity_reference' && $field_definition->getSetting('target_type') === 'taxonomy_term') {
            // Compare taxonomy term references.
            $new_term_ids = array_map('intval', TxcImportHelper::txc_getOrCreateTaxonomyTerm($new_value, $field_definition->getSetting('target_bundles')[0]));
            $existing_term_ids = array_map(fn($item) => (int) $item['target_id'], $existing_value);

            if (array_diff($new_term_ids, $existing_term_ids) || array_diff($existing_term_ids, $new_term_ids)) {
              $changesDetected = true;
              break;
            }
          } elseif ($field_definition->getType() === 'entity_reference' && $field_definition->getSetting('target_type') === 'paragraph') {
            // Compare paragraph references.
            $existing_paragraphs = $profile->get($field_name)->referencedEntities();
            $new_paragraph_values = array_filter(explode(',', $new_value));

            if (count($existing_paragraphs) !== count($new_paragraph_values)) {
              $changesDetected = true;
              break;
            }

            foreach ($existing_paragraphs as $index => $paragraph) {
              if ($paragraph->label() !== trim($new_paragraph_values[$index])) {
                $changesDetected = true;
                break;
              }
            }
          } else {
            // Compare regular field values.
            if ($existing_value[0]['value'] ?? NULL !== $new_value) {
              $changesDetected = true;
              break;
            }
          }
        }
      }
      if (!$changesDetected && $this->addressValuesDiffer($profile, $address_line1, $address_line2, $city, $state, $zip, $country)) {
        $changesDetected = true;
      }

      if (!$changesDetected) {
        $this->printRowStatus('info', "No changes detected for Profile ID: $profile_id.");
        return;
      }
    }

    if (!$profile) {

      // $this->output->writeln(print_r($existingProfiles, 1));
      // $this->output->writeln(count($existingProfiles));
      // $this->output->writeln("File: " . $file_name);
      // $this->output->writeln("Profiles ID: " . $profile_id);
      // // $this->output->writeln("Value in existing: " . $existingProfiles[$profile_id]);
      // die();

      // chekc if there is a user:
      $user_id = $uid;
      $profileId = $profile_id;
      $user = \Drupal\user\Entity\User::load($user_id);

      // $this->output->writeln("Profile Not Found - Attempting Creation: Profile ID: " . $profileId . ", User ID: " . $user_id);

      if (!$user) {
        $reason = sprintf('User %s not found for profile %s', $user_id ?: 'N/A', $profileId ?: 'N/A');
        \Drupal::logger('txc_csv_imports')->error("Skipping row: User with UID $user_id does not exist, on profile  $profileId");
        $this->skipRow($skippedLogPath, $profileId, $user_id, $reason, $row, $csvChanged, $profileChanged);
        return;
      }

      $profile = \Drupal\profile\Entity\Profile::create([
        'type' => 'contact_information',
        'uid' => $user_id,
        'profile_id' => $profileId,
      ]);

      if ($profile) {
        $this->printRowStatus('new', "Creating new profile for Profile ID: $profileId");
        $this->createdProfiles++;
      }
    } else {
      // Existing profile will be updated.
      $this->updatedProfiles++;
      $this->printRowStatus('updated');
    }

    // Convert date format.
    if (!empty($date_of_birth)) {
      $timestamp = strtotime($date_of_birth);
      $date_of_birth = $timestamp !== false ? date('Y-m-d\TH:i:s', $timestamp) : NULL;
    }

    // Set profile fields.
    $profile->set('field_d7_profile_id', $profile_id);
    $profile->set('field_d7_import_file_name', $file_name);
    $profile->set('field_company_name', $company_name);
    $profile->set('field_first_name', $first_name);
    $profile->set('field_last_name', $last_name);

    // ✅ Use TxcImportHelper for Taxonomy, Paragraphs, and Phone Fields.
    if (!empty($job_title)) {
      $profile->set('field_job_title', TxcImportHelper::txc_getOrCreateTaxonomyTerm($job_title, 'job_title'));
    }
    if (!empty($profession)) {
      $profile->set('field_profession', TxcImportHelper::txc_getOrCreateTaxonomyTerm($profession, 'profession'));
    }

    if (!empty($suffix)) {
      TxcImportHelper::txc_updateOrCreateParagraph(
        $profile,
        'field_suffix_paragraph',
        'suffix',
        'field_suffix',
        'suffix',
        $suffix,
        null,
        null,
        true
      );
    }

    if (!empty($telephone)) {
      $profile->set('field_telephone', TxcImportHelper::txc_getOrCreateTelephoneParagraph($telephone));
    }

    if (!empty($how_heard)) {
      TxcImportHelper::txc_updateOrCreateParagraph(
        $profile,
        'field_how_did_you_find_paragraph',
        'how_did_you_find_or_hear_about_t',
        'field_how_did_you_find_or_hear_a',
        'how_did_you_find_or_hear_about_t',
        $how_heard,
        null,
        null,
        true
      );
    }

    // Ensure at least one of the values is not empty before calling the function.
    if (!empty($firm_projects) || !empty($firm_project_others)) {
      TxcImportHelper::txc_updateOrCreateParagraph(
        $profile,
        'field_firm_project_scope_paragra',
        'firm_project_scope',
        'field_firm_project_scope',
        'firm_project_scope',
        $firm_projects,
        'field_firm_project_scope_other',
        $firm_project_others,
        true
      );
    }

    // Set address field.
    $country = $this->normalizeAddressCountry($country, $address_line1, $address_line2, $city, $state, $zip);
    $profile->set('address', [
      'address_line1' => $address_line1,
      'address_line2' => $address_line2,
      'locality' => $city,
      'administrative_area' => $state,
      'postal_code' => $zip,
      'country_code' => $country,
    ]);

    if (!empty($date_of_birth)) {
      $profile->set('field_date_of_birth', strtotime($date_of_birth));
    }

    // Save profile and log status.
    try {
      $profile->save();
    } catch (\Exception $e) {
      $this->logger()->error("\033[31mFailed to save profile: " . $e->getMessage() . "\033[0m");
      $this->errorProfiles++;
    }
  }

  protected function addressValuesDiffer($profile, string $addressLine1, string $addressLine2, string $city, string $state, string $zip, string $country): bool {
    if (!$profile->hasField('address')) {
      return FALSE;
    }

    $country = $this->normalizeAddressCountry($country, $addressLine1, $addressLine2, $city, $state, $zip);
    $existing = $profile->get('address')->first();
    if (!$existing) {
      return $this->hasAddressData($addressLine1, $addressLine2, $city, $state, $zip, $country);
    }

    $expected = [
      'address_line1' => $addressLine1,
      'address_line2' => $addressLine2,
      'locality' => $city,
      'administrative_area' => $state,
      'postal_code' => $zip,
      'country_code' => $country,
    ];
    foreach ($expected as $property => $value) {
      if ((string) ($existing->{$property} ?? '') !== (string) $value) {
        return TRUE;
      }
    }

    return FALSE;
  }

  protected function normalizeAddressCountry(string $country, string $addressLine1, string $addressLine2, string $city, string $state, string $zip): string {
    $country = strtoupper(trim($country));
    if ($country !== '') {
      return $country;
    }
    if (!$this->hasAddressData($addressLine1, $addressLine2, $city, $state, $zip, '')) {
      return '';
    }
    if (preg_match('/^[A-Z]\\d[A-Z][ -]?\\d[A-Z]\\d$/i', trim($zip))) {
      return 'CA';
    }
    return 'US';
  }

  protected function hasAddressData(string $addressLine1, string $addressLine2, string $city, string $state, string $zip, string $country): bool {
    return trim($addressLine1 . $addressLine2 . $city . $state . $zip . $country) !== '';
  }

  protected function fixAllCapsContactNames(): void {
    $storage = \Drupal::entityTypeManager()->getStorage('profile');
    $ids = $this->getAllCapsContactProfileIds();

    if (empty($ids)) {
      $this->logger()->success('No all-caps contact profile names found.');
      return;
    }

    $progress = new ProgressBar($this->output(), count($ids));
    $progress->setFormat("Fixing all-caps names [%bar%] %percent%% (%current%/%max%)");
    $progress->start();

    $checked = 0;
    $updated = 0;
    foreach (array_chunk($ids, 250, TRUE) as $chunk) {
      /** @var \Drupal\profile\Entity\Profile[] $profiles */
      $profiles = $storage->loadMultiple($chunk);
      foreach ($profiles as $profile) {
        $checked++;
        $original_changed = $profile->getChangedTime();
        $changed = FALSE;
        foreach (['field_first_name', 'field_last_name'] as $fieldName) {
          if (!$profile->hasField($fieldName) || $profile->get($fieldName)->isEmpty()) {
            continue;
          }
          $current = (string) $profile->get($fieldName)->value;
          $normalized = $this->normalizeAllCapsName($current);
          if ($normalized !== $current) {
            $profile->set($fieldName, $normalized);
            $changed = TRUE;
          }
        }
        if ($changed) {
          // Preserve the original updated timestamp; this is a data cleanup only.
          $profile->setChangedTime($original_changed);
          $profile->save();
          $updated++;
        }
        $progress->advance();
      }
      $storage->resetCache($chunk);
    }
    $progress->finish();
    $this->output()->writeln('');

    $this->logger()->success(sprintf('Checked %d all-caps candidate contact profiles. Updated %d name profiles.', $checked, $updated));
  }

  protected function getAllCapsContactProfileIds(): array {
    $database = \Drupal::database();
    $ids = [];

    foreach ([
      'profile__field_first_name' => 'field_first_name_value',
      'profile__field_last_name' => 'field_last_name_value',
    ] as $table => $column) {
      $query = $database->select($table, 'name_field');
      $query->join('profile', 'profile', 'profile.profile_id = name_field.entity_id');
      $query->fields('name_field', ['entity_id', $column]);
      $query->condition('profile.type', 'contact_information');
      $query->condition('name_field.deleted', 0);
      $query->isNotNull("name_field.$column");

      foreach ($query->execute() as $row) {
        if ($this->isAllCapsName((string) $row->{$column})) {
          $ids[(int) $row->entity_id] = (int) $row->entity_id;
        }
      }
    }

    ksort($ids);
    return $ids;
  }

  protected function normalizeAllCapsName(string $value): string {
    $trimmed = trim($value);
    if ($trimmed === '' || !$this->isAllCapsName($trimmed)) {
      return $value;
    }

    $converted = mb_convert_case(mb_strtolower($trimmed, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
    $converted = preg_replace_callback("/([\\s'-])([\\p{L}])/u", static function (array $matches): string {
      return $matches[1] . mb_strtoupper($matches[2], 'UTF-8');
    }, $converted);

    return $converted ?? $value;
  }

  protected function isAllCapsName(string $value): bool {
    if (!preg_match('/\\p{L}/u', $value)) {
      return FALSE;
    }
    if (mb_strlen($value, 'UTF-8') <= 2) {
      return FALSE;
    }

    $lettersOnly = preg_replace('/[^\\p{L}]/u', '', $value);
    if ($lettersOnly === NULL || mb_strlen($lettersOnly, 'UTF-8') <= 2) {
      return FALSE;
    }

    return $lettersOnly === mb_strtoupper($lettersOnly, 'UTF-8')
      && $lettersOnly !== mb_strtolower($lettersOnly, 'UTF-8');
  }

  // ✅ Function to display summary at the end.
  protected function displaySummary() {
    $totalProcessed = $this->createdProfiles + $this->updatedProfiles + $this->skippedProfiles;
    $combinedProcessed = $this->createdProfiles + $this->updatedProfiles;
    $this->output->writeln("\n\033[34mImport Summary\033[0m");
    $this->output->writeln("\033[32mTotal processed: {$totalProcessed}\033[0m");
    $this->output->writeln("\033[32mNew & Updated records:  {$combinedProcessed}\033[0m");
    $this->output->writeln("\033[32mNew records:  {$this->createdProfiles}\033[0m");
    $this->output->writeln("\033[33mUpdated records:  {$this->updatedProfiles}\033[0m");
    $this->output->writeln("\033[33mSkipped:  {$this->skippedProfiles}\033[0m");
    $this->output->writeln("\033[31mErrors:  {$this->errorProfiles}\033[0m");

    $this->output->writeln("\n\033[34mSkipped Reasons:\033[0m");
    if (empty($this->skipReasons)) {
      $this->output->writeln(" - None");
    }
    else {
      foreach ($this->skipReasons as $reason => $count) {
        $this->output->writeln(sprintf(" - %d × %s", $count, $reason));
      }
    }
  }

  /**
   * Validate the structure of a CSV file before processing.
   */
  protected function validateCsvFile($file_path, $delimiter = ';', $enclose = '"') {
    if (!file_exists($file_path) || !is_readable($file_path)) {
      $this->logger()->error("Cannot read file: " . basename($file_path));
      return FALSE;
    }

    $handle = fopen($file_path, 'r');
    if (!$handle) {
      return FALSE;
    }

    // Read the first row as the header.
    $header = fgetcsv($handle, 0, $delimiter, $enclose);
    if (!$header) {
      fclose($handle);
      return FALSE;
    }

    $header_count = count($header);
    $line_number = 1;
    $invalid_profiles = [];

    // Validate that each row has the same number of columns as the header.
    while (($row = fgetcsv($handle, 0, $delimiter, $enclose)) !== FALSE) {
      $line_number++;

      // 🛑 If column count doesn't match, log the issue
      if (count($row) !== $header_count) {
        $profile_id = $row[0] ?? 'N/A';
        $invalid_profiles[] = $profile_id;

        // Extract first 20 words from the row for debugging
        $row_text = implode(' ', $row);
        $row_snippet = implode(' ', array_slice(explode(' ', $row_text), 0, 20));

        $this->logger()->error("Invalid CSV format in file '@file' at line @line. Profile ID: @profile_id", [
          '@file' => basename($file_path),
          '@line' => $line_number,
          '@profile_id' => $profile_id,
        ]);

        // Print invalid row details
        echo "\n\033[31m❌ Invalid Row (Line $line_number in " . basename($file_path) . "):\033[0m\n";
        echo "\033[31m- Profile ID: $profile_id\033[0m\n";
        echo "\033[31m- Column Count: " . count($row) . " (Expected: $header_count)\033[0m\n";
        echo "\033[31m- First 20 words: $row_snippet\033[0m\n";

        fclose($handle);
        exit(1); // Stop execution
      }
    }

    fclose($handle);

    return TRUE;
  }

  /**
   * Ensure the required fields and their configuration exist before running imports.
   */
  private function ensureProfileFieldExists($field_name) {
    $entity_type = 'profile';
    $bundle = 'contact_information';

    // ✅ Check if field storage exists.
    $field_storage = FieldStorageConfig::load("$entity_type.$field_name");
    if (!$field_storage) {
      $field_storage = FieldStorageConfig::create([
        'field_name' => $field_name,
        'entity_type' => $entity_type,
        'type' => 'string',
        'cardinality' => 1,
        'translatable' => TRUE,
        'settings' => ['max_length' => 255],
      ]);
      $field_storage->save();
      $this->output->writeln("Created field storage for $field_name.");
    }

    // ✅ Check if the field is attached to the profile bundle.
    $field_config = FieldConfig::loadByName($entity_type, $bundle, $field_name);
    if (!$field_config) {
      $field_config = FieldConfig::create([
        'field_name' => $field_name,
        'entity_type' => $entity_type,
        'bundle' => $bundle,
        'label' => $field_name === 'field_d7_profile_id' ? 'D7 Profile ID' : 'D7 Import File Name',
        'settings' => [],
        'required' => FALSE,
      ]);
      $field_config->save();
      $this->output->writeln("Attached field $field_name to bundle $bundle.");
    }

    // ✅ Ensure field configuration exists in Drupal.
    $config_name = "field.field.$entity_type.$bundle.$field_name";
    $config = \Drupal::configFactory()->getEditable($config_name);
    if ($config->isNew()) {
      $config->set('field_name', $field_name)
        ->set('entity_type', $entity_type)
        ->set('bundle', $bundle)
        ->save();
      $this->output->writeln("Created configuration entry for $field_name.");
    } else {
      $this->output->writeln("Configuration for $field_name already exists.");
    }

    // ✅ Clear relevant caches to make sure the field is fully registered.
    \Drupal::service('cache.discovery')->deleteAll();
    \Drupal::service('cache.config')->deleteAll();
    \Drupal::service('entity_type.manager')->clearCachedDefinitions();

    $this->logger()->success("Field $field_name is fully registered, configured, and caches cleared.");
  }

  /**
   * NEW: Initialize or clear the duplicate tracking table.
   */
  protected function initDuplicateTable() {
    $connection = \Drupal::database();
    $schema = $connection->schema();

    if (!$schema->tableExists('txc_csv_import_duplicates')) {
      $schema->createTable('txc_csv_import_duplicates', [
        'fields' => [
          'id' => [
            'type' => 'serial',
            'not null' => TRUE,
          ],
          'unique_key' => [
            'type' => 'varchar',
            'length' => 255,
            'not null' => TRUE,
          ],
          'csv_data' => [
            'type' => 'text',
            'not null' => TRUE,
          ],
          'is_duplicate' => [
            'type' => 'int',
            'not null' => TRUE,
            'default' => 0,
          ],
        ],
        'primary key' => ['id'],
        'indexes' => [
          'unique_key_index' => ['unique_key'],
        ],
      ]);
      $this->output->writeln("Created duplicate tracking table 'txc_csv_import_duplicates'.");
    } else {
      // Clear the table for a new import process.
      $connection->truncate('txc_csv_import_duplicates')->execute();
      $this->output->writeln("Cleared duplicate tracking table 'txc_csv_import_duplicates'.");
    }
  }


  /**
   * Deletes the duplicate tracking table from the database.
   *
   * @command txc-import:delete-duplicate-table
   * @aliases txc-delete-duplicates
   * @usage drush txc-import:delete-duplicate-table
   *   Deletes the 'txc_csv_import_duplicates' table.
   */
  public function deleteDuplicateTable() {
    $connection = \Drupal::database();
    $schema = $connection->schema();
    if ($schema->tableExists('txc_csv_import_duplicates')) {
      $schema->dropTable('txc_csv_import_duplicates');
      $this->logger()->success("Duplicate tracking table 'txc_csv_import_duplicates' has been deleted.");
    } else {
      $this->output->writeln("Duplicate tracking table 'txc_csv_import_duplicates' does not exist.");
    }
  }

  private function skipRow(?string $skippedLogPath, ?string $profileId, ?string $userId, string $reason, array $row, ?int $csvChanged, ?int $profileChanged, bool $record = TRUE): void {
    $this->skippedProfiles++;
    $this->recordSkipReason($reason);
    $this->printRowStatus('skipped', $reason);
    if ($record && $skippedLogPath) {
      $this->logSkippedContact($skippedLogPath, $profileId, $userId, $reason, $csvChanged, $profileChanged, $row);
    }
  }

  private function logSkippedContact(string $path, ?string $profileId, ?string $userId, string $reason, ?int $csvChanged, ?int $profileChanged, array $row): void {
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

  private function ensureDirectory(string $directory): void {
    if (!is_dir($directory)) {
      mkdir($directory, 0775, TRUE);
    }
  }

  private function formatTimestamp(?int $timestamp): string {
    if (!$timestamp) {
      return 'n/a';
    }

    return gmdate('Y-m-d H:i:s', $timestamp);
  }

  private function recordSkipReason(string $reason): void {
    $normalized = $this->normalizeSkipReason($reason);
    $this->skipReasons[$normalized] = ($this->skipReasons[$normalized] ?? 0) + 1;
  }

  private function normalizeSkipReason(string $reason): string {
    $reason = trim($reason);
    $patterns = [
      'Missing PID or UID' => 'Missing PID or UID',
      '--no-update set; skipping update' => 'Duplicate skipped (--no-update)',
      'not type \'contact_information\'' => 'Profile type mismatch',
      'Existing profile newer' => 'Existing profile newer than CSV',
      'not found for profile' => 'User not found for profile',
    ];

    foreach ($patterns as $needle => $label) {
      if (stripos($reason, $needle) !== FALSE) {
        return $label;
      }
    }

    return preg_replace('/\s+/', ' ', $reason);
  }

  protected function printRowStatus(string $status, string $message = '') {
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
    default:
      $color = "\033[0m"; // Reset color
      $statusText = "Unknown status";
      break;
    }

    if ($message) {
      $statusText .= ", reason: $message";
    }

    // Print message in the terminal on the second line after "Overall"
    // $this->output()->writeln("\033[2F\033[K" . $color . $statusText . "\033[0m");
    $this->output()->writeln("\033[1A\r\033[K" . $color . $statusText . "\033[0m");
  }

  /**
   * Fetches existing profile IDs in bulk from the database.
   */
  private function fetchExistingProfiles(array $profileIdsInCsv) {

    $existingProfiles = [];

    if (empty($profileIdsInCsv)) {
      return;
    }

    $query = \Drupal::database()->select('profile', 'p');
    $query->fields('p', ['profile_id']);
    $query->condition('p.type', 'contact_information'); // Correct way to filter by profile type
    $query->condition('p.profile_id', $profileIdsInCsv, 'IN');
    $result = $query->execute()->fetchCol();

    $existingProfiles = array_flip($result);

    return $existingProfiles;
  }

  /**
   * Extract a best-guess timestamp from the CSV row.
   */
  protected function extractTimestamp(array $row): ?int {
    $candidateKeys = [
      'changed',
      'updated',
      'updated_at',
      'modified',
      'modified_at',
      'last_updated',
      'last updated',
      'lastupdated',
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
   * Removes extra profiles.
   */

   protected function removeExtraProfiles() {
    $this->output()->writeln("Removing extra profiles...");

    // Fetch the IDs of profiles that need to be deleted
    $ids = \Drupal::database()->query("
        SELECT p.profile_id 
        FROM profile p 
        JOIN profile__field_d7_profile_id f 
        ON p.profile_id = f.entity_id 
        WHERE p.type = 'contact_information' 
        AND p.profile_id != f.field_d7_profile_id_value;
    ")->fetchCol();

    $batch_size = 100; // Set batch size to avoid long-running transactions
    $total = count($ids);
    $deleted_count = 0;

    if ($total === 0) {
      $this->output()->writeln("ℹ️  No profiles found for deletion.");
      return;
    }

    // Initialize output and progress bar
    $output = new ConsoleOutput();
    $progressBar = new ProgressBar($output, $total);
    $progressBar->setFormat("Deleting Profiles [%bar%] %percent%% (%current%/%max%)");
    $progressBar->start();

    // Set up signal handling for Ctrl+C (SIGINT) to allow graceful stopping
    declare(ticks=1);
    pcntl_signal(SIGINT, function () use ($output) {
      $output->writeln("\n⛔ Process interrupted. Stopping deletion.");
      exit(1);
    });

    // Entity storage for deletion
    $storage = \Drupal::entityTypeManager()->getStorage('profile');

    // Process deletions in chunks
    foreach (array_chunk($ids, $batch_size) as $chunk) {
      if (function_exists('pcntl_signal_dispatch')) {
        pcntl_signal_dispatch(); // Allow handling of Ctrl+C
      }

      $entities = $storage->loadMultiple($chunk);
      $storage->delete($entities);

      $deleted_count += count($entities);
      $progressBar->advance(count($entities));
    }

    $progressBar->finish();
    $this->output()->writeln("\n✅ Finished deleting $deleted_count profiles.");
  }

}
