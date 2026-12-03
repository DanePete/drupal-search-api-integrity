<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Drush\Commands;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_integrity\Check\IntegrityChecker;
use Drupal\search_api_integrity\Repair\RepairException;
use Drupal\search_api_integrity\Repair\RepairManager;
use Drupal\search_api_integrity\Repair\RepairType;
use Drupal\search_api_integrity\Report\IndexReport;
use Drupal\search_api_integrity\Report\Severity;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for deploy pipelines and post-clone scripts.
 *
 * Exit codes: 0 when nothing reaches the --fail-on severity, 1 when
 * something does (or a repair failed), 2 for invalid input.
 */
final class SearchApiIntegrityCommands extends DrushCommands {

  use AutowireTrait;
  use StringTranslationTrait;

  /**
   * Exit code for invalid arguments or options.
   */
  public const EXIT_INVALID = 2;

  /**
   * Constructs the commands.
   */
  public function __construct(
    protected IntegrityChecker $checker,
    protected RepairManager $repairManager,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {
    parent::__construct();
  }

  /**
   * Checks search indexes against their backends.
   *
   * @param string $indexIds
   *   Comma-separated index IDs; all indexes when empty.
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'search-api-integrity:check', aliases: ['sapi-ic'])]
  #[CLI\Argument(name: 'indexIds', description: 'Comma-separated index IDs. Checks every index when omitted.')]
  #[CLI\Option(name: 'format', description: 'Output format: "table" for people, "json" for scripts.')]
  #[CLI\Option(name: 'fail-on', description: 'Exit with code 1 when any finding is at least this severe: error (default), warning, info or never.')]
  #[CLI\Option(name: 'sample-size', description: 'Items to sample in each direction; defaults to the configured size. 0 compares counts only.')]
  #[CLI\Option(name: 'store', description: 'Store the reports for the status report and log changes in health. Use --no-store to leave everything as it was.')]
  #[CLI\Usage(name: 'drush search-api-integrity:check', description: 'Check every index and print a table.')]
  #[CLI\Usage(name: 'drush sapi-ic content --format=json --fail-on=warning', description: 'Check the "content" index, print JSON, and exit 1 on warnings too.')]
  #[CLI\Usage(name: 'drush sapi-ic || drush sapi-ir content auto --yes', description: 'After a database clone: re-queue items when the backend is empty or behind.')]
  public function check(
    string $indexIds = '',
    array $options = [
      'format' => 'table',
      'fail-on' => 'error',
      'sample-size' => self::REQ,
      'store' => TRUE,
    ],
  ): int {
    try {
      $fail_on = $options['fail-on'] === 'never' ? NULL : Severity::fromName((string) $options['fail-on']);
      $indexes = $this->loadIndexes($indexIds);
    }
    catch (\InvalidArgumentException $e) {
      $this->logger()?->error($e->getMessage());
      return self::EXIT_INVALID;
    }
    $format = (string) $options['format'];
    if (!in_array($format, ['table', 'json'], TRUE)) {
      $this->logger()?->error(dt('Unknown format "@format". Use table or json.', ['@format' => $format]));
      return self::EXIT_INVALID;
    }
    $sample_size = $options['sample-size'] !== NULL && $options['sample-size'] !== '' ? max(0, (int) $options['sample-size']) : NULL;

    $reports = [];
    foreach ($indexes as $index) {
      $reports[] = $options['store']
        ? $this->checker->checkAndStore($index, $sample_size)
        : $this->checker->check($index, $sample_size);
    }
    $worst = Severity::worst(array_map(static fn (IndexReport $report): Severity => $report->severity(), $reports));

    if ($format === 'json') {
      try {
        $json = json_encode([
          'status' => $worst->machineName(),
          'fail_on' => $fail_on?->machineName() ?? 'never',
          'indexes' => array_map(static fn (IndexReport $report): array => $report->export(), $reports),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
      }
      catch (\JsonException $e) {
        // A truncated document with exit code 0 would pass a pipeline that
        // parses it; failing is the honest answer.
        $this->logger()?->error(dt('The report could not be encoded as JSON: @message', ['@message' => $e->getMessage()]));
        return self::EXIT_FAILURE;
      }
      $this->output()->writeln($json);
    }
    else {
      $this->printTable($reports);
    }
    return $fail_on && $worst->atLeast($fail_on) ? self::EXIT_FAILURE : self::EXIT_SUCCESS;
  }

  /**
   * Repairs one index.
   *
   * @param string $indexId
   *   The index ID.
   * @param string $repair
   *   The repair to run.
   * @param array<string, mixed> $options
   *   The command options.
   */
  #[CLI\Command(name: 'search-api-integrity:repair', aliases: ['sapi-ir'])]
  #[CLI\Argument(name: 'indexId', description: 'The index to repair.')]
  #[CLI\Argument(name: 'repair', description: 'delete-hash, reindex, requeue-missing, delete-orphans, or auto (only the non-destructive repairs the current findings call for).')]
  #[CLI\Option(name: 'hash', description: 'For delete-hash: the stale site hash whose documents of this index are deleted.')]
  #[CLI\Option(name: 'include-recent', description: 'For delete-hash: also delete a hash that was written to recently or at an unknown time. Another live site sharing the core probably owns those documents; pass this only after making sure none does.')]
  #[CLI\Option(name: 'dry-run', description: 'Scan and say what the repair would do, without changing anything.')]
  #[CLI\Usage(name: 'drush sapi-ir content delete-hash --hash=x7k2p9 --dry-run', description: 'Show how many documents the "content" index holds under x7k2p9 and when the newest was written.')]
  #[CLI\Usage(name: 'drush sapi-ir content delete-hash --hash=x7k2p9', description: 'Delete the "content" index\'s documents under the old site hash x7k2p9 (asks first).')]
  #[CLI\Usage(name: 'drush sapi-ir content delete-orphans --yes', description: 'Delete the documents of items that no longer exist, without asking. Without a terminal, destructive repairs refuse to run unless --yes is given.')]
  #[CLI\Usage(name: 'drush sapi-ir content auto --yes', description: 'Re-queue what an empty or lagging backend lacks; never deletes.')]
  public function repair(
    string $indexId,
    string $repair,
    array $options = [
      'hash' => self::REQ,
      'include-recent' => FALSE,
      'dry-run' => FALSE,
    ],
  ): int {
    try {
      $index = $this->loadIndexes($indexId)[0];
    }
    catch (\InvalidArgumentException $e) {
      $this->logger()?->error($e->getMessage());
      return self::EXIT_INVALID;
    }

    if ($repair === 'auto') {
      return $this->autoRepair($index);
    }
    $type = RepairType::tryFrom($repair);
    if (!$type || !$type->isOwn()) {
      $this->logger()?->error(dt('Unknown repair "@repair". Use delete-hash, reindex, requeue-missing, delete-orphans or auto.', ['@repair' => $repair]));
      return self::EXIT_INVALID;
    }
    $hash = (string) ($options['hash'] ?? '');
    if ($type === RepairType::DeleteHash && $hash === '') {
      $this->logger()?->error(dt('delete-hash needs --hash=HASH; "drush search-api-integrity:check" lists the stale hashes.'));
      return self::EXIT_INVALID;
    }
    $include_recent = !empty($options['include-recent']);

    try {
      if (!empty($options['dry-run'])) {
        $this->dryRun($index, $type, $hash);
        return self::EXIT_SUCCESS;
      }

      // A destructive repair needs somebody to say yes: either on the
      // command line or at a terminal. Prompt libraries answer a question
      // with its default when nobody can reply, which here would delete.
      if ($type->isDestructive() && !$this->isAffirmative() && !$this->input()->isInteractive()) {
        $this->logger()?->error(dt('"@repair" deletes documents and needs confirmation, but there is no interactive terminal to ask. Nothing was deleted. Run it with --yes to confirm in advance, and with --dry-run first to see what it would do.', ['@repair' => $type->value]));
        return self::EXIT_INVALID;
      }

      $question = $this->question($index, $type, $hash, $include_recent);
      if ($this->isAffirmative()) {
        $this->io()->comment($question . ': yes.');
      }
      // Destructive repairs default to "no"; the others keep the old default
      // so that a scripted re-queue still runs without a terminal.
      elseif (!$this->io()->confirm($question, !$type->isDestructive())) {
        $this->logger()?->notice(dt('Cancelled.'));
        return self::EXIT_SUCCESS;
      }
      $this->runRepair($index, $type, $hash, $include_recent);
    }
    catch (RepairException $e) {
      $this->logger()?->error($e->getMessage());
      return self::EXIT_FAILURE;
    }
    return self::EXIT_SUCCESS;
  }

  /**
   * Builds the confirmation question, with what the repair would touch.
   *
   * @throws \Drupal\search_api_integrity\Repair\RepairException
   *   When the repair would be refused anyway; better said before asking.
   */
  protected function question(IndexInterface $index, RepairType $type, string $hash, bool $include_recent): string {
    $args = ['@index' => (string) $index->id()];
    switch ($type) {
      case RepairType::DeleteHash:
        $facts = $this->repairManager->siteHashFacts($index, $hash);
        if ($facts['may_be_live'] && !$include_recent) {
          // Refuse here rather than after the question: a "yes" to a
          // question that cannot be honored teaches the wrong habit. Never
          // refuse by calling the delete: it reads the backend again, and a
          // hash that stopped counting as live meanwhile would be deleted
          // before anybody was asked.
          throw RepairManager::liveHashRefusal($hash, $facts['last_written']);
        }
        return (string) $this->formatPlural($facts['count'],
          'Delete 1 document of index @index written under site hash @hash (last written @date) from @endpoint? If another live site shares this core, its documents will be deleted and its search will lose them.',
          'Delete @count documents of index @index written under site hash @hash (last written @date) from @endpoint? If another live site shares this core, its documents will be deleted and its search will lose them.',
          $args + [
            '@hash' => $hash,
            '@date' => $facts['last_written'] !== NULL ? gmdate('Y-m-d H:i', $facts['last_written']) . ' UTC' : dt('unknown'),
            '@endpoint' => $facts['endpoint'] ?? dt('the backend'),
          ],
        );

      case RepairType::DeleteOrphans:
        $facts = $this->repairManager->backendFacts($index);
        return dt('Scan the documents of index @index on @endpoint (@count) and delete those whose items no longer exist? Run with --dry-run first to see how many that is.', $args + [
          '@count' => $facts->current ?? dt('number unknown'),
          '@endpoint' => $facts->endpoint ?? dt('the backend'),
        ]);

      case RepairType::RequeueMissing:
        return dt('Scan index @index and queue items the backend does not hold?', $args);

      default:
        return dt('Queue every item of index @index for reindexing?', $args);
    }
  }

  /**
   * Says what a repair would do, and changes nothing.
   *
   * @throws \Drupal\search_api_integrity\Repair\RepairException
   *   When the repair would be refused.
   */
  protected function dryRun(IndexInterface $index, RepairType $type, string $hash): void {
    $args = ['@index' => (string) $index->id()];
    switch ($type) {
      case RepairType::DeleteHash:
        $facts = $this->repairManager->siteHashFacts($index, $hash);
        $this->io()->success((string) $this->formatPlural($facts['count'], 'Dry run: would delete 1 document of index @index under site hash @hash (last written @date). @live', 'Dry run: would delete @count documents of index @index under site hash @hash (last written @date). @live', $args + [
          '@hash' => $hash,
          '@date' => $facts['last_written'] !== NULL ? gmdate('Y-m-d H:i', $facts['last_written']) . ' UTC' : dt('unknown'),
          '@live' => $facts['may_be_live'] ? dt('This hash may belong to a live site: it needs --include-recent.') : dt('Nothing has written to it for a while.'),
        ]));
        break;

      case RepairType::Reindex:
        $tracker = $index->getTrackerInstanceIfAvailable();
        $this->io()->success((string) $this->formatPlural($tracker ? $tracker->getTotalItemsCount() : 0, 'Dry run: would queue 1 item of index @index for reindexing.', 'Dry run: would queue @count items of index @index for reindexing.', $args));
        break;

      default:
        $totals = $this->repairManager->runScan($index, $type, NULL, TRUE);
        $args += ['@checked' => $totals['checked']];
        $this->io()->success((string) ($type === RepairType::DeleteOrphans
          ? $this->formatPlural($totals['affected'], 'Dry run: would delete 1 orphaned document of index @index (@checked checked).', 'Dry run: would delete @count orphaned documents of index @index (@checked checked).', $args)
          : $this->formatPlural($totals['affected'], 'Dry run: would queue 1 missing item of index @index (@checked indexed items checked).', 'Dry run: would queue @count missing items of index @index (@checked indexed items checked).', $args)));
    }
  }

  /**
   * Whether the operator said yes in advance (--yes).
   */
  protected function isAffirmative(): bool {
    $input = $this->input();
    return $input->hasOption('yes') && (bool) $input->getOption('yes');
  }

  /**
   * Runs the non-destructive repairs the current findings ask for.
   */
  protected function autoRepair(IndexInterface $index): int {
    $report = $this->checker->check($index);
    $todo = [];
    foreach ($report->findingsAtLeast(Severity::Warning) as $finding) {
      if ($finding->repair && $finding->repair->isOwn() && !$finding->repair->isDestructive()) {
        $todo[$finding->repair->value] = $finding->repair;
      }
    }
    // A full reindex covers whatever re-queueing missing items would.
    if (isset($todo[RepairType::Reindex->value])) {
      $todo = [RepairType::Reindex->value => RepairType::Reindex];
    }
    if (!$todo) {
      $this->io()->success(dt('Index @index needs no automatic repair.', ['@index' => $index->id()]));
      return self::EXIT_SUCCESS;
    }
    try {
      foreach ($todo as $type) {
        $this->runRepair($index, $type, '');
      }
    }
    catch (RepairException $e) {
      $this->logger()?->error($e->getMessage());
      return self::EXIT_FAILURE;
    }
    return self::EXIT_SUCCESS;
  }

  /**
   * Runs one repair and reports what it did.
   */
  protected function runRepair(IndexInterface $index, RepairType $type, string $hash, bool $include_recent = FALSE): void {
    $args = ['@index' => (string) $index->id()];
    switch ($type) {
      case RepairType::DeleteHash:
        $deleted = $this->repairManager->deleteSiteHash($index, $hash, $include_recent);
        $args += ['@hash' => $hash];
        $this->io()->success((string) $this->formatPlural($deleted, 'Deleted 1 document of index @index under site hash @hash.', 'Deleted @count documents of index @index under site hash @hash.', $args));
        break;

      case RepairType::Reindex:
        $queued = $this->repairManager->reindex($index);
        $this->io()->success((string) $this->formatPlural($queued, 'Queued 1 item of index @index. Run "drush search-api:index @index" to index it now.', 'Queued @count items of index @index. Run "drush search-api:index @index" to index them now.', $args));
        break;

      case RepairType::RequeueMissing:
      case RepairType::DeleteOrphans:
        $totals = $this->repairManager->runScan($index, $type);
        $args += ['@checked' => $totals['checked']];
        $this->io()->success((string) ($type === RepairType::DeleteOrphans
          ? $this->formatPlural($totals['affected'], 'Deleted 1 orphaned document of index @index (@checked checked).', 'Deleted @count orphaned documents of index @index (@checked checked).', $args)
          : $this->formatPlural($totals['affected'], 'Queued 1 missing item of index @index (@checked indexed items checked). Run "drush search-api:index @index" to index it now.', 'Queued @count missing items of index @index (@checked indexed items checked). Run "drush search-api:index @index" to index them now.', $args)));
        break;

      default:
        throw new RepairException('Search API performs this repair itself.');
    }
  }

  /**
   * Loads indexes by comma-separated IDs, or all of them.
   *
   * @return list<\Drupal\search_api\IndexInterface>
   *   The indexes, in ID order.
   *
   * @throws \InvalidArgumentException
   *   When an ID is unknown or no index exists.
   */
  protected function loadIndexes(string $index_ids): array {
    $storage = $this->entityTypeManager->getStorage('search_api_index');
    $ids = array_values(array_filter(array_map('trim', explode(',', $index_ids))));
    /** @var array<string, \Drupal\search_api\IndexInterface> $indexes */
    $indexes = $ids ? $storage->loadMultiple($ids) : $storage->loadMultiple();
    if ($missing = array_diff($ids, array_keys($indexes))) {
      throw new \InvalidArgumentException(dt('Unknown search index: @ids.', ['@ids' => implode(', ', $missing)]));
    }
    if (!$indexes) {
      throw new \InvalidArgumentException(dt('There are no search indexes.'));
    }
    ksort($indexes);
    return array_values($indexes);
  }

  /**
   * Prints reports as a table, one row per finding.
   *
   * @param list<\Drupal\search_api_integrity\Report\IndexReport> $reports
   *   The reports.
   */
  protected function printTable(array $reports): void {
    $rows = [];
    foreach ($reports as $report) {
      $tracker = $report->tracker;
      $backend = $report->backend;
      $counts = sprintf(
        'tracker %s/%s, backend %s',
        $tracker ? (string) $tracker->indexed : '?',
        $tracker ? (string) $tracker->total : '?',
        $backend && $backend->current !== NULL ? (string) $backend->current : '?',
      );
      $findings = $report->findingsAtLeast(Severity::Info);
      if (!$findings) {
        $rows[] = [$report->indexId, 'ok', $counts, dt('No problems found.')];
        continue;
      }
      foreach ($findings as $finding) {
        $message = strip_tags((string) $finding->message);
        if ($finding->repair) {
          $message .= "\n  → " . $finding->repair->drushCommand($report->indexId, $finding->repairArguments);
        }
        $rows[] = [$report->indexId, $finding->severity->machineName(), $counts, $message];
        $counts = '';
      }
    }
    $this->io()->table([dt('Index'), dt('Severity'), dt('Counts'), dt('Finding')], $rows);
  }

}
