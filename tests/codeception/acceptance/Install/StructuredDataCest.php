<?php

use Drupal\config_pages\Entity\ConfigPages;
use Drupal\menu_link_content\Entity\MenuLinkContent;

/**
 * Class StructuredDataCest.
 *
 * @group install
 * @group structured_data
 */
class StructuredDataCest {

  /**
   * Menu links to clean up.
   *
   * @var \Drupal\menu_link_content\MenuLinkContentInterface[]
   */
  protected $menuLinks = [];

  /**
   * Remove the menu links, children first.
   */
  public function _after(AcceptanceTester $I) {
    foreach (array_reverse($this->menuLinks) as $link) {
      $link->delete();
    }
    $this->menuLinks = [];
  }

  /**
   * The home page describes the site and where it sits within Stanford.
   */
  public function testHomePage(AcceptanceTester $I) {
    $I->amOnPage('/');
    $items = $this->grabStructuredData($I);

    $organization = $items['Organization'];
    $I->assertNotEmpty($organization['name']);
    $I->assertSame($organization['url'] . '#organization', $organization['@id']);

    $school = $organization['parentOrganization'];
    $I->assertSame('EducationalOrganization', $school['@type']);
    $I->assertSame('https://humsci.stanford.edu/#organization', $school['@id']);

    $university = $school['parentOrganization'];
    $I->assertSame('CollegeOrUniversity', $university['@type']);
    $I->assertSame('https://www.stanford.edu/#organization', $university['@id']);

    $I->assertSame($organization['url'], $items['WebSite']['url']);
    $I->assertArrayNotHasKey('breadcrumb', $items['WebPage']);
  }

  /**
   * Other pages carry the organization and a breadcrumb from the menu.
   */
  public function testInnerPage(AcceptanceTester $I) {
    $parent = $I->createEntity(['type' => 'hs_basic_page', 'title' => 'Structured Parent']);
    $child = $I->createEntity(['type' => 'hs_basic_page', 'title' => 'Structured Child']);
    $parent_link = $this->createMenuLink('Parent in menu', $parent->id());
    $this->createMenuLink('Child in menu', $child->id(), $parent_link->getPluginId());

    $I->amOnPage($child->toUrl()->toString());
    $items = $this->grabStructuredData($I);

    $I->assertArrayHasKey('Organization', $items);
    $I->assertArrayNotHasKey('WebSite', $items);
    $I->assertSame($items['Organization']['@id'], $items['WebPage']['publisher']['@id']);
    $I->assertSame(
      ['Home', 'Parent in menu', 'Structured Child'],
      array_column($items['WebPage']['breadcrumb']['itemListElement'], 'name')
    );
  }

  /**
   * Event pages describe the event, organized by the site unless sponsored.
   */
  public function testEvent(AcceptanceTester $I) {
    $event = $I->createEntity([
      'type' => 'hs_event',
      'title' => 'Structured Event',
      'field_hs_event_experience' => 'inperson',
      'field_hs_event_location' => 'Building 460, Room 126',
    ]);
    $I->amOnPage($event->toUrl()->toString());
    $items = $this->grabStructuredData($I);

    $I->assertSame('Structured Event', $items['Event']['name']);
    $I->assertSame($items['Organization']['@id'], $items['Event']['organizer']['@id']);
    $I->assertSame('Building 460, Room 126', $items['Event']['location']['name']);
    $I->assertArrayNotHasKey('startDate', $items['Event']);
    $I->assertArrayNotHasKey('image', $items['Event']);
  }

  /**
   * Person pages are a profile page about the person.
   */
  public function testPerson(AcceptanceTester $I) {
    $person = $I->createEntity([
      'type' => 'hs_person',
      'field_hs_person_first_name' => 'Structured',
      'field_hs_person_last_name' => 'Person',
      'field_hs_person_title' => ['Professor of English', 'Chair'],
      'field_hs_person_sunet_id' => 'structured-sunet',
    ]);
    $I->amOnPage($person->toUrl()->toString());
    $items = $this->grabStructuredData($I);

    $I->assertArrayNotHasKey('WebPage', $items);
    $I->assertSame($items['Person']['@id'], $items['ProfilePage']['mainEntity']['@id']);
    $I->assertSame('Structured', $items['Person']['givenName']);
    $I->assertSame('Person', $items['Person']['familyName']);
    $I->assertSame(['Professor of English', 'Chair'], $items['Person']['jobTitle']);
    $I->assertSame($items['Organization']['@id'], $items['Person']['worksFor']['@id']);
    $I->assertArrayNotHasKey('email', $items['Person']);
    $I->assertArrayNotHasKey('address', $items['Person']);
    $I->assertStringNotContainsString('structured-sunet', json_encode($items));
  }

