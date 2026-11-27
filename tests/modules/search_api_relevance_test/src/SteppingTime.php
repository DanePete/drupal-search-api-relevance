<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance_test;

use Drupal\Component\Datetime\TimeInterface;

/**
 * A clock whose microtime advances a fixed step on every read.
 *
 * Lets tests drive time budgets without waiting.
 */
final class SteppingTime implements TimeInterface {

  /**
   * The current microtime.
   */
  private float $now;

  public function __construct(
    private readonly int $requestTime,
    private readonly float $step,
  ) {
    $this->now = (float) $requestTime;
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestTime(): int {
    return $this->requestTime;
  }

  /**
   * {@inheritdoc}
   */
  public function getRequestMicroTime(): float {
    return (float) $this->requestTime;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentTime(): int {
    return (int) $this->getCurrentMicroTime();
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentMicroTime(): float {
    $now = $this->now;
    $this->now += $this->step;
    return $now;
  }

}
