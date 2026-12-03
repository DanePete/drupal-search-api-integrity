<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity_test\Plugin\search_api\tracker;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\Attribute\SearchApiTracker;
use Drupal\search_api\Plugin\IndexPluginBase;
use Drupal\search_api\Tracker\TrackerInterface;
use Drupal\search_api\Tracker\TrackerPluginManager;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * A tracker that does not extend TrackerPluginBase.
 *
 * Stands for any contributed or custom tracker with its own storage: the
 * integrity checker can then only use the tracker API, not the tracker
 * table. It hands every call to Search API's default tracker, so the counts
 * are real.
 */
#[SearchApiTracker(
  id: 'search_api_integrity_test_delegating',
  label: new TranslatableMarkup('Delegating (test)'),
  description: new TranslatableMarkup('Tracks through the default tracker, without extending its base class.'),
)]
class DelegatingTracker extends IndexPluginBase implements TrackerInterface {

  /**
   * The default tracker every call is handed to.
   */
  protected ?TrackerInterface $inner = NULL;

  /**
   * The tracker plugin manager.
   */
  protected TrackerPluginManager $trackerManager;

  /**
   * {@inheritdoc}
   *
   * @param \Symfony\Component\DependencyInjection\ContainerInterface $container
   *   The service container.
   * @param array<string, mixed> $configuration
   *   The plugin configuration.
   * @param string $plugin_id
   *   The plugin ID.
   * @param mixed $plugin_definition
   *   The plugin definition.
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $tracker = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $tracker->trackerManager = $container->get('plugin.manager.search_api.tracker');
    return $tracker;
  }

  /**
   * Returns the default tracker for the same index.
   */
  protected function inner(): TrackerInterface {
    if (!$this->inner) {
      $inner = $this->trackerManager->createInstance('default', ['#index' => $this->getIndex()]);
      assert($inner instanceof TrackerInterface);
      $this->inner = $inner;
    }
    return $this->inner;
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string> $ids
   *   Item IDs.
   */
  public function trackItemsInserted(array $ids): void {
    $this->inner()->trackItemsInserted($ids);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string> $ids
   *   Item IDs.
   */
  public function trackItemsUpdated(array $ids): void {
    $this->inner()->trackItemsUpdated($ids);
  }

  /**
   * {@inheritdoc}
   */
  public function trackAllItemsUpdated($datasource_id = NULL): void {
    $this->inner()->trackAllItemsUpdated($datasource_id);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string> $ids
   *   Item IDs.
   */
  public function trackItemsIndexed(array $ids): void {
    $this->inner()->trackItemsIndexed($ids);
  }

  /**
   * {@inheritdoc}
   *
   * @param array<string>|null $ids
   *   Item IDs, or NULL for all.
   */
  public function trackItemsDeleted(?array $ids = NULL): void {
    $this->inner()->trackItemsDeleted($ids);
  }

  /**
   * {@inheritdoc}
   */
  public function trackAllItemsDeleted($datasource_id = NULL): void {
    $this->inner()->trackAllItemsDeleted($datasource_id);
  }

  /**
   * {@inheritdoc}
   *
   * @return array<string>
   *   Item IDs.
   */
  public function getRemainingItems($limit = -1, $datasource_id = NULL): array {
    return $this->inner()->getRemainingItems($limit, $datasource_id);
  }

  /**
   * {@inheritdoc}
   */
  public function getTotalItemsCount($datasource_id = NULL): int {
    return (int) $this->inner()->getTotalItemsCount($datasource_id);
  }

  /**
   * {@inheritdoc}
   */
  public function getIndexedItemsCount($datasource_id = NULL): int {
    return (int) $this->inner()->getIndexedItemsCount($datasource_id);
  }

  /**
   * {@inheritdoc}
   */
  public function getRemainingItemsCount($datasource_id = NULL): int {
    return (int) $this->inner()->getRemainingItemsCount($datasource_id);
  }

}
