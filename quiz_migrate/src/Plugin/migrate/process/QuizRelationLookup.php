<?php

namespace Drupal\quiz_migrate\Plugin\migrate\process;

use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * Provides a 'quiz_relation_lookup' migrate process plugin.
 *
 * @MigrateProcessPlugin(
 *  id = "quiz_relation_lookup"
 * )
 */
class QuizRelationLookup extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {

    // @todo move to create()
    $database = \Drupal::database();

    $query = $database->select('migrate_map_quiz_relationship', 'map')
      ->fields('map', ['destid1']);
    $query->condition('sourceid3', $value);
    $source_quiz_id = $row->getSourceProperty('nid');
    $query->condition('sourceid1', $source_quiz_id);

    // Take the first as the parent normally comes first.
    // @todo change this to some smart condition
    $query->range(0, 1);
    $res = $query->execute()->fetch(\PDO::FETCH_NUM);
    // @todo fix [0] by fetchfield or pop or ...
    if (isset($res[0])) {
      return $res[0];
    }

  }

}
