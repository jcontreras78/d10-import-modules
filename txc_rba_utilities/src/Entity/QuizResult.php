<?php

namespace Drupal\txc_rba_utilities\Entity;

use Drupal\quiz\Entity\QuizResult as BaseQuizResult;

class QuizResult extends BaseQuizResult {

  /**
   * {@inheritdoc}
   */
  public function label() {
    // Make owner lookup null-safe.
    $owner = $this->getOwner();
    $owner_name = $owner ? $owner->getDisplayName() : $this->t('Anonymous');

    // Preserve whatever label format the parent uses; fallback example:
    // If parent::label() builds more complex strings, you can replicate it,
    // but the main goal is: never call getDisplayName() on NULL.
    return $this->t('Result @id by @user', [
      '@id' => $this->id(),
      '@user' => $owner_name,
    ]);
  }

}