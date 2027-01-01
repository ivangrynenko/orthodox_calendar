# Orthodox Calendar

Drupal 11 integration for the Orthodox calendar API at
`https://api.ispovednik.org`. It provides:

- Day pages (`/orthodox-calendar/{year}/{month}/{day}`) and a today redirect
  (`/orthodox-calendar`).
- Saint pages (`.../saint/{saint_id}`) and liturgical text pages
  (`.../saint/{saint_id}/{text_type}/{text_number}`).
- The "Orthodox Calendar" month calendar block (`orthodox_calendar_block`).
- The "Orthodox Calendar: today" homepage block
  (`orthodox_calendar_homepage_block`), a cacheable skeleton filled in by the
  browser from the calendar API.
- Fasting, Great Lent and Pascha pages.
- A same-origin API proxy under `/api/orthodox-calendar/` so the browser never
  calls the upstream API directly (avoids CORS/CSP issues).
- Icon sync: icons are discovered from the API, downloaded through a queue and
  managed at `/admin/config/services/orthodox-calendar/icon-sync`.

The month block and calendar entry route use the visitor's browser clock for
Today. The block can be cached without embedding a date. Its marker updates at
local midnight and when a tab resumes. Explicit day URLs and manually selected
months stay in view. The API and origin caches still supply calendar data.
Without JavaScript the uncached entry page links to the site-timezone day.

Requires Drupal core block and image modules.

## Submodules

| Module | Enable when | Requires |
|--------|-------------|----------|
| `orthodox_calendar_algolia` | The site indexes day and saint pages into Algolia. Uses the `search_api.server.algolia` server and `search_api.index.algolia_search_index` index config for credentials and index name. | `drupal/search_api_algolia` |
| `orthodox_calendar_linked_readings` | The site has node content linked to calendar days or saints and shows it as "readings" on day and saint pages (`/api/orthodox-calendar/readings`). | Drupal core `node` |
| `orthodox_calendar_simple_sitemap` | The site publishes day and saint URLs in its XML sitemap, with optional weekly regeneration on cron. | `drupal/simple_sitemap` |

The contrib dependencies are not required by this package; the site must require
it before enabling the submodule (see `suggest` in `composer.json`).

## Installation

Install the package from Packagist in the Drupal project:

```sh
composer require ivangrynenko/orthodox_calendar:^1.0
```

This package is `type: drupal-module`, so with the standard
`composer/installers` paths it lands in `web/modules/contrib/orthodox_calendar`
(`drupal-custom-module` packages go to `web/modules/custom/{$name}`). To keep the
module at `web/modules/custom/orthodox_calendar`, which is recommended while
migrating a site from an in-tree copy, add a package-specific installer path
before the generic entries:

```json
"extra": {
    "installer-paths": {
        "web/modules/custom/{$name}": ["ivangrynenko/orthodox_calendar"],
        "web/modules/contrib/{$name}": ["type:drupal-module"]
    }
}
```

Then run `drush en
orthodox_calendar` (plus any submodules) and `drush cr`.

### Authentication

The repository is public, so Composer needs no credentials. A GitHub token
(`COMPOSER_AUTH`) only helps to avoid API rate limits in busy CI.

### Upgrading from 1.0

Rebuild Drupal's caches immediately after updating the package. The cached
container and theme registry can still point to the old procedural hooks.
Use `drush deploy`, or run `drush cache:rebuild`, `drush updatedb -y` and
`drush cache:rebuild` before serving traffic on the updated code.

### Saint icon sidebar

Themes can inject `Drupal\orthodox_calendar\Service\SaintIconSidebarBuilder`
or use the `orthodox_calendar.saint_icon_sidebar_builder` service. Its
`build()` method returns the gallery render array for the current saint or
liturgical text route, or `NULL` when there is no gallery. The theme decides
which region receives it.

`orthodox_calendar_build_saint_icon_sidebar()` is deprecated from 1.1.0.
Update theme preprocess code to call the service before upgrading to 2.0.0.

## Configuration

Settings form: `/admin/config/services/orthodox-calendar` (permission
`administer orthodox calendar configuration`).

`orthodox_calendar.settings`:

