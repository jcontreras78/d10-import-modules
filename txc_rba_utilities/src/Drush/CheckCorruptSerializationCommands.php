<?php

namespace Drupal\txc_rba_utilities\Drush;

use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;
use Drupal\Component\Serialization\PhpSerialize;

/**
 * Drush commands for checking corrupted serialized data.
 */
final class CheckCorruptSerializationCommands extends DrushCommands {

  #[CLI\Command(name: 'txc:check-corrupt-serialization', aliases: ['txc-check-corrupt'])]
  #[CLI\Help(description: 'Scans the key_value table for corrupted serialized values.')]
  #[CLI\Option(name: 'fix', description: 'Delete corrupted entries.')]
  public function checkCorruptSerialization(bool $fix = FALSE): void {
    $connection = Database::getConnection();
    $results = $connection->query("SELECT collection, name, value FROM key_value")->fetchAll();

    $corrupt_count = 0;
    $deleted_count = 0;
    foreach ($results as $row) {
      $value = is_resource($row->value) ? stream_get_contents($row->value) : $row->value;

      // Only decode if value starts with "0x" and is all hex characters.
      if (is_string($value) && preg_match('/^0x[0-9a-fA-F]+$/', $value)) {
        $value = hex2bin(substr($value, 2));
      }

      // Safely attempt unserialization.
      try {
        $test = unserialize($value);
      } catch (\Throwable $e) {
        $test = false;
      }

      if ($test === false && $value !== 'b:0;') {
        $this->output()->writeln("❌ Corrupt: {$row->collection} :: {$row->name}");

        // Check if the value contains common signs of unserialization corruption.
        if (str_contains($e?->getMessage() ?? '', 'Error at offset')) {
          $this->output()->writeln("⚠️  Unserialize offset error detected.");
        }

        $corrupt_count++;
        if ($fix) {
          $connection->update('key_value')
            ->fields(['value' => 'N;']) // Optional: could also use '' to clear.
            ->condition('collection', $row->collection)
            ->condition('name', $row->name)
            ->execute();
          $this->output()->writeln("🧹 Cleared: {$row->collection} :: {$row->name}");
          $deleted_count++;
        }
      }
    }

    if ($corrupt_count === 0) {
      $this->output()->writeln("✅ No corrupted serialized values found.");
    } else {
      if ($fix) {
        $this->output()->writeln("⚠️  Found $corrupt_count corrupted entries. 🧹 Cleared $deleted_count entries.");
      }
      else {
        $this->output()->writeln("⚠️  Found $corrupt_count corrupted entries.");
      }
    }
  }

