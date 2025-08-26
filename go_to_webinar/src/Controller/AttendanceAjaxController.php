<?php

namespace Drupal\go_to_webinar\Controller;

use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Drupal\quiz\Entity\QuizResult;

final class AttendanceAjaxController extends ControllerBase {

  public function getAttendance(): JsonResponse {
    $results = [];

    $quiz_results = \Drupal::entityTypeManager()
      ->getStorage('quiz_result')
      ->loadMultiple();

    foreach ($quiz_results as $result) {
      /** @var \Drupal\quiz\Entity\QuizResult $result */
      $user = $result->getOwner();
      $quiz = $result->getQuiz();

      $results[] = [
        'uid' => $user->id(),
        'name' => $user->getDisplayName(),
        'email' => $user->getEmail(),
        'quiz' => $quiz ? $quiz->label() : 'Unknown',
        'score' => $result->getScore(),
        'evaluated' => $result->isEvaluated(),
        'completed' => $result->get('result')->value,
      ];
    }

    return new JsonResponse($results);
  }

}
