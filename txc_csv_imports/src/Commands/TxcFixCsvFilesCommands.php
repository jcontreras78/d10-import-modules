<?php

namespace Drupal\txc_csv_imports\Commands;

use Drush\Commands\DrushCommands;

/**
 * Drush commands for repairing common CSV export issues before imports.
 */
class TxcFixCsvFilesCommands extends DrushCommands {

  /**
   * Checks and fixes common malformed CSV rows before running imports.
   *
   * @command txc-import:fix-csv-files
   * @aliases txc-import-fix-csv
   * @option directory Directory to scan recursively. Defaults to D7_exports.
   * @option dry-run Report issues without writing changes.
   * @usage drush txc-import:fix-csv-files
   *   Fixes importable CSV files under D7_exports.
   * @usage drush txc-import:fix-csv-files --directory=D7_exports/contact-profiles
   *   Fixes only contact profile CSV files.
   * @usage drush txc-import:fix-csv-files --dry-run
   *   Reports fixable/unresolved rows without changing files.
   */
  public function fixCsvFiles(array $options = ['directory' => NULL, 'dry-run' => FALSE]): void {
    $directory = trim((string) ($options['directory'] ?? ''));
    if ($directory === '') {
      $directory = DRUPAL_ROOT . '/../D7_exports';
    }
    elseif ($directory[0] !== '/') {
      $directory = DRUPAL_ROOT . '/../' . $directory;
    }

    if (!is_dir($directory)) {
      $this->logger()->error(sprintf('CSV directory does not exist: %s', $directory));
      return;
    }

    $dryRun = !empty($options['dry-run']);
    $files = $this->csvFiles($directory);
    if (empty($files)) {
      $this->logger()->warning(sprintf('No importable CSV files found in %s.', $directory));
      return;
    }

    $filesChanged = 0;
    $rowsFixed = 0;
    $unresolved = 0;

    foreach ($files as $file) {
      $result = $this->fixCsvFile($file, $dryRun, $directory);
      if ($result['changed']) {
        $filesChanged++;
      }
      $rowsFixed += $result['fixed'];
      $unresolved += $result['unresolved'];
    }

    $message = sprintf(
      'CSV scan complete. Files scanned: %d. Files changed: %d. Rows fixed: %d. Unresolved invalid rows: %d.',
      count($files),
      $filesChanged,
      $rowsFixed,
      $unresolved
    );
    $unresolved > 0 ? $this->logger()->warning($message) : $this->logger()->success($message);
  }

  /**
   * Returns CSV files under a directory that are used by txc-import commands.
   */
  protected function csvFiles(string $directory): array {
    $files = [];
    $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
    foreach ($iterator as $file) {
      if ($file instanceof \SplFileInfo && $file->isFile() && $this->isImportableCsv($file)) {
        $files[] = $file->getPathname();
      }
    }
    sort($files);
    return $files;
  }

  /**
   * Checks whether a CSV file matches one of the import command inputs.
   */
  protected function isImportableCsv(\SplFileInfo $file): bool {
    if (strtolower($file->getExtension()) !== 'csv') {
      return FALSE;
    }

    $path = str_replace('\\', '/', $file->getPathname());
    $patterns = [
      '#/D7_exports/contact-profiles/d7_profile_contact_info_\d+\.csv$#',
      '#/D7_exports/organization-memberships/d7_organization_memberships_\d+\.csv$#',
      '#/D7_exports/quiz-results/d7_quiz_results_batch_\d+\.csv$#',
      '#/D7_exports/webinar-results/d7_webinar_results_\d+\.csv$#',
      '#/D7_exports/users/d7_users_export\.csv$#',
    ];

    foreach ($patterns as $pattern) {
      if (preg_match($pattern, $path)) {
        return TRUE;
      }
    }

    return FALSE;
  }

  /**
   * Fixes one CSV file.
   */
  protected function fixCsvFile(string $file, bool $dryRun, string $scanRoot): array {
    $lines = file($file);
    if ($lines === FALSE || empty($lines)) {
      return ['changed' => FALSE, 'fixed' => 0, 'unresolved' => 0];
    }

    $header = str_getcsv(rtrim($lines[0], "\r\n"), ';', '"');
    $expectedCount = count($header);
    if ($expectedCount <= 1) {
      return ['changed' => FALSE, 'fixed' => 0, 'unresolved' => 0];
    }

    $changed = FALSE;
    $fixed = 0;
    $unresolved = 0;

    $lineCount = count($lines);
    for ($index = 0; $index < $lineCount; $index++) {
      $line = $lines[$index];
      if ($index === 0 || trim($line) === '') {
        continue;
      }

      $row = str_getcsv(rtrim($line, "\r\n"), ';', '"');
      if (count($row) === $expectedCount) {
        continue;
      }

      $logicalRecord = $line;
      for ($lookAhead = $index + 1; $lookAhead < min($lineCount, $index + 10); $lookAhead++) {
        $logicalRecord .= $lines[$lookAhead];
        if (count(str_getcsv(rtrim($logicalRecord, "\r\n"), ';', '"')) === $expectedCount) {
          $index = $lookAhead;
          continue 2;
        }
      }

      $fixedLine = $this->fixCommonCsvLineIssues($line, $expectedCount);
      if ($fixedLine !== NULL) {
        $lines[$index] = $fixedLine;
        $changed = TRUE;
        $fixed++;
        $this->logger()->notice(sprintf('Fixed %s line %d.', basename($file), $index + 1));
        continue;
      }

      $unresolved++;
      $profileId = $row[0] ?? 'N/A';
      $this->logger()->warning(sprintf(
        'Unresolved invalid CSV row in %s line %d. Profile ID: %s. Columns: %d, expected: %d.',
        basename($file),
        $index + 1,
        $profileId,
        count($row),
        $expectedCount
      ));
    }

    if ($changed && !$dryRun) {
      $backup = $this->backupPath($file, $scanRoot);
      copy($file, $backup);
      file_put_contents($file, implode('', $lines));
      $this->logger()->notice(sprintf('Updated %s. Backup: %s', basename($file), $backup));
    }

    return ['changed' => $changed, 'fixed' => $fixed, 'unresolved' => $unresolved];
  }

  /**
   * Builds a backup path in a sibling -bkp folder.
   */
  protected function backupPath(string $file, string $scanRoot): string {
    $sourceDir = dirname($file);
    $backupDir = $sourceDir . '-bkp';

    $normalizedRoot = rtrim(str_replace('\\', '/', $scanRoot), '/');
    $normalizedSourceDir = str_replace('\\', '/', $sourceDir);
    if ($normalizedSourceDir === $normalizedRoot) {
      $backupDir = $sourceDir . '-bkp';
    }

    if (!is_dir($backupDir)) {
      mkdir($backupDir, 0775, TRUE);
    }

    return $backupDir . '/' . basename($file) . '.bak-' . date('Ymd-His');
  }

  /**
   * Applies conservative fixes only when the resulting row parses correctly.
   */
  protected function fixCommonCsvLineIssues(string $line, int $expectedCount): ?string {
    $lineEnding = str_ends_with($line, "\r\n") ? "\r\n" : (str_ends_with($line, "\n") ? "\n" : '');
    $body = rtrim($line, "\r\n");

    $candidates = [
      str_replace('\\";', '";', $body),
      preg_replace('/\\\\"$/', '"', $body),
    ];

    foreach ($candidates as $candidate) {
      if (!is_string($candidate) || $candidate === $body) {
        continue;
      }
      if (count(str_getcsv($candidate, ';', '"')) === $expectedCount) {
        return $candidate . $lineEnding;
      }
    }

    return NULL;
  }

}
