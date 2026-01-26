<?php

namespace Drupal\txc_csv_imports\Commands;

use Drush\Commands\DrushCommands;
use Drush\Drush;
use Symfony\Component\Console\Output\ConsoleOutput;
use Symfony\Component\Process\Process;

/**
 * Orchestrate TXC CSV imports.
 */
class TxcImportRunAllCommands extends DrushCommands {

  /**
   * Run all txc-import commands in a chosen order with interactive options.
   *
   * @command txc-import:run-all
   * @aliases txc-import-run-all
   */
  public function runAllImports(): void {
    $output = new ConsoleOutput();

    $imports = [
      'txc-import:users' => [
        'label' => 'Users',
        'options' => [
          'no-update' => 'Prevent updating existing records.',
          'force-update' => 'Force update existing records even if no changes are detected.',
          'update-init-only' => 'Only backfill the users_field_data.init column; insert full users if missing.',
          'continue' => 'Resume the import process from the last processed record.',
        ],
      ],
      'txc-import:contact-info' => [
        'label' => 'Contact Profiles',
        'options' => [
          'no-update' => 'If set, existing profiles will be skipped instead of updated.',
          'force-update' => 'Update every record, regardless of changes.',
          'continue' => 'Resume the import process from the last saved progress.',
          'remove-extras' => 'Remove incorrect made profiles.',
        ],
      ],
      'txc-import:memberships' => [
        'label' => 'Organization Memberships',
        'options' => [
          'no-update' => 'Prevent updating existing records.',
          'force-update' => 'Force update existing records even if no changes are detected.',
          'continue' => 'Resume the import process from the last processed record.',
          'fix-state-values' => 'Only update malformed state membership values when the CSV contains valid numbers.',
          'report' => 'Generate a CSV report of malformed state membership entries already stored in Drupal (no import).',
        ],
      ],
      'txc-import:webinar-results' => [
        'label' => 'Webinar Results',
        'options' => [
          'no-update' => 'Prevent updating existing records.',
          'force-update' => 'Force update existing records even if no changes are detected.',
          'continue' => 'Resume the import process from the last processed record.',
          'check-quizes' => 'Generate a missing quiz report (no import).',
          'check-conflicts' => 'Report D7 IDs that already exist as non-webinar_result types.',
          'clean-orphans-only' => 'Clean orphaned quiz_result field rows and exit.',
          'skip-report' => 'Only gather skip statistics without importing data.',
        ],
      ],
      'txc-import:quiz-results' => [
        'label' => 'Quiz Results',
        'options' => [
          'no-update' => 'Prevent updating existing records.',
          'force-update' => 'Force update existing records even if no changes are detected.',
          'continue' => 'Resume the import process from the last processed record.',
          'check-quizes' => 'Generate a missing quiz report (no import).',
          'clean-orphans-only' => 'Clean orphaned quiz_result field rows and exit.',
          'skip-report' => 'Only gather skip statistics without importing data.',
        ],
      ],
    ];

    $defaultOrder = array_keys($imports);
    $order = $defaultOrder;

    $output->writeln('<comment>Default import order:</comment>');
    foreach ($defaultOrder as $command) {
      $output->writeln(' - ' . $imports[$command]['label']);
    }

    if (!$this->io()->confirm('Use default order?', TRUE)) {
      $remaining = $defaultOrder;
      $order = [];
      while (!empty($remaining)) {
        $choice = $this->io()->choice('Pick next import', array_map(function ($cmd) use ($imports) {
          return $imports[$cmd]['label'];
        }, $remaining), 0);
        $selectedIndex = array_search($choice, array_map(function ($cmd) use ($imports) {
          return $imports[$cmd]['label'];
        }, $remaining), TRUE);
        $selected = $remaining[$selectedIndex];
        $order[] = $selected;
        array_splice($remaining, $selectedIndex, 1);
      }
    }

    foreach ($order as $command) {
      $label = $imports[$command]['label'];
      $output->writeln("\n<info>Configure options for {$label}</info>");
      $options = [];
      foreach ($imports[$command]['options'] as $option => $description) {
        $prompt = "Enable --{$option}? {$description}";
        if ($this->io()->confirm($prompt, FALSE)) {
          $options[$option] = TRUE;
        }
      }

      $output->writeln("<comment>Running {$command}...</comment>");
      $aliasManager = Drush::service('site.alias.manager');
      $process = $this->processManager()->drush($aliasManager->getSelf(), $command, [], $options);
      $process->setTimeout(NULL);
      if (Process::isTtySupported()) {
        $process->setTty(TRUE);
        $process->run();
      }
      else {
        $process->run(function ($type, $buffer) use ($output) {
          $output->write($buffer);
        });
      }

      if (!$process->isSuccessful()) {
        $output->writeln("<error>{$command} failed.</error>");
        $errorOutput = trim($process->getErrorOutput());
        if ($errorOutput !== '') {
          $output->writeln($errorOutput);
        }
        if (!$this->io()->confirm('Continue to next import?', FALSE)) {
          return;
        }
      }
    }
  }
}
