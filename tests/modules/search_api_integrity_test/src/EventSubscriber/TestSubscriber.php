<?php

declare(strict_types=1);

namespace Drupal\search_api_integrity_test\EventSubscriber;

use Drupal\Core\State\StateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\search_api_integrity\Event\IndexCheckedEvent;
use Drupal\search_api_integrity\Event\RepairPerformedEvent;
use Drupal\search_api_integrity\Event\SearchApiIntegrityEvents;
use Drupal\search_api_integrity\Report\Finding;
use Drupal\search_api_integrity\Report\Severity;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Alters findings and records repairs, as told by state.
 */
class TestSubscriber implements EventSubscriberInterface {

  /**
   * Constructs a TestSubscriber.
   */
  public function __construct(
    protected StateInterface $state,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      SearchApiIntegrityEvents::INDEX_CHECKED => 'onIndexChecked',
      SearchApiIntegrityEvents::REPAIR_PERFORMED => 'onRepairPerformed',
    ];
  }

  /**
   * Removes or adds findings.
   */
  public function onIndexChecked(IndexCheckedEvent $event): void {
    foreach ((array) $this->state->get('search_api_integrity_test.remove', []) as $code) {
      $event->removeFinding((string) $code);
    }
    if ($this->state->get('search_api_integrity_test.add')) {
      $event->addFinding(new Finding(
        'acme_custom',
        Severity::Warning,
        new TranslatableMarkup('A finding added by a subscriber for index @index.', ['@index' => (string) $event->getIndex()->id()]),
      ));
    }
  }

  /**
   * Records each repair.
   */
  public function onRepairPerformed(RepairPerformedEvent $event): void {
    $log = (array) $this->state->get('search_api_integrity_test.repairs', []);
    $log[] = [
      'index' => (string) $event->index->id(),
      'repair' => $event->repair->value,
      'affected' => $event->affected,
      'arguments' => $event->arguments,
    ];
    $this->state->set('search_api_integrity_test.repairs', $log);
  }

}
