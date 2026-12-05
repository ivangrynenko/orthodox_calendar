const test = require('node:test');
const assert = require('node:assert/strict');

const helpers = require('./homepage-today.helpers.js');

const ICON_PATTERN = '/api/orthodox-calendar/proxy/icon/OCSID/OCFID/png';

test('orderSaintsForHomepage keeps type precedence and richer icon sets first', function () {
  const ordered = helpers.orderSaintsForHomepage([
    { name: 'One icon', typeId: 6, icons: [{}] },
    { name: 'Two icons', typeId: 6, icons: [{}, {}] },
    { name: 'Feast', typeId: 2, icons: [] },
    { name: 'No type', icons: [{}, {}, {}] },
  ]);

  assert.deepEqual(
    ordered.map(function (saint) {
      return saint.name;
    }),
    ['Feast', 'Two icons', 'One icon', 'No type']
  );
});

test('isLabelAvailable suppresses untranslated Cyrillic labels in English only', function () {
  assert.equal(helpers.isLabelAvailable('Ап. от 70-и Акилы', 'en'), false);
  assert.equal(helpers.isLabelAvailable('Ап. от 70-и Акилы', 'ru'), true);
  assert.equal(helpers.isLabelAvailable('Olga of Kyiv', 'en'), true);
  assert.equal(helpers.isLabelAvailable('', 'ru'), false);
});

test('buildPrincipalItem falls back when no English label is available', function () {
  const saints = [{ id: 1335, name: 'Ап. от 70-и Акилы', typeId: 6, icons: [] }];

  assert.equal(helpers.buildPrincipalItem([], saints, 'en'), null);
  assert.equal(helpers.buildPrincipalItem([], saints, 'ru').label, 'Ап. от 70-и Акилы');
  assert.equal(helpers.buildPrincipalItem([{ label: 'Feast' }], saints, 'ru'), null);
});

test('buildSpecialItems collects events and major commemorations', function () {
  const items = helpers.buildSpecialItems(
    { events: [{ label: 'Holy Week', kind: 'event' }, { label: null, name: null }] },
    [
      { name: 'Peter and Paul', typeId: 2, details_url: '/saint/1236' },
      { name: 'Minor', typeId: 6 },
      { name: 'Displayed', displayTypeId: 101 },
    ],
    'en'
  );

  assert.deepEqual(items, [
    { label: 'Holy Week', kind: 'event' },
    { label: 'Peter and Paul', kind: 'saint', url: '/saint/1236' },
    { label: 'Displayed', kind: 'saint', url: '' },
  ]);
});

test('buildFastingDescription supports both API fasting flag shapes', function () {
  const english = { lang: 'en', text: { fasting: 'Fasting day', noFast: 'No fast' } };

  assert.equal(
    helpers.buildFastingDescription({ isFasting: true, description: 'Постный день' }, english),
    'Fasting day'
  );
  assert.equal(
    helpers.buildFastingDescription({ is_fasting: true, description: 'Постный день' }, english),
    'Fasting day'
  );
  assert.equal(
    helpers.buildFastingDescription({ is_fasting: false, description: 'Поста нет' }, english),
    'No fast'
  );
  assert.equal(helpers.buildFastingDescription({ description: '' }, english), '');
  assert.equal(
    helpers.buildFastingDescription({ description: 'Поста нет' }, { lang: 'ru', text: {} }),
    'Поста нет'
  );
});

test('hasContentRows rejects akathist and canon rows with only empty html', function () {
  assert.equal(
    helpers.hasContentRows([{ title: 'Акафист', sections: [], prayers: [] }], 'akathist'),
    false
  );
  assert.equal(
    helpers.hasContentRows([{ sections: [{ html: '<p>  </p>' }] }], 'akathist'),
    false
  );
  assert.equal(
    helpers.hasContentRows([{ sections: [{ html: '<p>Кондак 1</p>' }] }], 'akathist'),
    true
  );
  assert.equal(helpers.hasContentRows([{ repeatEnding: '<b>Аллилуиа</b>' }], 'akathist'), true);
  assert.equal(
    helpers.hasContentRows([{ title: 'Канон', odes: [{ items: [] }], prayers: [] }], 'canon'),
    false
  );
  assert.equal(
    helpers.hasContentRows([{ odes: [{ items: [{ html: '<p>Песнь 1</p>' }] }] }], 'canon'),
    true
  );
  assert.equal(helpers.hasContentRows(undefined, 'canon'), false);
});

test('stripTags keeps a non-breaking space as content, like PHP trim', function () {
  assert.equal(helpers.stripTags('<p>   </p>'), '');
  assert.equal(helpers.stripTags('<p>&nbsp;</p>'), '&nbsp;');
  assert.equal(helpers.stripTags('<p>\n  Текст \n</p>'), 'Текст');
  assert.equal(helpers.stripTags(null), '');
});

test('stripTags keeps a decoded non-breaking space when a DOM parser exists', function () {
  // Minimal inert parser shim: browsers decode entities before trimming.
  class DomParserShim {
    parseFromString(html) {
      const text = String(html)
        .replace(/<[^>]*>/g, '')
        .replace(/&nbsp;/g, '\u00A0');

      return { body: { textContent: text } };
    }
  }

  const original = globalThis.DOMParser;
  globalThis.DOMParser = DomParserShim;
  try {
    assert.equal(helpers.stripTags('<p>&nbsp;</p>'), '\u00A0');
    assert.equal(helpers.stripTags('<p> \n Текст \t</p>'), 'Текст');
    assert.equal(helpers.hasHtmlRows([{ html: '<p>&nbsp;</p>' }]), true);
    assert.equal(helpers.hasHtmlRows([{ html: '<p> </p>' }]), false);
  }
  finally {
    globalThis.DOMParser = original;
  }
});

