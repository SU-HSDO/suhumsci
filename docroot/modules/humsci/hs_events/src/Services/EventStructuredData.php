<?php

namespace Drupal\hs_events\Services;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Url;
use Drupal\hs_field_helpers\DisplayedFields;
use Drupal\node\NodeInterface;
use Drupal\smart_date\SmartDateTrait;

/**
 * Builds the Schema.org properties of an event that tokens can't express.
 *
 * These depend on more than one field or can have several values. Schema.org
 * Metatag also splits nested values at every comma, which breaks addresses and
 * names.
 */
class EventStructuredData {

  use SmartDateTrait;

  /**
   * Schema.org attendance modes keyed by the value of the experience field.
   */
  const ATTENDANCE_MODES = [
    'inperson' => 'https://schema.org/OfflineEventAttendanceMode',
    'virtual' => 'https://schema.org/OnlineEventAttendanceMode',
    'hybrid' => 'https://schema.org/MixedEventAttendanceMode',
  ];

  /**
   * Constructs a new EventStructuredData service.
   *
   * @param \Drupal\Core\Config\ConfigFactoryInterface $configFactory
   *   The config factory.
   * @param \Drupal\hs_field_helpers\DisplayedFields $displayedFields
   *   The displayed fields service.
   */
  public function __construct(
    protected ConfigFactoryInterface $configFactory,
    protected DisplayedFields $displayedFields,
  ) {}

  /**
   * Get the properties of an event.
   *
   * @param \Drupal\node\NodeInterface $event
   *   The event.
   * @param \Drupal\Core\Cache\CacheableMetadata $cache
   *   Collects the cacheability of everything the properties are built from.
   *
   * @return array
   *   Property values keyed by their Schema.org name, without empty ones.
   */
  public function getProperties(NodeInterface $event, CacheableMetadata $cache): array {
    return array_filter($this->getDates($event, $cache) + [
      'eventAttendanceMode' => self::ATTENDANCE_MODES[$this->getText($event, 'field_hs_event_experience')] ?? NULL,
      'location' => $this->unwrap($this->getLocations($event, $cache)),
      'performer' => $this->unwrap($this->getPerformers($event, $cache)),
      'organizer' => $this->unwrap($this->getSponsors($event)),
      'offers' => $this->getOffer($event),
      'superEvent' => $this->unwrap($this->getSeries($event, $cache)),
    ]);
  }

  /**
   * Get the start and end date.
   *
   * @param \Drupal\node\NodeInterface $event
   *   The event.
   * @param \Drupal\Core\Cache\CacheableMetadata $cache
   *   Collects the cacheability of the site's time zone.
   *
   * @return array
   *   The startDate and endDate, or nothing for an event without a date.
   */
  public function getDates(NodeInterface $event, CacheableMetadata $cache): array {
    if (!$event->hasField('field_hs_event_date') || $event->get('field_hs_event_date')->isEmpty()) {
      return [];
    }
    $item = $event->get('field_hs_event_date')->first();
    $start = (int) $item->get('value')->getValue();
    $end = (int) $item->get('end_value')->getValue();

    $site_date = $this->configFactory->get('system.date');
    $cache->addCacheableDependency($site_date);
    $timezone = $item->get('timezone')->getValue() ?: $site_date->get('timezone.default') ?: 'UTC';

    // An all day event is stored as midnight to 23:59, which are not the times
    // that it really starts and ends.
    // @phpstan-ignore argument.type, argument.type (Smart Date documents timestamps as objects.)
    $format = static::isAllDay($start, $end, $timezone) ? 'Y-m-d' : 'c';
    $format_date = fn (int $timestamp) => (new \DateTimeImmutable("@$timestamp"))
      ->setTimezone(new \DateTimeZone($timezone))
      ->format($format);

    return [
      'startDate' => $format_date($start),
      // Imported events without an end get their start as the end.
      'endDate' => $end > $start ? $format_date($end) : NULL,
    ];
  }

  /**
   * Get the physical and virtual places where the event happens.
   */
  protected function getLocations(NodeInterface $event, CacheableMetadata $cache): array {
    $experience = $this->getText($event, 'field_hs_event_experience');
    $locations = [];

    $lines = $this->getLines($event, 'field_hs_event_location');
    if ($lines && $experience !== 'virtual') {
      $locations[] = [
        '@type' => 'Place',
        'name' => $lines[0],
        'address' => implode(', ', $lines),
      ];
    }

    $stream = $this->getLinkUrl($event, 'field_hs_event_stream');
    // A link that the page doesn't display can be private, like the one of a
    // Zoom meeting.
    if ($stream && $experience !== 'inperson' && $this->displayedFields->isDisplayed($event, 'field_hs_event_stream', $cache)) {
      $locations[] = ['@type' => 'VirtualLocation', 'url' => $stream];
    }
    return $locations;
  }