  #[CLI\Command(name: 'txc:fix-unserialized', aliases: ['txc-fix-unserialized'])]
  #[CLI\Help(description: 'Scans key_value for unserializable values and prints a per-row diagnosis (does not modify data).')]
  #[CLI\Option(name: 'details', description: 'Show length and head/tail previews for each broken value.')]
  public function fixUnserialized(array $options = ['details' => FALSE]): void {
    $connection = Database::getConnection();
    $results = $connection->query("SELECT collection, name, value FROM key_value")->fetchAll();

    $broken = 0;

    foreach ($results as $row) {
      // Normalize value: fetch stream if needed.
      $raw = is_resource($row->value) ? stream_get_contents($row->value) : $row->value;

      // Some DBs may store hex-literal values like 0x.... Convert if detected.
      if (is_string($raw) && preg_match('/^0x[0-9a-fA-F]+$/', $raw)) {
        $raw = hex2bin(substr($raw, 2));
      }

      // Accept the special-case serialized FALSE value as valid.
      if ($raw === 'b:0;') {
        continue;
      }

      $len = is_string($raw) ? strlen($raw) : 0;
      $looks_php = is_string($raw) && (preg_match('/^[abisOd]:/i', substr($raw, 0, 2)) || preg_match('/^C:\\d+:\"/i', substr($raw, 0, 6)));
      $looks_json = is_string($raw) && preg_match('/^\s*[\[{]/', substr($raw, 0, 10));

      $decoded_ok = TRUE;
      $error_msg = '';
      try {
        // PhpSerialize::decode() returns FALSE on failure; may also throw.
        $decoded = @PhpSerialize::decode($raw);
        if ($decoded === FALSE && $raw !== 'b:0;') {
          $decoded_ok = FALSE;
        }
      }
      catch (\Throwable $e) {
        $decoded_ok = FALSE;
        $error_msg = $e->getMessage();
      }

      // Also attempt native unserialize to capture E_WARNING messages like
      // "Error at offset N of M bytes" for diagnosis.
      $warning_msg = '';
      if (!$decoded_ok && is_string($raw)) {
        set_error_handler(function ($no, $str) use (&$warning_msg) {
          $warning_msg = $str;
          return true; // mark handled
        }, E_WARNING);
        try {
          // Intentionally no @ so warnings are caught by the handler above.
          unserialize($raw);
        }
        catch (\Throwable $t) {
          // ignore; goal is to capture warning not exception
        }
        restore_error_handler();
      }

      if ($decoded_ok) {
        continue; // Looks fine.
      }

      // Diagnose the likely issue.
      $reason = 'PhpSerialize decode failed';
      if ($warning_msg && stripos($warning_msg, 'Error at offset') !== FALSE) {
        $reason = $warning_msg;
      }
      if ($looks_json) {
        $reason = 'JSON stored where PHP-serialized expected';
      }
      elseif (!is_string($raw) || $len === 0) {
        $reason = 'Empty/Non-string stored';
      }
      elseif ($error_msg && stripos($error_msg, 'Error at offset') !== FALSE) {
        $reason = 'Unserialize "Error at offset" (likely truncated)';
      }
      elseif ($looks_php) {
        $last = substr($raw, -1);
        if (!in_array($last, [';', '}', '"'], TRUE)) {
          $reason = 'Likely truncated serialized value (bad terminator)';
        }
      }

      $broken++;
      $this->output()->writeln("❌ Broken: {$row->collection} :: {$row->name} — {$reason}");

      if (!empty($options['details'])) {
        $this->output()->writeln("    WARNING: " . ($warning_msg ?: '(none)'));
        $head = is_string($raw) ? substr($raw, 0, 80) : '';
        $tail = is_string($raw) ? substr($raw, max(0, $len - 80)) : '';
        $this->output()->writeln(sprintf("    Length: %d", $len));
        $this->output()->writeln("    First 80: " . $head);
        $this->output()->writeln("    Last 80:  " . $tail);
        // Also show a short HEX tail to spot abrupt endings / invalid bytes.
        if (is_string($raw)) {
          $hex_tail = strtoupper(bin2hex(substr($raw, max(0, $len - 16))));
          $this->output()->writeln("    Tail HEX(<=16): " . $hex_tail);
        }
        // Detect any non-printable / non-ASCII bytes that can break lengths.
        $badBytes = [];
        if (is_string($raw)) {
          $lenAll = strlen($raw);
          for ($i = 0; $i < $lenAll; $i++) {
            $ord = ord($raw[$i]);
            if (($ord < 0x20 && !in_array($ord, [0x09, 0x0A, 0x0D], true)) || $ord > 0x7E) {
              $badBytes[] = ['pos' => $i, 'hex' => strtoupper(bin2hex($raw[$i]))];
            }
          }
        }
        if ($badBytes) {
          $this->output()->writeln("    BAD BYTES:");
          foreach ($badBytes as $b) {
            $this->output()->writeln("      - pos {$b['pos']}, hex {$b['hex']}");
          }
        }
        else {
          $this->output()->writeln("    BAD BYTES: none detected");
        }

        // Check that declared string lengths match actual byte lengths.
        $lenMismatchFound = false;
        if (is_string($raw)) {
          if (preg_match_all('/s:(\\d+):\"(.*?)\";/s', $raw, $matches, PREG_OFFSET_CAPTURE)) {
            for ($i = 0; $i < count($matches[0]); $i++) {
              $decl = (int) $matches[1][$i][0];
              $str  = $matches[2][$i][0];
              $off  = $matches[0][$i][1];
              $bytes = strlen($str);
              if ($decl !== $bytes) {
                $lenMismatchFound = true;
                $sample = substr($str, 0, 60);
                $this->output()->writeln("    LEN MISMATCH at offset $off: declared=$decl actual=$bytes sample=\"$sample\"");
              }
            }
          }
        }
        if (!$lenMismatchFound) {
          $this->output()->writeln("    LEN MISMATCH: none detected");
        }
      }
    }

    if ($broken === 0) {
      $this->output()->writeln('✅ No unserialization issues detected.');
    } else {
      $this->output()->writeln("⚠️  Total broken rows: {$broken}");
      $this->output()->writeln('   (Run with --details for previews)');
    }
  }

