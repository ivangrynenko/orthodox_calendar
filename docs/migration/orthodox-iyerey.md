# Migrating orthodox-iyerey to the shared module

The site currently ships its own copy at `web/modules/custom/orthodox_calendar`.
These steps replace it with the `ivangrynenko/orthodox_calendar` package. The site
code that the shared module no longer carries moves to the
`orthodoxiyerey_marian` theme.

What changed for this site:

- The month calendar inside the day page is now opt-in through the
  `day_page_embed_month_block` setting (default `false`).
- The intro strip and the `orthodox-calendar-page`, `__layout` and `__day`
  wrappers are gone from the module's day template. The date heading is an
  `h1` again.
- The module no longer implements `hook_preprocess_page()`. It does not
  remove the calendar block from the sidebar or add the saint icon gallery.
  The theme does both now, using `orthodox_calendar_build_saint_icon_sidebar()`.
- The module no longer implements `hook_page_attachments_alter()`, which used
  to strip the canonical link and `og:url` from liturgical text pages.
- Fonts are neutral (Georgia) CSS custom properties. The Google Fonts
  `@import` is gone from `css/day-page.css`.
- The saint icon sidebar is `position: static` by default.
- UI strings use English source text. Russian comes from
  `translations/orthodox_calendar.ru.po`, which already includes the intro
  strings used below.

## 1. Replace the in-tree copy with the package

```bash
git rm -r web/modules/custom/orthodox_calendar
```

Add the following to the root `composer.json`. The package-specific installer
path keeps the module at the same path, so nothing else needs to move:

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

## 2. Turn on the embedded month block

Run the database update first. It adds the new key with the value `false`.
Then switch the key on and export:

```bash
ahoy drush updb -y
ahoy drush cset orthodox_calendar.settings day_page_embed_month_block 1 -y
ahoy drush cex -y
```

After this, `config/default/orthodox_calendar.settings.yml` contains
`day_page_embed_month_block: true`. The same switch is under **Display** on
`/admin/config/services/orthodox-calendar`.

With the key on, the module does three things:

- Renders the month block in the day template's `calendar_block` variable.
- Hides the placed `orthodox_calendar_block` on the day route.
- Sets `drupalSettings.orthodoxCalendarDayPage.embeddedMonthSidebar`, which
  enables the `.orthodox-calendar-page__month` handling in `js/day-page.js`.

## 3. Override the day template in the theme

Copy the module's day template into the theme:

```bash
mkdir -p web/themes/custom/orthodoxiyerey_marian/templates/orthodox-calendar
cp web/modules/custom/orthodox_calendar/templates/orthodox-calendar-day.html.twig \
  web/themes/custom/orthodoxiyerey_marian/templates/orthodox-calendar/orthodox-calendar-day.html.twig
```

Make three edits to the copy.

(a) Insert the following directly before `<div class="orthodox-calendar-day-page">`:

```twig
<div class="orthodox-calendar-page">
<section class="orthodox-calendar-page__intro" aria-labelledby="orthodox-calendar-page-title">
    <p class="orthodox-calendar-page__eyebrow">{{ 'Saints · Feasts · Fasting'|t }}</p>
    <h1 id="orthodox-calendar-page-title">{{ 'Orthodox Calendar'|t }}</h1>
    <p class="orthodox-calendar-page__summary">{{ 'The complete calendar is embedded on this site. Choose a day in the month, then open a saint’s commemoration, life, hymnography, akathist, or canon when available.'|t }}</p>
    <a class="orthodox-calendar-page__jump" href="#orthodox-calendar-day-header">{{ 'Go to the selected day'|t }} <span aria-hidden="true">↓</span></a>
</section>
<div class="orthodox-calendar-page__layout">
<div class="orthodox-calendar-page__day">
```

(b) Make the date heading an `h2`, since the intro now holds the `h1`:

```twig
<h2 class="orthodox-calendar-day-header__date">{{ new_style }}</h2>
```

(c) The template ends with the closing `</div>` of
`orthodox-calendar-day-page` followed by the `{% if calendar_block %}` aside.
Change that ending to:

```twig
</div>
</div>
{% if calendar_block %}
    <aside class="orthodox-calendar-page__month" aria-label="{{ 'Choose a calendar day'|t }}">
        {{ calendar_block }}
    </aside>
{% endif %}
</div>
</div>
```

This closes, in order: `orthodox-calendar-day-page`, `__day`, the aside,
`__layout` and `orthodox-calendar-page`.

Leave `{{ additional_sections }}` in place. When you update the module, diff
the module template against this copy.

## 4. Theme hooks

Add the following to `orthodoxiyerey_marian.theme`. The existing
`orthodoxiyerey_marian_preprocess_page()` already strips the calendar block
from the sidebar on the day route, so keep it and append the call at its end:

```php
use Drupal\block\Entity\Block;

// At the end of orthodoxiyerey_marian_preprocess_page():
  _orthodoxiyerey_marian_calendar_saint_sidebar($variables, (string) $route_name);
```

