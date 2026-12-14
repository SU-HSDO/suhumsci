<?php

/**
 * @file
 * REAL_AES_ENCRYPTION rotation, step 4: re-encrypt with the new key, clean up.
 *
 * Run this AFTER REAL_AES_ENCRYPTION has been changed to the new value, while
 * REAL_AES_ENCRYPTION_OLD still holds the old value. It:
 *  - checks that keys already on the `real_aes` profile decrypt with the new
 *    key,
 *  - re-saves every key on the `real_aes_old` profile so it uses `real_aes`
 *    (the new key) again, and verifies each value is unchanged after saving,
 *  - deletes the temporary profile and key once nothing uses them.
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
$key_current = 'real_aes';
$profile_temp = 'real_aes_old';
$key_temp = 'real_aes_old';

$old = (string) getenv('REAL_AES_ENCRYPTION_OLD');
$current = (string) getenv('REAL_AES_ENCRYPTION');
if (strlen($current) !== 32) {
  $report('fail', 'REAL_AES_ENCRYPTION is missing or not 32 characters');
  return;
}
if (hash_equals($old, $current)) {
  $report('fail', 'REAL_AES_ENCRYPTION still equals REAL_AES_ENCRYPTION_OLD: change it before running step 4');
  return;
}
$base = Key::load($key_current);
if (!$base || !hash_equals($current, (string) $base->getKeyValue(TRUE))) {
  $report('fail', "key $key_current does not return the new REAL_AES_ENCRYPTION value");
  return;
}

$keys_on = function (string $profile): array {
  return array_filter(Key::loadMultiple(), function (Key $key) use ($profile) {
    $settings = (array) $key->get('key_provider_settings');
    return $key->getKeyProvider()->getPluginId() === 'encrypted_config'
      && ($settings['encryption_profile'] ?? NULL) === $profile;
  });
};

// Anything on the current profile must already decrypt with the new key. If
// not, step 2 missed it (or it was saved after step 2 ran) and only the old
// key can read it.
$broken = [];
foreach ($keys_on($profile_current) as $id => $key) {
  try {
    $key->getKeyValue(TRUE);
  }
  catch (\Throwable $e) {
    $broken[] = $id;
  }
}
if ($broken) {
  $report('fail', 'key(s) ' . implode(',', $broken) . " on $profile_current do not decrypt with the new key; they were not moved in step 2");
  return;
}

$to_move = $keys_on($profile_temp);
if ($to_move && (!EncryptionProfile::load($profile_temp) || !Key::load($key_temp))) {
  $report('fail', count($to_move) . " key(s) use $profile_temp but the temporary profile or key is missing");
  return;
}
if ($to_move && strlen($old) !== 32) {
  $report('fail', 'REAL_AES_ENCRYPTION_OLD is missing or not 32 characters');
  return;
}

$values = [];
foreach ($to_move as $id => $key) {
  try {
    $values[$id] = (string) $key->getKeyValue(TRUE);
  }
  catch (\Throwable $e) {
    $report('fail', "key $id does not decrypt with the old key: " . $short_class($e));
    return;
  }
}

if ($dry_run) {
  $report('ok', 'to_move=' . count($to_move) . ' temp_key=' . (Key::load($key_temp) ? 'exists' : 'missing'));
  return;
}

$storage = \Drupal::entityTypeManager()->getStorage('key');
$moved = 0;
foreach ($to_move as $id => $key) {
  try {
    $settings = (array) $key->get('key_provider_settings');
    $settings['encryption_profile'] = $profile_current;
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
  if ($profile !== $profile_current || !hash_equals($values[$id], $after)) {
    $report('fail', "moved=$moved; key $id did not verify after save (profile '$profile')");
    return;
  }
  $moved++;
}

if ($keys_on($profile_temp)) {
  $report('fail', "moved=$moved but keys still use $profile_temp; temporary key kept");
  return;
}
// Delete the profile before its key. Deleting a profile that keys still
// depend on would delete those keys too, which the check above rules out.
EncryptionProfile::load($profile_temp)?->delete();
Key::load($key_temp)?->delete();
$report('ok', "moved=$moved temp_key=deleted");
