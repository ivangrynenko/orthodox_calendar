/**
 * @file
 * Client-rendered "today" ribbon for the homepage Orthodox calendar block.
 *
 * The block markup is a permanently cacheable skeleton, so the day data has to
 * be resolved in the browser. The pure selection rules live in
 * homepage-today.helpers.js; this file loads the data and writes the same
 * final DOM the Twig template used to render, which keeps the existing ribbon
 * CSS working unchanged.
 */

(function (Drupal, once, helpers) {
  'use strict';

  /**
   * Maximum number of IDs allowed in one liturgical text request.
   */
  const BATCH_SIZE = 10;

  /**
   * English weekday names used when Intl is unavailable.
   */
  const ENGLISH_WEEKDAYS = [
    'Sunday',
    'Monday',
    'Tuesday',
    'Wednesday',
    'Thursday',
    'Friday',
    'Saturday',
  ];

  /**
   * Reads the block configuration from the skeleton element.
   *
   * @param {HTMLElement} element
   *   The ribbon element.
   *
   * @returns {object}
   *   Block settings.
   */
  function readSettings(element) {
    const data = element.dataset;

    return {
      apiBase: (data.apiBase || '').replace(/\/+$/, ''),
      lang: data.lang || 'ru',
      timezone: data.timezone || 'UTC',
      saintLinks: data.saintLinks === '1',
      dayUrlBase: (data.dayUrlBase || '').replace(/\/+$/, ''),
      iconProxyPattern: data.iconProxyPattern || '',
      origin: window.location.origin,
      text: {
        oldStyle: data.tOldStyle || '',
        more: data.tMore || '',
        fasting: data.tFasting || '',
        noFast: data.tNoFast || '',
        iconAlt: data.tIconAlt || '',
      },
    };
  }

  /**
   * Resolves today's date parts in the configured site timezone.
   *
   * @param {string} timezone
   *   IANA timezone name.
   *
   * @returns {object|null}
   *   Date parts, or null when the date cannot be resolved.
   */
  function todayParts(timezone) {
    const options = { year: 'numeric', month: '2-digit', day: '2-digit' };
    const now = new Date();
    let formatted = '';

    try {
      formatted = new Intl.DateTimeFormat(
        'en-CA',
        Object.assign({ timeZone: timezone }, options)
      ).format(now);
    }
    catch (error) {
      formatted = '';
    }

    if (!/^\d{4}-\d{2}-\d{2}$/.test(formatted)) {
      try {
        formatted = new Intl.DateTimeFormat('en-CA', options).format(now);
      }
      catch (error) {
        formatted = '';
      }
    }

    if (!/^\d{4}-\d{2}-\d{2}$/.test(formatted)) {
      return null;
    }

    return {
      date: formatted,
      year: formatted.slice(0, 4),
      month: formatted.slice(5, 7),
      day: formatted.slice(8, 10),
    };
  }

  /**
   * Fetches and decodes JSON, resolving to null on any failure.
   *
   * @param {string} url
   *   Request URL.
   *
   * @returns {Promise<object|null>}
   *   Decoded payload, or null.
   */
  function fetchJson(url) {
    return fetch(url)
      .then(function (response) {
        return response.ok ? response.json() : null;
      })
      .catch(function () {
        return null;
      });
  }

  /**
   * Loads one liturgical text endpoint for all requested saint IDs.
   *
   * @param {object} settings
   *   Block settings.
   * @param {string} endpoint
   *   API endpoint name.
   * @param {Array<string>} ids
   *   Saint IDs.
   *
   * @returns {Promise<Map>}
   *   Map of saint ID to API row. Failed requests yield missing entries.
   */
  function fetchTextsById(settings, endpoint, ids) {
    const requests = helpers.chunk(ids, BATCH_SIZE).map(function (batch) {
      return fetchJson(
        settings.apiBase + '/api/v1/' + endpoint + '?'
        + helpers.buildIdQuery(batch, settings.lang)
      );
    });

    return Promise.all(requests).then(function (payloads) {
      const rows = new Map();

      payloads.forEach(function (payload) {
        const items = helpers.toArray(helpers.isObject(payload) ? payload.data : null);
        items.forEach(function (row) {
          if (!helpers.isObject(row) || row.id === undefined || row.id === null) {
            return;
          }
          const id = String(row.id).trim();
          if (id !== '') {
            rows.set(id, row);
          }
        });
      });

      return rows;
    });
  }

  /**
   * Formats the ribbon date with a localized month name.
   *
   * @param {Date} date
   *   Local date object.
   * @param {object} parts
   *   Gregorian date parts.
   * @param {string} lang
   *   API language code.
   *
   * @returns {string}
   *   Localized date.
   */
  function formatDisplayDate(date, parts, lang) {
    try {
      const formatted = new Intl.DateTimeFormat(lang, {
        day: 'numeric',
        month: 'long',
        year: 'numeric',
      }).formatToParts(date);
      const values = {};
      formatted.forEach(function (part) {
        values[part.type] = part.value;
      });
      if (values.day && values.month && values.year) {
        return values.day + ' ' + values.month + ' ' + values.year;
      }
    }
    catch (error) {
      // Fall through to the numeric fallback.
    }

    return parts.day + '.' + parts.month + '.' + parts.year;
  }

  /**
   * Formats the weekday name in lower case.
   *
   * When Intl is unavailable, English uses the local weekday name and other
   * languages fall back to the weekday supplied by the API.
   *
   * @param {Date} date
   *   Local date object.
   * @param {string} lang
   *   API language code.
   * @param {string} apiWeekday
   *   Weekday name from the day payload.
   *
   * @returns {string}
   *   Localized weekday.
   */
  function formatWeekday(date, lang, apiWeekday) {
    let weekday = '';

    try {
      weekday = new Intl.DateTimeFormat(lang, { weekday: 'long' }).format(date);
    }
    catch (error) {
      weekday = lang === 'en' ? ENGLISH_WEEKDAYS[date.getDay()] : apiWeekday;
    }

    weekday = String(weekday || '').trim();
    if (weekday === '') {
      return '';
    }

    try {
      return weekday.toLocaleLowerCase(lang);
    }
    catch (error) {
      return weekday.toLowerCase();
    }
  }

  /**
   * Builds the saint page URL for one commemoration.
   *
   * @param {object} settings
   *   Block settings.
   * @param {object} parts
   *   Gregorian date parts.
   * @param {string} id
   *   Saint ID.
   *
   * @returns {string}
   *   Root-relative saint URL.
   */
  function buildSaintUrl(settings, parts, id) {
    return settings.dayUrlBase
      + '/' + parts.year
      + '/' + parts.month
      + '/' + parts.day
      + '/saint/' + encodeURIComponent(id);
  }

  /**
   * Adds detail links to saints that have publishable content.
   *
   * @param {object} settings
   *   Block settings.
   * @param {object} parts
   *   Gregorian date parts.
   * @param {Array} saints
   *   Saint rows from the day payload.
   *
   * @returns {Promise}
   *   Resolves once every reachable text endpoint has been checked.
   */
  function attachSaintLinks(settings, parts, saints) {
    if (!settings.saintLinks) {
      return Promise.resolve();
    }

    const ids = [];
    const seen = new Set();
    saints.forEach(function (saint) {
      const id = String(saint.id ?? '').trim();
      if (id !== '' && !seen.has(id)) {
        seen.add(id);
        ids.push(id);
      }
    });

    if (ids.length === 0) {
      return Promise.resolve();
    }

    return Promise.all([
      fetchTextsById(settings, 'hymnography', ids),
      fetchTextsById(settings, 'akathists', ids),
      fetchTextsById(settings, 'canons', ids),
    ]).then(function (maps) {
      const hymnography = maps[0];
      const akathists = maps[1];
      const canons = maps[2];

      saints.forEach(function (saint) {
        const id = String(saint.id ?? '').trim();
        if (id === '') {
          return;
        }
        const publishable = helpers.hasMeaningfulContent(hymnography.get(id))
          || helpers.hasContentRows((akathists.get(id) || {}).akathists, 'akathist')
          || helpers.hasContentRows((canons.get(id) || {}).canons, 'canon');
        if (publishable) {
          saint.details_url = buildSaintUrl(settings, parts, id);
        }
      });
    });
  }

  /**
   * Builds every value the ribbon renders.
   *
   * @param {object} settings
   *   Block settings.
   * @param {object} parts
   *   Gregorian date parts.
   * @param {object} dayData
   *   Day payload.
   * @param {Array} saints
   *   Saint rows with resolved detail URLs.
   * @param {number} saintCount
   *   Number of commemorations in the day payload.
   *
   * @returns {object}
   *   Ribbon view model.
   */
  function buildView(settings, parts, dayData, saints, saintCount) {
    const orderedSaints = helpers.orderSaintsForHomepage(saints);
    const specialItems = helpers.buildSpecialItems(dayData, saints, settings.lang);
    const featured = specialItems.length > 0
      ? specialItems[0]
      : helpers.buildPrincipalItem(specialItems, orderedSaints, settings.lang);
    const date = new Date(
      Number(parts.year),
      Number(parts.month) - 1,
      Number(parts.day),
      12
    );
    const otherCount = featured && (featured.kind || 'saint') === 'saint'
      ? saintCount - 1
      : saintCount;

    return {
      date: parts.date,
      displayDate: formatDisplayDate(date, parts, settings.lang),
      weekday: formatWeekday(date, settings.lang, String(dayData.dayOfWeek ?? '')),
      julian: helpers.formatJulianDate(dayData.julianDate),
      fasting: helpers.buildFastingDescription(dayData.fasting, settings),
      featured: featured,
      icon: helpers.buildRemoteIconItems(orderedSaints, settings),
      otherCount: otherCount,
      dayUrl: settings.dayUrlBase + '/' + parts.year + '/' + parts.month + '/' + parts.day,
    };
  }

  /**
   * Creates a labelled node, linked when a URL is available.
   *
   * @param {string} label
   *   Commemoration label.
   * @param {string} url
   *   Optional saint page URL.
   *
   * @returns {Node}
   *   Text or anchor node.
   */
  function createLabelNode(label, url) {
    if (!url) {
      return document.createTextNode(label);
    }

    const link = document.createElement('a');
    link.setAttribute('href', url);
    link.textContent = label;

    return link;
  }

  /**
   * Creates one metadata span.
   *
   * @param {string} text
   *   Metadata text.
   *
   * @returns {HTMLElement}
   *   Span element.
   */
  function createMetaSpan(text) {
    const span = document.createElement('span');
    span.textContent = text;

    return span;
  }

  /**
   * Fills the ribbon metadata row.
   *
   * @param {HTMLElement} meta
   *   Metadata container.
   * @param {object} settings
   *   Block settings.
   * @param {object} view
   *   Ribbon view model.
   */
  function renderMeta(meta, settings, view) {
    meta.textContent = '';

    if (view.julian && settings.text.oldStyle) {
      meta.appendChild(createMetaSpan(settings.text.oldStyle.replace('@date', view.julian)));
    }
    if (view.fasting) {
      meta.appendChild(createMetaSpan(view.fasting));
    }
    if (view.otherCount > 0 && settings.text.more) {
      const link = document.createElement('a');
      link.setAttribute('href', view.dayUrl);
      link.textContent = settings.text.more.replace('@count', String(view.otherCount));
      meta.appendChild(link);
    }
  }

  /**
   * Adds the ribbon icon, restoring the icon-less layout when it fails.
   *
   * @param {HTMLElement} element
   *   The ribbon element.
   * @param {object} view
   *   Ribbon view model.
   */
  function renderIcon(element, view) {
    if (!view.icon) {
      return;
    }

    const image = document.createElement('img');
    image.className = 'calendar-ribbon__icon';
    image.setAttribute('decoding', 'async');
    image.setAttribute('alt', view.icon.caption);
    image.setAttribute('src', view.icon.url);

    let node = image;
    if (view.icon.detailsUrl) {
      const link = document.createElement('a');
      link.setAttribute('href', view.icon.detailsUrl);
      link.appendChild(image);
      node = link;
    }

    image.addEventListener('error', function () {
      if (node.parentNode) {
        node.parentNode.removeChild(node);
      }
      element.classList.add('calendar-ribbon--without-icon');
    });

    element.insertBefore(node, element.firstChild);
    element.classList.remove('calendar-ribbon--without-icon');
  }

  /**
   * Writes the resolved day into the ribbon skeleton.
   *
   * @param {HTMLElement} element
   *   The ribbon element.
   * @param {object} settings
   *   Block settings.
   * @param {object} view
   *   Ribbon view model.
   */
  function render(element, settings, view) {
    const eyebrowRest = element.querySelector('[data-oc-eyebrow-rest]');
    const weekday = element.querySelector('[data-oc-weekday]');
    const time = element.querySelector('[data-oc-time]');
    const heading = element.querySelector('[data-oc-heading]');
    const meta = element.querySelector('[data-oc-meta]');
    const cta = element.querySelector('[data-oc-cta]');

    if (weekday) {
      weekday.textContent = view.weekday;
    }
    if (time) {
      time.setAttribute('datetime', view.date);
      time.textContent = view.displayDate;
    }
    if (eyebrowRest) {
      eyebrowRest.hidden = false;
    }

    if (heading && view.featured) {
      heading.textContent = '';
      heading.appendChild(createLabelNode(view.featured.label, view.featured.url));
    }
    else if (heading) {
      const headingLink = heading.querySelector('a');
      if (headingLink) {
        headingLink.setAttribute('href', view.dayUrl);
      }
    }

    if (meta) {
      renderMeta(meta, settings, view);
    }
    if (cta) {
      cta.setAttribute('href', view.dayUrl);
    }

    renderIcon(element, view);
  }

  /**
   * Loads today's calendar data and renders it into the skeleton.
   *
   * Any failure leaves the server-rendered skeleton untouched.
   *
   * @param {HTMLElement} element
   *   The ribbon element.
   */
  function loadRibbon(element) {
    const settings = readSettings(element);
    if (settings.apiBase === '') {
      return;
    }

    const parts = todayParts(settings.timezone);
    if (parts === null) {
      return;
    }

    const dayUrl = settings.apiBase
      + '/api/v1/calendar/day/' + encodeURIComponent(parts.date)
      + '?lang=' + encodeURIComponent(settings.lang);

    fetchJson(dayUrl)
      .then(function (payload) {
        const dayData = helpers.isObject(payload) && helpers.isObject(payload.data)
          ? payload.data[parts.date]
          : null;
        if (!helpers.isObject(dayData)) {
          return null;
        }

        const rows = helpers.toArray(dayData.saints);
        const saints = rows.filter(helpers.isObject);

        return attachSaintLinks(settings, parts, saints).then(function () {
          return buildView(settings, parts, dayData, saints, rows.length);
        });
      })
      .then(function (view) {
        if (view) {
          render(element, settings, view);
        }
      })
      .catch(function () {
        // Keep the static skeleton when anything goes wrong.
      });
  }

  Drupal.behaviors.orthodoxCalendarHomepageToday = {
    attach: function (context) {
      const ready = typeof window.fetch === 'function'
        && typeof helpers.orderSaintsForHomepage === 'function';
      if (!ready) {
        return;
      }

      once('orthodox-homepage-today', '[data-orthodox-today]', context).forEach(function (element) {
        loadRibbon(element);
      });
    },
  };
})(Drupal, once, window.OrthodoxCalendarHomepageHelpers || {});
