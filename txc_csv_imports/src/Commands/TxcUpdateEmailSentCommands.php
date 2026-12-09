<?php

namespace Drupal\txc_csv_imports\Commands;

use Drupal\Core\Database\Connection;
use Drush\Commands\DrushCommands;

/**
 * SQL-only commands for backfilling field_email_sent.
 */
class TxcUpdateEmailSentCommands extends DrushCommands {

  /**
   * Target node bundles keyed by human-readable label.
   */
  protected const TARGET_BUNDLES = [
    'Lunch & Learn Course' => 'lunch_learn_course',
    'Online Course' => 'online_course',
    'Podcast Course' => 'podcast',
    'Webinar Course' => 'webinar_course',
    'Webinar Presentation' => 'webinar_presentation',
    'Spec Shaman Blog' => 'spec_shaman_blog',
    'Manufacturer Summit' => 'summit_event',
    'Manufacturer Course' => 'manufacturer_course',
    'Manufacturer Webinar' => 'manufacturer_webinar',
  ];

  /**
   * Constructs the command service.
   */
  public function __construct(
    protected Connection $database,
  ) {
    parent::__construct();
  }

  /**
   * Backfills the "Email Sent" boolean field using SQL only.
   *
   * This command avoids entity saves and revision hooks so no outbound email
   * behavior is triggered. It only inserts/updates the field storage tables.
   *
   * @command txc-import:update-email-sent
   * @aliases txc-update-email-sent
   * @option dry-run Show counts and SQL targets without writing changes.
   * @usage drush txc-import:update-email-sent
   *   Sets field_email_sent=1 for supported content bundles using SQL only.
   */
  public function updateEmailSent(array $options = ['dry-run' => FALSE]): void {
    $configuredBundles = $this->getConfiguredBundles();
    $targetBundles = array_intersect(self::TARGET_BUNDLES, $configuredBundles);
    $missingBundles = array_diff(self::TARGET_BUNDLES, $configuredBundles);

    $this->output()->writeln('<info>field_email_sent bundle verification</info>');
    foreach (self::TARGET_BUNDLES as $label => $bundle) {
      $status = isset($configuredBundles[$bundle]) ? 'FOUND' : 'MISSING';
      $this->output()->writeln(sprintf(' - %s [%s] => %s', $label, $bundle, $status));
    }

    if (!$targetBundles) {
      $this->logger()->warning('No target bundles have field_email_sent configured.');
      return;
    }

    $bundleList = array_values($targetBundles);
    $stats = $this->collectStats($bundleList);

    $this->output()->writeln('');
    $this->output()->writeln('<info>Current field_email_sent stats</info>');
    $rows = [];
    foreach ($stats as $bundle => $row) {
      $rows[] = [
        $bundle,
        $row['node_count'],
        $row['current_missing'],
        $row['current_off'],
      ];
    }
    $this->io()->table(
      ['Bundle', 'Total Nodes', 'Missing Current Rows', 'Current Rows OFF'],
      $rows
    );

    if (!empty($missingBundles)) {
      $this->output()->writeln('');
      $this->output()->writeln('<comment>Skipped bundles without field_email_sent:</comment>');
      foreach ($missingBundles as $label => $bundle) {
        $this->output()->writeln(sprintf(' - %s [%s]', $label, $bundle));
      }
    }

    if (!empty($options['dry-run'])) {
      $this->logger()->success('Dry run complete. No rows were changed.');
      return;
    }

    $this->database->startTransaction();
    try {
      $currentInserted = array_sum(array_column($stats, 'current_missing'));
      $currentUpdated = array_sum(array_column($stats, 'current_off'));
      $this->insertMissingCurrentRows($bundleList);
      $this->updateCurrentRows($bundleList);

      $this->output()->writeln('');
      $this->output()->writeln('<info>SQL update results</info>');
      $this->output()->writeln(sprintf(' - node__field_email_sent inserted: %d', $currentInserted));
      $this->output()->writeln(sprintf(' - node__field_email_sent updated to 1: %d', $currentUpdated));
    }
    catch (\Throwable $e) {
      $this->logger()->error('Update failed: ' . $e->getMessage());
      throw $e;
    }

    $this->logger()->success('field_email_sent has been set to ON for all supported content using SQL only.');
  }

