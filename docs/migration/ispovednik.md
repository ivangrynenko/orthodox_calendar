# Migrating ispovednik.org to the shared module

The site currently ships its own copy at `web/modules/custom/orthodox_calendar`.
These steps replace it with the `ivangrynenko/orthodox_calendar` package. The site
code that the shared module no longer carries moves to the `rospc` theme.

What changed for this site:

- Linked readings are now the optional submodule
  `orthodox_calendar_linked_readings`, which requires `node`. The core module
  no longer depends on `node`.
  - The route was `orthodox_calendar.linked_readings` and is now
    `orthodox_calendar_linked_readings.lookup`.
  - The path `/api/orthodox-calendar/readings` and the response are
    unchanged.
  - Day and saint pages show the readings only while the submodule is enabled.
- Algolia page metadata now comes from
  `orthodox_calendar_algolia_orthodox_calendar_page_build_alter()`. The core
  controllers no longer call the Algolia services. Nothing to do while
  `orthodox_calendar_algolia` stays enabled.
- The module no longer implements `hook_preprocess_page()`. On saint and
  liturgical text pages it no longer replaces the sidebar with the icon
  gallery. The theme does that now, using
  `orthodox_calendar_build_saint_icon_sidebar()`.
- Fonts are neutral (Georgia) CSS custom properties instead of PT Serif.
- UI strings use English source text. Russian comes from
  `translations/orthodox_calendar.ru.po`. Until the import in step 6 runs,
  English labels show on the site.
- Hardening from orthodox-iyerey:
  - Icon files are stored under `{sourceId}-{delta}-{sha256 prefix}`
    directories, and only image extensions are accepted.
  - Day data is cached for 900 seconds and sent with `Expires`.
  - Saint and liturgical pages vary by `languages:language_interface`.
  - `drush orthodox-calendar:icons-recheck-today` uses the site timezone.
- The homepage "Orthodox Calendar: today" block
  (`orthodox_calendar_homepage_block`) is new and optional.

## 1. Replace the in-tree copy with the package

```bash
git rm -r web/modules/custom/orthodox_calendar
```

Add the following to the root `composer.json`. The package-specific installer
path keeps the module at the same path:

```json
"repositories": [
    {"type": "vcs", "url": "https://github.com/ivangrynenko/orthodox_calendar.git"}
],
"extra": {
    "installer-paths": {
        "web/modules/custom/{$name}": ["ivangrynenko/orthodox_calendar"]
    }
}
```

Put the `ivangrynenko/orthodox_calendar` entry before the generic
`type:drupal-module` entry. Then run:

```bash
ahoy composer require ivangrynenko/orthodox_calendar:^1.0
```

Also exclude `web/modules/custom/orthodox_calendar` in `.gitignore`.
`drupal/search_api_algolia` and `drupal/simple_sitemap` stay required by the
site, as they are now.

## 2. Move the homepage readings JS test into the theme

`js/homepage-readings.helpers.test.js` tested
`rospc/js/calendar-readings.helpers.js`, so it is no longer in the module.
Restore it from the site's history next to the file it tests, and fix its
`require()` path:

```bash
git show HEAD:web/modules/custom/orthodox_calendar/js/homepage-readings.helpers.test.js \
  > web/themes/custom/rospc/js/calendar-readings.helpers.test.js
sed -i '' "s#require('../../../../themes/custom/rospc/js/calendar-readings.helpers.js')#require('./calendar-readings.helpers.js')#" \
  web/themes/custom/rospc/js/calendar-readings.helpers.test.js
node --test web/themes/custom/rospc/js/calendar-readings.helpers.test.js
```

Run the `git show` before committing the removal from step 1, or use
`git show <previous commit>:...`.

## 3. Theme: icon gallery sidebar

Append the following to `rospc_preprocess_page()` in `rospc.theme`:

```php
  $route_name = (string) \Drupal::routeMatch()->getRouteName();
  if (in_array($route_name, ['orthodox_calendar.saint', 'orthodox_calendar.saint_liturgical_text'], TRUE)) {
    $gallery = orthodox_calendar_build_saint_icon_sidebar();
    $variables['page']['sidebar'] = $gallery === NULL
      ? []
      : ['orthodox_calendar_saint_icons' => $gallery];
  }
```

