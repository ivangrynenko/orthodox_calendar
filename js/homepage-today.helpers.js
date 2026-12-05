/**
 * @file
 * Pure helpers for the homepage Orthodox calendar "today" ribbon.
 *
 * Every function here is a faithful port of the block's former PHP logic, kept
 * free of DOM and network access so it can be unit tested with node:test.
 */

(function (root, factory) {
  if (typeof module === 'object' && module.exports) {
    module.exports = factory();
    return;
  }

  root.OrthodoxCalendarHomepageHelpers = factory();
}(typeof globalThis !== 'undefined' ? globalThis : this, function () {
  'use strict';

  /**
   * Commemoration types that are treated as major feasts.
   */
  const MAJOR_TYPE_IDS = [1, 2];

  /**
   * Display type that marks an additional major commemoration.
   */
  const MAJOR_DISPLAY_TYPE_ID = 101;

  /**
   * Saint ID shape accepted by the icon proxy route.
   */
  const SAINT_ID_PATTERN = /^[A-Za-z0-9_-]+$/;

  /**
   * Icon file name shape accepted by the icon proxy route.
   */
  const ICON_FILENAME_PATTERN = /^[A-Za-z0-9_.-]+\.(jpe?g|png|webp|gif)$/i;

  /**
   * Whitespace trimmed by PHP trim(), which excludes the Unicode NBSP.
   */
  const PHP_TRIM_PATTERN = /^[ \t\n\r\0\x0B]+|[ \t\n\r\0\x0B]+$/g;

  /**
   * Detects Cyrillic characters, with a range fallback for old engines.
   */
  const CYRILLIC_PATTERN = (function () {
    try {
      return new RegExp('\\p{Script=Cyrillic}', 'u');
    }
    catch (error) {
      return /[\u0400-\u04FF]/;
    }
  })();

  /**
   * Checks whether a value is a plain object or array from the API.
   *
   * @param {*} value
   *   Any decoded API value.
   *
   * @returns {boolean}
   *   True when the value can carry API properties.
   */
  function isObject(value) {
    return Boolean(value) && typeof value === 'object';
  }

  /**
   * Normalizes an API collection into an array of rows.
   *
   * The API returns either lists or maps keyed by identifier, and PHP decoded
   * both shapes into arrays.
   *
   * @param {*} value
   *   Collection candidate.
   *
   * @returns {Array}
   *   Collection rows.
   */
  function toArray(value) {
    if (Array.isArray(value)) {
      return value;
    }

    return isObject(value) ? Object.values(value) : [];
  }

  /**
   * Reads a numeric API field, falling back when it is not a number.
   *
   * @param {*} value
   *   Raw field value.
   * @param {number} fallback
   *   Value used when the field is not numeric.
   *
   * @returns {number}
   *   Integer field value.
   */
  function numericValue(value, fallback) {
    if (value === null || value === undefined || value === '' || typeof value === 'boolean') {
      return fallback;
    }

    const number = Number(value);

    return Number.isFinite(number) ? Math.trunc(number) : fallback;
  }

  /**
   * Returns the text content of an API HTML string.
   *
   * The HTML is parsed in an inert document, so no markup is ever attached to
   * the page and no remote resource is requested. Trimming matches PHP trim(),
   * which keeps a non-breaking space as content.
   *
   * @param {*} value
   *   HTML string candidate.
   *
   * @returns {string}
   *   Trimmed text content.
   */
  function stripTags(value) {
    const html = value === null || value === undefined ? '' : String(value);

    if (html === '') {
      return '';
    }

    const parser = typeof globalThis !== 'undefined' ? globalThis.DOMParser : undefined;
    if (typeof parser !== 'function') {
      return html.replace(/<[^>]*>/g, '').replace(PHP_TRIM_PATTERN, '');
    }

    try {
      const parsed = new parser().parseFromString(html, 'text/html');

      return (parsed.body.textContent || '').replace(PHP_TRIM_PATTERN, '');
    }
    catch (error) {
      return html.replace(/<[^>]*>/g, '').replace(PHP_TRIM_PATTERN, '');
    }
  }

  /**
   * Checks whether one hagiography variant or variant list has content.
   *
   * @param {*} variant
   *   Hagiography variant.
   *
   * @returns {boolean}
   *   True when the variant carries texts.
   */
  function hagiographyVariantHasContent(variant) {
    if (!isObject(variant)) {
      return false;
    }

    if (Object.prototype.hasOwnProperty.call(variant, 'texts')) {
      return Array.isArray(variant.texts)
        ? variant.texts.length > 0
        : Boolean(variant.texts);
    }

    return Object.values(variant).some(hagiographyVariantHasContent);
  }

  /**
   * Returns true when hymnography or hagiography has publishable content.
   *
   * @param {*} item
   *   Hymnography API row.
   *
   * @returns {boolean}
   *   True when the saint page would have content.
   */
  function hasMeaningfulContent(item) {
    if (!isObject(item) || item.found === false) {
      return false;
    }

    const hasHymnography = ['troparia', 'kontakia', 'prayers', 'magnifications'].some(
      function (key) {
        return toArray(item[key]).length > 0;
      }
    );
    if (hasHymnography) {
      return true;
    }

    if (!isObject(item.hagiography)) {
      return false;
    }

    return hagiographyVariantHasContent(item.hagiography.short)
      || hagiographyVariantHasContent(item.hagiography.full);
  }

  /**
   * Checks whether a list contains at least one HTML row.
   *
   * @param {*} items
   *   Row collection.
   *
   * @returns {boolean}
   *   True when at least one row has text.
   */
  function hasHtmlRows(items) {
    return toArray(items).some(function (item) {
      return stripTags(isObject(item) ? item.html : item) !== '';
    });
  }

  /**
   * Checks whether one text row has displayable body content.
   *
   * @param {*} text
   *   Akathist or canon row.
   * @param {string} textType
   *   Either "akathist" or "canon".
   *
   * @returns {boolean}
   *   True when the row has body content.
   */
  function hasContent(text, textType) {
    if (!isObject(text)) {
      return false;
    }

    if (textType === 'akathist') {
      return hasHtmlRows(text.sections)
        || hasHtmlRows(text.prayers)
        || stripTags(text.repeatEnding) !== '';
    }

    if (textType === 'canon') {
      const hasOdeContent = toArray(text.odes).some(function (ode) {
        return isObject(ode) && hasHtmlRows(ode.items);
      });

      return hasOdeContent || hasHtmlRows(text.prayers);
    }

    return false;
  }

  /**
   * Checks whether a text collection has at least one displayable row.
   *
   * @param {*} texts
   *   Akathist or canon collection.
   * @param {string} textType
   *   Either "akathist" or "canon".
   *
   * @returns {boolean}
   *   True when at least one row has content.
   */
  function hasContentRows(texts, textType) {
    return toArray(texts).some(function (text) {
      return hasContent(text, textType);
    });
  }

  /**
   * Checks whether an API label is suitable for the requested language.
   *
   * The calendar API can return Russian names for English requests when a
   * translation is missing. Those labels are skipped in English.
   *
   * @param {string} label
   *   API label.
   * @param {string} lang
   *   API language code.
   *
   * @returns {boolean}
   *   True when the label can be displayed.
   */
  function isLabelAvailable(label, lang) {
    if (!label) {
      return false;
    }

    return lang !== 'en' || !CYRILLIC_PATTERN.test(label);
  }

  /**
   * Orders saint rows for the compact homepage presentation.
   *
   * Special-day types keep precedence. Within one type, the row with the
   * richest icon set is the most useful principal item. API order breaks ties.
   *
   * @param {Array} saints
   *   Saint rows.
   *
   * @returns {Array}
   *   Ordered rows.
   */
  function orderSaintsForHomepage(saints) {
    return toArray(saints)
      .map(function (saint, index) {
        return { index: index, saint: saint };
      })
      .sort(function (left, right) {
        const leftType = numericValue(isObject(left.saint) ? left.saint.typeId : null, Infinity);
        const rightType = numericValue(isObject(right.saint) ? right.saint.typeId : null, Infinity);
        if (leftType !== rightType) {
          return leftType < rightType ? -1 : 1;
        }

        const leftIcons = toArray(isObject(left.saint) ? left.saint.icons : null).length;
        const rightIcons = toArray(isObject(right.saint) ? right.saint.icons : null).length;
        if (leftIcons !== rightIcons) {
          return rightIcons - leftIcons;
        }

        return left.index - right.index;
      })
      .map(function (row) {
        return row.saint;
      });
  }

  /**
   * Builds the banner items for special days and major commemorations.
   *
   * @param {object} dayData
   *   Day payload.
   * @param {Array} saints
   *   Saint rows with resolved detail URLs.
   * @param {string} lang
   *   API language code.
   *
   * @returns {Array<object>}
   *   Special event and major commemoration rows.
   */
  function buildSpecialItems(dayData, saints, lang) {
    const items = [];

    toArray(isObject(dayData) ? dayData.events : null).forEach(function (event) {
      if (!isObject(event)) {
        return;
      }
      const label = String(event.label ?? event.name ?? '').trim();
      if (isLabelAvailable(label, lang)) {
        items.push({
          label: label,
          kind: String(event.kind ?? 'event'),
        });
      }
    });

    toArray(saints).forEach(function (saint) {
      if (!isObject(saint)) {
        return;
      }
      const typeId = numericValue(saint.typeId, 0);
      const displayTypeId = numericValue(saint.displayTypeId, 0);
      if (MAJOR_TYPE_IDS.indexOf(typeId) === -1 && displayTypeId !== MAJOR_DISPLAY_TYPE_ID) {
        return;
      }
      const label = String(saint.name ?? '').trim();
      if (isLabelAvailable(label, lang)) {
        items.push({
          label: label,
          kind: 'saint',
          url: saint.details_url || '',
        });
      }
    });

    return items;
  }

  /**
   * Selects one ordinary-day commemoration for the compact ribbon.
   *
   * @param {Array} specialItems
   *   Major commemorations already displayed in the banner.
   * @param {Array} orderedSaints
   *   Saint rows in homepage order.
   * @param {string} lang
   *   API language code.
   *
   * @returns {object|null}
   *   One linked commemoration, or null when no label is available.
   */
  function buildPrincipalItem(specialItems, orderedSaints, lang) {
    if (toArray(specialItems).length > 0) {
      return null;
    }

    let principal = null;
    toArray(orderedSaints).some(function (saint) {
      if (!isObject(saint)) {
        return false;
      }
      const label = String(saint.name ?? '').trim();
      if (!isLabelAvailable(label, lang)) {
        return false;
      }
      principal = {
        label: label,
        url: saint.details_url || '',
      };

      return true;
    });

    return principal;
  }

  /**
   * Returns the path component of an icon URL.
   *
   * @param {string} value
   *   Absolute or relative URL.
   * @param {string} origin
   *   Page origin used to resolve relative URLs.
   *
   * @returns {string}
   *   URL path.
   */
  function urlPathname(value, origin) {
    if (value === '') {
      return '';
    }

    try {
      return new URL(value, origin || 'https://localhost').pathname;
    }
    catch (error) {
      return value;
    }
  }

  /**
   * Builds a same-origin proxy URL for an API icon.
   *
   * @param {object} icon
   *   Icon metadata.
   * @param {string} saintId
   *   Calendar source ID.
   * @param {string} pattern
   *   Icon proxy URL template with OCSID and OCFID placeholders.
   * @param {string} origin
   *   Page origin used to resolve relative icon URLs.
   *
   * @returns {string}
   *   Proxy URL, or an empty string when the icon is unusable.
   */
  function buildIconProxyUrl(icon, saintId, pattern, origin) {
    if (!pattern || !SAINT_ID_PATTERN.test(saintId)) {
      return '';
    }

    let path = String((isObject(icon) ? icon.path : '') ?? '').trim();
    if (path === '') {
      const raw = isObject(icon) ? (icon.url ?? icon.icon_url ?? '') : '';
      path = urlPathname(String(raw).trim(), origin);
    }

    const filename = path.split('/').pop() || '';
    if (!ICON_FILENAME_PATTERN.test(filename)) {
      return '';
    }

    const extension = filename.slice(filename.lastIndexOf('.') + 1).toLowerCase();
    const fileId = filename.slice(0, filename.length - extension.length - 1);
    if (fileId === '') {
      return '';
    }

    // One pass, so an ID that literally contains the other placeholder cannot
    // be rewritten twice.
    return pattern
      .replace(/OCSID|OCFID/g, function (placeholder) {
        return placeholder === 'OCSID'
          ? encodeURIComponent(saintId)
          : encodeURIComponent(fileId);
      })
      .replace(/\/png$/, '/' + extension);
  }

  /**
   * Builds the single ribbon icon from icons already present in day data.
   *
   * @param {Array} orderedSaints
   *   Saint rows in homepage order.
   * @param {object} settings
   *   Block settings with lang, iconProxyPattern, origin, and text.
   *
   * @returns {object|null}
   *   Icon item, or null when no usable icon exists.
   */
  function buildRemoteIconItems(orderedSaints, settings) {
    const rows = toArray(orderedSaints);
    const items = [];
    const seen = new Set();
    const hasMajorCommemoration = rows.some(function (saint) {
      return isObject(saint)
        && MAJOR_TYPE_IDS.indexOf(numericValue(saint.typeId, 0)) !== -1;
    });

    rows.forEach(function (saint) {
      if (!isObject(saint)) {
        return;
      }
      const typeId = numericValue(saint.typeId, 0);
      if (hasMajorCommemoration && MAJOR_TYPE_IDS.indexOf(typeId) === -1) {
        return;
      }

      let icons = toArray(saint.icons);
      if (!hasMajorCommemoration) {
        icons = icons.slice(0, 1);
      }

      icons.forEach(function (icon) {
        if (!isObject(icon)) {
          return;
        }
        const url = buildIconProxyUrl(
          icon,
          String(saint.id ?? ''),
          settings.iconProxyPattern,
          settings.origin
        );
        if (url === '' || seen.has(url)) {
          return;
        }
        seen.add(url);

        const label = String(saint.name ?? '').trim();
        const hasLocalizedLabel = isLabelAvailable(label, settings.lang);
        items.push({
          url: url,
          caption: hasLocalizedLabel ? label : (settings.text || {}).iconAlt || '',
          detailsUrl: hasLocalizedLabel ? (saint.details_url || '') : '',
        });
      });
    });

    // The homepage is a compact summary ribbon. The complete, interactive icon
    // carousel remains on the calendar day page.
    return items.length > 0 ? items[0] : null;
  }

  /**
   * Uses a localized fallback when English fasting text is unavailable.
   *
   * @param {*} fasting
   *   Fasting payload.
   * @param {object} settings
   *   Block settings with lang and text.
   *
   * @returns {string}
   *   Fasting description.
   */
  function buildFastingDescription(fasting, settings) {
    if (!isObject(fasting)) {
      return '';
    }

    const text = settings.text || {};
    const description = String(fasting.description ?? '').trim();
    if (isLabelAvailable(description, settings.lang)) {
      return description;
    }
    if (description === '' || settings.lang !== 'en') {
      return description;
    }

    return fasting.isFasting || fasting.is_fasting
      ? text.fasting || ''
      : text.noFast || '';
  }

  /**
   * Converts an API Julian date into the displayed old style date.
   *
   * @param {*} value
   *   Julian date in YYYY-MM-DD format.
   *
   * @returns {string}
   *   Date in DD.MM.YYYY format, or an empty string.
   */
  function formatJulianDate(value) {
    const match = /^(\d{4})-(\d{2})-(\d{2})/.exec(String(value ?? '').trim());

    return match ? match[3] + '.' + match[2] + '.' + match[1] : '';
  }

  /**
   * Splits IDs into request batches the API accepts.
   *
   * @param {Array} items
   *   Items to split.
   * @param {number} size
   *   Maximum batch size.
   *
   * @returns {Array<Array>}
   *   Batches.
   */
  function chunk(items, size) {
    const rows = toArray(items);
    const batches = [];

    for (let index = 0; index < rows.length; index += size) {
      batches.push(rows.slice(index, index + size));
    }

    return batches;
  }

  /**
   * Builds a liturgical text query string with repeated ID arguments.
   *
   * @param {Array<string>} ids
   *   Saint IDs.
   * @param {string} lang
   *   API language code.
   *
   * @returns {string}
   *   Query string.
   */
  function buildIdQuery(ids, lang) {
    const parts = ['lang=' + encodeURIComponent(lang)];

    toArray(ids).forEach(function (id) {
      parts.push('id=' + encodeURIComponent(id));
    });

    return parts.join('&');
  }

  return {
    buildFastingDescription: buildFastingDescription,
    buildIconProxyUrl: buildIconProxyUrl,
    buildIdQuery: buildIdQuery,
    buildPrincipalItem: buildPrincipalItem,
    buildRemoteIconItems: buildRemoteIconItems,
    buildSpecialItems: buildSpecialItems,
    chunk: chunk,
    formatJulianDate: formatJulianDate,
    hagiographyVariantHasContent: hagiographyVariantHasContent,
    hasContent: hasContent,
    hasContentRows: hasContentRows,
    hasHtmlRows: hasHtmlRows,
    hasMeaningfulContent: hasMeaningfulContent,
    isLabelAvailable: isLabelAvailable,
    isObject: isObject,
    numericValue: numericValue,
    orderSaintsForHomepage: orderSaintsForHomepage,
    stripTags: stripTags,
    toArray: toArray,
  };
}));
