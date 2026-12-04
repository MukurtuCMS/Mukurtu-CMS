<?php
/**
 * @file settings.local.php
 *
 * Local environment overrides and settings.
 */

declare(strict_types=1);

// Suppress PHP error output so it cannot reach the response body before
// session headers are set. Errors are still written to the server error log.
// This runs too late for startup warnings (such as an upload over
// post_max_size), so tugboat.ini in .tugboat/config.yml also turns off
// display_errors and display_startup_errors. Keep both.
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');

// Set database settings for Tugboat.
$databases['default']['default'] = [
  'database' => 'tugboat',
  'username' => 'tugboat',
  'password' => 'tugboat',
  'prefix' => '',
  'host' => 'mariadb',
  'port' => '3306',
  'namespace' => 'Drupal\\Core\\Database\\Driver\\mysql',
  'driver' => 'mysql',
];

// Use the TUGBOAT_REPO_ID to generate a hash salt for Tugboat sites.
$settings['hash_salt'] = hash('sha256', getenv('TUGBOAT_REPO_ID'));

// Set trusted hosts to disallow pointing other domains at the previews.
$settings['trusted_host_patterns'] = [
  '\.tugboatqa\.com$',
];

// Prevent Drupal from setting read-only permissions on sites/default.
$settings['skip_permissions_hardening'] = TRUE;

// Specify a private files path.
$settings['file_private_path'] = '../private_files';

// Show Drupal's form errors instead of the browser's, as Mukurtu sites do (#2468).
$settings['enable_html5_validation'] = FALSE;

// Specify a config directory.
$settings['config_sync_directory'] = 'sites/default/files/sync';
