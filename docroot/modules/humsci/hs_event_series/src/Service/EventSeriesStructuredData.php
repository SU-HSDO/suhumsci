<?php

namespace Drupal\hs_event_series\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\hs_events\Services\EventStructuredData;
use Drupal\node\NodeInterface;

/**
 * Builds the Schema.org properties of a series that tokens can't express.
 */
class EventSeriesStructuredData {

  /**
   * Constructs a new EventSeriesStructuredData service.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entityTypeManager
   *   The entity type manager.
   * @param \Drupal\Component\Datetime\TimeInterface $time
   *   The time service.
   * @param \Drupal\hs_events\Services\EventStructuredData $eventStructuredData
   *   The structured data of events.
   */
  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected TimeInterface $time,
    protected EventStructuredData $eventStructuredData,
  ) {}

  /**
   * Get the properties of an event series.
   *
   * @param \Drupal\node\NodeInterface $series
   *   The event series.
   * @param \Drupal\Core\Cache\CacheableMetadata $cache
   *   Collects the cacheability of everything the properties are built from.
   *
   * @return array
   *   Property values keyed by their Schema.org name, without empty ones.
   */
  public function getProperties(NodeInterface $series, CacheableMetadata $cache): array {
    $events = $this->getEvents($series, $cache);
    return array_filter(['subEvent' => count($events) === 1 ? $events[0] : $events]);
  }

  /**
   * Get the events of the series that have not ended, the next one first.
   *
   * A series can have years of past events, which would make the page heavier.
   */
  protected function getEvents(NodeInterface $series, CacheableMetadata $cache): array {
    // Any event can be added to the series or removed from it.
    $cache->addCacheTags(['node_list:hs_event']);

    $storage = $this->entityTypeManager->getStorage('node');
    // Access is checked below for anonymous visitors, not for the current user.
    $ids = $storage->getQuery()
      ->accessCheck(FALSE)
      ->condition('type', 'hs_event')
      ->condition('status', NodeInterface::PUBLISHED)
      ->condition('field_hs_event_series', $series->id())
      ->condition('field_hs_event_date.end_value', $this->time->getRequestTime(), '>=')
      ->sort('field_hs_event_date.value')
      ->execute();

    // Pages are cached and shared, so what the current user can see must not
    // change the output.
    $anonymous = new AnonymousUserSession();
    $events = [];
    /** @var \Drupal\node\NodeInterface $event */
    foreach ($storage->loadMultiple($ids) as $event) {
      $access = $event->access('view', $anonymous, TRUE);
      $cache->addCacheableDependency($event)->addCacheableDependency($access);
      if (!$access->isAllowed()) {
        continue;
      }
      $url = $event->toUrl()->setAbsolute()->toString(TRUE);
      $cache->addCacheableDependency($url);
      $events[] = [
        '@type' => 'Event',
        'name' => $event->label(),
        'url' => $url->getGeneratedUrl(),
        'startDate' => $this->eventStructuredData->getDates($event, $cache)['startDate'],
      ];
    }
    return $events;
  }

}