```php
/**
 * Replaces the calendar block with the icon gallery on saint pages.
 */
function _orthodoxiyerey_marian_calendar_saint_sidebar(array &$variables, string $route_name): void {
  if (!in_array($route_name, ['orthodox_calendar.saint', 'orthodox_calendar.saint_liturgical_text'], TRUE)) {
    return;
  }

  if (is_array($variables['page']['sidebar'] ?? NULL)) {
    _orthodoxiyerey_marian_remove_calendar_block($variables['page']['sidebar']);
  }

  $gallery = orthodox_calendar_build_saint_icon_sidebar();
  if ($gallery !== NULL) {
    $variables['page']['sidebar']['orthodox_calendar_saint_icons'] = $gallery;
  }
}

/**
 * Removes the placed orthodox_calendar_block from a region.
 */
function _orthodoxiyerey_marian_remove_calendar_block(array &$region): void {
  foreach ($region as $key => $element) {
    if (!is_array($element)) {
      continue;
    }

    $plugin_id = $element['#plugin_id'] ?? $element['#base_plugin_id'] ?? NULL;
    if ($plugin_id === 'orthodox_calendar_block') {
      unset($region[$key]);
      continue;
    }
    if ($plugin_id !== NULL || !is_string($key) || str_starts_with($key, '#')) {
      continue;
    }

    // At page preprocess time, region children may still be unresolved block
    // placeholders keyed only by block config ID.
    try {
      $placed_block = Block::load($key);
    }
    catch (\Throwable) {
      $placed_block = NULL;
    }
    if ($placed_block?->getPluginId() === 'orthodox_calendar_block') {
      unset($region[$key]);
    }
  }
}

/**
 * Implements hook_page_attachments_alter().
 *
 * Liturgical text pages carry no canonical URL or og:url.
 */
function orthodoxiyerey_marian_page_attachments_alter(array &$attachments): void {
  if (\Drupal::routeMatch()->getRouteName() !== 'orthodox_calendar.saint_liturgical_text') {
    return;
  }

  foreach ($attachments['#attached']['html_head_link'] ?? [] as $index => $definition) {
    $attributes = is_array($definition[0] ?? NULL) ? $definition[0] : [];
    if (($attributes['rel'] ?? '') === 'canonical') {
      unset($attachments['#attached']['html_head_link'][$index]);
    }
  }

  foreach ($attachments['#attached']['html_head'] ?? [] as $index => $definition) {
    $element = is_array($definition[0] ?? NULL) ? $definition[0] : [];
    $attributes = is_array($element['#attributes'] ?? NULL) ? $element['#attributes'] : [];
    if (
      (($element['#tag'] ?? '') === 'link' && ($attributes['rel'] ?? '') === 'canonical')
      || (($element['#tag'] ?? '') === 'meta' && ($attributes['property'] ?? '') === 'og:url')
    ) {
      unset($attachments['#attached']['html_head'][$index]);
    }
  }
}
```

The theme now depends on the `block` module. That module is already enabled.

## 5. Fonts and the sticky sidebar

The month block appears on pages outside the calendar routes, so add its font
variables to the global theme CSS (`css/calendar.css`):

```css
:root {
  --orthodox-calendar-font-serif: "EB Garamond", "Cormorant Garamond", "Noto Serif", "Georgia", serif;
  --orthodox-calendar-font-headings: "Playfair Display", "Noto Serif", "Georgia", serif;
}
```

Add the following to `css/calendar-day-overrides.css`, which loads only on
calendar routes. It already sets `--orthodox-day-font-*` to `var(--marian-serif)`
on line 135. Keep that rule if it is the current design, or use the old module
values:

```css
.orthodox-calendar-day-page {
  --orthodox-day-font-display: "Playfair Display", var(--orthodox-calendar-font-headings, "Noto Serif"), "Georgia", "Times New Roman", serif;
  --orthodox-day-font-body: "EB Garamond", var(--orthodox-calendar-font-serif, "Noto Serif"), "Georgia", "Times New Roman", serif;
}

.orthodox-calendar-saint-sidebar-icons,
body.orthodox-calendar-liturgical-text-page .layout-sidebar,
body.orthodox-calendar-saint-icon-sidebar-page .layout-sidebar {
  position: sticky;
  top: 1rem;
}
```

If the EB Garamond, Cormorant Garamond or Playfair Display fonts are still
used, load them from the theme's `global` library as an external stylesheet.
The module's `day-page.css` no longer imports them:

```yaml
'https://fonts.googleapis.com/css2?family=Cormorant+Garamond:ital,wght@0,400;0,500;0,600;0,700;1,400&family=Playfair+Display:wght@400;700;900&family=EB+Garamond:ital,wght@0,400;0,500;0,600;0,700;1,400&display=swap':
  type: external
  minified: true
```

## 6. Translations and caches

```bash
ahoy drush locale:check
ahoy drush locale:update
ahoy drush cr
```

The module's `hook_locale_translation_projects_alter()` points the translation
server pattern at the module's real install path, so the import works from
`modules/custom` as well as `modules/contrib`. If no strings are imported, run
the import by hand:

```bash
ahoy drush locale:import ru web/modules/custom/orthodox_calendar/translations/orthodox_calendar.ru.po --type=not-customized --override=not-customized
```

## 7. Check

- Check a day page such as `/orthodox-calendar/2026/01/07`:
  - The intro strip shows.
  - The month block sits in the right column.
  - The sidebar calendar block is gone.
  - Grouped joint commemorations render on one line.
  - The labels are in Russian.
- Check a saint page: the sidebar shows the icon gallery and not the calendar
  block. The gallery is sticky.
- Check a liturgical text page: it has no `<link rel="canonical">` and no
  `og:url`.
- Check the homepage "today" block, which is unchanged.
- Run `ahoy lint-be` for the theme changes, then commit:
  - `composer.json` and `composer.lock`.
  - `config/default/orthodox_calendar.settings.yml`.
  - The theme files.
  - The removal of the in-tree module.
