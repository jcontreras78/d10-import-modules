<?php

namespace Drupal\credited_hours_formatter\Plugin\Field\FieldFormatter;

use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\Plugin\Field\FieldFormatter\EntityReferenceFormatterBase;

/**
 * Plugin implementation of the 'CreditedHoursFormatter' formatter.
 *
 * @FieldFormatter(
 *   id = "credited_hours_formatter",
 *   label = @Translation("Credited Hours Formatter"),
 *   field_types = {
 *     "entity_reference",
 *   }
 * )
 */
class CreditedHoursFormatter extends EntityReferenceFormatterBase {

  /**
   * Implements viewElements().
   */
  public function viewElements(FieldItemListInterface $items, $langcode) {
    $elements = [];
    $host = $items->getEntity();
    $credit_hours_field = $host->hasField('field_course_credit_hours') ? $host->get('field_course_credit_hours') : NULL;
    $credit_hours_str = $credit_hours_field && !$credit_hours_field->isEmpty()
      ? (string) ($credit_hours_field->first()->value ?? '')
      : '';

    /** @var \Drupal\Core\Entity\FieldableEntityInterface $entity */
    $entities = $this->getEntitiesToView($items, $langcode);

    if (!is_numeric($credit_hours_str)) {
      $elements[0] = [
        '#markup' => 'Course Credit Hours is not a valid number',
      ];
      return $elements;
    }

    $credit_hours = (float) $credit_hours_str;

    foreach ($entities as $delta => $entity) {
      $creditIssuerAbbr = '';
      $convFactor = 0.0;
      $title = $entity->label() ?? '';

      if ($entity->hasField('field_credit_conversion_factor') && !$entity->get('field_credit_conversion_factor')->isEmpty()) {
        $conv_factor_str = (string) ($entity->get('field_credit_conversion_factor')->first()->value ?? '');
        if (is_numeric($conv_factor_str)) {
          $convFactor = (float) $conv_factor_str;
        }
      }

      if ($entity->hasField('field_credit_issuer') && !$entity->get('field_credit_issuer')->isEmpty()) {
        $creditIssuer = $entity->get('field_credit_issuer')->entity;
        if ($creditIssuer && $creditIssuer->hasField('field_abbreviation') && !$creditIssuer->get('field_abbreviation')->isEmpty()) {
          $creditIssuerAbbr = (string) ($creditIssuer->get('field_abbreviation')->first()->value ?? '');
        }
      }

      $creditable_hours = $convFactor * $credit_hours;
      $markup = trim(sprintf('%s %s %s', $creditable_hours, $creditIssuerAbbr, $title));

      $elements[$delta] = [
        '#markup' => $markup,
      ];
    }

    return $elements;
  }

}
