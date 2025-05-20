<?php

namespace Drupal\txc_migration\EventSubscriber;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Drupal\migrate\Event\MigrateEvents;
use Drupal\migrate\Event\MigrateImportEvent;
use Drupal\Core\State\StateInterface;

class MigrateUserSubscriber implements EventSubscriberInterface {

  protected $state;

  public function __construct(StateInterface $state) {
    $this->state = $state;
  }

  public static function getSubscribedEvents() {
    return [
      MigrateEvents::PRE_IMPORT => 'onPreImport',
      MigrateEvents::POST_IMPORT => 'onPostImport',
    ];
  }

  public function onPreImport(MigrateImportEvent $event) {
    // Disable emails before migration starts.
    $this->state->set('txc_migration_disable_emails', TRUE);
  }

  public function onPostImport(MigrateImportEvent $event) {
    // Re-enable emails after migration is completed.
    $this->state->delete('txc_migration_disable_emails');
  }
}
