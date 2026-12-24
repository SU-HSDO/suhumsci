<?php

namespace Drupal\hs_field_helpers;

use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\layout_builder\Entity\LayoutEntityDisplayInterface;

/**
 * Checks which fields the page of an entity displays.
 *
 * Every site can change its displays, so this can't be known from the exported
 * configuration.
 */
class DisplayedFields {

  /**
   * Check if the page of an entity displays a field.
   *
   * Fields that are only displayed by a view are not found.
   *
   * @param \Drupal\Core\Entity\FieldableEntityInterface $entity
   *   The entity.
   * @param string $field_name
   *   The field name.
   * @param \Drupal\Core\Cache\CacheableMetadata $cache
   *   Collects the cacheability of the display.
   *
   * @return bool
   *   TRUE if the field is on the page.
   */
  public function isDisplayed(FieldableEntityInterface $entity, string $field_name, CacheableMetadata $cache): bool {
    $display = EntityViewDisplay::collectRenderDisplay($entity, 'full');
    $cache->addCacheableDependency($display);

    if (!$display instanceof LayoutEntityDisplayInterface || !$display->isLayoutBuilderEnabled()) {
      return $display->getComponent($field_name) !== NULL;
    }

    $plugin_id = "field_block:{$entity->getEntityTypeId()}:{$entity->bundle()}:$field_name";
    foreach ($display->getSections() as $section) {
      foreach ($section->getComponents() as $component) {
        if ($this->hasBlock($component->get('configuration'), $plugin_id)) {
          return TRUE;
        }
      }
    }
    return FALSE;
  }

  /**
   * Check if a block, or any block grouped inside of it, is the given plugin.
   *
   * @see \Drupal\hs_blocks\Plugin\Block\GroupBlock
   */
  protected function hasBlock(array $configuration, string $plugin_id): bool {
    if (($configuration['id'] ?? NULL) === $plugin_id) {
      return TRUE;
    }
    foreach ($configuration['children'] ?? [] as $child) {
      if ($this->hasBlock($child ?: [], $plugin_id)) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
