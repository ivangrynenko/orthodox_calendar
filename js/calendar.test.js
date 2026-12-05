const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function loadWidget(language, translations = {}) {
  const sourcePath = path.join(__dirname, 'calendar.js');
  const source = fs.readFileSync(sourcePath, 'utf8').replace(
    /\n\}\)\(Drupal, once, drupalSettings\);\s*$/,
    '\n  window.OrthodoxCalendarTestExports = { OrthodoxCalendarWidget };\n})(Drupal, once, drupalSettings);\n'
  );
  const context = {
    console,
    Date,
    Map,
    Promise,
    Set,
    URL,
    window: {
      location: {
        origin: 'https://example.test',
        pathname: '/orthodox-calendar',
      },
      OrthodoxCalendarHelpers: {},
    },
    Drupal: {
      behaviors: {},
      t(source, args = {}, options = {}) {
        const key = options.context ? `${options.context}\u0004${source}` : source;
        const template = translations[key] || source;
        return Object.keys(args).reduce((result, placeholder) => (
          result.split(placeholder).join(args[placeholder])
        ), template);
      },
    },
    once() {
      return [];
    },
    drupalSettings: {
      orthodoxCalendar: {
        language,
      },
    },
  };

  vm.runInNewContext(source, context, { filename: sourcePath });
  return context.window.OrthodoxCalendarTestExports.OrthodoxCalendarWidget;
}

function createWidget(language, translations) {
  const Widget = loadWidget(language, translations);
  return new Widget(null, null);
}

test('month labels use English source strings on English pages', function () {
  const widget = createWidget('en');

  assert.equal(widget.getMonthName(0), 'January');
  assert.equal(widget.getMonthNameGenitive(6), 'July');
  assert.equal(widget.getMonthYearLabel(new Date(2026, 6, 1)), 'July 2026');
  assert.equal(widget.formatDateLabel(new Date(2026, 6, 27)), 'July 27, 2026');
  assert.equal(widget.formatJulianDate('2026-07-14'), 'July 14 O.S.');
});

test('month labels preserve Russian when translations are not yet imported', function () {
  const widget = createWidget('ru');

  assert.equal(widget.getMonthName(0), 'Январь');
  assert.equal(widget.getMonthNameGenitive(6), 'июля');
  assert.equal(widget.getMonthYearLabel(new Date(2026, 6, 1)), 'Июль 2026');
  assert.equal(widget.formatDateLabel(new Date(2026, 6, 27)), '27 июля 2026 г.');
  assert.equal(widget.formatJulianDate('2026-07-14'), '14 июля ст. ст.');
});

test('Drupal translations win over Russian fallbacks when available', function () {
  const widget = createWidget('ru', {
    January: 'Январь из Drupal.t',
    'Genitive month name\u0004January': 'января из Drupal.t',
    '@day @month O.S.': '@day @month по старому стилю',
  });

  assert.equal(widget.getMonthName(0), 'Январь из Drupal.t');
  assert.equal(widget.getMonthNameGenitive(0), 'января из Drupal.t');
  assert.equal(widget.formatJulianDate('2026-01-14'), '14 января из Drupal.t по старому стилю');
});

test('nominative month translations do not override Russian genitive fallbacks', function () {
  const widget = createWidget('ru', {
    July: 'Июль из Drupal.t',
  });

  assert.equal(widget.getMonthName(6), 'Июль из Drupal.t');
  assert.equal(widget.getMonthNameGenitive(6), 'июля');
  assert.equal(widget.formatDateLabel(new Date(2026, 6, 27)), '27 июля 2026 г.');
});
