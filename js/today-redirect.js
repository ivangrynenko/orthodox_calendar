/**
 * @file
 * Open the visitor's local day, retaining language and installation prefixes.
 */

(function (drupalSettings) {
  'use strict';

  // The entry route may be the front page or have a path alias.
  const template = drupalSettings.orthodoxCalendarToday.day_url_template;
  const now = new Date();
  const path = template
    .replace('__YEAR__', String(now.getFullYear()))
    .replace('__MONTH__', String(now.getMonth() + 1).padStart(2, '0'))
    .replace('__DAY__', String(now.getDate()).padStart(2, '0'));
  const { search, hash } = window.location;
  window.location.replace(`${path}${search}${hash}`);
})(drupalSettings);
