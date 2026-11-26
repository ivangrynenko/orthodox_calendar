const test = require('node:test');
const assert = require('node:assert/strict');

const helpers = require('../../../../themes/custom/rospc/js/calendar-readings.helpers.js');

test('collectCalendarIds keeps saint then event order and removes duplicates', function () {
  assert.deepEqual(helpers.collectCalendarIds({
    saints: [
      { id: 1512 },
      { id: '1513' },
      { id: 1512 },
    ],
    events: [
      { id: 'easter' },
      { id: '1513' },
      { id: 'palm_sunday' },
    ],
  }), ['1512', '1513', 'easter', 'palm_sunday']);
});

test('collectCalendarIds ignores missing and endpoint-invalid IDs', function () {
  assert.deepEqual(helpers.collectCalendarIds({
    saints: [{}, null, { id: '' }, { id: 'contains space' }],
    events: [{ id: 'valid:id-1.2' }, { id: null }],
  }), ['valid:id-1.2']);
});

test('buildReadingsUrl produces a stable comma-separated query', function () {
  assert.equal(
    helpers.buildReadingsUrl('/api/orthodox-calendar/readings', ['1512', 'easter', 'feast:id']),
    '/api/orthodox-calendar/readings?ids=1512,easter,feast%3Aid'
  );
});

test('extractUniqueReadings preserves group order and de-duplicates nodes', function () {
  const readings = helpers.extractUniqueReadings({
    data: [
      {
        calendarId: '1512',
        items: [
          { id: 'uuid-a', title: 'Первое чтение', url: '/first' },
          { id: 'uuid-b', title: 'Второе чтение', url: 'https://example.org/second' },
        ],
      },
      {
        calendarId: 'easter',
        items: [
          { id: 'uuid-a', title: 'Первое чтение', url: '/first' },
          { id: 'uuid-c', title: 'Третье чтение', url: '/third' },
        ],
      },
    ],
  }, 'https://example.org');

  assert.deepEqual(readings, [
    { id: 'uuid-a', title: 'Первое чтение', url: 'https://example.org/first' },
    { id: 'uuid-b', title: 'Второе чтение', url: 'https://example.org/second' },
    { id: 'uuid-c', title: 'Третье чтение', url: 'https://example.org/third' },
  ]);
});

test('extractUniqueReadings rejects malformed, unsafe, and cross-origin items', function () {
  const readings = helpers.extractUniqueReadings({
    data: [{
      items: [
        { id: '', title: 'No identifier', url: '/one' },
        { id: 'uuid-empty-title', title: ' ', url: '/two' },
        { id: 'uuid-script', title: 'Unsafe', url: 'javascript:alert(1)' },
        { id: 'uuid-external', title: 'External', url: 'https://other.example/three' },
        { id: 'uuid-safe', title: 'Безопасное чтение', url: '/safe' },
      ],
    }],
  }, 'https://example.org');

  assert.deepEqual(readings, [{
    id: 'uuid-safe',
    title: 'Безопасное чтение',
    url: 'https://example.org/safe',
  }]);
  assert.deepEqual(helpers.extractUniqueReadings(null, 'https://example.org'), []);
});

test('fetchReadings skips the network for a day without Calendar IDs', async function () {
  let calls = 0;
  const readings = await helpers.fetchReadings(function () {
    calls += 1;
  }, '/api/orthodox-calendar/readings', [], 'https://example.org');

  assert.equal(calls, 0);
  assert.deepEqual(readings, []);
});

test('fetchReadings requests multiple IDs once and returns safe unique items', async function () {
  const calls = [];
  const readings = await helpers.fetchReadings(function (url, options) {
    calls.push({ url, options });
    return Promise.resolve({
      ok: true,
      json: function () {
        return Promise.resolve({
          data: [{
            calendarId: '1512',
            items: [{ id: 'uuid-a', title: 'Чтение', url: '/reading' }],
          }],
        });
      },
    });
  }, '/api/orthodox-calendar/readings', ['1512', 'easter'], 'https://example.org');

  assert.equal(calls.length, 1);
  assert.equal(calls[0].url, '/api/orthodox-calendar/readings?ids=1512,easter');
  assert.equal(calls[0].options.credentials, 'same-origin');
  assert.deepEqual(readings, [{
    id: 'uuid-a',
    title: 'Чтение',
    url: 'https://example.org/reading',
  }]);
});

test('fetchReadings batches more than 50 unique IDs in order and de-duplicates readings across batches', async function () {
  const ids = Array.from({ length: 51 }, function (_, index) {
    return String(index + 1);
  });
  const calls = [];
  const readings = await helpers.fetchReadings(function (url, options) {
    const requestIds = new URL(url, 'https://example.org').searchParams.get('ids').split(',');
    calls.push({ url, options, requestIds });

    return Promise.resolve({
      ok: true,
      json: function () {
        return Promise.resolve({
          data: [{
            calendarId: requestIds[0],
            items: requestIds.length === 50 ? [
              { id: 'uuid-shared', title: 'Общее чтение', url: '/shared' },
              { id: 'uuid-first', title: 'Первая группа', url: '/first-batch' },
            ] : [
              { id: 'uuid-shared', title: 'Общее чтение', url: '/shared' },
              { id: 'uuid-second', title: 'Вторая группа', url: '/second-batch' },
            ],
          }],
        });
      },
    });
  }, '/api/orthodox-calendar/readings', ids.concat(['1']), 'https://example.org');

  assert.equal(calls.length, 2);
  assert.deepEqual(calls.map(function (call) {
    return call.requestIds.length;
  }), [50, 1]);
  assert.deepEqual(calls[0].requestIds, ids.slice(0, 50));
  assert.deepEqual(calls[1].requestIds, ids.slice(50));
  assert.equal(calls.every(function (call) {
    return call.options.credentials === 'same-origin';
  }), true);
  assert.deepEqual(readings, [
    { id: 'uuid-shared', title: 'Общее чтение', url: 'https://example.org/shared' },
    { id: 'uuid-first', title: 'Первая группа', url: 'https://example.org/first-batch' },
    { id: 'uuid-second', title: 'Вторая группа', url: 'https://example.org/second-batch' },
  ]);
});

test('fetchReadings rejects the whole lookup when one batch fails for isolated widget cleanup', async function () {
  const ids = Array.from({ length: 51 }, function (_, index) {
    return String(index + 1);
  });
  const requestSizes = [];

  await assert.rejects(helpers.fetchReadings(function (url) {
    const requestIds = new URL(url, 'https://example.org').searchParams.get('ids').split(',');
    requestSizes.push(requestIds.length);
    if (requestSizes.length === 2) {
      return Promise.resolve({ ok: false, status: 503 });
    }
    return Promise.resolve({
      ok: true,
      json: function () {
        return Promise.resolve({ data: [] });
      },
    });
  }, '/api/orthodox-calendar/readings', ids, 'https://example.org'), /HTTP 503/);

  assert.deepEqual(requestSizes, [50, 1]);
});
