<?php

namespace Drupal\quiz_migrate\Plugin\migrate\process;

use Drupal\migrate\MigrateExecutableInterface;
use Drupal\migrate\ProcessPluginBase;
use Drupal\migrate\Row;

/**
 * Provides a 'quiz_relation_question_lookup' migrate process plugin.
 *
 * @MigrateProcessPlugin(
 *  id = "quiz_relation_question_lookup"
 * )
 */
class QuizRelationQuestionLookup extends ProcessPluginBase {

  /**
   * {@inheritdoc}
   */
  public function transform($value, MigrateExecutableInterface $migrate_executable, Row $row, $destination_property) {
    $database = \Drupal::database();
    $query = $database->select('quiz_question', 'q')
      ->fields('q', ['vid']);
    $query->condition('qqid', $value);
    $query->range(0, 1);
    $res = $query->execute()->fetch(\PDO::FETCH_NUM);
    if (isset($res[0])) {
      return $res[0];
    }
    return $res;
  }

}
