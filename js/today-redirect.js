/**
 * @file
 * Frontend redirect for /orthodox-calendar to today's date.
 */

(function (drupalSettings) {
  'use strict';

  const targetPath = drupalSettings?.orthodoxCalendarToday?.targetUrl;
  if (typeof targetPath !== 'string' || targetPath === '') {
    return;
  }

  const targetUrl = `${targetPath}${window.location.search || ''}`;
  const currentUrl = `${window.location.pathname}${window.location.search || ''}`;

  if (currentUrl === targetUrl) {
    return;
  }

  window.location.replace(targetUrl);
})(drupalSettings);
