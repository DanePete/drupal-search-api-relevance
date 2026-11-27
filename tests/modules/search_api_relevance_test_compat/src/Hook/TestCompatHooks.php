<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance_test_compat\Hook;

use Drupal\Core\Extension\Extension;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Marks Search API Database installable on core versions it runs on.
 *
 * Search API 1.43 declares its Database backend for Drupal 10 and 11 only,
 * although it runs on Drupal 12: the kernel tests, which do not check
 * declared compatibility, use it there. The installer refuses a module
 * declared incompatible, so without this the browser tests could not run on
 * Drupal 12 at all. Where the backend declares the running core, this
 * changes nothing. Remove it once Search API declares Drupal 12.
 */
final class TestCompatHooks {

  /**
   * Implements hook_system_info_alter().
   *
   * @param array<string, mixed> $info
   *   The extension's info.
   * @param \Drupal\Core\Extension\Extension $file
   *   The extension.
   * @param string $type
   *   The extension type.
   */
  #[Hook('system_info_alter')]
  public function systemInfoAlter(array &$info, Extension $file, string $type): void {
    if ($type === 'module' && $file->getName() === 'search_api_db' && !empty($info['core_incompatible'])) {
      $info['core_incompatible'] = FALSE;
    }
  }

}