| Key | Default | Purpose |
|-----|---------|---------|
| `api_url` | `https://api.ispovednik.org` | Upstream calendar API base URL. |
| `saint_pages_public_indexable` | `true` | Whether saint pages are public and indexable. |
| `icon_sync_cron_limit` | `10` | Icon sync items processed per cron run. |
| `icon_sync_log_retention_days` | `30` | Days to keep icon sync activity rows. |
| `icon_sync_batch_chunk` | `25` | Items per batch operation chunk. |

`orthodox_calendar_algolia.settings`: `enabled`, `cron_page_limit`,
`chunk_char_limit`, `saint_indexing_enabled`.

`orthodox_calendar_simple_sitemap.settings`: `weekly_regeneration_enabled`,
`weekly_regeneration_day`, `weekly_regeneration_hour`,
`weekly_regeneration_window_hours`.

To reproduce live API issues through Cloudflare locally, set
`ORTHODOX_CALENDAR_API_BYPASS_TOKEN` in the environment (for example
`.env.local`). It is forwarded only to `api.ispovednik.org`.

## Drush commands

| Command | Purpose |
|---------|---------|
| `orthodox-calendar:icons-recheck-today` | Queue icon discovery for today. |
| `orthodox-calendar:icons-recheck-day <date>` | Queue icon discovery for one day (`YYYY-MM-DD`). |
| `orthodox-calendar:icons-recheck-month <year> <month>` | Queue icon discovery for a month. |
| `orthodox-calendar:icons-purge-removed-day <date>` | Purge icons no longer served for a day. |
| `orthodox-calendar:icons-purge-removed-month <year> <month>` | Purge icons no longer served for a month. |
| `orthodox-calendar:icons-recheck-all` | Requeue every icon in the registry. |
| `orthodox-calendar:icons-recheck-icon <sourceType> <sourceId>` | Requeue registry rows for one source. |
| `orthodox-calendar:icons-process-queue [limit]` | Process queued icon downloads. |
| `orthodox-calendar:icons-prune-logs` | Delete activity rows older than the retention period. |
| `orthodox-calendar:icons-hard-reset` | Delete all downloaded icons and reset icon sync state. |

## Local development

Coding standards (Drupal + DrupalPractice, see `phpcs.xml.dist`):

```sh
composer install
vendor/bin/phpcs
vendor/bin/phpcbf   # auto-fix
```

Unit tests run inside a Drupal project with core's PHPUnit config. This mirrors
the CI `phpunit` job:

```sh
composer create-project drupal/recommended-project:^11.4 drupal
composer -d drupal require --dev drupal/core-dev:^11.4 -W
composer -d drupal require drupal/search_api_algolia:^3.1 drupal/simple_sitemap:^4.1 -W
rsync -a --exclude .git --exclude vendor --exclude drupal ./ drupal/web/modules/custom/orthodox_calendar/
cd drupal
vendor/bin/phpunit -c web/core web/modules/custom/orthodox_calendar/tests/src/Unit
vendor/bin/phpunit -c web/core web/modules/custom/orthodox_calendar/modules/orthodox_calendar_algolia/tests/src/Unit
```

Kernel tests (`tests/src/Kernel`) need a database (`SIMPLETEST_DB`). CI runs
them using SQLite.

JavaScript helper tests use the Node test runner (Node 22+):

```sh
node --test js/*.test.js
```

CI (`.github/workflows/ci.yml`) runs PHPCS, unit tests and JS tests on pull
requests and pushes to `main`.

## Releases

Versions follow semantic versioning with `v1.x.y` git tags. Sites require
`^1.0`; breaking changes (removed routes, config keys or services) need a new
major version.

## Calendar title colouring


This module colors month-grid, tooltip, and day-page titles using API data from
`/api/v1/calendar/month/{year}/{month}`.

All exception routing is based on exact `event.id` matching.

### Narrative headings

Saint-page headings and contents links share the same label: `История иконы`
for Theotokos icons with narrative type `history`, `История праздника` for
feasts with type `history`, and `История` for other history subjects.
Non-history narratives retain `Житие`. History summaries also use history
labels, including English fallbacks. Narrative label resolution accepts `икн.`
and `Б.М.` (with optional spaces) as well as full names and canonical type 17.
Abbreviations are expanded only for labels; gallery classification, icon
captions, and sibling navigation retain their existing rules across views.
The default heading does
not assert canonization; API taxonomy is not a canonization-status field.
The existing `orthodox-calendar-saint-hagiography-title` anchor is preserved.

