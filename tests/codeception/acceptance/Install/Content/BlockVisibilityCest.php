<?php

use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Faker\Factory;

/**
 * Tests date-based block visibility rules on a live Layout Builder page.
 *
 * @group install
 * @group hs_blocks
 */
class BlockVisibilityCest {

  /**
   * The block on the event layout that gets the visibility rule.
   */
  const LOCATION_BLOCK = 'field_block:node:hs_event:field_hs_event_location';

  /**
   * Faker service.
   *
   * @var \Faker\Generator
   */
  protected $faker;

  /**
   * The page cache max-age before the test changed it.
   *
   * @var int|null
   */
  protected $originalMaxAge;

  /**
   * The Location block's visibility rule before the test changed it.
   *
   * @var array|null
   */
  protected $originalRule;

  /**
   * Test constructor.
   */
  public function __construct() {
    $this->faker = Factory::create();
  }

  /**
   * Use the long page lifetime production sends to Varnish.
   */
  public function _before(AcceptanceTester $I) {
    $config = \Drupal::configFactory()->getEditable('system.performance');
    $this->originalMaxAge = $config->get('cache.page.max_age');
    $config->set('cache.page.max_age', 16588800)->save();
  }

  /**
   * Restore the page lifetime and the Location block's rule.
   */
  public function _after(AcceptanceTester $I) {
    \Drupal::configFactory()->getEditable('system.performance')
      ->set('cache.page.max_age', $this->originalMaxAge)
      ->save();
    $this->setLocationRule($this->originalRule);
  }

  /**
   * A block hidden until a date tells Varnish to expire the page at that date.
   */
  public function testHiddenUntilDate(AcceptanceTester $I) {
    $location = $this->faker->words(3, TRUE);
    $url = $this->createEvent($I, 3600, $location);
    $this->originalRule = $this->setLocationRule(['field' => 'field_hs_event_date', 'operator' => 'future', 'boundary' => 'start']);

    // The second request comes from Drupal's caches without building the
    // blocks, and must still carry the flip time.
    foreach (['first request', 'cached request'] as $request) {
      $I->amOnPage($url);
      $I->canSeeResponseCodeIs(200);
      $I->cantSee($location);
      $shared_max_age = $this->getSharedMaxAge($I);
      $I->assertNotNull($shared_max_age, "The $request has an s-maxage.");
      $I->assertGreaterThan(0, $shared_max_age);
      $I->assertLessThanOrEqual(3600, $shared_max_age);
    }
  }

  /**
   * Once the date has passed, the block shows and the page lifetime is normal.
   */
  public function testDatePassed(AcceptanceTester $I) {
    $location = $this->faker->words(3, TRUE);
    $url = $this->createEvent($I, -3600, $location);
    $this->originalRule = $this->setLocationRule(['field' => 'field_hs_event_date', 'operator' => 'future', 'boundary' => 'start']);

    $I->amOnPage($url);
    $I->canSeeResponseCodeIs(200);
    $I->canSee($location);
    $I->assertNull($this->getSharedMaxAge($I));
  }

  /**
   * Creates a published event.
   *
   * @param \AcceptanceTester $I
   *   Tester.
   * @param int $start_offset
   *   Seconds from now until the event starts.
   * @param string $location
   *   The event's location.
   *
   * @return string
   *   The event's path.
   */
  protected function createEvent(AcceptanceTester $I, int $start_offset, string $location): string {
    $start = \Drupal::time()->getCurrentTime() + $start_offset;
    $node = $I->createEntity([
      'type' => 'hs_event',
      'title' => $this->faker->words(3, TRUE),
      'status' => 1,
      'field_hs_event_date' => [
        'value' => $start,
        'end_value' => $start + 7200,
        'duration' => 120,
        'timezone' => 'America/Los_Angeles',
      ],
      'field_hs_event_location' => $location,
    ]);
    return $node->toUrl()->toString();
  }

  /**
   * Sets the visibility rule of the Location block on the event layout.
   *
   * @param array|null $rule
   *   The rule, or NULL for none.
   *
   * @return array|null
   *   The rule it replaced.
   */
  protected function setLocationRule(?array $rule): ?array {
    $display = EntityViewDisplay::load('node.hs_event.default');
    $previous = NULL;
    foreach ($display->getSections() as $section) {
      foreach ($section->getComponents() as $component) {
        if ($component->getPluginId() === self::LOCATION_BLOCK) {
          $previous = $component->get('visibility_rule');
          $component->set('visibility_rule', $rule);
        }
      }
    }
    $display->save();
    return $previous;
  }

  /**
   * Gets the s-maxage of the current response.
   *
   * @param \AcceptanceTester $I
   *   Tester.
   *
   * @return int|null
   *   The s-maxage, or NULL when there is none.
   */
  protected function getSharedMaxAge(AcceptanceTester $I): ?int {
    $cache_control = (string) $I->grabResponseHeader('Cache-Control');
    return preg_match('/s-maxage=(\d+)/', $cache_control, $matches) ? (int) $matches[1] : NULL;
  }

}
