const test = require('node:test');
const assert = require('node:assert/strict');

const helpers = require('./calendar.helpers.js');

test('normalizeProxyBaseUrl preserves language and installation prefixes', function () {
  assert.equal(
    helpers.normalizeProxyBaseUrl(
      '/subdir/ru/api/orthodox-calendar/proxy/month?preview=1',
      'https://example.test'
    ),
    '/subdir/ru/api/orthodox-calendar/proxy/month?preview=1'
  );
});

test('normalizeProxyBaseUrl rejects another origin and a wrong route', function () {
  assert.equal(
    helpers.normalizeProxyBaseUrl(
      'https://other.test/ru/api/orthodox-calendar/proxy/month',
      'https://example.test'
    ),
    '/api/orthodox-calendar/proxy/month'
  );
  assert.equal(
    helpers.normalizeProxyBaseUrl('/ru/api/not-calendar', 'https://example.test'),
    '/api/orthodox-calendar/proxy/month'
  );
});

test('buildMonthProxyUrl preserves existing query and stays root relative', function () {
  assert.equal(
    helpers.buildMonthProxyUrl(
      '/subdir/ru/api/orthodox-calendar/proxy/month?preview=1&lang=en',
      'https://example.test',
      2026,
      7,
      'ru'
    ),
    '/subdir/ru/api/orthodox-calendar/proxy/month/2026/7?preview=1&lang=ru'
  );
});

test('parseCalendarDate preserves the configured civil date', function () {
  const date = helpers.parseCalendarDate('2026-07-27');

  assert.equal(date.getFullYear(), 2026);
  assert.equal(date.getMonth(), 6);
  assert.equal(date.getDate(), 27);
  assert.equal(helpers.parseCalendarDate('2026-02-30'), null);
});

test('getAdjacentMonth stops at supported calendar boundaries', function () {
  assert.equal(helpers.getAdjacentMonth(1900, 1, -1), null);
  assert.deepEqual(
    helpers.getAdjacentMonth(1900, 1, 1),
    {year: 1900, month: 2}
  );
  assert.deepEqual(
    helpers.getAdjacentMonth(2200, 12, -1),
    {year: 2200, month: 11}
  );
  assert.equal(helpers.getAdjacentMonth(2200, 12, 1), null);
});

test('isSupportedYear rejects overflow years outside the API range', function () {
  assert.equal(helpers.isSupportedYear(1899), false);
  assert.equal(helpers.isSupportedYear(1900), true);
  assert.equal(helpers.isSupportedYear(2200), true);
  assert.equal(helpers.isSupportedYear(2201), false);
});
