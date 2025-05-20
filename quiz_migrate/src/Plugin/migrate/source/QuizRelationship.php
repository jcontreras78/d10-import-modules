<?php

namespace Drupal\quiz_migrate\Plugin\migrate\source;

use Drupal\migrate_drupal\Plugin\migrate\source\DrupalSqlBase;

/**
 * Drupal 7 module source from database.
 *
 * @MigrateSource(
 *   id = "quiz_relationship",
 *   source_module = "quiz"
 * )
 */
class QuizRelationship extends DrupalSqlBase {

  /**
   * Implements query().
   */
  public function query() {
    $query = $this->select('node', 'n')
      ->fields('n', [
        'nid',
        'vid',
      ])
      ->condition('n.type', 'quiz');

    $query->Join('quiz_node_relationship', 'qr', 'n.nid = qr.parent_nid AND n.vid = qr.parent_vid');
    $query->fields('qr', [
      'qnr_id',
      'qnr_pid',
      'child_nid',
      'child_vid',
      'question_status',
      'weight',
      'max_score',
      'auto_update_max_score',
    ]);

    $query->LeftJoin('node', 'qn', 'qr.child_nid = qn.nid');
    $question_types = [
      'long_answer', 'matching', 'quiz_directions', 'multichoice', 'quiz_page', 'short_answer', 'truefalse',
    ];
    $query->condition('qn.type', $question_types, 'in');
    $query->orderBy('n.nid', 'ASC');
    // Make sure parents are imported first, so hierarchy is maintained.
    $query->orderBy('qr.qnr_pid', 'ASC');
    $query->orderBy('qr.weight', 'ASC');

    return $query;
  }

  /**
   * Implements getIds().
   */
  public function getIds() {
    return [
      'nid' => [
        'type' => 'integer',
        'alias' => 'n',
      ],
      'child_nid' => [
        'type' => 'integer',
        'alias' => 'qr',
      ],
      'qnr_id' => [
        'type' => 'integer',
        'alias' => 'qr',
      ],
    ];
  }

  /**
   * Implements fields().
   */
  public function fields() {
    $fields = [
      'nid' => $this->t('The quiz nid'),
      'vid' => $this->t('The quiz vid'),
      'qnr_pid' => $this->t('Parent question'),
      'child_nid' => $this->t('The question nid'),
      'child_vid' => $this->t('The question vid'),
      'question_status' => $this->t('The question status'),
      'weight' => $this->t('The question weight'),
      'max_score' => $this->t('The question max score'),
      'auto_update_max_score' => $this->t('The question auto update max score'),
    ];

    return $fields;
  }

}
