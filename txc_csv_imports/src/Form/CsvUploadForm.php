<?php

namespace Drupal\txc_csv_imports\Form;

use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\file\Entity\File;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Batch\BatchBuilder;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\field\Entity\FieldConfig;


/**
 * Provides a CSV upload form for importing profiles.
 */
class CsvUploadForm extends FormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId() {
    return 'txc_csv_imports_upload_form';
  }


  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state) {
    // Define the directory path.
    $csv_directory = DRUPAL_ROOT . '/../d7_contact_profiles';

    // Check if the directory exists and count the .csv files.
    if (file_exists($csv_directory) && is_dir($csv_directory)) {
      $csv_files = glob($csv_directory . '/*.csv');
      $file_count = count($csv_files);
    } else {
      $file_count = 0; // If the directory doesn't exist, set file count to 0.
    }

    // Provide instructions for the user.
    $form['instructions'] = [
      '#markup' => $this->t('<p><br>Number of files found: <strong>@count</strong>.</p>', [
        '@directory' => $csv_directory,
        '@count' => $file_count,
      ]),
    ];

    // Add a submit button for starting the import process.
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Import Profiles'),
    ];

    return $form;
  }


  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    // No validation required as we're processing files from a directory.
  }



  /**
   * {@inheritdoc}
   */
 /**
 * {@inheritdoc}
 */
