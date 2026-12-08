<?php

/**
 * @file
 * REAL_AES_ENCRYPTION rotation: read-only inventory of one site.
 *
 * Lists the encryption profiles and key entities on the site, which config
 * refers to each key, and whether each encrypted value decrypts with the
 * current REAL_AES_ENCRYPTION value. It changes nothing and never prints key
 * values or decrypted values. The env vars are reported as a length and a
 * short SHA-256 fingerprint, so environments can be compared without
 * revealing the value.
 *
 * Usage (run.sh strips the opening PHP tag and pipes this in):
 *   drush @site.env php:script -
 *
 * Prints tab-separated lines, one record each:
 *   ENV      <var> <set|unset> <length> <fingerprint>
 *   MODULE   <module> <enabled|disabled>
 *   PROFILE  <id> <method> <key id> <status>
 *   KEY      <id> <key type> <provider> <source> <status> <in_sync> <used_by>
 *   RESULT   <ok|fail> <summary>
 *
 * KEY status is one of: decrypts, empty, fails:<exception class>, plaintext
 * (stored unencrypted in config), env_set or env_unset (read from an env var),
 * or other (any other provider, not checked).
 */

use Drupal\encrypt\Entity\EncryptionProfile;
use Drupal\key\Entity\Key;

$row = function (string ...$fields): void {
  print implode("\t", array_map(fn($f) => str_replace(["\t", "\n", "\r"], ' ', $f), $fields)) . PHP_EOL;
};
$fingerprint = fn(string $value): string => $value === '' ? '-' : substr(hash('sha256', $value), 0, 12);
$short_class = fn(\Throwable $e): string => substr(strrchr('\\' . get_class($e), '\\'), 1);

// The _OLD and _NEW variables don't exist yet; they are reported so the same
// script can confirm the env changes during the rotation.
foreach (['REAL_AES_ENCRYPTION', 'REAL_AES_ENCRYPTION_OLD', 'REAL_AES_ENCRYPTION_NEW'] as $var) {
  $value = (string) getenv($var);
  $row('ENV', $var, $value === '' ? 'unset' : 'set', (string) strlen($value), $fingerprint($value));
}

$module_handler = \Drupal::moduleHandler();
foreach (['key', 'encrypt', 'real_aes', 'field_encrypt'] as $module) {
  $row('MODULE', $module, $module_handler->moduleExists($module) ? 'enabled' : 'disabled');
}
if (!$module_handler->moduleExists('key')) {
  $row('RESULT', 'ok', 'key module not enabled');
  return;
}

$failures = 0;

if ($module_handler->moduleExists('encrypt')) {
  foreach (EncryptionProfile::loadMultiple() as $profile) {
    try {
      $profile_key = $profile->getEncryptionKey();
      $status = $profile_key && strlen((string) $profile_key->getKeyValue()) === 32 ? 'key_ok' : 'key_missing_or_not_32';
    }
    catch (\Throwable $e) {
      $status = 'fails:' . $short_class($e);
    }
    if ($status !== 'key_ok') {
      $failures++;
    }
    $row('PROFILE', $profile->id(), (string) $profile->getEncryptionMethodId(), (string) $profile->getEncryptionKeyId(), $status);
  }
}

$keys = Key::loadMultiple();

// Find config that refers to each key. Raw active storage is read so that
// config overrides (hs_capx, hs_algolia) don't run and try to decrypt.
// Only values under a setting name that looks like a credential are counted,
// to avoid matching unrelated strings that happen to equal a key ID.
$used_by = array_fill_keys(array_keys($keys), []);
$active = \Drupal::service('config.storage');
$names = array_filter($active->listAll(), fn($name) => !str_starts_with($name, 'key.key.'));
$walk = function ($data, string $path) use (&$walk, &$used_by): void {
  foreach ((array) $data as $name => $value) {
    $child = $path === '' ? (string) $name : "$path.$name";
    if (is_array($value)) {
      $walk($value, $child);
    }
    elseif (is_string($value) && isset($used_by[$value]) && preg_match('/key|pass|secret|token|cred/i', (string) $name)) {
      $used_by[$value][] = $child;
    }
  }
};
foreach (array_chunk($names, 200) as $chunk) {
  foreach ($active->readMultiple($chunk) as $name => $data) {
    $walk($data, $name);
  }
}

$sync = \Drupal::service('config.storage.sync');
foreach ($keys as $id => $key) {
  $provider = $key->getKeyProvider()->getPluginId();
  $settings = (array) $key->get('key_provider_settings');
  $source = '-';
  try {
    switch ($provider) {
      case 'encrypted_config':
        $source = (string) ($settings['encryption_profile'] ?? '');
        if (($settings['key_value'] ?? '') === '') {
          $status = 'empty';
        }
        else {
          $key->getKeyValue(TRUE);
          $status = 'decrypts';
        }
        break;

      case 'config':
        $status = ($settings['key_value'] ?? '') === '' ? 'empty' : 'plaintext';
        break;

      case 'env':
        $source = (string) ($settings['env_variable'] ?? '');
        $status = getenv($source) === FALSE || getenv($source) === '' ? 'env_unset' : 'env_set';
        break;

      default:
        $status = 'other';
    }
  }
  catch (\Throwable $e) {
    $status = 'fails:' . $short_class($e);
    $failures++;
  }

  // Whether the stored value matches the copy in config/default. A key that
  // is in config/default is re-imported on every deploy, so its encrypted
  // value has to be rotated in git as well as on the site.
  $sync_data = $sync->read("key.key.$id");
  if ($sync_data === FALSE) {
    $in_sync = 'not_in_git';
  }
  else {
    $in_sync = ($sync_data['key_provider_settings']['key_value'] ?? NULL) === ($settings['key_value'] ?? NULL) ? 'matches_git' : 'differs_from_git';
  }

  $row('KEY', $id, $key->getKeyType()->getPluginId(), $provider, $source, $status, $in_sync, implode(',', $used_by[$id]) ?: '-');
}

$row('RESULT', $failures ? 'fail' : 'ok', 'keys=' . count($keys) . " failures=$failures");
