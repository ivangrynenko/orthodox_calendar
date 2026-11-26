/**
 * @file
 * Frontend redirect for /orthodox-calendar to today's date.
 */

(function () {
  'use strict';

  const calendarRoot = '/orthodox-calendar';
  const rawPath = window.location.pathname || '';
  const normalizedPath = rawPath.endsWith('/') ? rawPath.slice(0, -1) : rawPath;

  if (!normalizedPath.endsWith(calendarRoot)) {
    return;
  }

  const prefix = normalizedPath.slice(0, -calendarRoot.length);
  const now = new Date();
  const year = String(now.getFullYear());
  const month = String(now.getMonth() + 1).padStart(2, '0');
  const day = String(now.getDate()).padStart(2, '0');

  const targetPath = `${prefix}${calendarRoot}/${year}/${month}/${day}`;
  const targetUrl = `${targetPath}${window.location.search || ''}`;
  const currentUrl = `${rawPath}${window.location.search || ''}`;

  if (currentUrl === targetUrl) {
    return;
  }

  window.location.replace(targetUrl);
})();
