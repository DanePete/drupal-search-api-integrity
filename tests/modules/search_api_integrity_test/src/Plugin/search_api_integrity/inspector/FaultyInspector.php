<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity_test\Plugin\search_api_integrity\inspector;

use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\Backend\BackendInterface;
use Drupal\search_api\IndexInterface;
use Drupal\search_api_integrity\Attribute\IntegrityInspector;
use Drupal\search_api_integrity\Plugin\search_api_integrity\inspector\GenericInspector;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * An inspector that fails mid-check, when state asks it to.
 */
#[IntegrityInspector(
  id: 'search_api_integrity_test_faulty',
  label: new TranslatableMarkup('Faulty (test)'),
  weight: 1000,
)]
class FaultyInspector extends GenericInspector {

  /**
   * The state service.
   */
  protected StateInterface $state;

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
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->state = $container->get('state');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function applies(BackendInterface $backend): bool {
    return (bool) $this->state->get('search_api_integrity_test.faulty_inspector', FALSE);
  }

  /**
   * {@inheritdoc}
   */
  public function sampleItemIds(IndexInterface $index, int $limit): array {
    throw new \RuntimeException('Sampling exploded at https://user:hunter2@search.example.test/');
  }

}
