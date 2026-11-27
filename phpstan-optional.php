<?php

/**
 * @file
 * Leaves the AI submodule out of PHPStan where drupal/ai is not installed.
 *
 * The drupal/ai package is a development requirement for the submodule and
 * its tests, and it does not install on every supported core yet (Drupal
 * 12). Without it every AI class is unknown, which is all PHPStan could
 * report there. Where drupal/ai is installed, everything is analysed.
 */

declare(strict_types=1);

use Composer\InstalledVersions;

if (class_exists(InstalledVersions::class) && InstalledVersions::isInstalled('drupal/ai')) {
  return [];
}
return [
  'parameters' => [
    'excludePaths' => [
      'analyseAndScan' => [
        // Patterns, not paths: tools may analyse a copy of the module.
        '*/modules/search_api_relevance_ai/*',
        '*/tests/src/*/Ai/*',
      ],
    ],
  ],
];
