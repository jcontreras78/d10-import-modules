<?php

namespace Drupal\go_to_webinar\Service;

use Drupal\node\Entity\Node;
use Drupal\user\Entity\User;
use Drupal\quiz\Entity\QuizResult;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\entity_type_manager;

/**
 * Handles webinar attendance recording as quiz results.
 */
class WebinarResultStorageService {

  /** @var \Psr\Log\LoggerInterface */
  protected $logger;

  public function __construct(LoggerChannelFactoryInterface $logger_factory) {
    $this->logger = $logger_factory->get('go_to_webinar');
  }

  /**
   * Ensures a webinar-type quiz exists for a given title (webinar ID or name).
   *
   * @param string $webinar_name
   * @return \Drupal\node\Entity\Node
   */
  public function ensureQuizNode(string $webinar_name): Node {
    $existing = \Drupal::entityTypeManager()
      ->getStorage('node')
      ->loadByProperties([
        'type' => 'quiz',
        'title' => $webinar_name,
      ]);

    if ($existing) {
      return reset($existing);
    }

    $quiz_node = Node::create([
      'type' => 'quiz',
      'title' => $webinar_name,
      'status' => 0,
      'promote' => 0,
    ]);
    $quiz_node->save();
    $this->logger->info('Created new hidden quiz node for webinar: @title', ['@title' => $webinar_name]);
    return $quiz_node;
  }

  /**
   * Records a quiz result for a given user and quiz.
   *
   * @param \Drupal\user\Entity\User $user
   * @param \Drupal\node\Entity\Node $quiz
   * @param array $values
   * @return \Drupal\quiz\Entity\QuizResult|null
   */
  public function createQuizResult(User $user, Node $quiz, array $values = []): ?QuizResult {
    $existing = \Drupal::entityTypeManager()
      ->getStorage('quiz_result')
      ->loadByProperties([
        'uid' => $user->id(),
        'quiz_id' => $quiz->id(),
      ]);

    if (!empty($existing)) {
      $this->logger->notice('User @uid already has result for quiz @qid', ['@uid' => $user->id(), '@qid' => $quiz->id()]);
      return NULL;
    }

    $result = QuizResult::create([
      'uid' => $user->id(),
      'quiz_id' => $quiz->id(),
      'score' => $values['score'] ?? 100,
      'is_evaluated' => TRUE,
      'result' => 'completed',
    ]);

    $result->save();
    $this->logger->info('Created quiz result for user @uid on quiz @qid', ['@uid' => $user->id(), '@qid' => $quiz->id()]);

    return $result;
  }

}