  /**
   * Get the speakers.
   */
  protected function getPerformers(NodeInterface $event, CacheableMetadata $cache): array {
    $performers = [];
    foreach ($this->getPublicEntities($event, 'field_hs_event_speaker', $cache) as $speaker) {
      // The page shows the person instead of the speaker label when there is
      // one.
      $people = $speaker->hasField('field_speaker_person') ? $this->getPublicEntities($speaker, 'field_speaker_person', $cache) : [];
      foreach ($people as $person) {
        $performers[] = [
          '@type' => 'Person',
          'name' => $person->label(),
          'url' => $this->getEntityUrl($person, $cache),
        ];
      }
      if (!$people && trim((string) $speaker->label()) !== '') {
        $performers[] = ['@type' => 'Person', 'name' => trim($speaker->label())];
      }
    }
    return $performers;
  }

  /**
   * Get the sponsors. The importer puts each department on its own line.
   */
  protected function getSponsors(NodeInterface $event): array {
    return array_map(
      fn (string $name) => ['@type' => 'Organization', 'name' => $name],
      $this->getLines($event, 'field_hs_event_sponsor')
    );
  }

  /**
   * Get the offer for the ticket link.
   */
  protected function getOffer(NodeInterface $event): array {
    $url = $this->getLinkUrl($event, 'field_hs_event_ticket');
    return $url ? ['@type' => 'Offer', 'url' => $url] : [];
  }

  /**
   * Get the series that the event is part of.
   */
  protected function getSeries(NodeInterface $event, CacheableMetadata $cache): array {
    return array_map(fn (EntityInterface $series) => [
      '@type' => 'EventSeries',
      'name' => $series->label(),
      'url' => $this->getEntityUrl($series, $cache),
    ], $this->getPublicEntities($event, 'field_hs_event_series', $cache));
  }

  /**
   * Get the referenced entities that everyone can see.
   *
   * @return \Drupal\Core\Entity\FieldableEntityInterface[]
   *   The entities.
   */
  protected function getPublicEntities(FieldableEntityInterface $entity, string $field_name, CacheableMetadata $cache): array {
    if (!$entity->hasField($field_name)) {
      return [];
    }
    $field = $entity->get($field_name);
    if (!$field instanceof EntityReferenceFieldItemListInterface) {
      return [];
    }
    // Pages are cached and shared, so what the current user can see must not
    // change the output.
    $anonymous = new AnonymousUserSession();
    $entities = [];
    foreach ($field->referencedEntities() as $referenced) {
      $access = $referenced->access('view', $anonymous, TRUE);
      $cache->addCacheableDependency($referenced)->addCacheableDependency($access);
      if ($referenced instanceof FieldableEntityInterface && $access->isAllowed()) {
        $entities[] = $referenced;
      }
    }
    return $entities;
  }

  /**
   * Get the absolute URL of an entity.
   */
  protected function getEntityUrl(EntityInterface $entity, CacheableMetadata $cache): string {
    $url = $entity->toUrl()->setAbsolute()->toString(TRUE);
    $cache->addCacheableDependency($url);
    return $url->getGeneratedUrl();
  }

  /**
   * Get the absolute URL of a link field.
   */
  protected function getLinkUrl(NodeInterface $event, string $field_name): string {
    if (!$event->hasField($field_name)) {
      return '';
    }
    $uri = trim((string) $event->get($field_name)->uri);
    if ($uri === '') {
      return '';
    }
    try {
      return Url::fromUri($uri)->setAbsolute()->toString(TRUE)->getGeneratedUrl();
    }
    catch (\InvalidArgumentException) {
      // Importers save links without validating them.
      return '';
    }
  }

  /**
   * Get the value of a text field.
   */
  protected function getText(NodeInterface $event, string $field_name): string {
    return $event->hasField($field_name) ? trim((string) $event->get($field_name)->value) : '';
  }

  /**
   * Get the lines of a multi-line text field, without empty ones.
   *
   * @return string[]
   *   The lines.
   */
  protected function getLines(NodeInterface $event, string $field_name): array {
    $lines = array_map('trim', preg_split('/\R/', $this->getText($event, $field_name)));
    return array_values(array_filter($lines, fn (string $line) => $line !== ''));
  }

  /**
   * Return a single item as an object instead of a list.
   */
  protected function unwrap(array $items): array {
    return count($items) === 1 ? $items[0] : $items;
  }

}
