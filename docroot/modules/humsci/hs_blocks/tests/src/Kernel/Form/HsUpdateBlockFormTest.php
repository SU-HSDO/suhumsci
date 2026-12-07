<?php

namespace Drupal\Tests\hs_blocks\Kernel\Form;

use Drupal\Core\Form\FormState;
use Drupal\Core\Plugin\Context\EntityContext;
use Drupal\Core\Url;
use Drupal\hs_blocks\Form\HsConfigureBlockFormBase;
use Drupal\hs_blocks\Form\HsUpdateBlockForm;
use Drupal\KernelTests\KernelTestBase;
use Drupal\layout_builder\LayoutTempstoreRepositoryInterface;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\layout_builder\SectionStorageInterface;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests updating a block nested in a group block.
 */
#[CoversClass(HsConfigureBlockFormBase::class)]
#[Group('hs_blocks')]
#[RunTestsInSeparateProcesses]
class HsUpdateBlockFormTest extends KernelTestBase {

  const GROUP_UUID = '22222222-2222-4222-8222-222222222222';

  const CHILD_UUID = '33333333-3333-4333-8333-333333333333';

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
   * Tests editing a child keeps its visibility rule and other extra data.
   */
  public function testUpdateKeepsAdditional(): void {
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installConfig(['system', 'node', 'filter']);
    NodeType::create(['type' => 'page', 'name' => 'Page'])->save();

    $additional = [
      'visibility_rule' => ['field' => 'title', 'operator' => 'empty'],
      'component_attributes' => ['block_attributes' => ['class' => 'my-class']],
    ];
    $section = new Section('layout_onecol');
    $section->appendComponent(new SectionComponent(self::GROUP_UUID, 'content', [
      'id' => 'group_block:node',
      'uuid' => self::GROUP_UUID,
      'children' => [
        self::CHILD_UUID => [
          'id' => 'system_powered_by_block',
          'label' => 'Old label',
          'provider' => 'system',
          'label_display' => '0',
          'additional' => $additional,
        ],
      ],
    ]));

    $node = Node::create(['type' => 'page', 'title' => 'Hello']);
    $storage = $this->createMock(SectionStorageInterface::class);
    $storage->method('getSection')->willReturn($section);
    $storage->method('getContextsDuringPreview')->willReturn(['layout_builder.entity' => EntityContext::fromEntity($node)]);
    $storage->method('getLayoutBuilderUrl')->willReturn(Url::fromRoute('<front>'));

    $this->container->set('layout_builder.tempstore_repository', $this->createMock(LayoutTempstoreRepositoryInterface::class));
    $form_object = HsUpdateBlockForm::create($this->container);
    $form_state = new FormState();
    $form = $form_object->buildForm([], $form_state, $storage, 0, self::GROUP_UUID, self::CHILD_UUID);

    // Set what the form builder would, so the plugin's subform can find its
    // values.
    $form['#parents'] = [];
    $form['settings']['#parents'] = ['settings'];
    $form_state->setValues(['settings' => ['label' => 'New label', 'label_display' => '0']]);
    $form_object->submitForm($form, $form_state);

    $child = $section->getComponent(self::GROUP_UUID)->get('configuration')['children'][self::CHILD_UUID];
    $this->assertSame('New label', $child['label']);
    $this->assertSame($additional, $child['additional']);
  }

}
