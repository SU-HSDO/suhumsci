<?php

namespace Drupal\hs_canvas\Drush\Commands;

use Drupal\hs_canvas\ContentTemplateBuilder;
use Drupal\hs_canvas\LegacyContentGenerator;
use Drupal\hs_canvas\Migration\ParagraphToCanvasMigrator;
use Drupal\Core\Entity\EntityTypeManagerInterface;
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
    protected ContentTemplateBuilder $contentTemplateBuilder,
    protected ParagraphToCanvasMigrator $migrator,
    protected EntityTypeManagerInterface $entityTypeManager,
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

  /**
   * Builds the Flexible Page, Event and News Canvas content templates.
   */
  #[CLI\Command(name: 'hs-canvas:templates', aliases: ['hsct'])]
  #[CLI\Usage(name: 'drush hs-canvas:templates', description: 'Create or rebuild the Canvas content templates and exposed slot fields.')]
  public function templates(): void {
    foreach ($this->contentTemplateBuilder->buildAll() as $id) {
      $this->logger()->success("Saved content template $id.");
    }
  }

  /**
   * Converts Flexible Page paragraphs into Canvas exposed slot content.
   */
  #[CLI\Command(name: 'hs-canvas:migrate', aliases: ['hscm'])]
  #[CLI\Argument(name: 'nids', description: 'Comma-separated node IDs. Defaults to every Flexible Page.')]
  #[CLI\Option(name: 'dry-run', description: 'Validate the conversion without saving.')]
  #[CLI\Usage(name: 'drush hs-canvas:migrate --dry-run', description: 'Check every Flexible Page converts cleanly.')]
  public function migrate(string $nids = '', array $options = ['dry-run' => FALSE]): void {
    $storage = $this->entityTypeManager->getStorage('node');
    $ids = $nids ? explode(',', $nids) : $storage->getQuery()->accessCheck(FALSE)->condition('type', 'hs_basic_page')->execute();
    foreach ($storage->loadMultiple($ids) as $node) {
      $result = $this->migrator->migrate($node, !$options['dry-run']);
      $skipped = $result['skipped'] ? ' Skipped: ' . http_build_query($result['skipped'], '', ', ') : '';
      $this->logger()->success(sprintf('node/%s "%s": %d components.%s', $node->id(), $node->label(), $result['migrated'], $skipped));
    }
  }

}
