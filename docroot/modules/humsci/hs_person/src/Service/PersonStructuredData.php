<?php

namespace Drupal\hs_person\Service;

use Drupal\address\AddressInterface;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Url;
use Drupal\hs_field_helpers\DisplayedFields;
use Drupal\node\NodeInterface;

/**
 * Builds the Schema.org properties of a person that tokens can't express.
 *
 * These can have several values or depend on more than one field. Schema.org
 * Metatag also splits multiple values at every comma, which breaks job titles
 * and research areas.
 */
class PersonStructuredData {

  /**
   * Constructs a new PersonStructuredData service.
   *
   * @param \Drupal\hs_field_helpers\DisplayedFields $displayedFields
   *   The displayed fields service.
   */
  public function __construct(protected DisplayedFields $displayedFields) {}

  /**
   * Get the properties of a person.
   *
   * @param \Drupal\node\NodeInterface $person
   *   The person.
   * @param \Drupal\Core\Cache\CacheableMetadata $cache
   *   Collects the cacheability of everything the properties are built from.
   *
   * @return array
   *   Property values keyed by their Schema.org name, without empty ones.
   */
  public function getProperties(NodeInterface $person, CacheableMetadata $cache): array {
    return array_filter([
      'jobTitle' => $this->clean($this->getColumn($person, 'field_hs_person_title', 'value')),
      'address' => $this->getAddress($person, $cache),
      'knowsAbout' => $this->clean([
        ...$this->getColumn($person, 'field_hs_person_interests', 'value'),
        ...$this->getResearchAreas($person, $cache),
      ]),
      'sameAs' => $this->clean([
        ...$this->getLinks($person, 'field_hs_person_external_profile'),
        ...$this->getLinks($person, 'field_hs_person_links'),
      ]),
    ]);
  }

  /**
   * Check if the profile image is the site's default one.
   *
   * A person without a photo is saved with the default image of the field,
   * which doesn't show the person.
   *
   * @param \Drupal\node\NodeInterface $person
   *   The person.
   *
   * @return bool
   *   TRUE if the image is the default one.
   */
  public function hasDefaultImage(NodeInterface $person): bool {
    if (!$person->hasField('field_hs_person_square_img')) {
      return FALSE;
    }
    $default = $person->getFieldDefinition('field_hs_person_square_img')->getDefaultValue($person);
    $image = $person->get('field_hs_person_square_img')->target_id;
    return $image && $image == ($default[0]['target_id'] ?? NULL);
  }

  /**
   * Get the mailing address, if the person page displays it.
   */
  protected function getAddress(NodeInterface $person, CacheableMetadata $cache): array {
    if (!$this->displayedFields->isDisplayed($person, 'field_hs_person_mail', $cache)) {
      return [];
    }
    $address = $person->hasField('field_hs_person_mail') ? $person->get('field_hs_person_mail')->first() : NULL;
    if (!$address instanceof AddressInterface) {
      return [];
    }
    $street = array_filter([$address->getAddressLine1(), $address->getAddressLine2()]);
    $properties = array_filter([
      'streetAddress' => implode(', ', $street),
      'addressLocality' => $address->getLocality(),
      'addressRegion' => $address->getAdministrativeArea(),
      'postalCode' => $address->getPostalCode(),
    ]);
    // The form preselects the country, so it can be the only value of an
    // address that nobody filled in.
    return $properties ? ['@type' => 'PostalAddress'] + $properties + ['addressCountry' => $address->getCountryCode()] : [];
  }

  /**
   * Get the names of the research areas that everyone can see.
   */
  protected function getResearchAreas(NodeInterface $person, CacheableMetadata $cache): array {
    $field = $person->hasField('field_hs_person_research') ? $person->get('field_hs_person_research') : NULL;
    if (!$field instanceof EntityReferenceFieldItemListInterface) {
      return [];
    }
    // Pages are cached and shared, so what the current user can see must not
    // change the output.
    $anonymous = new AnonymousUserSession();
    $names = [];
    foreach ($field->referencedEntities() as $research) {
      $access = $research->access('view', $anonymous, TRUE);
      $cache->addCacheableDependency($research)->addCacheableDependency($access);
      if ($access->isAllowed()) {
        $names[] = $research->label();
      }
    }
    return $names;
  }

  /**
   * Get the absolute URLs of a link field.
   */
  protected function getLinks(NodeInterface $person, string $field_name): array {
    $urls = [];
    foreach ($this->getColumn($person, $field_name, 'uri') as $uri) {
      try {
        $url = Url::fromUri((string) $uri)->setAbsolute()->toString(TRUE)->getGeneratedUrl();
      }
      catch (\InvalidArgumentException) {
        // Importers save links without validating them.
        continue;
      }
      // Email links and links without a destination don't identify the person.
      if (preg_match('/^https?:/i', $url)) {
        $urls[] = $url;
      }
    }
    return $urls;
  }

  /**
   * Get one column of all the values of a field.
   */
  protected function getColumn(NodeInterface $person, string $field_name, string $column): array {
    return $person->hasField($field_name) ? array_column($person->get($field_name)->getValue(), $column) : [];
  }

  /**
   * Remove empty and repeated values, and return a single one as a string.
   */
  protected function clean(array $values): array|string {
    $values = array_map(fn ($value) => trim((string) $value), $values);
    $values = array_values(array_unique(array_filter($values, fn (string $value) => $value !== '')));
    return count($values) === 1 ? $values[0] : $values;
  }

}