This reproduces the old module behaviour. The whole sidebar is replaced by
the gallery, or emptied when the saint has no icons.

## 4. Theme: fonts

Add the following to `web/themes/custom/rospc/css/tokens/fonts.css` or any
global theme stylesheet. PT Serif is already loaded by the theme:

```css
:root {
  --orthodox-calendar-font-serif: "PT Serif", "Georgia", serif;
  --orthodox-calendar-font-headings: "PT Serif", "Georgia", serif;
}

.orthodox-calendar-day-page {
  --orthodox-day-font-display: "PT Serif", "Georgia", serif;
  --orthodox-day-font-body: "PT Serif", "Georgia", serif;
}
```

The breadcrumb rules in `day-page.css` use `--orthodox-calendar-font-serif`.
They pick up PT Serif from the `:root` rule.

## 5. Database updates, submodule and config

```bash
ahoy drush updb -y
ahoy drush en orthodox_calendar_linked_readings -y
ahoy drush cex -y
```

`orthodox_calendar_update_10006()` adds two keys to
`orthodox_calendar.settings`:

- `day_page_embed_month_block: false`. Keep it `false`, because rospc places
  the month block itself.
- `saint_pages_public_indexable: true`.

`cex` writes both keys, plus `orthodox_calendar_linked_readings` in
`core.extension.yml`. Commit both files.

Deploy the code and config together. The config import enables the submodule
on the remote environments (`drush cim -y` in the deploy).

## 6. Translations and caches

```bash
ahoy drush locale:check
ahoy drush locale:update
ahoy drush cr
```

`hook_locale_translation_projects_alter()` resolves the module's real install
path, so the import works from `modules/custom`. If no strings are imported,
run the import by hand:

```bash
ahoy drush locale:import ru web/modules/custom/orthodox_calendar/translations/orthodox_calendar.ru.po --type=not-customized --override=not-customized
```

Add the same `locale:check` and `locale:update` pair to the deploy script, so
that Russian labels are in place on the remote environments.

## 7. Relocate icons

Local icon paths now end in a sha256 prefix of the source ID. The downloader
writes to the `local_uri` stored in the registry, so existing rows keep
their old paths until they are relocated. Do not delete the old directories
by hand, because the registry still points at them.

First run a dry run. It changes nothing and reports how many files would
move:

```bash
ahoy drush orthodox-calendar:icons-relocate
```

Then apply it. This moves each file into its new directory, removes old
directories left empty, updates `local_uri` and `relative_local_url`, and
invalidates the `orthodox_calendar:icons` cache tag:

```bash
ahoy drush orthodox-calendar:icons-relocate --apply
```

Rows whose old file was already missing are marked `missing_local`. To
download them to the new paths, run:

```bash
ahoy drush orthodox-calendar:icons-recheck-all
ahoy drush orthodox-calendar:icons-process-queue 500
```

Run the relocation on every environment after the code deploy. It is safe to
re-run: a second run reports every row as already in place.

## 8. Check

- Confirm `cdr_search.module` still filters on the `orthodox_calendar_day`
  item type. `CalendarAlgoliaDocumentBuilder` still emits it, so no change is
  expected.
- Check a day page: the readings section shows with the heading
  "Чтение на этот день", and the Algolia meta tags are in `<head>`.
- Check a saint page:
  - The readings section shows.
  - The hagiography labels ("Житие", "Краткое житие") are in Russian.
  - The sidebar shows only the icon gallery.
  - `/api/orthodox-calendar/day/2026/01/07/saints?fields=links` returns a public
    `Cache-Control` and `Expires`.
  - The full variant is not page-cached.
- Check that `/api/orthodox-calendar/readings?ids=1512` still answers, so
  the rospc homepage widgets work.
- Run `ahoy lint-be` and the theme's JS test, then commit:
  - `composer.json` and `composer.lock`.
  - `config/default/*`.
  - The theme changes.
  - The removal of the in-tree module.
