<?php

namespace Drupal\hs_courses\Service;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Field\EntityReferenceFieldItemListInterface;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;

/**
 * Builds the Schema.org properties of a course that tokens can't express.
 *
 * These depend on more than one field, or Schema.org Metatag has no tag for
 * them.
 */
class CourseStructuredData {

  /**
   * Get the properties of a course.
   *
   * @param \Drupal\node\NodeInterface $course
   *   The course.
   * @param \Drupal\Core\Cache\CacheableMetadata $cache
   *   Collects the cacheability of everything the properties are built from.
   *
   * @return array
   *   Property values keyed by their Schema.org name, without empty ones.
   */
  public function getProperties(NodeInterface $course, CacheableMetadata $cache): array {
    return array_filter([
      'courseCode' => trim($this->getText($course, 'field_hs_course_subject') . ' ' . $this->getText($course, 'field_hs_course_code')),
      'sameAs' => $this->getLink($course),
      'hasCourseInstance' => $this->getInstance($course, $cache),
    ]);
  }

  /**
   * Get the section of the course. Each course node is a single section.
   */
  protected function getInstance(NodeInterface $course, CacheableMetadata $cache): array {
    $location = $this->getText($course, 'field_hs_course_section_location');
    $instructors = $this->getInstructors($course, $cache);
    $properties = array_filter([
      'name' => $this->getTerm($course),
      'startDate' => $this->getText($course, 'field_hs_course_section_st_date'),
      'endDate' => $this->getText($course, 'field_hs_course_section_end_date'),
      'location' => $location === '' ? [] : ['@type' => 'Place', 'name' => $location],
      'instructor' => count($instructors) === 1 ? $instructors[0] : $instructors,
    ]);
    return $properties ? ['@type' => 'CourseInstance'] + $properties : [];
  }

  /**
   * Get the quarter and academic year, like "Autumn 2026-2027".
   */
  protected function getTerm(NodeInterface $course): string {
    // The importer only keeps the year in which the academic year ends. The
    // autumn quarter is in the year before, so that year alone is misleading.
    $end_year = (int) substr($this->getText($course, 'field_hs_course_academic_year'), 0, 4);
    $year = $end_year ? ($end_year - 1) . "-$end_year" : '';
    return trim($this->getText($course, 'field_hs_course_section_quarter') . " $year");
  }

  /**
   * Get the instructors.
   */
  protected function getInstructors(NodeInterface $course, CacheableMetadata $cache): array {
    $instructors = [];
    foreach ($this->getPublicEntities($course, 'field_hs_course_section_instruc', $cache) as $instructor) {
      // The page shows the person instead of the instructor label when there is
      // one.
      $people = $this->getPublicEntities($instructor, 'field_instructor_person', $cache);
      foreach ($people as $person) {
        $url = $person->toUrl()->setAbsolute()->toString(TRUE);
        $cache->addCacheableDependency($url);
        $instructors[] = [
          '@type' => 'Person',
          'name' => $person->label(),
          'url' => $url->getGeneratedUrl(),
        ];
      }
      if (!$people && trim((string) $instructor->label()) !== '') {
        $instructors[] = ['@type' => 'Person', 'name' => trim($instructor->label())];
      }
    }
    return $instructors;
  }

  /**
   * Get the referenced entities that everyone can see.
   *
   * @return \Drupal\Core\Entity\FieldableEntityInterface[]
   *   The entities.
   */
  protected function getPublicEntities(FieldableEntityInterface $entity, string $field_name, CacheableMetadata $cache): array {
    $field = $entity->hasField($field_name) ? $entity->get($field_name) : NULL;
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
   * Get the absolute URL of the course link.
   */
  protected function getLink(NodeInterface $course): string {
    $uri = $course->hasField('field_hs_course_link') ? trim((string) $course->get('field_hs_course_link')->uri) : '';
    if ($uri === '') {
      return '';
    }
    try {
      $url = Url::fromUri($uri)->setAbsolute()->toString(TRUE)->getGeneratedUrl();
    }
    catch (\InvalidArgumentException) {
      // Importers save links without validating them.
      return '';
    }
    // Links without a destination don't identify the course.
    return preg_match('/^https?:/i', $url) ? $url : '';
  }

  /**
   * Get the value of a text field.
   */
  protected function getText(NodeInterface $course, string $field_name): string {
    return $course->hasField($field_name) ? trim((string) $course->get($field_name)->value) : '';
  }

}
