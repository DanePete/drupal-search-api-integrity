<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Inspector;

use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;
use Drupal\search_api\Backend\BackendInterface;
use Drupal\search_api_integrity\Attribute\IntegrityInspector;

/**
 * Discovers inspector plugins and picks the one that fits a backend.
 *
 * Plugins live in Plugin/search_api_integrity/inspector, following Search
 * API's own plugin directory layout.
 */
class InspectorManager extends DefaultPluginManager {

  /**
   * Instantiated inspectors, keyed by plugin ID. They are stateless.
   *
   * @var array<string, \Drupal\search_api_integrity\Inspector\InspectorInterface>
   */
  protected array $instances = [];

  /**
   * Constructs an InspectorManager.
   *
   * @param \Traversable<string, string> $namespaces
   *   Namespaces to search for plugins.
   * @param \Drupal\Core\Cache\CacheBackendInterface $cache_backend
   *   The discovery cache.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler, for the alter hook.
   */
  public function __construct(\Traversable $namespaces, CacheBackendInterface $cache_backend, ModuleHandlerInterface $module_handler) {
    parent::__construct('Plugin/search_api_integrity/inspector', $namespaces, $module_handler, InspectorInterface::class, IntegrityInspector::class);
    $this->alterInfo('search_api_integrity_inspector_info');
    $this->setCacheBackend($cache_backend, 'search_api_integrity_inspector_plugins');
  }

  /**
   * Returns the most specific inspector that understands a backend.
   *
   * @throws \LogicException
   *   When no inspector applies, which only happens if the generic inspector
   *   was removed by an alter hook.
   */
  public function getInspectorFor(BackendInterface $backend): InspectorInterface {
    $definitions = $this->getDefinitions();
    uasort($definitions, static fn (array $a, array $b): int => ($b['weight'] ?? 0) <=> ($a['weight'] ?? 0));
    foreach (array_keys($definitions) as $plugin_id) {
      $inspector = $this->getInspector($plugin_id);
      if ($inspector->applies($backend)) {
        return $inspector;
      }
    }
    throw new \LogicException(sprintf('No integrity inspector applies to the "%s" backend.', $backend->getPluginId()));
  }

  /**
   * Returns a shared instance of an inspector.
   */
  public function getInspector(string $plugin_id): InspectorInterface {
    if (!isset($this->instances[$plugin_id])) {
      $instance = $this->createInstance($plugin_id);
      assert($instance instanceof InspectorInterface);
      $this->instances[$plugin_id] = $instance;
    }
    return $this->instances[$plugin_id];
  }

}