test('hasMeaningfulContent accepts object-shaped API collections', function () {
  assert.equal(helpers.hasMeaningfulContent({ troparia: { '1': { html: 'a' } } }), true);
  assert.equal(helpers.hasMeaningfulContent({ troparia: {}, kontakia: [] }), false);
  assert.equal(helpers.hasMeaningfulContent({ found: false, troparia: [{ html: 'a' }] }), false);
  assert.equal(helpers.hasMeaningfulContent(undefined), false);
  assert.equal(
    helpers.hasMeaningfulContent({ hagiography: { short: { ru: { texts: ['житие'] } } } }),
    true
  );
  assert.equal(
    helpers.hasMeaningfulContent({ hagiography: { short: { ru: { texts: [] } }, full: null } }),
    false
  );
});

test('buildIconProxyUrl normalizes extensions and rejects unusable files', function () {
  assert.equal(
    helpers.buildIconProxyUrl({ path: '/images/icons/1373/1373-001-x.jpg' }, '1373', ICON_PATTERN),
    '/api/orthodox-calendar/proxy/icon/1373/1373-001-x/jpg'
  );
  assert.equal(
    helpers.buildIconProxyUrl(
      { url: 'https://api.ispovednik.org/images/icons/1373/1373-002.PNG' },
      '1373',
      ICON_PATTERN
    ),
    '/api/orthodox-calendar/proxy/icon/1373/1373-002/png'
  );
  assert.equal(helpers.buildIconProxyUrl({ path: '/images/icons/note.txt' }, '1373', ICON_PATTERN), '');
  assert.equal(helpers.buildIconProxyUrl({ path: '/images/icons/1.png' }, 'bad id', ICON_PATTERN), '');
  assert.equal(helpers.buildIconProxyUrl({ path: '/images/icons/1.png' }, '1373', ''), '');
  assert.equal(
    helpers.buildIconProxyUrl({ path: '/images/OCSID.png' }, 'OCFID', ICON_PATTERN),
    '/api/orthodox-calendar/proxy/icon/OCFID/OCSID/png'
  );
});

test('buildRemoteIconItems slices to one icon without a major commemoration', function () {
  const settings = { lang: 'en', iconProxyPattern: ICON_PATTERN, text: { iconAlt: 'Icon of a saint' } };
  const minorOnly = helpers.buildRemoteIconItems(
    [{ id: 1, name: 'Минор', typeId: 6, icons: [{ path: '/i/1-1.jpg' }, { path: '/i/1-2.jpg' }] }],
    settings
  );

  assert.deepEqual(minorOnly, {
    url: '/api/orthodox-calendar/proxy/icon/1/1-1/jpg',
    caption: 'Icon of a saint',
    detailsUrl: '',
  });

  const withMajor = helpers.buildRemoteIconItems(
    [
      { id: 2, name: 'Major feast', typeId: 2, details_url: '/saint/2', icons: [{ path: '/i/2-1.jpg' }] },
      { id: 1, name: 'Minor', typeId: 6, icons: [{ path: '/i/1-1.jpg' }] },
    ],
    settings
  );

  assert.deepEqual(withMajor, {
    url: '/api/orthodox-calendar/proxy/icon/2/2-1/jpg',
    caption: 'Major feast',
    detailsUrl: '/saint/2',
  });
});

test('buildRemoteIconItems skips non-object icons after slicing, like PHP', function () {
  const settings = { lang: 'ru', iconProxyPattern: ICON_PATTERN, text: {} };

  assert.equal(
    helpers.buildRemoteIconItems(
      [{ id: 1, name: 'Святой', typeId: 6, icons: ['broken', { path: '/i/1-1.jpg' }] }],
      settings
    ),
    null
  );
});

test('formatJulianDate converts API dates to the old style format', function () {
  assert.equal(helpers.formatJulianDate('2026-06-29'), '29.06.2026');
  assert.equal(helpers.formatJulianDate(''), '');
  assert.equal(helpers.formatJulianDate(undefined), '');
});

test('chunk and buildIdQuery mirror the batched API requests', function () {
  const ids = Array.from({ length: 23 }, function (value, index) {
    return String(index + 1);
  });
  const batches = helpers.chunk(ids, 10);

  assert.equal(batches.length, 3);
  assert.equal(batches[0].length, 10);
  assert.equal(batches[2].length, 3);
  assert.equal(helpers.buildIdQuery(['12', '3 4'], 'ru'), 'lang=ru&id=12&id=3%204');
});

test('numericValue and toArray mirror PHP is_numeric and is_array checks', function () {
  assert.equal(helpers.numericValue('6', 0), 6);
  assert.equal(helpers.numericValue('', 0), 0);
  assert.equal(helpers.numericValue(true, 7), 7);
  assert.equal(helpers.numericValue('abc', Infinity), Infinity);
  assert.deepEqual(helpers.toArray({ a: 1, b: 2 }), [1, 2]);
  assert.deepEqual(helpers.toArray('text'), []);
});
