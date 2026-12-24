# Structured Data

Every public page on HSDP carries a JSON-LD block that tells search engines and AI assistants who published the page and where it sits within the site. The [Schema.org Metatag](https://www.drupal.org/project/schema_metatag) module generates it from the Metatag defaults in `config/default/`.

## What Each Page Outputs

| Type | Pages | Set in |
|---|---|---|
| `Organization` (the site, its parent H&S, and Stanford above it) | All public pages | `metatag.metatag_defaults.global.yml` |
| `WebPage` (publisher and breadcrumb) | All public pages. The home page has no breadcrumb. | `metatag.metatag_defaults.global.yml` |
| `Chapter`, `Book`, `ScholarlyArticle`, `Thesis`, `Report`, `Article`, or `CreativeWork` | Publications pages | `metatag.metatag_defaults.node__hs_publications.yml` and `PublicationStructuredData` |
| `WebPage` with its name, description, URL, and topic | Research Area pages | `metatag.metatag_defaults.node__hs_research.yml` and `hs_research_page_attachments_alter()` |
| `WebSite` | Home page | `metatag.metatag_defaults.front.yml` |
| `Event` | Event pages | `metatag.metatag_defaults.node__hs_event.yml` and `EventStructuredData` |
| `EventSeries` | Event Series pages | `metatag.metatag_defaults.node__hs_event_series.yml` and `EventSeriesStructuredData` |
| `Person`, and `ProfilePage` instead of `WebPage` | Person pages | `metatag.metatag_defaults.node__hs_person.yml` and `PersonStructuredData` |
| `Course` | Course pages, only on sites with **Disable Rabbit Hole on Courses** turned on in Site Options. On other sites, the course page redirects to ExploreCourses. | `metatag.metatag_defaults.node__hs_course.yml` and `CourseStructuredData` |
| `NewsArticle` | News pages. A news item that redirects to an external article has no page. | `metatag.metatag_defaults.node__hs_news.yml` and `NewsStructuredData` |

Error pages, and content that anonymous visitors can't view, output nothing. `su_humsci_profile_metatags_alter()` removes it.

The `Organization` name is the site name from **Configuration > System > Basic site settings**.

## Reference the Organization

Use these identifiers to point to an organization instead of describing it again:

| Organization | `@id` |
|---|---|
| The current site | `[site:url]#organization` |
| H&S | `https://humsci.stanford.edu/#organization` |
| Stanford University | `https://www.stanford.edu/#organization` |

> **Important:** Do not change these values. Other pages and sites refer to them.

To add a type for a content type, enable the matching submodule with an update hook and set its tags in `metatag.metatag_defaults.node__<CONTENT_TYPE>.yml` (for example, `metatag.metatag_defaults.node__hs_event.yml`). The global tags still apply. In a property such as `organizer` or `publisher`, set only `@type` to `Organization` and `@id` to `[site:url]#organization`.

> **Warning:** The Metatag form has no field for the parent of a parent organization. Saving the Global defaults in the admin UI and exporting them removes Stanford University. Edit `schema_organization_parent_organization` in the YAML file instead.

## Breadcrumb

The breadcrumb exists only in the structured data. `MenuBreadcrumbList` in `su_humsci_profile` builds it from the main menu: the home page, the menu links above the current page, then the current page. It leaves out menu links that have no page on the site and links that anonymous visitors can't open.

## Events

The name, description, URL, image, and default organizer come from tokens in the Metatag defaults. `EventStructuredData` in `hs_events` adds the properties that depend on more than one field or have several values. A property with no value is left out.

| Property | Source |
|---|---|
| `startDate`, `endDate` | Date Range, in the time zone of the event or else of the site. All-day events have a date without a time. |
| `eventAttendanceMode` | Experience Type |
| `location` | Location as a `Place`, unless the event is virtual. Stream Link as a `VirtualLocation`, unless the event is in person or its page does not display the link. |
| `performer` | Speakers. Uses the person's name and page if visitors can view it, otherwise the speaker label. |
| `organizer` | Event Sponsor, one organization per line. Without a sponsor, the site's `Organization`. |
| `offers` | Ticket Link |
| `superEvent` | Event Series |

> **Important:** By default, the event page does not display the Stream Link, so the structured data leaves it out. It is included on the sites that add the field to the event layout. A link that only a view displays is not included. The Ticket Link is always included.

An event with several dates outputs the full range in Date Range, not each date.

## Event Series

The name, description, URL, image, and organizer come from tokens in the Metatag defaults. `EventSeriesStructuredData` in `hs_event_series` adds `subEvent`: the public events of the series that have not ended, with their name, URL, and `startDate`. Past events and events without a date are left out, to keep the page small.

## People

The page is a `ProfilePage` whose `mainEntity` points to the `Person`. The names, biography summary, URL, image, email, telephone, and `worksFor` come from tokens in the Metatag defaults. `PersonStructuredData` in `hs_person` adds the properties that can have several values or depend on more than one field. A property with no value is left out.

| Property | Source |
|---|---|
| `jobTitle` | Title or Position |
| `address` | Mailing Address, if the person page displays it and more than the country is set |
| `knowsAbout` | Field of Interest, and the Research Area(s) that visitors can view |
| `sameAs` | External Profile and Info Links, only links to web pages |

The default profile image of the site is left out, because it does not show the person. The alternate contact details and the SUNet ID are never included.

> **Important:** By default, the person page does not display the Mailing Address, so the structured data leaves it out. It is included on the sites that add the field to the person layout.

## News

Most properties, including the default author, come from tokens in the Metatag defaults. `datePublished` is the Publish date, and is left out when that field is empty. `NewsStructuredData` in `hs_news` adds the properties whose text can have commas:

| Property | Source |
|---|---|
| `author` | Byline, as the name of a `Person` and without parsing it. Without a byline, the site's `Organization`. |
| `articleSection` | Categories |

## Courses

The name, description, and provider come from tokens in the Metatag defaults. `hs_courses_page_attachments_alter()` adds the URL, and `CourseStructuredData` in `hs_courses` adds the properties below. A property with no value is left out.

| Property | Source |
|---|---|
| `courseCode` | Subject and Course Code |
| `sameAs` | Course Link, only if it leads to a web page |
| `hasCourseInstance` | One `CourseInstance`, because each course node is a single section |

The `CourseInstance` has these properties:

| Property | Source |
|---|---|
| `name` | Quarter and Academic Year, for example "Autumn 2026-2027". The Academic Year field holds the year in which the academic year ends. |
| `startDate`, `endDate` | Start Date and End Date, without the times |
| `location` | Location, as the name of a `Place` |
| `instructor` | Instructors. Uses the person's name and page if visitors can view it, otherwise the instructor label. |

## Publications

The name, description, URL, and image come from tokens in the Metatag defaults. `PublicationStructuredData` in `hs_publications` adds the type and the properties below. A property with no value is left out.

| Property | Source |
|---|---|
| `author` | Authors. Uses the person's name and page if visitors can view it, otherwise the author label. |
| `publisher` | Publisher, as the name of an `Organization` |
| `datePublished` | Publication Year, only the year |
| `sameAs` | Publication Link, only links to web pages |

The type comes from whole words in the name of the Publication Type, in upper or lower case, singular or plural:

| Words | Type |
|---|---|
| Chapter, Book Chapter | `Chapter` |
| Working Paper, Report | `Report` |
| Book | `Book` |
| Journal, Article, Paper, Proceeding | `ScholarlyArticle` |
| Thesis, Dissertation | `Thesis` |
| Newsletter | `Article` |
| Any other name, no Publication Type, or a name that matches more than one type, such as "Books and Book Chapters" | `CreativeWork` |

The Citation field is not used. In Schema.org, `citation` means the works that the publication cites.

> **Note:** The tags use the `schema_article` group for every type, because Schema.org Metatag has no modules for most of them. `PublicationStructuredData` replaces the default type.

## Research Areas

The page keeps the `WebPage` of the global tags, with its publisher and breadcrumb. The description comes from a token in the Metatag defaults, and is left out when there is no text. Schema.org Metatag has no tags for `name`, `url`, and `about`, so `hs_research_page_attachments_alter()` adds them. `about` is a `Thing` with the name of the research area.

## Validate the Output

Paste the source of a page into the [Schema Markup Validator](https://validator.schema.org/). The validator shows the `Organization` inside the `WebPage` publisher, because both use the same `@id`.