### Data sources

- Fixed feasts: `saints[].typeId`
- Movable events: `events[]` (`kind`, `id`, `label`)
- Optional saint presentation fields: `saints[].displayTypeId` and
  `saints[].displayTypes`. These are display-only overrides from the API and do
  not replace canonical `typeId`/`types` taxonomy.

The two calendar block plugins fetch calendar data differently:

- `orthodox_calendar_block` renders the complete month calendar through the
  cached server-side API client.
- `orthodox_calendar_homepage_block` renders a permanently cacheable skeleton.
  The `orthodox_calendar/homepage_today` library then fetches today's summary,
  special-day banner data, saint links, and the ribbon icon in the browser, so
  the front page never serves a stale day from a CDN cache.

The current interface language (`ru` or `en`) is included in API requests,
browser cache keys, Drupal cache IDs, and generated day links. The homepage
block markup varies by interface language only, and degrades to an empty
linked calendar shell when JavaScript or the remote API is unavailable.

### Exact ID lists

#### Holy Week daily feast exceptions (blue titles)

These IDs are always blue titles in day-page and tooltip:

- `great_monday`
- `great_tuesday`
- `great_wednesday`
- `great_thursday`
- `great_friday`
- `great_saturday`

#### Week title feast IDs (blue titles)

- `sunday_of_the_forefathers`
- `sunday_before_nativity`
- `sunday_after_nativity`
- `zacchaeus_sunday`
- `publican_pharisee_sunday`
- `prodigal_son_sunday`
- `meatfare_sunday`
- `cheesefare_sunday`
- `first_sunday_lent`
- `second_sunday_lent`
- `third_sunday_lent`
- `fourth_sunday_lent`
- `fifth_sunday_lent`
- `thomas_sunday`
- `myrrhbearers_sunday`
- `paralytic_sunday`
- `samaritan_woman_sunday`
- `blind_man_sunday`
- `fathers_first_council_sunday`
- `all_saints_sunday`
- `all_saints_russia_sunday`

#### Non-holiday feast IDs (blue titles, no holiday border)

- `synaxis_all_venerable_fathers`

#### Month-grid non-holiday border exceptions

These IDs stay visible in tooltip/day-page but must not add month
holiday border:

- `lazarus_saturday`
- `great_monday`
- `great_tuesday`
- `great_wednesday`
- `great_thursday`
- `great_friday`
- `great_saturday`
- `synaxis_kiev_caves_saints`
- `life_giving_spring`
- `forefeast_ascension`
- `leave_taking_ascension`
- `holy_spirit_monday`
- `leave_taking_pentecost`

#### Holy Week context ID

- `holy_week` (`event.kind === "week"`)

### Canonical rules

1. Red holiday titles:
- `saints[].typeId in [1,2]`
- `event.kind === "feast"` where `event.id` is not in blue ID lists
- `event.kind === "memorial"`

2. Blue titles:
- Holy Week daily feast exceptions (`great_*` above)
- Week title feast IDs
- Non-holiday feast IDs
- `event.kind === "week"`

3. Day-page/tooltip title order:
- border-feast blue (forefeast/postfeast/leave-taking labels)
- red holiday titles
- Holy Week daily blue (`great_*`)
- post-holiday blue (week-title feast IDs and week event)

4. Day-page gold panel historical items:
- `displayTypeId ?? typeId === 101`
- Canonical grouping, filtering, and taxonomy-sensitive behavior must continue
  to use `typeId`, not `displayTypeId`.

### Maintenance

When reproducing live API issues through Cloudflare locally, you can set
`ORTHODOX_CALENDAR_API_BYPASS_TOKEN` in `.env.local`. Drupal and Drush will
forward it only to `api.ispovednik.org`.

When API movable feast IDs change:

1. Update identical ID lists in:
- `web/modules/custom/orthodox_calendar/js/calendar.js`
- `web/modules/custom/orthodox_calendar/templates/
  orthodox-calendar-day.html.twig`
- `web/modules/custom/orthodox_calendar/README.md`

2. Re-run:
- `ahoy drush cr`
- `ahoy test-bdd tests/behat/features/orthodox_calendar/calendar_block.feature`
- `ahoy test-bdd tests/behat/features/orthodox_calendar/day_page.feature`
