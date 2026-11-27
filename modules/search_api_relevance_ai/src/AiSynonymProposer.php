<?php

declare(strict_types=1);

namespace Drupal\search_api_relevance_ai;

use Drupal\ai\AiProviderPluginManager;
use Drupal\ai\OperationType\Chat\ChatInterface;
use Drupal\ai\OperationType\Chat\ChatMessage;
use Drupal\ai\OperationType\Chat\ChatOutput;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Plugin\Exception\PluginException;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\State\StateInterface;
use Drupal\Core\Language\LanguageManagerInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\SearchApiException;
use Drupal\search_api_relevance\Entity\ProposalInterface;
use Drupal\search_api_relevance\Proposal\ProposalManager;
use Drupal\search_api_relevance\Replay\ReplayRunner;
use Drupal\search_api_relevance\Report\ReportFilter;
use Drupal\search_api_relevance\Report\ReportRepository;
use Drupal\search_api_relevance\Text\LogKeysPreparer;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Asks a chat model for alternatives to zero-result queries.
 *
 * The model only drafts. A suggested term becomes part of a proposal only if
 * a real search for it on the index finds something, and the proposal then
 * waits like any other for a replay and a person's approval.
 */
final class AiSynonymProposer {

  /**
   * The tag sent with every chat request, for drupal/ai's logging.
   */
  public const TAG = 'search_api_relevance_ai';

  /**
   * The expirable key-value collection that remembers queries already tried.
   */
  public const ATTEMPTS = 'search_api_relevance_ai.attempts';

  /**
   * The state key that counts cron's requests to the provider per day.
   */
  public const STATE_CALLS = 'search_api_relevance_ai.cron_calls';

  public function __construct(
    #[Autowire(service: 'ai.provider')]
    protected AiProviderPluginManager $providerManager,
    protected ConfigFactoryInterface $configFactory,
    protected PromptBuilder $promptBuilder,
    protected ProposalManager $proposalManager,
    protected ReplayRunner $replayRunner,
    protected ReportRepository $reports,
    protected LogKeysPreparer $preparer,
    protected LanguageManagerInterface $languageManager,
    protected TimeInterface $time,
    #[Autowire(service: 'keyvalue.expirable')]
    protected KeyValueExpirableFactoryInterface $keyValueExpirable,
    protected StateInterface $state,
    #[Autowire(service: 'logger.channel.search_api_relevance_ai')]
    protected LoggerInterface $logger,
  ) {}

