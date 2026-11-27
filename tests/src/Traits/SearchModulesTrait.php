<?php

declare(strict_types=1);

namespace Drupal\Tests\search_api_relevance\Traits;

/**
 * Installs the database backend and the test search page after the site.
 *
 * Browser tests install static::$modules through the installer, which
 * refuses Search API Database on Drupal 12 because Search API 1.43 does not
 * declare it there yet. Installing it afterwards lets
 * search_api_relevance_test_compat (in static::$modules) vouch for it; on
 * Drupal 11 the result is the same as listing the modules directly.
 */
trait SearchModulesTrait {

  /**
   * Installs Search API Database and the test search page.
   *
   * @param list<string> $extra
   *   More modules that depend on Search API Database.
   */
  protected function installSearchModules(array $extra = []): void {
    $this->container->get('module_installer')->install(array_merge(['search_api_db', 'search_api_relevance_test_views'], $extra));
    $this->rebuildContainer();
  }

}
