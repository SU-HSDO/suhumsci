<?php

namespace Drupal\hs_canvas\Field;

use Drupal\Core\Field\FieldItemList;
use Drupal\Core\TypedData\ComputedItemListTrait;

/**
 * Exposes another field's formatted output as plain text.
 *
 * Canvas links component props to field properties by JSON schema shape, and
 * it has no shape for Smart Date or date-only values that matches the way the
 * site displays them. Rendering the source field through its existing default
 * display formatter keeps date formatting in one place and gives Canvas a
 * plain string to link to.
 */
class FormattedFieldItemList extends FieldItemList {

  use ComputedItemListTrait;

  /**
   * {@inheritdoc}
   */
  protected function computeValue(): void {
    $entity = $this->getEntity();
    $source = $this->getSetting('source_field');
    if (!$source || !$entity->hasField($source) || $entity->get($source)->isEmpty()) {
      return;
    }
    $display = \Drupal::service('entity_display.repository')
      ->getViewDisplay($entity->getEntityTypeId(), $entity->bundle(), 'default');
    $component = $this->getSetting('formatter') ?? $display->getComponent($source) ?? [];
    $component['label'] = 'hidden';
    $build = $entity->get($source)->view($component);
    $markup = (string) \Drupal::service('renderer')->renderInIsolation($build);
    $text = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($markup))));
    if ($text !== '') {
      $this->list[0] = $this->createItem(0, $text);
    }
  }

}