  /**
   * Returns the configured chat provider and model, if usable.
   *
   * @return array{provider: \Drupal\ai\Plugin\ProviderProxy, provider_id: string, model: string}|null
   *   The provider, or NULL when none is configured or usable.
   */
  public function provider(): ?array {
    $option = (string) $this->configFactory->get('search_api_relevance_ai.settings')->get('provider');
    if ($option === '') {
      $default = $this->providerManager->getDefaultProviderForOperationType('chat');
      if (empty($default['provider_id']) || empty($default['model_id'])) {
        return NULL;
      }
      $option = $default['provider_id'] . '__' . $default['model_id'];
    }
    $parts = explode('__', $option, 2);
    if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
      return NULL;
    }
    try {
      $provider = $this->providerManager->createInstance($parts[0]);
    }
    catch (PluginException) {
      return NULL;
    }
    // The proxy wraps the plugin so drupal/ai's events, logging and
    // hostname filtering apply to the call.
    if (!$provider->getPlugin() instanceof ChatInterface || !$provider->getPlugin()->isUsable('chat')) {
      return NULL;
    }
    return ['provider' => $provider, 'provider_id' => $parts[0], 'model' => $parts[1]];
  }

  /**
   * Returns zero-result queries worth asking about, most frequent first.
   *
   * Queries that already have a pending or rejected proposal are skipped, and
   * so are queries sent recently that led nowhere: the model would only be
   * asked, and paid, for the same unfixable query again on every run.
   *
   * @return list<array{keys: string, langcode: string}>
   *   Up to $limit queries with the language they were searched in.
   */
  public function candidates(IndexInterface $index, int $limit): array {
    $config = $this->configFactory->get('search_api_relevance_ai.settings');
    $filter = ReportFilter::lastDays((int) ($config->get('days') ?? 30), $this->time->getRequestTime(), (string) $index->id());
    $min = max(1, (int) ($config->get('min_searches') ?? 2));
    $queries = [];
    // Read a few pages: some rows are recovered or already proposed.
    foreach ($this->reports->zeroResultQueries($filter, max(10, $limit * 5)) as $row) {
      if (count($queries) >= $limit) {
        break;
      }
      if ($row['recovered'] || $row['zero'] < $min) {
        continue;
      }
      if ($this->proposalManager->findExisting((string) $index->id(), $row['keys']) || $this->wasTried($index, $row['keys'], $row['langcode'])) {
        continue;
      }
      $queries[] = ['keys' => $row['keys'], 'langcode' => $row['langcode']];
    }
    return $queries;
  }

  /**
   * Drafts a proposal for one query.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param string $keys
   *   The query; it is redacted again before it leaves the site.
   * @param bool $force
   *   Ask even when a pending or rejected proposal exists.
   * @param string $langcode
   *   The language the query was searched in; '' for the site's default.
   */
  public function propose(IndexInterface $index, string $keys, bool $force = FALSE, string $langcode = ''): ProposeOutcome {
    $keys = $this->preparer->prepare($keys);
    if ($keys === NULL) {
      return new ProposeOutcome(ProposeOutcome::FAILED, '', message: 'The query is empty after redaction.');
    }
    if (!$force && ($existing = $this->proposalManager->findExisting((string) $index->id(), $keys))) {
      return new ProposeOutcome(ProposeOutcome::EXISTS, $keys, $existing);
    }
    $provider = $this->provider();
    if ($provider === NULL) {
      return new ProposeOutcome(ProposeOutcome::FAILED, $keys, message: 'No usable AI chat provider is configured.');
    }
    if (!$force && $this->wasTried($index, $keys, $langcode)) {
      return new ProposeOutcome(ProposeOutcome::TRIED, $keys);
    }

    $config = $this->configFactory->get('search_api_relevance_ai.settings');
    $max = max(1, min(10, (int) ($config->get('max_candidates') ?? 5)));
    $input = $this->promptBuilder->build(
      $keys,
      (string) $index->label(),
      $langcode !== '' ? $langcode : $this->languageManager->getDefaultLanguage()->getId(),
      $max,
      (string) ($config->get('instructions') ?? ''),
    );
    try {
      // ProviderProxy forwards operations through __call() and declares no
      // chat() method; calling it explicitly keeps drupal/ai's events,
      // guardrails and hostname filtering on the request.
      $output = $provider['provider']->__call('chat', [$input, $provider['model'], [self::TAG]]);
      if (!$output instanceof ChatOutput || !$output->getNormalized() instanceof ChatMessage) {
        throw new \UnexpectedValueException('Not a complete chat reply.');
      }
      $text = $output->getNormalized()->getText();
    }
    catch (\Throwable $e) {
      // The exception text can echo the request; log only its class.
      $this->logger->error('The AI provider @provider failed to answer (@class).', [
        '@provider' => $provider['provider_id'],
        '@class' => get_class($e),
      ]);
      // A failure is retried sooner than a verdict, but not on every run.
      $this->recordAttempt($index, $keys, $langcode, ProposeOutcome::FAILED, 86400);
      return new ProposeOutcome(ProposeOutcome::FAILED, $keys, message: 'The AI provider did not answer.', called: TRUE);
    }

    $candidates = ResponseParser::parse($text, $keys, $max);
    if ($candidates === NULL) {
      $this->logger->warning('The reply of AI provider @provider held no usable JSON.', ['@provider' => $provider['provider_id']]);
      $this->recordAttempt($index, $keys, $langcode, ProposeOutcome::UNREADABLE);
      return new ProposeOutcome(ProposeOutcome::UNREADABLE, $keys, message: 'The AI reply could not be read.', called: TRUE);
    }

    $tried = [];
    $verified = [];
    $reasons = [];
    $too_broad = [];
    // A brand name or a generic word "finds results" on any catalogue; a
    // term that matches more than a set share of the index would turn this
    // query into almost every item, so it is not offered as a synonym.
    $total = $this->indexSize($index);
    $share = max(1, min(100, (int) ($config->get('max_match_share') ?? 25)));
    foreach ($candidates as $candidate) {
      try {
        $count = $this->replayRunner->search($index, $candidate['term'], 'terms', NULL, 1)['count'];
      }
      catch (SearchApiException | PluginException) {
        $count = 0;
      }
      $tried[$candidate['term']] = $count;
      if ($total >= 20 && $count * 100 > $total * $share) {
        $too_broad[] = $candidate['term'];
        continue;
      }
      if ($count > 0) {
        $verified[] = $candidate['term'];
        $reasons[] = sprintf('"%s" finds %d result%s: %s', $candidate['term'], $count, $count === 1 ? '' : 's', $candidate['reason']);
      }
    }
    if ($verified === []) {
      $this->recordAttempt($index, $keys, $langcode, ProposeOutcome::NOTHING_VERIFIED);
      return new ProposeOutcome(ProposeOutcome::NOTHING_VERIFIED, $keys, tried: $tried, called: TRUE);
    }
    $rejected = array_keys(array_filter($tried, static fn (int $count): bool => $count === 0));
    $rationale = sprintf('Drafted by %s (%s). Every term below was searched on the index first. The reasons are the model\'s own words and are not checked.', $provider['provider_id'], $provider['model']) . "\n- " . implode("\n- ", $reasons);
    if ($rejected !== []) {
      $rationale .= "\nDropped because they find nothing: " . implode(', ', $rejected) . '.';
    }
    if ($too_broad !== []) {
      $rationale .= sprintf("\nDropped because each matches more than %d%% of the index: ", $share) . implode(', ', $too_broad) . '.';
    }

    $proposal = $this->proposalManager->create((string) $index->id(), ProposalInterface::TYPE_SYNONYM, $keys, [
      'label' => $keys,
      // Suggestions are words of the query's language; on a one-language
      // site the set stays language-neutral.
      'language' => $this->languageManager->isMultilingual() ? $langcode : '',
      'type' => 'one_way',
      'terms' => [$keys],
      'expansions' => $verified,
    ], ProposalInterface::SOURCE_AI, $rationale);
    $this->logger->info('Drafted relevance proposal @id with @count verified terms.', [
      '@id' => $proposal->id(),
      '@count' => count($verified),
    ]);
    return new ProposeOutcome(ProposeOutcome::CREATED, $keys, $proposal, $tried, called: TRUE);
  }

  /**
   * Tells whether a query was sent recently and led nowhere.
   */
  public function wasTried(IndexInterface $index, string $keys, string $langcode): bool {
    return $this->keyValueExpirable->get(self::ATTEMPTS)->has($this->attemptKey($index, $keys, $langcode));
  }

  /**
   * Remembers that a query was sent and found no usable answer.
   *
   * @param \Drupal\search_api\IndexInterface $index
   *   The index.
   * @param string $keys
   *   The query.
   * @param string $langcode
   *   The language the query was searched in.
   * @param string $outcome
   *   The ProposeOutcome status, kept for support.
   * @param int|null $seconds
   *   How long to leave it alone; the configured retry period by default.
   */
  protected function recordAttempt(IndexInterface $index, string $keys, string $langcode, string $outcome, ?int $seconds = NULL): void {
    $days = max(1, min(365, (int) ($this->configFactory->get('search_api_relevance_ai.settings')->get('retry_days') ?? 14)));
    $this->keyValueExpirable->get(self::ATTEMPTS)->setWithExpire(
      $this->attemptKey($index, $keys, $langcode),
      ['outcome' => $outcome, 'time' => $this->time->getRequestTime()],
      $seconds ?? $days * 86400,
    );
  }

  /**
   * Builds the key an attempt is stored under; no query text is kept.
   */
  protected function attemptKey(IndexInterface $index, string $keys, string $langcode): string {
    return hash('sha256', $index->id() . "\0" . $langcode . "\0" . $keys);
  }

  /**
   * Counts the items of an index a visitor can see, to size a match.
   */
  protected function indexSize(IndexInterface $index): int {
    try {
      return $this->replayRunner->indexSize($index);
    }
    catch (SearchApiException | PluginException) {
      return 0;
    }
  }

  /**
   * Returns how many requests cron may still send today.
   */
  public function cronCallsLeft(): int {
    $limit = max(1, min(10000, (int) ($this->configFactory->get('search_api_relevance_ai.settings')->get('cron.daily_limit') ?? 100)));
    return max(0, $limit - $this->cronCallsToday());
  }

  /**
   * Returns how many requests cron has sent today (UTC).
   */
  public function cronCallsToday(): int {
    $record = $this->state->get(self::STATE_CALLS, []);
    return is_array($record) && ($record['date'] ?? '') === gmdate('Y-m-d', $this->time->getRequestTime()) ? (int) ($record['count'] ?? 0) : 0;
  }

  /**
   * Counts one request sent by cron.
   */
  public function countCronCall(): void {
    $this->state->set(self::STATE_CALLS, [
      'date' => gmdate('Y-m-d', $this->time->getRequestTime()),
      'count' => $this->cronCallsToday() + 1,
    ]);
  }

}
