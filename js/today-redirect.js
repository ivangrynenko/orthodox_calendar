/**
 * @file
 * Open the visitor's local day, retaining language and installation prefixes.
 */

(function () {
  'use strict';

  const path = window.location.pathname.replace(/\/+$/, '');
  if (!path.endsWith('/orthodox-calendar')) {
    return;
  }

  const now = new Date();
  const year = now.getFullYear();
  const month = String(now.getMonth() + 1).padStart(2, '0');
  const day = String(now.getDate()).padStart(2, '0');
  const { search, hash } = window.location;
  window.location.replace(`${path}/${year}/${month}/${day}${search}${hash}`);
})();
