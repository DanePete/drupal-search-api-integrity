<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines an integrity inspector plugin.
 *
 * An inspector knows how to read the truth out of one kind of Search API
 * backend. The manager asks inspectors in order of descending weight whether
 * they apply to an index's backend; the generic inspector (lowest weight)
 * applies to every backend through the Search API query API.
 *
 * @see \Drupal\search_api_integrity\Inspector\InspectorInterface
 * @see \Drupal\search_api_integrity\Inspector\InspectorManager
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class IntegrityInspector extends Plugin {

  /**
   * Constructs an IntegrityInspector attribute.
   *
   * @param string $id
   *   The plugin ID.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $label
   *   A human-readable name.
   * @param \Drupal\Core\StringTranslation\TranslatableMarkup|null $description
   *   What the inspector can check beyond the generic one.
   * @param int $weight
   *   Inspectors with a higher weight are asked first.
   * @param class-string|null $deriver
   *   (optional) The deriver class.
   */
  public function __construct(
    public readonly string $id,
    public readonly ?TranslatableMarkup $label = NULL,
    public readonly ?TranslatableMarkup $description = NULL,
    public readonly int $weight = 0,
    public readonly ?string $deriver = NULL,
  ) {}

}
