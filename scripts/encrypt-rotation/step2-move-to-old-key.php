<?php

/**
 * @file
 * REAL_AES_ENCRYPTION rotation, step 2: move encrypted keys to a temporary key.
 *
 * Run this BEFORE REAL_AES_ENCRYPTION is changed, after
 * REAL_AES_ENCRYPTION_OLD has been added with the current value. It:
 *  - creates key `real_aes_old` (reads REAL_AES_ENCRYPTION_OLD) and encryption
 *    profile `real_aes_old`,
 *  - re-saves every key entity stored with the Encrypted Configuration
 *    provider on the `real_aes` profile so it uses `real_aes_old` instead, and
 *    verifies each value is unchanged after saving.
 *
 * Safe to run more than once. Pass `dry-run` to only check and report.
 * Never prints key values.
 *
 * Usage (run.sh strips the opening PHP tag and pipes this in):
 *   drush @site.env php:script - [dry-run]
 *
 * Prints a single "RESULT <ok|fail> ..." line for the runner.
 */

use Drupal\encrypt\Entity\EncryptionProfile;
use Drupal\key\Entity\Key;

$dry_run = in_array('dry-run', $extra ?? [], TRUE);
$report = function (string $status, string $message) use ($dry_run): void {
  print "RESULT\t" . $status . "\t" . ($dry_run ? '[dry-run] ' : '') . $message . PHP_EOL;
};
$short_class = fn(\Throwable $e): string => substr(strrchr('\\' . get_class($e), '\\'), 1);

$profile_current = 'real_aes';
$profile_temp = 'real_aes_old';
$key_temp = 'real_aes_old';

$old = (string) getenv('REAL_AES_ENCRYPTION_OLD');
$current = (string) getenv('REAL_AES_ENCRYPTION');
if (strlen($old) !== 32) {
  $report('fail', 'REAL_AES_ENCRYPTION_OLD is missing or not 32 characters');
  return;
}

$keys_on = function (string $profile): array {
  return array_filter(Key::loadMultiple(), function (Key $key) use ($profile) {
    $settings = (array) $key->get('key_provider_settings');
    return $key->getKeyProvider()->getPluginId() === 'encrypted_config'
      && ($settings['encryption_profile'] ?? NULL) === $profile;
  });
};
$to_move = $keys_on($profile_current);

// Keys still on the current profile can only be read while
// REAL_AES_ENCRYPTION still holds the old value.
if ($to_move && !hash_equals($old, $current)) {
  $report('fail', 'REAL_AES_ENCRYPTION no longer equals REAL_AES_ENCRYPTION_OLD but ' . count($to_move) . " key(s) still use $profile_current: stop the rotation for this site");
  return;
}

// Make sure every key still decrypts before changing anything.
$values = [];
foreach ($to_move as $id => $key) {
  try {
    $values[$id] = (string) $key->getKeyValue(TRUE);
  }
  catch (\Throwable $e) {
    $report('fail', "key $id does not decrypt with the current key: " . $short_class($e));
    return;
  }
}

if ($dry_run) {
  $report('ok', 'to_move=' . count($to_move) . ' already_moved=' . count($keys_on($profile_temp))
    . ' temp_key=' . (Key::load($key_temp) ? 'exists' : 'missing'));
  return;
}

// Create the temporary key and profile.
$temp = Key::load($key_temp);
if (!$temp) {
  $temp = Key::create([
    'id' => $key_temp,
    'label' => 'Real AES (old, rotation)',
    'description' => 'Temporary key used while rotating REAL_AES_ENCRYPTION.',
    'key_type' => 'encryption',
    'key_type_settings' => ['key_size' => 256],
    'key_provider' => 'env',
    'key_provider_settings' => [
      'env_variable' => 'REAL_AES_ENCRYPTION_OLD',
      'base64_encoded' => FALSE,
      'strip_line_breaks' => TRUE,
    ],
    'key_input' => 'none',
    'key_input_settings' => [],
  ]);
  $temp->save();
}
if (!hash_equals($old, (string) $temp->getKeyValue(TRUE))) {
  $report('fail', "key $key_temp does not return the REAL_AES_ENCRYPTION_OLD value");
  return;
}
if (!EncryptionProfile::load($profile_temp)) {
  EncryptionProfile::create([
    'id' => $profile_temp,
    'label' => 'Real AES (old, rotation)',
    'encryption_method' => 'real_aes',
    'encryption_method_configuration' => [],
    'encryption_key' => $key_temp,
  ])->save();
}

// Re-encrypt each key with the temporary profile and verify.
$storage = \Drupal::entityTypeManager()->getStorage('key');
$moved = 0;
foreach ($to_move as $id => $key) {
  try {
    $settings = (array) $key->get('key_provider_settings');
    $settings['encryption_profile'] = $profile_temp;
    $key->set('key_provider_settings', $settings);
    $key->setKeyValue($values[$id]);
    $key->save();

    $storage->resetCache([$id]);
    $reloaded = Key::load($id);
    $profile = ((array) $reloaded->get('key_provider_settings'))['encryption_profile'] ?? '';
    $after = (string) $reloaded->getKeyValue(TRUE);
  }
  catch (\Throwable $e) {
    $report('fail', "moved=$moved; saving key $id failed: " . $short_class($e));
    return;
  }
  if ($profile !== $profile_temp || !hash_equals($values[$id], $after)) {
    $report('fail', "moved=$moved; key $id did not verify after save (profile '$profile')");
    return;
  }
  $moved++;
}

$remaining = count($keys_on($profile_current));
$report($remaining ? 'fail' : 'ok', "moved=$moved remaining_on_$profile_current=$remaining");
