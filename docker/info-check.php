<?php

/**
 * @file
 * Checks every module's and theme's .info.yml file, for the entrypoint.
 *
 * Usage: php info-check.php.
 *
 * Drupal reads the .info.yml file of every module and theme it finds, turned on
 * or not, and one it can't parse stops the site from starting (#2735). This finds
 * the files with Drupal's own discovery rules and parses them with Drupal's own
 * parser, without booting Drupal or using the database, so it reports what Drupal
 * would. It prints Drupal's error, one line per broken file, with the path
 * relative to the web root, and nothing when all of them parse. It exits 2 if the
 * check itself can't run.
 */

use Drupal\Core\Extension\Discovery\RecursiveExtensionFilterCallback;
use Drupal\Core\Extension\ExtensionDiscovery;
use Drupal\Core\Extension\InfoParserDynamic;
use Drupal\Core\Extension\InfoParserException;

$root = '/var/www/html/web';

try {
  require '/var/www/html/vendor/autoload.php';
  // Drupal's discovery and parser work with paths relative to the web root.
  chdir($root);

  // As ExtensionDiscovery::scanDirectory() scans the web root: only the
  // profiles, modules, themes and theme_engines folders, without tests folders
  // and the other folders Drupal skips.
  $flags = FilesystemIterator::UNIX_PATHS
    | FilesystemIterator::SKIP_DOTS
    | FilesystemIterator::FOLLOW_SYMLINKS
    | FilesystemIterator::CURRENT_AS_SELF;
  $directories = new RecursiveDirectoryIterator($root, $flags);
  $callback = new RecursiveExtensionFilterCallback([], FALSE);
  $filter = new RecursiveCallbackFilterIterator($directories, [$callback, 'accept']);
  $files = new RecursiveIteratorIterator(
    $filter,
    RecursiveIteratorIterator::LEAVES_ONLY,
    RecursiveIteratorIterator::CATCH_GET_CHILD,
  );

  $parser = new InfoParserDynamic($root);
  foreach ($files as $file) {
    // Drupal ignores a file whose name isn't a valid extension name.
    if (!preg_match(ExtensionDiscovery::PHP_FUNCTION_PATTERN, $file->getBasename('.info.yml'))) {
      continue;
    }
    try {
      $parser->parse($file->getSubPathname());
    }
    catch (InfoParserException $e) {
      echo $e->getMessage(), "\n";
    }
  }
}
catch (Throwable $e) {
  fwrite(STDERR, $e->getMessage() . "\n");
  exit(2);
}