  /**
   * News pages describe the article, written by the byline or else the site.
   */
  public function testNews(AcceptanceTester $I) {
    $news = $I->createEntity([
      'type' => 'hs_news',
      'title' => 'Structured News',
      'field_hs_news_date' => '2027-01-15',
      'field_news_byline' => 'By Jane Doe, Stanford Report',
    ]);
    $I->amOnPage($news->toUrl()->toString());
    $items = $this->grabStructuredData($I);

    $I->assertSame('Structured News', $items['NewsArticle']['headline']);
    $I->assertSame('2027-01-15', $items['NewsArticle']['datePublished']);
    $I->assertSame('By Jane Doe, Stanford Report', $items['NewsArticle']['author']['name']);
    $I->assertSame($items['Organization']['@id'], $items['NewsArticle']['publisher']['@id']);
    $I->assertArrayNotHasKey('articleSection', $items['NewsArticle']);

    $news = $I->createEntity(['type' => 'hs_news', 'title' => 'Structured News Without Byline']);
    $I->amOnPage($news->toUrl()->toString());
    $items = $this->grabStructuredData($I);
    $I->assertSame($items['Organization']['@id'], $items['NewsArticle']['author']['@id']);
  }

  /**
   * Course pages describe the course and its section.
   */
  public function testCourse(AcceptanceTester $I) {
    $course = $I->createEntity([
      'type' => 'hs_course',
      'title' => 'Structured Course',
      'field_hs_course_subject' => 'ENGLISH',
      'field_hs_course_code' => '10A',
      'field_hs_course_section_quarter' => 'Autumn',
      'field_hs_course_academic_year' => '2027-06-01',
    ]);

    // Course pages redirect to ExploreCourses unless the site turns it off.
    $options = ConfigPages::config('hs_site_options');
    $is_new = !$options;
    $options = $options ?: ConfigPages::create([
      'type' => 'hs_site_options',
      'label' => 'Site Options',
      'context' => serialize([]),
    ]);
    $original = $options->get('field_site_courses_rabbit')->getValue();
    $options->set('field_site_courses_rabbit', TRUE)->save();
    try {
      $I->amOnPage($course->toUrl()->toString());
      $items = $this->grabStructuredData($I);
    }
    finally {
      $is_new ? $options->delete() : $options->set('field_site_courses_rabbit', $original)->save();
    }

    $I->assertSame('Structured Course', $items['Course']['name']);
    $I->assertStringEndsWith($course->toUrl()->toString(), $items['Course']['url']);
    $I->assertSame('ENGLISH 10A', $items['Course']['courseCode']);
    $I->assertSame($items['Organization']['@id'], $items['Course']['provider']['@id']);
    $I->assertSame('Autumn 2026-2027', $items['Course']['hasCourseInstance']['name']);
    $I->assertArrayNotHasKey('sameAs', $items['Course']);
    $I->assertArrayNotHasKey('location', $items['Course']['hasCourseInstance']);
  }

  /**
   * Research area pages are a web page about the research area.
   */
  public function testResearchArea(AcceptanceTester $I) {
    $research = $I->createEntity([
      'type' => 'hs_research',
      'title' => 'Structured Race, Gender & Power',
      'body' => 'How identities shape power.',
    ]);
    $I->amOnPage($research->toUrl()->toString());
    $items = $this->grabStructuredData($I);

    $I->assertSame('Structured Race, Gender & Power', $items['WebPage']['name']);
    $I->assertSame('How identities shape power.', $items['WebPage']['description']);
    $I->assertStringEndsWith($research->toUrl()->toString(), $items['WebPage']['url']);
    $I->assertSame(['@type' => 'Thing', 'name' => 'Structured Race, Gender & Power'], $items['WebPage']['about']);
    $I->assertSame($items['Organization']['@id'], $items['WebPage']['publisher']['@id']);

    $research = $I->createEntity(['type' => 'hs_research', 'title' => 'Structured Research Without Body']);
    $I->amOnPage($research->toUrl()->toString());
    $items = $this->grabStructuredData($I);
    $I->assertArrayNotHasKey('description', $items['WebPage']);
  }

