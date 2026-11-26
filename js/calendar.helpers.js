/**
 * @file
 * Pure URL helpers for the Orthodox Calendar month widget.
 */

(function (root, factory) {
  if (typeof module === 'object' && module.exports) {
    module.exports = factory();
    return;
  }

  root.OrthodoxCalendarHelpers = factory();
}(typeof globalThis !== 'undefined' ? globalThis : this, function () {
  'use strict';

  const PROXY_ROUTE_SUFFIX = '/api/orthodox-calendar/proxy/month';
  const MIN_YEAR = 1900;
  const MAX_YEAR = 2200;

  /**
   * Validates a configured proxy URL and returns its same-origin relative URL.
   *
   * Language and installation prefixes before the proxy route are retained.
   *
   * @param {string} configured
   *   Configured proxy base URL.
   * @param {string} pageOrigin
   *   Current page origin.
   * @param {string} fallback
   *   Root-relative fallback path.
   *
   * @returns {string}
   *   Same-origin proxy path with its existing query string.
   */
  function normalizeProxyBaseUrl(configured, pageOrigin, fallback = PROXY_ROUTE_SUFFIX) {
    if (typeof configured !== 'string' || configured.trim() === '') {
      return fallback;
    }

    try {
      const url = new URL(configured, pageOrigin);
      const pathname = url.pathname.replace(/\/+$/, '');
      if (url.origin !== pageOrigin || !pathname.endsWith(PROXY_ROUTE_SUFFIX)) {
        return fallback;
      }

      return `${pathname}${url.search}`;
    }
    catch (error) {
      return fallback;
    }
  }

  /**
   * Appends a month and language to a normalized proxy base URL.
   *
   * @param {string} proxyBaseUrl
   *   Root-relative proxy base URL.
   * @param {string} pageOrigin
   *   Current page origin.
   * @param {number|string} year
   *   Gregorian year.
   * @param {number|string} month
   *   Gregorian month.
   * @param {string} language
   *   API language.
   *
   * @returns {string}
   *   Root-relative month request URL.
   */
  function buildMonthProxyUrl(proxyBaseUrl, pageOrigin, year, month, language) {
    const url = new URL(proxyBaseUrl, pageOrigin);
    const basePath = url.pathname.replace(/\/+$/, '');
    url.searchParams.set('lang', language);

    return `${basePath}/${year}/${month}?${url.searchParams.toString()}`;
  }

  /**
   * Parses a server-provided Gregorian date without browser timezone shifts.
   *
   * @param {string} value
   *   Date in YYYY-MM-DD form.
   *
   * @returns {Date|null}
   *   Local Date carrying the same civil date, or null for invalid input.
   */
  function parseCalendarDate(value) {
    const match = typeof value === 'string'
      ? value.match(/^(\d{4})-(\d{2})-(\d{2})$/)
      : null;
    if (!match) {
      return null;
    }

    const year = Number(match[1]);
    const month = Number(match[2]);
    const day = Number(match[3]);
    const date = new Date(year, month - 1, day);
    if (
      date.getFullYear() !== year
      || date.getMonth() !== month - 1
      || date.getDate() !== day
    ) {
      return null;
    }

    return date;
  }

  /**
   * Returns an adjacent supported month or null at the API boundaries.
   *
   * @param {number} year
   *   Gregorian year.
   * @param {number} month
   *   One-based Gregorian month.
   * @param {number} offset
   *   Month offset, normally -1 or 1.
   *
   * @returns {{year: number, month: number}|null}
   *   Normalized adjacent month within the supported range.
   */
  function getAdjacentMonth(year, month, offset) {
    const normalized = new Date(year, month - 1 + offset, 1);
    const adjacent = {
      year: normalized.getFullYear(),
      month: normalized.getMonth() + 1,
    };

    return adjacent.year >= MIN_YEAR && adjacent.year <= MAX_YEAR
      ? adjacent
      : null;
  }

  /**
   * Checks whether a Gregorian year is supported by the calendar API.
   *
   * @param {number} year
   *   Gregorian year.
   *
   * @returns {boolean}
   *   True when the year is inside the supported range.
   */
  function isSupportedYear(year) {
    return Number.isInteger(year) && year >= MIN_YEAR && year <= MAX_YEAR;
  }

  return {
    buildMonthProxyUrl,
    getAdjacentMonth,
    isSupportedYear,
    normalizeProxyBaseUrl,
    parseCalendarDate,
  };
}));
