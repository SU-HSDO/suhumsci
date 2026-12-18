<?php

namespace Drupal\hs_canvas\Drush\Commands;

use Drupal\hs_canvas\LegacyContentGenerator;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

/**
 * Drush commands for the HSD8-2072 Canvas prototype.
 */
final class HsCanvasCommands extends DrushCommands {

  use AutowireTrait;

  public function __construct(
    protected LegacyContentGenerator $legacyContentGenerator,
  ) {
    parent::__construct();
  }

  /**
   * Generates Paragraphs-built demo content to migrate into Canvas.
   */
  #[CLI\Command(name: 'hs-canvas:generate-legacy', aliases: ['hscg'])]
  #[CLI\Usage(name: 'drush hs-canvas:generate-legacy', description: 'Create demo Flexible Pages, events and news built with Paragraphs.')]
  public function generateLegacy(): void {
    foreach ($this->legacyContentGenerator->generate() as $key => $node) {
      $this->logger()->success(sprintf('%s: node/%s (%s)', $key, $node->id(), $node->label()));
    }
  }

}
