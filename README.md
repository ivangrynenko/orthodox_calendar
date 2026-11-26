# Orthodox Calendar module: color classification by exact IDs

This module colors month-grid, tooltip, and day-page titles using API data from
`/api/v1/calendar/month/{year}/{month}`.

All exception routing is based on exact `event.id` matching.

## Narrative headings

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

## Data sources

- Fixed feasts: `saints[].typeId`
- Movable events: `events[]` (`kind`, `id`, `label`)
- Optional saint presentation fields: `saints[].displayTypeId` and
  `saints[].displayTypes`. These are display-only overrides from the API and do
  not replace canonical `typeId`/`types` taxonomy.

## Exact ID lists

### Holy Week daily feast exceptions (blue titles)

These IDs are always blue titles in day-page and tooltip:

- `great_monday`
- `great_tuesday`
- `great_wednesday`
- `great_thursday`
- `great_friday`
- `great_saturday`

### Week title feast IDs (blue titles)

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

### Non-holiday feast IDs (blue titles, no holiday border)

- `synaxis_all_venerable_fathers`

### Month-grid non-holiday border exceptions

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

### Holy Week context ID

- `holy_week` (`event.kind === "week"`)

## Canonical rules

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

## Maintenance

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