  #[CLI\Command(name: 'txc:repair-bundle-fieldmap', aliases: ['txc-repair-bundle-fieldmap'])]
  #[CLI\Help(description: 'Repairs corrupt key_value entries in entity.definitions.bundle_field_map by deleting just the broken rows so Drupal can rebuild them.')]
  #[CLI\Option(name: 'dry-run', description: 'Show what would be deleted without making changes.')]
  public function repairBundleFieldMap(array $options = ['dry-run' => FALSE]): void {
    $connection = Database::getConnection();
    $results = $connection->select('key_value', 'kv')
      ->fields('kv', ['name', 'value'])
      ->condition('collection', 'entity.definitions.bundle_field_map')
      ->execute()
      ->fetchAll();

    if (empty($results)) {
      $this->output()->writeln('✅ No entries found in entity.definitions.bundle_field_map.');
      return;
    }

    $toDelete = [];

    foreach ($results as $row) {
      $raw = is_resource($row->value) ? stream_get_contents($row->value) : $row->value;
      if (is_string($raw) && preg_match('/^0x[0-9a-fA-F]+$/', $raw)) {
        $raw = hex2bin(substr($raw, 2));
      }

      // Skip valid special case.
      if ($raw === 'b:0;') {
        continue;
      }

      $warning_msg = '';
      set_error_handler(function ($no, $str) use (&$warning_msg) { $warning_msg = $str; return true; }, E_WARNING);
      $ok = (unserialize($raw) !== FALSE);
      restore_error_handler();

      if (!$ok) {
        $toDelete[] = [
          'name' => $row->name,
          'reason' => $warning_msg ?: 'unserialize failed',
          'length' => is_string($raw) ? strlen($raw) : 0,
        ];
      }
    }

    if (empty($toDelete)) {
      $this->output()->writeln('✅ No corrupt bundle_field_map rows detected.');
      return;
    }

    $this->output()->writeln('The following bundle_field_map rows appear corrupt and will be deleted so Drupal can rebuild them:');
    foreach ($toDelete as $d) {
      $this->output()->writeln(" - {$d['name']} (" . ($d['reason'] ?: 'unknown reason') . ", length={$d['length']})");
    }

    if (!empty($options['dry-run'])) {
      $this->output()->writeln('🧪 Dry run: no changes made.');
      return;
    }

    foreach ($toDelete as $d) {
      $connection->delete('key_value')
        ->condition('collection', 'entity.definitions.bundle_field_map')
        ->condition('name', $d['name'])
        ->execute();
      $this->output()->writeln("🧹 Deleted: entity.definitions.bundle_field_map :: {$d['name']}");
    }

    $this->output()->writeln('✅ Done. Run `drush cr` to rebuild caches.');
  }

  #[CLI\Command(name: 'txc:fix-bundle-fieldmap-empty', aliases: ['txc-fix-bundle-fieldmap'])]
  #[CLI\Help(description: 'Fixes corrupted empty entries in bundle_field_map by replacing with a:0:{}')]
  public function fixBundleFieldMapEmpty(): void {
    $connection = Database::getConnection();

    // Fetch the affected rows before updating.
    $results = $connection->select('key_value', 'kv')
      ->fields('kv', ['name', 'value'])
      ->condition('collection', 'entity.definitions.bundle_field_map')
      ->where('LENGTH(value) < 10')
      ->execute()
      ->fetchAll();

    if (empty($results)) {
      $this->output()->writeln("✅ No broken entries found in bundle_field_map.");
      return;
    }

    $this->output()->writeln("🛠 Fixing corrupted entries in bundle_field_map...\n");
    $this->output()->writeln(str_pad("Name", 40) . str_pad("Raw Original (Decoded)", 30) . str_pad("Raw Original (Hex)", 28) . str_pad("Raw New", 12) . "Raw New (Hex)");

    $expected = 'a:0:{}';
    $expected_hex = bin2hex($expected);

    $fixed_count = 0;

    foreach ($results as $row) {
      $raw_value = is_resource($row->value) ? stream_get_contents($row->value) : $row->value;
      $hex_original = bin2hex($raw_value);
      if ($hex_original === $expected_hex) {
        continue;
      }
      $raw_new_value = hex2bin('613A303A7B7D'); // a:0:{}

      $connection->update('key_value')
        ->fields(['value' => $raw_new_value])
        ->condition('collection', 'entity.definitions.bundle_field_map')
        ->condition('name', $row->name)
        ->execute();
      $fixed_count++;

      $decoded_original = @unserialize($raw_value);
      $decoded_original_display = is_array($decoded_original) ? 'a:0:{}' : substr($raw_value, 0, 28);
      $hex_original = strtoupper(bin2hex($raw_value));

      $this->output()->writeln(
        str_pad($row->name, 40) .
        str_pad($decoded_original_display, 30) .
        str_pad(substr($hex_original, 0, 26), 28) .
        str_pad('a:0:{}', 12) .
        strtoupper(bin2hex($raw_new_value))
      );
    }

    $this->output()->writeln("\n✅ Fixed $fixed_count corrupted entries in bundle_field_map.");
  }

}