  /**
   * Publication pages have a type that depends on the publication type.
   */
  public function testPublication(AcceptanceTester $I) {
    $type = $I->createEntity(['vid' => 'hs_publication_type', 'name' => 'Structured Books'], 'taxonomy_term');
    $publication = $I->createEntity([
      'type' => 'hs_publications',
      'title' => 'Structured Publication',
      'field_hs_publication_type' => $type->id(),
      'field_hs_publication_year' => '2019-01-01',
      'field_hs_publication_publisher' => 'Farrar, Straus and Giroux',
    ]);
    $I->amOnPage($publication->toUrl()->toString());
    $items = $this->grabStructuredData($I);

    $I->assertSame('Structured Publication', $items['Book']['name']);
    $I->assertSame('2019', $items['Book']['datePublished']);
    $I->assertSame('Farrar, Straus and Giroux', $items['Book']['publisher']['name']);
    $I->assertArrayNotHasKey('author', $items['Book']);
    $I->assertArrayNotHasKey('image', $items['Book']);

    $publication = $I->createEntity(['type' => 'hs_publications', 'title' => 'Structured Without Type']);
    $I->amOnPage($publication->toUrl()->toString());
    $items = $this->grabStructuredData($I);
    $I->assertSame('Structured Without Type', $items['CreativeWork']['name']);
  }

  /**
   * Event series pages list the events that have not ended.
   */
  public function testEventSeries(AcceptanceTester $I) {
    $series = $I->createEntity(['type' => 'hs_event_series', 'title' => 'Structured Series']);
    $event = $I->createEntity([
      'type' => 'hs_event',
      'title' => 'Structured Upcoming Event',
      'field_hs_event_series' => $series->id(),
      'field_hs_event_date' => [
        'value' => strtotime('+1 month'),
        'end_value' => strtotime('+1 month +1 hour'),
      ],
    ]);
    $I->amOnPage($series->toUrl()->toString());
    $items = $this->grabStructuredData($I);
    $I->assertSame('Structured Series', $items['EventSeries']['name']);
    $I->assertSame($items['Organization']['@id'], $items['EventSeries']['organizer']['@id']);
    $sub_event = $items['EventSeries']['subEvent'];
    $I->assertSame('Structured Upcoming Event', $sub_event['name']);
    $I->assertStringEndsWith($event->toUrl()->toString(), $sub_event['url']);
    $I->assertNotEmpty($sub_event['startDate']);

    $series = $I->createEntity(['type' => 'hs_event_series', 'title' => 'Structured Empty Series']);
    $I->amOnPage($series->toUrl()->toString());
    $items = $this->grabStructuredData($I);
    $I->assertSame('Structured Empty Series', $items['EventSeries']['name']);
    $I->assertArrayNotHasKey('subEvent', $items['EventSeries']);
  }

  /**
   * Error pages and private pages have no structured data.
   */
  public function testHiddenPages(AcceptanceTester $I) {
    $I->amOnPage('/structured-data-missing-page');
    $I->seeResponseCodeIs(404);
    $I->dontSeeElement('script[type="application/ld+json"]');

    $private_page = $I->createEntity(['type' => 'hs_private_page', 'title' => 'Structured Private']);
    $I->logInWithRole('site_manager');
    $I->amOnPage($private_page->toUrl()->toString());
    $I->seeResponseCodeIs(200);
    $I->canSee('Structured Private', 'h1');
    $I->dontSeeElement('script[type="application/ld+json"]');
  }

  /**
   * Create a link to a node in the main menu.
   */
  protected function createMenuLink(string $title, $node_id, string $parent = '') {
    $link = MenuLinkContent::create([
      'title' => $title,
      'link' => ['uri' => "entity:node/$node_id"],
      'menu_name' => 'main',
      'parent' => $parent,
    ]);
    $link->save();
    $this->menuLinks[] = $link;
    return $link;
  }

  /**
   * Get the structured data of the current page, keyed by type.
   */
  protected function grabStructuredData(AcceptanceTester $I): array {
    $I->seeNumberOfElements('script[type="application/ld+json"]', 1);
    $data = json_decode($I->grabTextFrom('script[type="application/ld+json"]'), TRUE);
    $I->assertSame('https://schema.org', $data['@context']);
    return array_column($data['@graph'], NULL, '@type');
  }

}