  /**
   * Returns configured node bundles that have field_email_sent attached.
   */
  protected function getConfiguredBundles(): array {
    $names = $this->database->select('config', 'c')
      ->fields('c', ['name'])
      ->condition('name', 'field.field.node.%.field_email_sent', 'LIKE')
      ->execute()
      ->fetchCol();

    $bundles = [];
    foreach ($names as $name) {
      if (preg_match('/^field\.field\.node\.([^.]+)\.field_email_sent$/', $name, $matches)) {
        $bundles[$matches[1]] = $matches[1];
      }
    }

    return $bundles;
  }

  /**
   * Collects per-bundle before-state counts.
   */
  protected function collectStats(array $bundles): array {
    $stats = [];
    foreach ($bundles as $bundle) {
      $nodeCount = (int) $this->database->select('node_field_data', 'n')
        ->condition('n.type', $bundle)
        ->countQuery()
        ->execute()
        ->fetchField();

      $currentMissing = (int) $this->database->query(
        'SELECT COUNT(*) FROM {node_field_data} n
         LEFT JOIN {node__field_email_sent} f ON f.entity_id = n.nid AND f.deleted = 0 AND f.langcode = n.langcode AND f.delta = 0
         WHERE n.type = :bundle AND f.entity_id IS NULL',
        [':bundle' => $bundle]
      )->fetchField();

      $currentOff = (int) $this->database->query(
        'SELECT COUNT(*) FROM {node_field_data} n
         INNER JOIN {node__field_email_sent} f ON f.entity_id = n.nid AND f.deleted = 0 AND f.langcode = n.langcode AND f.delta = 0
         WHERE n.type = :bundle AND f.field_email_sent_value <> 1',
        [':bundle' => $bundle]
      )->fetchField();

      $stats[$bundle] = [
        'node_count' => $nodeCount,
        'current_missing' => $currentMissing,
        'current_off' => $currentOff,
      ];
    }

    return $stats;
  }

  /**
   * Inserts missing current field rows.
   */
  protected function insertMissingCurrentRows(array $bundles): int {
    [$inClause, $args] = $this->buildInConditionArgs('bundle', $bundles);
    $this->database->query(
      'INSERT INTO {node__field_email_sent} (bundle, deleted, entity_id, revision_id, langcode, delta, field_email_sent_value)
       SELECT n.type, 0, n.nid, n.vid, n.langcode, 0, 1
       FROM {node_field_data} n
       LEFT JOIN {node__field_email_sent} f ON f.entity_id = n.nid AND f.deleted = 0 AND f.langcode = n.langcode AND f.delta = 0
       WHERE n.type IN (' . $inClause . ') AND f.entity_id IS NULL',
      $args
    );
    return 0;
  }

  /**
   * Updates existing current field rows to ON.
   */
  protected function updateCurrentRows(array $bundles): int {
    [$inClause, $args] = $this->buildInConditionArgs('bundle', $bundles);
    $this->database->query(
      'UPDATE {node__field_email_sent} f
       INNER JOIN {node_field_data} n ON n.nid = f.entity_id AND n.langcode = f.langcode
       SET f.field_email_sent_value = 1
       WHERE n.type IN (' . $inClause . ') AND f.deleted = 0 AND f.delta = 0 AND f.field_email_sent_value <> 1',
      $args
    );
    return 0;
  }

  /**
   * Builds explicit placeholders for an IN() clause.
   */
  protected function buildInConditionArgs(string $prefix, array $values): array {
    $placeholders = [];
    $args = [];
    foreach (array_values($values) as $index => $value) {
      $key = ':' . $prefix . '_' . $index;
      $placeholders[] = $key;
      $args[$key] = $value;
    }
    return [implode(', ', $placeholders), $args];
  }

}