public function submitForm(array &$form, FormStateInterface $form_state) {
  $entity_type = 'contact_information'; // Adjust if necessary

  // 🔍 Check if the field exists, create it if missing.
  self::ensureProfileFieldExists('profile', $entity_type, 'field_d7_profile_id');
  self::ensureProfileFieldExists('profile', $entity_type, 'field_d7_import_file_name');


  // Define the directory path (above the web root).
  $csv_directory = DRUPAL_ROOT . '/../d7_contact_profiles';

  // Check if the directory exists.
  if (!file_exists($csv_directory) || !is_dir($csv_directory)) {
    $this->messenger()->addError($this->t('The directory "@dir" does not exist.', ['@dir' => $csv_directory]));
    return;
  }

  // Scan the directory for CSV files.
  $csv_files = glob($csv_directory . '/*.csv');
  if (empty($csv_files)) {
    $this->messenger()->addError($this->t('No CSV files found in the directory "@dir".', ['@dir' => $csv_directory]));
    return;
  }

  // Validate each CSV file before proceeding.
  foreach ($csv_files as $file_path) {
    if (!self::validate_csv_file($file_path)) {
      $this->messenger()->addError($this->t('The file "@file" is invalid and cannot be processed.', ['@file' => basename($file_path)]));
      return; // Stop processing if any file is invalid.
    }
  }

  // Initialize batch process.
  $batch = [
    'title' => $this->t('Importing profiles from CSV files'),
    'operations' => [],
    'finished' => [static::class, 'batchFinished'],
  ];

  // Add each CSV file as a batch operation.
  foreach ($csv_files as $file_path) {
    $batch['operations'][] = [
      [static::class, 'processCsvFile'],
      [$file_path],
    ];
  }

  // Set the batch process.
  batch_set($batch);}


  /**
   * Process a single CSV file.
   */
  public static function processCsvFile($file_path, &$context) {
    // Open the file for reading.
    $handle = fopen($file_path, 'r');
    if (!$handle) {
      \Drupal::logger('txc_csv_imports')->error('Failed to open file: @file', ['@file' => $file_path]);
      return;
    }

    // Read the header row.
    $header = fgetcsv($handle, 0, ';', '"');
    if (!$header) {
      fclose($handle);
      \Drupal::logger('txc_csv_imports')->error('Failed to read header row from file: @file', ['@file' => $file_path]);
      return;
    }

    // Process rows.
    $row_count = 0;
    while (($row = fgetcsv($handle, 0, ';', '"')) !== FALSE) {
      // Trim whitespace and quotes around each value.
      $row = array_map(function ($value) {
        return trim($value, " \t\n\r\0\x0B\"");
      }, $row);

      // Ensure the row matches the header length.
      if (count($header) !== count($row)) {
        \Drupal::logger('txc_csv_imports')->warning('Row @row_num has an inconsistent number of columns. Skipping.', [
          '@row_num' => $row_count + 1,
        ]);
        continue;
      }

      $data = array_combine($header, $row);

      // Process the data.
      // \Drupal::logger('txc_csv_imports')->notice('Processing row: @data', ['@data' => json_encode($data)]);

      // Call `processCsvRow()` for each row.
      self::processCsvRow($data, $row_count + 1, $file_path, $context);

      // Increment the row count.
      $row_count++;
    }

    fclose($handle);

    // Add results to batch context.
    if (!isset($context['results']['files'])) {
      $context['results']['files'] = [];
    }
    $context['results']['files'][] = basename($file_path);
    $context['results']['rows'] = ($context['results']['rows'] ?? 0) + $row_count;

    $context['message'] = t('Processed file @file with @count rows.', [
      '@file' => basename($file_path),
      '@count' => $row_count,
    ]);

  }

  function validate_csv_file($file_path, $delimiter = ';', $enclose = '"' ) {
    $handle = fopen($file_path, 'r');
    if (!$handle) {
      \Drupal::logger('txc_csv_imports')->error('Failed to open file: @file', ['@file' => $file_path]);
      return FALSE;
    }
  
    $header = fgetcsv($handle, 0, $delimiter, $enclose);
    if (!$header) {
      fclose($handle);
      \Drupal::logger('txc_csv_imports')->error('Failed to read header row from file: @file', ['@file' => $file_path]);
      return FALSE;
    }
  
    $header_count = count($header);
    $line_number = 1;
  
    while (($row = fgetcsv($handle, 0, $delimiter, $enclose)) !== FALSE) {
      $line_number++;
      if (count($row) !== $header_count) {
        \Drupal::logger('txc_csv_imports')->warning('File "@file" has an inconsistent row at line @line. Header count: @header_count, Row count: @row_count. Row data: @row', [
          '@file' => $file_path,
          '@line' => $line_number,
          '@header_count' => $header_count,
          '@row_count' => count($row),
          '@row' => json_encode($row),
        ]);
        return FALSE; // Stop validation and mark the file as invalid.
      }
    }
  
    fclose($handle);
    return TRUE;
  }


  /**
   * Process a single CSV row.
   */
  public static function processCsvRow(array $row, $row_number, $file_path, &$context) {
    // Ensure context counters are initialized.
    if (!isset($context['results']['created'])) {
      $context['results']['created'] = 0;
    }
    if (!isset($context['results']['updated'])) {
      $context['results']['updated'] = 0;
    }
    if (!isset($context['results']['errors'])) {
      $context['results']['errors'] = 0;
    }

    // Extract the file name from the full path.
    $file_name = basename($file_path);
  
    // Extract values from the CSV row.
    $profile_id = $row['PID'] ?? '';
    $uid = $row['UID'] ?? '';
    $company_name = $row['company_name'] ?? '';
    $first_name = self::normalizeAllCapsName((string) ($row['first_name'] ?? ''));
    $last_name = self::normalizeAllCapsName((string) ($row['last_name'] ?? ''));
    $job_title = $row['Job Title'] ?? '';
    $suffix = $row['Suffix'] ?? '';
    $telephone = $row['Telephone'] ?? '';
    // $date_of_birth = $row['Date of Birth'] ?? '';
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

    // Convert Date of Birth to Drupal-compatible format.
    if (!empty($date_of_birth)) {
      // Convert to UNIX timestamp
      $timestamp = strtotime($date_of_birth);
      if ($timestamp !== false) {
          // Option 1: Convert to 'YYYY-MM-DDTHH:MM:SS' (ISO 8601 format for datetime fields)
          $date_of_birth = date('Y-m-d\TH:i:s', $timestamp);

          // Option 2: Convert to UNIX timestamp (if required for storage)
          // $date_of_birth = $timestamp;
      } else {
          // Log error if date conversion fails
          $context['results']['errors']++;
          \Drupal::logger('txc_migration')->error("Invalid date format in row {$row_number}: '{$date_of_birth}'");
          $date_of_birth = NULL;
      }
    }
  
    // Check for required fields.
    if (empty($profile_id) || empty($uid)) {
      \Drupal::logger('txc_csv_imports')->warning('Row @number skipped: Missing PID or UID.', [
        '@number' => $row_number,
      ]);
      $context['results']['errors']++;
      return;
    }
  
    try {
      // Load existing profile or create a new one.
      $profile_storage = \Drupal::entityTypeManager()->getStorage('profile');
      $profiles = $profile_storage->loadByProperties([
        'uid' => $uid,
        'type' => 'contact_information',
        'profile_id' => $profile_id,
      ]);
  
      $profile = is_array($profiles) ? reset($profiles) : null; // Check if $profiles is an array.
  
      if (!$profile) {
        try {
          // Create a new profile.
          $profile = $profile_storage->create([
            'type' => 'contact_information',
            'uid' => $uid,
            'profile_id' => $profile_id,
            'created' => REQUEST_TIME,
            'changed' => REQUEST_TIME,
          ]);
          $context['results']['created']++;
        } catch (\Exception $e) {
          \Drupal::logger('txc_csv_imports')->error('Error creating profile for row @number: @message', [
            '@number' => $row_number,
            '@message' => $e->getMessage(),
          ]);
          $context['results']['create_errors']++;
          return; // Skip further processing for this row.
        }
      } else {
        try {
          // Update profile fields here as per your existing logic.
          $context['results']['updated']++;
        } catch (\Exception $e) {
          \Drupal::logger('txc_csv_imports')->error('Error updating profile for row @number: @message', [
            '@number' => $row_number,
            '@message' => $e->getMessage(),
          ]);
          $context['results']['update_errors']++;
          return; // Skip further processing for this row.
        }
      }
  
      // Map CSV values to profile fields.
      $profile->set('field_d7_profile_id', $profile_id);
      $profile->set('field_company_name', $company_name);
      $profile->set('field_first_name', $first_name);
      $profile->set('field_last_name', $last_name);
  
      // Handle taxonomy term lookups for job title and profession.
      if (!empty($job_title)) {
        $profile->set('field_job_title', self::getOrCreateTaxonomyTerm($job_title, 'job_title'));
      }
      if (!empty($profession)) {
        $profile->set('field_profession', self::getOrCreateTaxonomyTerm($profession, 'profession'));
      }
  
      // Handle the suffix field as a taxonomy term within a paragraph.
      if (!empty($suffix)) {
        self::updateOrCreateParagraph(
          $profile,
          'field_suffix_paragraph',
          'suffix',
          'field_suffix',
          'suffix',
          $suffix,
          true
        );
      }
  
      // Handle the telephone field as a paragraph entity.
      if (!empty($telephone)) {
        $profile->set('field_telephone', self::getOrCreateTelephoneParagraph($telephone));
      }
  
      // Handle the "how heard" field as a taxonomy term within a paragraph.
      if (!empty($how_heard)) {
        self::updateOrCreateParagraph(
          $profile,
          'field_how_did_you_find_paragraph',
          'how_did_you_find_or_hear_about_t',
          'field_how_did_you_find_or_hear_a',
          'how_did_you_find_or_hear_about_t',
          $how_heard,
          true
        );
      }
  
      // Handle firm projects field.
      self::updateOrCreateParagraph(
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
  
      // Handle address field mapping.
      $country = self::normalizeAddressCountry($country, $address_line1, $address_line2, $city, $state, $zip);
      $profile->set('address', [
        'address_line1' => $address_line1,
        'address_line2' => $address_line2,
        'locality' => $city,
        'administrative_area' => $state,
        'postal_code' => $zip,
        'country_code' => $country,
      ]);
  
      // Handle date of birth if available.
      if (!empty($date_of_birth)) {
        $profile->set('field_date_of_birth', strtotime($date_of_birth));
      }

      // Add the file name to the field.
      $profile->set('field_d7_import_file_name', $file_name);
  
      // Save the profile.
      $profile->save();
    } catch (\Drupal\Core\Entity\EntityStorageException $e) {
      // Handle storage-specific exceptions (e.g., duplicate IDs).
      \Drupal::logger('txc_csv_imports')->error('Entity storage error on row @number: @message', [
        '@number' => $row_number,
        '@message' => $e->getMessage(),
      ]);
      $context['results']['errors']++;
    } catch (\Exception $e) {
      // Handle any other general exceptions.
      \Drupal::logger('txc_csv_imports')->error('Error processing row @number: @message', [
        '@number' => $row_number,
        '@message' => $e->getMessage(),
      ]);
      $context['results']['errors']++;
    }
  }

  protected static function normalizeAddressCountry(string $country, string $addressLine1, string $addressLine2, string $city, string $state, string $zip): string {
    $country = strtoupper(trim($country));
    if ($country !== '') {
      return $country;
    }
    if (trim($addressLine1 . $addressLine2 . $city . $state . $zip) === '') {
      return '';
    }
    if (preg_match('/^[A-Z]\d[A-Z][ -]?\d[A-Z]\d$/i', trim($zip))) {
      return 'CA';
    }
    return 'US';
  }

  protected static function normalizeAllCapsName(string $value): string {
    $trimmed = trim($value);
    if ($trimmed === '' || !self::isAllCapsName($trimmed)) {
      return $value;
    }

    $converted = mb_convert_case(mb_strtolower($trimmed, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
    $converted = preg_replace_callback("/([\\s'-])([\\p{L}])/u", static function (array $matches): string {
      return $matches[1] . mb_strtoupper($matches[2], 'UTF-8');
    }, $converted);

    return $converted ?? $value;
  }

  protected static function isAllCapsName(string $value): bool {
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


  /**
   * Batch finished callback.
   */
  public static function batchFinished($success, $results, $operations) {
    if ($success) {
      $created_count = $results['created'] ?? 0;
      $updated_count = $results['updated'] ?? 0;
      $error_count = $results['errors'] ?? 0;
      $create_error_count = $results['create_errors'] ?? 0;
      $update_error_count = $results['update_errors'] ?? 0;
      $row_count = $results['rows'] ?? 0;
  
      \Drupal::messenger()->addStatus(t('Successfully processed @count rows.', [
        '@count' => $row_count,
      ]));
  
      \Drupal::messenger()->addStatus(t('Profiles created: @created', [
        '@created' => $created_count,
      ]));
  
      \Drupal::messenger()->addStatus(t('Profiles updated: @updated', [
        '@updated' => $updated_count,
      ]));

      if ($update_error_count > 0) {
        \Drupal::messenger()->addError(t('There were @errors errors during update processing. Please check the logs for details.', [
          '@errors' => $update_error_count,
        ]));
      }
      
      if ($create_error_count > 0) {
        \Drupal::messenger()->addError(t('There were @errors errors during creating new processing. Please check the logs for details.', [
          '@errors' => $create_error_count,
        ]));
      }
      
      if ($error_count > 0) {
        \Drupal::messenger()->addError(t('There were @errors errors during processing. Check the logs for details.', [
          '@errors' => $error_count,
        ]));
      }
  
      // if (!empty($results['files'])) {
      //   foreach ($results['files'] as $file) {
      //     \Drupal::messenger()->addStatus(t('- @file', ['@file' => $file]));
      //   }
      // }
    } else {
      \Drupal::messenger()->addError(t('An error occurred during processing.'));
    }
  }
  

/**
 * Create or update paragraphs for a profile field based on CSV data.
 *
 * @param \Drupal\profile\Entity\Profile $profile
 *   The profile entity to update.
 * @param string $profile_field
 *   The profile field referencing the paragraphs.
 * @param string $paragraph_type
 *   The paragraph type to create or update.
 * @param string $taxonomy_field
 *   The field name in the paragraph referencing the taxonomy term.
 * @param string $vocabulary
 *   The vocabulary ID for the taxonomy terms.
 * @param string $values
 *   Comma-separated values to process for taxonomy terms.
 * @param string|null $additional_field
 *   (Optional) The field name in the paragraph for additional values.
 * @param string|null $additional_value
 *   (Optional) The value to set for the additional field.
 * @param string|false $single_paragraph
 *   (Optional) Process single pargarphs for multiple taxonomies, deafult preocess multiple pragraphs per taxonomy.
 */
protected static function updateOrCreateParagraph(
  $profile,
  $profile_field,
  $paragraph_type,
  $taxonomy_field,
  $vocabulary,
  $values,
  $additional_field = null,
  $additional_value = null,
  $single_paragraph = false // New parameter
) {
  // If there are no values to process, return early.
  if (empty($values) && empty($additional_value)) {
    \Drupal::logger('txc_csv_imports')->debug('No values provided for @field; skipping. for profile: @profile', [
      '@field' => $profile_field,
      '@porfile' => print_r($profile,1)
    ]);
    // Log all incoming values for debugging
    // \Drupal::logger('txc_csv_imports')->notice('Processing updateOrCreateParagraph with the following data:');
    // \Drupal::logger('txc_csv_imports')->notice('Profile Field: @profile_field', ['@profile_field' => $profile_field]);
    // \Drupal::logger('txc_csv_imports')->notice('Paragraph Type: @paragraph_type', ['@paragraph_type' => $paragraph_type]);
    // \Drupal::logger('txc_csv_imports')->notice('Taxonomy Field: @taxonomy_field', ['@taxonomy_field' => $taxonomy_field]);
    // \Drupal::logger('txc_csv_imports')->notice('Vocabulary: @vocabulary', ['@vocabulary' => $vocabulary]);
    // \Drupal::logger('txc_csv_imports')->notice('Additional Field: @additional_field', ['@additional_field' => $additional_field ?: 'N/A']);
    // \Drupal::logger('txc_csv_imports')->notice('Additional Value: @additional_value', ['@additional_value' => $additional_value ?: 'N/A']);
    // \Drupal::logger('txc_csv_imports')->notice('Single Paragraph Mode: @single_paragraph', ['@single_paragraph' => $single_paragraph ? 'TRUE' : 'FALSE']);

    return;
  }

  // Normalize $values into an array.
  if (!is_array($values)) {
    $values = is_string($values) ? explode(',', $values) : [$values];
  }

  // Trim whitespace and filter empty values.
  $values = array_filter(array_map('trim', $values));

  // Retrieve existing paragraphs for the profile.
  $paragraph_storage = \Drupal::entityTypeManager()->getStorage('paragraph');
  $existing_paragraphs = $profile->get($profile_field)->referencedEntities();

  // If processing in single paragraph mode.
  if ($single_paragraph) {
    // Get the first existing paragraph or create a new one.
    $paragraph = !empty($existing_paragraphs) ? reset($existing_paragraphs) : $paragraph_storage->create(['type' => $paragraph_type]);

    // Get or create taxonomy terms for all values.
    $term_ids = self::getOrCreateTaxonomyTerm($values, $vocabulary);
    if (empty($term_ids)) {
      \Drupal::logger('txc_csv_imports')->error('No term IDs could be created for values "@values" in vocabulary "@vocabulary".', [
        '@values' => implode(', ', $values),
        '@vocabulary' => $vocabulary,
      ]);
      return;
    }

    // Set the taxonomy field with all term IDs.
    if ($paragraph->hasField($taxonomy_field)) {
      $paragraph->set($taxonomy_field, $term_ids);
    } else {
      \Drupal::logger('txc_csv_imports')->error('Field @field does not exist on the paragraph type @type.', [
        '@field' => $taxonomy_field,
        '@type' => $paragraph_type,
      ]);
      return;
    }

    // Validate and set the additional field if provided.
    if ($additional_field && $additional_value) {
      if ($paragraph->hasField($additional_field)) {
        $paragraph->set($additional_field, $additional_value);
      } else {
        \Drupal::logger('txc_csv_imports')->error('Additional field @field does not exist on the paragraph type @type.', [
          '@field' => $additional_field,
          '@type' => $paragraph_type,
        ]);
      }
    }

    // Save the paragraph and update the profile field.
    $paragraph->save();
    $profile->set($profile_field, [
      ['target_id' => $paragraph->id(), 'target_revision_id' => $paragraph->getRevisionId()],
    ]);
  } else {
    // Map existing paragraphs by taxonomy term ID for easier lookup.
    $existing_paragraphs_map = [];
    foreach ($existing_paragraphs as $paragraph) {
      if ($paragraph->hasField($taxonomy_field)) {
        $term_ids = $paragraph->get($taxonomy_field)->target_id;
        $existing_paragraphs_map[$term_ids] = $paragraph;
      }
    }

    // Create a new array to store updated paragraph references.
    $paragraph_values = [];

    // Loop through each value and handle paragraphs.
    foreach ($values as $value) {
      // Get or create taxonomy term for the current value.
      $term_ids = self::getOrCreateTaxonomyTerm([$value], $vocabulary);
      if (empty($term_ids)) {
        \Drupal::logger('txc_csv_imports')->error('No term ID could be created for value "@value" in vocabulary "@vocabulary".', [
          '@value' => $value,
          '@vocabulary' => $vocabulary,
        ]);
        continue;
      }

      $term_id = reset($term_ids); // Get the first (and expected only) term ID.

      // Check if a paragraph already exists for this taxonomy term.
      if (isset($existing_paragraphs_map[$term_id])) {
        // Reuse the existing paragraph.
        $paragraph = $existing_paragraphs_map[$term_id];
        unset($existing_paragraphs_map[$term_id]); // Mark it as processed.
      } else {
        // Create a new paragraph for this taxonomy term.
        $paragraph = $paragraph_storage->create(['type' => $paragraph_type]);

        // Set the taxonomy field.
        if ($paragraph->hasField($taxonomy_field)) {
          $paragraph->set($taxonomy_field, $term_id);
        } else {
          \Drupal::logger('txc_csv_imports')->error('Field @field does not exist on the paragraph type @type.', [
            '@field' => $taxonomy_field,
            '@type' => $paragraph_type,
          ]);
          continue;
        }

        // Validate and set the additional field if provided.
        if ($additional_field && $additional_value) {
          if ($paragraph->hasField($additional_field)) {
            $paragraph->set($additional_field, $additional_value);
          } else {
            \Drupal::logger('txc_csv_imports')->error('Additional field @field does not exist on the paragraph type @type.', [
              '@field' => $additional_field,
              '@type' => $paragraph_type,
            ]);
          }
        }

        // Save the new paragraph.
        $paragraph->save();
      }

      // Add the paragraph to the list of updated paragraph references.
      $paragraph_values[] = [
        'target_id' => $paragraph->id(),
        'target_revision_id' => $paragraph->getRevisionId(),
      ];
    }

    // Remove paragraphs for taxonomy terms not in the provided values.
    foreach ($existing_paragraphs_map as $unused_paragraph) {
      $unused_paragraph->delete();
    }

    // Set the updated paragraph field on the profile.
    $profile->set($profile_field, $paragraph_values);
  }
}



  /**
   * Get or create taxonomy terms by name (case-insensitive).
   *
   * @param string|array $term_names
   *   A single term name as a string or multiple terms as a comma-separated string/array.
   * @param string $vocabulary
   *   The vocabulary ID to which the terms belong.
   *
   * @return array
   *   An array of taxonomy term IDs.
   */
  protected static function getOrCreateTaxonomyTerm($term_names, $vocabulary) {
    $term_storage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
    $term_ids = [];
  
    // Convert the input to an array if it's a string.
    if (is_string($term_names)) {
      $term_names = array_map('trim', explode(',', $term_names));
    }
  
    foreach ($term_names as $term_name) {
      if (empty($term_name)) {
        continue;
      }
  
      // Convert the term name to lowercase for case-insensitive comparison.
      $term_name_lower = strtolower($term_name);
  
      // Perform a case-insensitive search for the term.
      $query = \Drupal::database()->select('taxonomy_term_field_data', 't');
      $query->fields('t', ['tid']);
      $query->condition('t.name', $term_name, '=');
      $query->condition('t.vid', $vocabulary, '=');
      $query->where('LOWER(t.name) = :lower_name', [':lower_name' => $term_name_lower]);
      $result = $query->execute()->fetchField();
  
      // If a term exists, add its ID to the array.
      if ($result) {
        $term_ids[] = $result;
      } else {
        // Otherwise, create a new term.
        $term = $term_storage->create([
          'vid' => $vocabulary,
          'name' => $term_name,
        ]);
        $term->save();
        $term_ids[] = $term->id();
      }
    }
  
    return $term_ids;
  }  
  
  

  /**
   * Get or create a telephone paragraph based on the telephone value.
   */
  protected static function getOrCreateTelephoneParagraph($telephone) {
    // Load paragraphs with the same telephone number.
    $paragraph_storage = \Drupal::entityTypeManager()->getStorage('paragraph');
    $paragraphs = $paragraph_storage->loadByProperties([
      'type' => 'telephone',
      'field_telephone' => $telephone,
    ]);

    // Return the first matching paragraph if found.
    if ($paragraph = reset($paragraphs)) {
      return [
        'target_id' => $paragraph->id(),
        'target_revision_id' => $paragraph->getRevisionId(),
      ];
    }

    // Create a new telephone paragraph if no match is found.
    $paragraph = $paragraph_storage->create([
      'type' => 'telephone',
      'field_telephone' => $telephone,
    ]);
    $paragraph->save();

    return [
      'target_id' => $paragraph->id(),
      'target_revision_id' => $paragraph->getRevisionId(),
    ];
  }


/**
 * Ensures the profile entity type has the "field_d7_profile_id" field.
 */
public static function ensureProfileFieldExists($entity_type, $bundle, $field_name) {
  // Check if the field storage already exists.
  if (!FieldStorageConfig::load("$entity_type.$field_name")) {
    FieldStorageConfig::create([
      'field_name' => $field_name,
      'entity_type' => $entity_type,
      'type' => 'string',
      'cardinality' => 1,
      'translatable' => TRUE,
      'settings' => ['max_length' => 255],
    ])->save();
  }

  // Ensure the field is attached to the profile entity type with the correct bundle.
  if (!FieldConfig::loadByName($entity_type, $bundle, $field_name)) {
    FieldConfig::create([
      'field_name' => $field_name,
      'entity_type' => $entity_type,
      'bundle' => $bundle, // ✅ Explicitly attach it to the correct profile bundle
      'label' => 'D7 Profile ID',
      'settings' => [],
      'required' => FALSE,
    ])->save();
  }

  // Apply schema updates
  // \Drupal::service('entity.definition_update_manager')->applyUpdates();
  // drupal_flush_all_caches();
}




}
