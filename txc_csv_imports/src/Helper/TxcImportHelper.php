<?php

namespace Drupal\txc_csv_imports\Helper;

use Drupal\paragraphs\Entity\Paragraph;
use Drupal\taxonomy\Entity\Term;
use Drupal\profile\Entity\Profile;
use Drupal\Core\Entity\EntityTypeManagerInterface;

/**
 * Helper functions for handling paragraph field processing.
 */
class TxcImportHelper {

  /**
   * Create or update paragraphs for a profile field based on CSV data.
   */
  public static function txc_updateOrCreateParagraph(
    Profile $profile,
    string $profile_field,
    string $paragraph_type,
    string $taxonomy_field,
    string $vocabulary,
    $values,
    ?string $additional_field = null,
    ?string $additional_value = null,
    bool $single_paragraph = false ) {


    if (empty($values) && empty($additional_value)) {
      \Drupal::logger('txc_csv_imports')->error(
        "\n" .
        "\033[31mSkipping Paragraph import: No values provided.\n" .
        "Profile ID: " . ($profile->id() ?: '') . "\n" .
        "Field: $profile_field\n" .
        "Paragraph Type: $paragraph_type\n" .
        "Taxonomy Field: $taxonomy_field\n" .
        "Vocabulary: $vocabulary\n" .
        "Additional Field: " . ($additional_field ?: '') . "\n" .
        "Additional Value: " . ($additional_value ?: '') . "\n" .
        "Values Provided: " . (!empty($values) ? json_encode($values) : '') . "\n" .
        "Existing Paragraphs Count: " . count($profile->get($profile_field)->referencedEntities()) . "\033[0m"
      );
      return;
    }

    $values = is_array($values) ? array_filter(array_map('trim', $values)) : array_filter(array_map('trim', explode(',', $values)));
    $paragraph_storage = \Drupal::entityTypeManager()->getStorage('paragraph');
    $existing_paragraphs = $profile->get($profile_field)->referencedEntities();

    if ($single_paragraph) {
      $paragraph = !empty($existing_paragraphs) ? reset($existing_paragraphs) : $paragraph_storage->create(['type' => $paragraph_type]);
      $term_ids = self::txc_getOrCreateTaxonomyTerm($values, $vocabulary);

      if (!empty($term_ids)) {
        $paragraph->set($taxonomy_field, $term_ids);
        if ($additional_field && $additional_value && $paragraph->hasField($additional_field)) {
          $paragraph->set($additional_field, $additional_value);
        }
        $paragraph->save();
        $profile->set($profile_field, [['target_id' => $paragraph->id(), 'target_revision_id' => $paragraph->getRevisionId()]]);
      } else {
        \Drupal::logger('txc_csv_imports')->error(
          "\033[31mSkipping paragraph creation: No valid terms found for vocabulary '$vocabulary'.\n" .
            "Profile ID: " . ($profile->id() ?: 'N/A') . "\n" .
            "User ID: " . ($profile->getOwnerId() ?: 'N/A') . "\033[0m"
        );
      }
    } else {
      $existing_paragraphs_map = [];
      foreach ($existing_paragraphs as $paragraph) {
        if ($paragraph->hasField($taxonomy_field)) {
          $term_ids = $paragraph->get($taxonomy_field)->target_id;
          $existing_paragraphs_map[$term_ids] = $paragraph;
        }
      }

      $paragraph_values = [];
      foreach ($values as $value) {
        $term_ids = self::txc_getOrCreateTaxonomyTerm([$value], $vocabulary);
        if (empty($term_ids)) {
          \Drupal::logger('txc_csv_imports')->error(
            "\033[31mSkipping paragraph update: No matching term found for value '$value'.\n" .
              "Profile ID: " . ($profile->id() ?: 'N/A') . "\n" .
              "User ID: " . ($profile->getOwnerId() ?: 'N/A') . "\033[0m"
          );
          continue;
        }

        $term_id = reset($term_ids);
        if (isset($existing_paragraphs_map[$term_id])) {
          $paragraph = $existing_paragraphs_map[$term_id];
          unset($existing_paragraphs_map[$term_id]);
        } else {
          $paragraph = $paragraph_storage->create(['type' => $paragraph_type]);
          if ($paragraph->hasField($taxonomy_field)) {
            $paragraph->set($taxonomy_field, $term_id);
            if ($additional_field && $additional_value && $paragraph->hasField($additional_field)) {
              $paragraph->set($additional_field, $additional_value);
            }
            $paragraph->save();
          }
        }
        $paragraph_values[] = ['target_id' => $paragraph->id(), 'target_revision_id' => $paragraph->getRevisionId()];
      }

      foreach ($existing_paragraphs_map as $unused_paragraph) {
        $unused_paragraph->delete();
      }

      $profile->set($profile_field, $paragraph_values);
    }
  }


  /**
   * Get or create taxonomy terms by name.
   */
  public static function txc_getOrCreateTaxonomyTerm($term_names, string $vocabulary) {
    $term_storage = \Drupal::entityTypeManager()->getStorage('taxonomy_term');
    $term_ids = [];

    $term_names = is_array($term_names) ? $term_names : explode(',', $term_names);
    foreach ($term_names as $term_name) {
      if (empty($term_name)) {
        \Drupal::logger('txc_csv_imports')->error("\033[31mSkipping taxonomy term creation: Empty term name in vocabulary '$vocabulary'.\033[0m");
        continue;
      }

      $term_name_lower = strtolower($term_name);
      try {
        $query = \Drupal::database()->select('taxonomy_term_field_data', 't')
          ->fields('t', ['tid'])
          ->condition('t.vid', $vocabulary)
          ->where('LOWER(t.name) = :lower_name', [':lower_name' => $term_name_lower]);

        $result = $query->execute()->fetchField();
        if ($result) {
          $term_ids[] = $result;
        } else {
          $term = Term::create(['vid' => $vocabulary, 'name' => $term_name]);
          $term->save();
          $term_ids[] = $term->id();
        }
      } catch (\Exception $e) {
        \Drupal::logger('txc_csv_imports')->error(
          "\033[31mFailed to create taxonomy term in vocabulary '$vocabulary'.\n" .
            "Term Name: '$term_name'\n" .
            "Error: " . $e->getMessage() . "\033[0m"
        );
      }
    }
    return $term_ids;
  }

  /**
   * Get or create a telephone paragraph.
   */
  public static function txc_getOrCreateTelephoneParagraph(string $telephone) {
    $paragraph_storage = \Drupal::entityTypeManager()->getStorage('paragraph');

    try {
      $paragraphs = $paragraph_storage->loadByProperties(['type' => 'telephone', 'field_telephone' => $telephone]);

      if ($paragraph = reset($paragraphs)) {
        return ['target_id' => $paragraph->id(), 'target_revision_id' => $paragraph->getRevisionId()];
      }

      $paragraph = $paragraph_storage->create(['type' => 'telephone', 'field_telephone' => $telephone]);
      $paragraph->save();

      return ['target_id' => $paragraph->id(), 'target_revision_id' => $paragraph->getRevisionId()];
    } catch (\Exception $e) {
      \Drupal::logger('txc_csv_imports')->error(
        "\033[31mFailed to create telephone paragraph.\n" .
          "Telephone: '$telephone'\n" .
          "Error: " . $e->getMessage() . "\033[0m"
      );
      return NULL;
    }
  }
}
