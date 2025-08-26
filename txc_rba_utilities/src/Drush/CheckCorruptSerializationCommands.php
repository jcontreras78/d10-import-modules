<?php

namespace Drupal\txc_rba_utilities\Drush;

use Drush\Attributes as CLI;
use Drush\Commands\DrushCommands;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Database;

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