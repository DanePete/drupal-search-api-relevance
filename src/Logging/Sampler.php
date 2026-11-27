<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance\Logging;

/**
 * Decides whether one search is sampled into the log.
 *
 * A service of its own so tests (and sites with their own sampling needs)
 * can replace the randomness.
 */
class Sampler {

  /**
   * Whether to log a search at the given sampling percentage.
   */
  public function shouldSample(int $rate): bool {
    if ($rate >= 100) {
      return TRUE;
    }
    if ($rate <= 0) {
      return FALSE;
    }
    return random_int(1, 100) <= $rate;
  }

}
