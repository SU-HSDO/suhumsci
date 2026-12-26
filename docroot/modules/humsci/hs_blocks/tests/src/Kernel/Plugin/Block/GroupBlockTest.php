<?php

namespace Drupal\Tests\hs_blocks\Kernel\Plugin\Block;

use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Plugin\Context\EntityContext;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\hs_blocks\Plugin\Block\GroupBlock;
use Drupal\hs_blocks\VisibilityRuleEvaluator;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests a group block whose children have visibility rules.
 */
#[CoversClass(GroupBlock::class)]
#[Group('hs_blocks')]
#[RunTestsInSeparateProcesses]
class GroupBlockTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'node',
    'field',
    'text',
    'filter',
    'block',
    'layout_builder',
    'layout_discovery',
    'hs_blocks',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installConfig(['system', 'node', 'filter']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();

    // A timestamp field lets a date rule hide a child until a known time.
    FieldStorageConfig::create([
      'field_name' => 'field_stamp',
      'entity_type' => 'node',
      'type' => 'timestamp',
    ])->save();
    FieldConfig::create([
      'field_name' => 'field_stamp',
      'entity_type' => 'node',
      'bundle' => 'page',
    ])->save();
  }

  /**
   * Checks a group block's access on the live page.
   *
   * @param array $children
   *   The group's children, keyed by UUID.
   * @param int $flip
   *   The node's timestamp, which the children's date rules compare.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The group block's access result.
   */
  protected function groupAccess(array $children, int $flip) {
    $node = Node::create(['type' => 'page', 'title' => 'Test', 'field_stamp' => $flip]);
    $node->save();

    /** @var \Drupal\hs_blocks\Plugin\Block\GroupBlock $group */
    $group = $this->container->get('plugin.manager.block')->createInstance('group_block:node', [
      'uuid' => $this->container->get('uuid')->generate(),
      'children' => $children,
    ]);
    $group->setContext('entity', EntityContext::fromEntity($node));
    return $group->access(new AnonymousUserSession(), TRUE);
  }

  /**
   * Builds a group child, optionally with a visibility rule.
   *
   * @param array|null $rule
   *   The child's visibility rule.
   *
   * @return array
   *   The child's stored configuration.
   */
  protected function child(?array $rule = NULL): array {
    $child = ['id' => 'system_powered_by_block', 'label' => 'Powered by', 'provider' => 'system', 'label_display' => '0'];
    if ($rule) {
      $child['additional']['visibility_rule'] = $rule;
    }
    return $child;
  }

  /**
   * Tests a group hidden by its children reappears when their date flips.
   */
  public function testHiddenGroupCarriesChildCacheability(): void {
    $flip = $this->container->get('datetime.time')->getRequestTime() + 60;
    $hide_until_flip = ['field' => 'field_stamp', 'operator' => 'future'];

    $access = $this->groupAccess([
      'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa' => $this->child($hide_until_flip),
    ], $flip);

    // Every child is hidden, so the group hides itself rather than showing an
    // empty wrapper and label.
    $this->assertTrue($access->isForbidden());
    // The hidden child's cacheability comes with it, so the page that hides
    // the group expires when the date passes and the child shows again.
    $this->assertInstanceOf(CacheableDependencyInterface::class, $access);
    $this->assertSame(60, $access->getCacheMaxAge());
    $this->assertContains(VisibilityRuleEvaluator::FLIP_CACHE_TAG_PREFIX . $flip, $access->getCacheTags());
  }

  /**
   * Tests a group with a visible child shows, and still carries the flip.
   */
  public function testVisibleGroupCarriesChildCacheability(): void {
    $flip = $this->container->get('datetime.time')->getRequestTime() + 60;

    $access = $this->groupAccess([
      'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa' => $this->child(['field' => 'field_stamp', 'operator' => 'future']),
      'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb' => $this->child(),
    ], $flip);

    $this->assertTrue($access->isAllowed());
    $this->assertInstanceOf(CacheableDependencyInterface::class, $access);
    $this->assertContains(VisibilityRuleEvaluator::FLIP_CACHE_TAG_PREFIX . $flip, $access->getCacheTags());
  }

}
