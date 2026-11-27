<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity_test\Plugin\search_api\processor;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api\Attribute\SearchApiProcessor;
use Drupal\search_api\Processor\ProcessorPluginBase;

/**
 * Rejects entities whose label starts with "Rejected", like entity_status.
 */
#[SearchApiProcessor(
  id: 'search_api_integrity_test_reject',
  label: new TranslatableMarkup('Reject by name (test)'),
  description: new TranslatableMarkup('Excludes entities whose label starts with "Rejected".'),
  stages: [
    'alter_items' => 0,
  ],
)]
class RejectByName extends ProcessorPluginBase {

  /**
   * {@inheritdoc}
   *
   * @param array<string, mixed> $items
   *   The items to index.
   */
  public function alterIndexedItems(array &$items): void {
    foreach ($items as $item_id => $item) {
      $object = $item->getOriginalObject()?->getValue();
      if ($object instanceof EntityInterface && str_starts_with((string) $object->label(), 'Rejected')) {
        unset($items[$item_id]);
      }
    }
  }

}
