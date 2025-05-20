<?php

namespace Drupal\credited_hours_formatter\Plugin\Field\FieldFormatter;

use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Field\Plugin\Field\FieldFormatter\EntityReferenceFormatterBase;
use Drupal\node\Entity\Node;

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
    /**
     * @var string[] Elements to render
     */
    $elements = [];
    $credit_hours_str = $items->getEntity()->get('field_course_credit_hours')->getValue()[0]['value'];

    /** @var \Drupal\Core\Entity\FieldableEntityInterface $entity */
    $entities = $this->getEntitiesToView($items, $langcode);

    if (is_float((float) $credit_hours_str)) {
      $credit_hours = floatval($credit_hours_str);
      foreach ($entities as $delta => $entity) {

        /** @var Drupal\node\Entity\Node $entity */
        $fields = $entity->getFields();

        /** @var Drupal\Core\Field\EntityReferenceFieldItemList */
        $credit_issuer_id = $fields['field_credit_issuer']->getValue()[0]['target_id'];
        // TODO: Retrieve the credit issuer's image for display
        // dump($fields['field_image']); exit();
        $credit_issuer = Node::load($credit_issuer_id);
        $credit_issuer_abbr = $credit_issuer->get('field_abbreviation')->getValue()[0]['value'];

        /** @var string */
        $conv_factor_str = $fields['field_credit_conversion_factor']->getValue()[0]['value'];

        // Check for a valid conv_factor.
        if (is_float((float) $conv_factor_str)) {
          $conv_factor = floatval($conv_factor_str);
          $creditable_hours = $conv_factor * $credit_hours;
        }
        else {
          // The factor was not a valid number, so we assume it's 0.
          $creditable_hours = 0;
        }
        $elements[$delta] = [
          '#markup' => "$creditable_hours $credit_issuer_abbr " . $fields['title']->getValue()[0]['value'],
        ];

      }
    }
    else {
      $elements[0] = [
        '#markup' => "Course Credit Hours is not a valid number",
      ];
    }
    return $elements;
  }

}
