const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

function loadWidget(language, translations = {}, overrides = {}) {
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
        today_date: '2026-12-20',
        today_url: '/wrong-day',
      },
    },
  };

  Object.assign(context, overrides);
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

test('Today ignores stale settings and uses local fields rather than UTC', () => {
  const Widget = loadWidget('ru', {}, {
    Date: class extends Date {
      constructor() {
        super(2027, 0, 1, 0, 5);
      }
    },
  });
  const widget = new Widget(null, {
    getDayUrl: (year, month, day) => [year, month, day],
  });
  assert.deepEqual(widget.getTodayUrl(), [2027, 1, 1]);
});

test('midnight updates the selected day and button without fetching data', () => {
  const states = {};
  const cells = ['2026-12-31', '2027-01-01'].map((date, index) => ({
    dataset: { date, active: index === 0 ? 'true' : undefined },
    classList: { toggle(name, value) { states[date + name] = value; } },
  }));
  const button = {
    disabled: true,
    classList: { toggle() {} },
    setAttribute(name, value) { this[name] = value; },
  };
  const widget = createWidget('ru');
  widget.container = { querySelectorAll: () => cells, querySelector: () => button };
  widget.state = {
    activeDate: new Date(2026, 11, 31),
    currentDate: new Date(2026, 11, 1),
    followToday: false,
  };
  widget.scheduleMidnight = () => {};
  widget.getTodayDate = () => new Date(2027, 0, 1);
  widget.fetchAndRender = () => assert.fail('The selected month must stay in view');
  widget.refreshToday();
  assert.equal(states['2026-12-31orthodox-calendar__day--active'], true);
  assert.equal(states['2026-12-31orthodox-calendar__day--today'], false);
  assert.equal(states['2027-01-01orthodox-calendar__day--today'], true);
  assert.equal(button.disabled, false);
  assert.equal(button['aria-disabled'], 'false');
});

test('a month following the clock advances at local New Year', () => {
  const widget = createWidget('ru');
  widget.state = { currentDate: new Date(2026, 11, 1), followToday: true };
  widget.getTodayDate = () => new Date(2027, 0, 1);
  widget.scheduleMidnight = () => {};
  let renders = 0;
  widget.fetchAndRender = () => { renders++; };
  widget.refreshToday();
  assert.equal(widget.formatIsoDate(widget.state.currentDate), '2027-01-01');
  assert.equal(renders, 1);
});

test('a failed month rollover retries on resume and stops retrying after success', async () => {
  const Widget = loadWidget('ru', {}, {
    console: { warn() {} },
    window: {},
  });
  const requests = [];
  const widget = new Widget(null, {
    async getMonth(year, month) {
      requests.push([year, month]);
      if (requests.length === 1) {
        throw new Error('Offline');
      }
      return {};
    },
  });
  widget.state = { currentDate: new Date(2026, 11, 1), followToday: true };
  widget.getTodayDate = () => new Date(2027, 0, 1);
  widget.scheduleMidnight = () => {};
  widget.updateTodayMarker = () => {};
  let status;
  widget.renderError = () => { status = 'failed'; };
  widget.render = () => { status = 'loaded'; };

  await widget.refreshToday();
  assert.equal(status, 'failed');
  const retry = widget.refreshToday();
  widget.refreshToday();
  await retry;
  assert.equal(status, 'loaded');
  await widget.refreshToday();
  assert.deepEqual(requests, [[2027, 1], [2027, 1]]);
});

for (const pathname of ['/site/ru/orthodox-calendar/', '/', '/ru', '/kalendar']) {
  test(`calendar entry at ${pathname} uses the Drupal day route at local New Year`, () => {
    const source = fs.readFileSync(path.join(__dirname, 'today-redirect.js'), 'utf8');
    const location = {
      pathname,
      search: '?view=short',
      hash: '#icons',
      replace(url) { this.destination = url; },
    };
    vm.runInNewContext(source, {
      window: { location },
      drupalSettings: {
        orthodoxCalendarToday: {
          day_url_template: '/site/ru/orthodox-calendar/__YEAR__/__MONTH__/__DAY__',
        },
      },
      Date: class extends Date {
        constructor() {
          super(2027, 0, 1, 0, 5);
        }
      },
    });
    assert.equal(location.destination, '/site/ru/orthodox-calendar/2027/01/01?view=short#icons');
  });
}
