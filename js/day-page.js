/**
 * @file
 * Motion effect for the golden feast panel on Orthodox calendar day pages.
 */

(function (Drupal, once, drupalSettings) {
  'use strict';

  const PANEL_SELECTOR = '.orthodox-calendar-day-feast-panel';
  const SAINT_PAGE_SELECTOR = '.orthodox-calendar-saint-page';
  const LITURGICAL_TEXT_SELECTOR = '.orthodox-calendar-liturgical-text';
  const LITURGICAL_LANGUAGE_SWITCHER_SELECTOR = '.js-orthodox-liturgical-language-switcher';
  const LITURGICAL_LANGUAGE_BUTTON_SELECTOR = '.js-orthodox-liturgical-language-button';
  const LITURGICAL_LANGUAGE_PANEL_SELECTOR = '.js-orthodox-liturgical-language-panel';
  const LITURGICAL_LANGUAGE_TITLE_SELECTOR = '.js-orthodox-liturgical-language-title';
  const LITURGICAL_LANGUAGE_LABEL_SELECTOR = '.js-orthodox-liturgical-language-label';
  const LITURGICAL_LANGUAGE_TONE_SELECTOR = '.js-orthodox-liturgical-language-tone';
  const LITURGICAL_LANGUAGE_META_SELECTOR = '.js-orthodox-liturgical-language-meta';
  const LITURGICAL_FONT_SIZE_SWITCHER_SELECTOR = '.js-orthodox-liturgical-font-size-switcher';
  const LITURGICAL_FONT_SIZE_BUTTON_SELECTOR = '.js-orthodox-liturgical-font-size-button';
  const TRANSLATION_BTN_SELECTOR = '.js-orthodox-calendar-translation-btn';
  const TRANSLATION_BLOCK_SELECTOR = '.js-orthodox-calendar-translation';
  const DAY_PAGE_HEADER_SELECTOR = '#orthodox-calendar-day-header';
  // Block DOM IDs include the active theme machine name. Target the Drupal
  // block plugin class so the day-page sidebar works in both CDR and RosPC.
  const MONTH_SIDEBAR_SELECTOR = '.orthodox-calendar-page__month';
  const SIDEBAR_BLOCK_SELECTOR = '.block-orthodox-calendar-block';
  const GALLERY_SELECTOR = '.js-orthodox-icon-gallery';
  const GALLERY_TRACK_SELECTOR = '.js-orthodox-icon-gallery-track';
  const GALLERY_CARD_SELECTOR = '.js-orthodox-icon-card';
  const THEOTOKOS_GALLERY_CARD_SELECTOR = GALLERY_CARD_SELECTOR + '[data-gallery="day-theotokos"]';
  const GALLERY_CAPTION_SELECTOR = '.icon-card__caption';
  const GALLERY_ARROW_LEFT_SELECTOR = '.js-orthodox-icon-gallery-arrow-left';
  const GALLERY_ARROW_RIGHT_SELECTOR = '.js-orthodox-icon-gallery-arrow-right';
  const ICON_TOOLTIP_SELECTOR = '.js-orthodox-icon-tooltip';
  const ICON_TOOLTIP_CONTENT_SELECTOR = '.icon-tooltip__content';
  const VIEWER_SELECTOR = '.js-orthodox-icon-viewer';
  const VIEWER_CLOSE_SELECTOR = '.js-orthodox-icon-viewer-close';
  const VIEWER_BACKDROP_SELECTOR = '.js-orthodox-icon-viewer-backdrop';
  const VIEWER_VIEWPORT_SELECTOR = '.js-orthodox-icon-viewer-viewport';
  const VIEWER_TRACK_SELECTOR = '.js-orthodox-icon-viewer-track';
  const VIEWER_IMAGE_SELECTOR = '.js-orthodox-icon-viewer-image';
  const VIEWER_PREV_IMAGE_SELECTOR = '.js-orthodox-icon-viewer-prev-image';
  const VIEWER_NEXT_IMAGE_SELECTOR = '.js-orthodox-icon-viewer-next-image';
  const VIEWER_CURRENT_SLIDE_SELECTOR = '.js-orthodox-icon-viewer-slide-current';
  const VIEWER_PREV_SLIDE_SELECTOR = '.js-orthodox-icon-viewer-slide-prev';
  const VIEWER_NEXT_SLIDE_SELECTOR = '.js-orthodox-icon-viewer-slide-next';
  const VIEWER_TITLE_SELECTOR = '.js-orthodox-icon-viewer-title';
  const VIEWER_COUNTER_SELECTOR = '.js-orthodox-icon-viewer-counter';
  const VIEWER_PREV_SELECTOR = '.js-orthodox-icon-viewer-prev';
  const VIEWER_NEXT_SELECTOR = '.js-orthodox-icon-viewer-next';
  const STICKY_LAYOUT_CLASS = 'orthodox-calendar-day-has-sticky-sidebar';
  const STICKY_LAYOUT_ROW_CLASS = 'orthodox-calendar-day-sticky-layout';
  const MAX_SHIFT_PERCENT = 15;
  const SAINT_CAROUSEL_SETTINGS_KEY = 'orthodoxCalendarSaintCarousel';
  const SAINT_CAROUSEL_VIEWPORT_CLASS = 'js-orthodox-calendar-saint-carousel';
  const SAINT_CAROUSEL_STAGE_CLASS = 'js-orthodox-calendar-saint-carousel-stage';
  const SAINT_CAROUSEL_SLIDE_CLASS = 'js-orthodox-calendar-saint-carousel-slide';
  const SAINT_CAROUSEL_SLIDE_PREV_CLASS = 'orthodox-calendar-saint-carousel__slide--prev';
  const SAINT_CAROUSEL_SLIDE_CURRENT_CLASS = 'orthodox-calendar-saint-carousel__slide--current';
  const SAINT_CAROUSEL_SLIDE_NEXT_CLASS = 'orthodox-calendar-saint-carousel__slide--next';
  const SAINT_NAV_BUTTON_SELECTOR = '.orthodox-calendar-saint-page__saint-nav-btn';
  const SAINT_INTERACTIVE_IGNORE_SELECTOR = [
    GALLERY_SELECTOR,
    VIEWER_SELECTOR,
    'a',
    'button',
    'summary',
    'input',
    'select',
    'textarea',
    '[contenteditable="true"]',
    '.js-orthodox-calendar-translation-btn',
  ].join(', ');
  const SAINT_DRAG_LOCK_THRESHOLD = 18;
  const SAINT_DRAG_RATIO = 1.35;
  const SAINT_DRAG_COMMIT_RATIO = 0.22;
  const SAINT_SWIPE_VELOCITY = 0.35;
  const SAINT_EDGE_RESISTANCE = 0.35;
  const SAINT_TRANSITION_MS = 300;
  const SHINE_FACTOR = 0.6;
  const EASE_FACTOR = 0.16;
  const STOP_DELTA = 0.02;
  const VIEWER_TRANSITION_MS = 300;
  const ICON_TOOLTIP_OFFSET = 12;
  const TOUCH_TOOLTIP_RESET_MS = 800;
  const VIEWER_SWIPE_THRESHOLD = 40;
  const VIEWER_DRAG_THRESHOLD_RATIO = 0.18;
  const VIEWER_SWIPE_VELOCITY = 0.35;
  const VIEWER_EDGE_RESISTANCE = 0.35;
  const VIEWER_TRACK_BASE = '-33.333333%';
  const VIEWER_TRACK_PREV = '0%';
  const VIEWER_TRACK_NEXT = '-66.666667%';
  const VIEWER_TRACK_EASING = 'cubic-bezier(0.22, 1, 0.36, 1)';
  const VIEWER_LOAD_ERROR_LABEL = Drupal.t('Не удалось загрузить изображение');
  const VIEWER_MAX_ZOOM = 4;
  const VIEWER_MIN_ZOOM = 1;
  const VIEWER_ZOOM_EPSILON = 0.01;
  let activeViewerState = null;
  let activeIconTooltipState = null;
  let viewerSequence = 0;
  let viewerViewportListenersBound = false;
  const viewerImageLoadCache = new Map();
  const viewerCloseTimers = new WeakMap();
  const {
    clampViewerPan = function (scale, x, y) {
      return { x: x, y: y };
    },
    getPinchZoomTransform = function (state) {
      return {
        x: state?.pinchStartX || 0,
        y: state?.pinchStartY || 0,
      };
    },
    getTouchDistance = function (pointA, pointB) {
      if (!pointA || !pointB) {
        return 0;
      }

      return Math.hypot(pointB.clientX - pointA.clientX, pointB.clientY - pointA.clientY);
    },
    getTouchMidpointOffset = function () {
      return { x: 0, y: 0 };
    },
    getViewerDeviceFixedStyles = function () {
      return null;
    },
    UNSAFE_SAINT_MARKUP_SELECTOR = 'script, iframe, object, embed, base, meta[http-equiv="refresh"]',
    isUnsafeUrl = function (value) {
      if (typeof value !== 'string' || value.trim() === '') {
        return false;
      }

      try {
        return ['javascript:', 'data:', 'vbscript:']
          .includes(new URL(value, window.location.origin).protocol.toLowerCase());
      }
      catch (error) {
        return true;
      }
    },
    shouldRemoveSaintMarkupAttribute = function (name, value) {
      const normalised = String(name || '').toLowerCase();

      if (normalised.startsWith('on') || normalised === 'srcdoc') {
        return true;
      }

      return ['href', 'src', 'xlink:href', 'action', 'formaction']
        .includes(normalised) && isUnsafeUrl(value, window.location.origin);
    },
    shouldBindSaintCarousel = function (page) {
      return Boolean(page && !page.orthodoxCalendarSaintCarousel);
    },
  } = window.OrthodoxCalendarDayPageHelpers || {};
  const viewerZoomState = new WeakMap();

  /**
   * Restricts a number to the provided range.
   *
   * @param {number} value
   *   Value to clamp.
   * @param {number} min
   *   Minimum allowed value.
   * @param {number} max
   *   Maximum allowed value.
   *
   * @returns {number}
   *   Clamped value.
   */
  function clamp(value, min, max) {
    return Math.min(Math.max(value, min), max);
  }

  /**
   * Applies current gold shift values to CSS custom properties.
   *
   * @param {HTMLElement} panel
   *   Target feast panel element.
   * @param {number} x
   *   Horizontal shift in percent.
   * @param {number} y
   *   Vertical shift in percent.
   */
  function applyShift(panel, x, y) {
    panel.style.setProperty('--orthodox-day-gold-shift-x', `${x.toFixed(2)}%`);
    panel.style.setProperty('--orthodox-day-gold-shift-y', `${y.toFixed(2)}%`);
    panel.style.setProperty('--orthodox-day-gold-shine-shift-x', `${(x * SHINE_FACTOR).toFixed(2)}%`);
    panel.style.setProperty('--orthodox-day-gold-shine-shift-y', `${(y * SHINE_FACTOR).toFixed(2)}%`);
  }

  /**
   * Creates pointer-driven motion handling for one feast panel.
   *
   * @param {HTMLElement} panel
   *   Target feast panel element.
   */
  function bindPanelMotion(panel) {
    let frameId = 0;
    let currentX = 0;
    let currentY = 0;
    let targetX = 0;
    let targetY = 0;

    const animate = function () {
      frameId = 0;
      currentX += (targetX - currentX) * EASE_FACTOR;
      currentY += (targetY - currentY) * EASE_FACTOR;
      applyShift(panel, currentX, currentY);

      const isSettled = Math.abs(targetX - currentX) < STOP_DELTA
        && Math.abs(targetY - currentY) < STOP_DELTA;

      if (!isSettled) {
        frameId = window.requestAnimationFrame(animate);
      }
    };

    const requestAnimation = function () {
      if (!frameId) {
        frameId = window.requestAnimationFrame(animate);
      }
    };

    const onPointerMove = function (event) {
      if (event.pointerType === 'touch') {
        return;
      }

      const rect = panel.getBoundingClientRect();
      if (!rect.width || !rect.height) {
        return;
      }

      const normalizedX = ((event.clientX - rect.left) / rect.width - 0.5) * 2;
      const normalizedY = ((event.clientY - rect.top) / rect.height - 0.5) * 2;
      targetX = clamp(normalizedX, -1, 1) * MAX_SHIFT_PERCENT;
      targetY = clamp(normalizedY, -1, 1) * MAX_SHIFT_PERCENT;
      requestAnimation();
    };

    panel.addEventListener('pointermove', onPointerMove);
    panel.addEventListener('pointerenter', onPointerMove);
    // Keep last visual position after pointer leaves the panel.
    // New movement updates targetX/targetY on next pointerenter/pointermove.
  }

  /**
   * Wires per-entry translation toggle for a single "Показать перевод" button.
   *
   * The button must have a sibling `.js-orthodox-calendar-translation` element
   * that is toggled on each click. Button text switches between data-show-label
   * and data-hide-label attributes.
   *
   * @param {HTMLButtonElement} button
   *   Per-entry translation toggle button.
   */
  function bindEntryTranslationToggle(button) {
    // Find the nearest following sibling that is a translation block.
    var block = button.nextElementSibling;
    while (block && !block.matches(TRANSLATION_BLOCK_SELECTOR)) {
      block = block.nextElementSibling;
    }

    if (!block) {
      button.hidden = true;
      return;
    }

    var showLabel = button.getAttribute('data-show-label') || Drupal.t('Показать перевод');
    var hideLabel = button.getAttribute('data-hide-label') || Drupal.t('Спрятать перевод');
    var isVisible = false;

    var updateState = function () {
      button.textContent = isVisible ? hideLabel : showLabel;
      button.setAttribute('aria-pressed', isVisible ? 'true' : 'false');
      block.hidden = !isVisible;
    };

    updateState();
    button.addEventListener('click', function () {
      isVisible = !isVisible;
      updateState();
    });
  }

  /**
   * Binds the no-reload language switcher on akathist and canon pages.
   *
   * @param {HTMLElement} switcher
   *   Language switcher element.
   */
  function bindLiturgicalLanguageSwitcher(switcher) {
    const page = switcher.closest(LITURGICAL_TEXT_SELECTOR);
    if (!page) {
      return;
    }

    const buttons = Array.prototype.slice.call(switcher.querySelectorAll(LITURGICAL_LANGUAGE_BUTTON_SELECTOR));
    const panels = Array.prototype.slice.call(page.querySelectorAll(LITURGICAL_LANGUAGE_PANEL_SELECTOR));
    const title = page.querySelector(LITURGICAL_LANGUAGE_TITLE_SELECTOR);
    const label = page.querySelector(LITURGICAL_LANGUAGE_LABEL_SELECTOR);
    const tone = page.querySelector(LITURGICAL_LANGUAGE_TONE_SELECTOR);
    const meta = page.querySelector(LITURGICAL_LANGUAGE_META_SELECTOR);
    let documentTitleText = title ? title.textContent.trim() : '';

    const updateLanguageQuery = function (language) {
      if (!window.history || typeof window.history.replaceState !== 'function') {
        return;
      }

      const url = new URL(window.location.href);
      url.searchParams.delete('language');
      if (language && language !== 'ru') {
        url.searchParams.set('lang', language);
      }
      else {
        url.searchParams.delete('lang');
      }

      window.history.replaceState(window.history.state, '', url.toString());
    };

    const setLanguage = function (language, updateUrl) {
      const activePanel = panels.find(function (panel) {
        return panel.getAttribute('data-language') === language;
      });

      if (!activePanel) {
        return;
      }

      const htmlLang = activePanel.getAttribute('lang') || language;
      const nextTitle = activePanel.getAttribute('data-title') || '';
      const nextLabel = activePanel.getAttribute('data-label') || '';
      const nextTone = activePanel.getAttribute('data-tone-label') || '';

      panels.forEach(function (panel) {
        panel.hidden = panel !== activePanel;
      });

      buttons.forEach(function (button) {
        const isActive = button.getAttribute('data-language') === language;
        button.classList.toggle('is-active', isActive);
        button.setAttribute('aria-pressed', isActive ? 'true' : 'false');
      });

      page.setAttribute('lang', htmlLang);
      page.setAttribute('data-orthodox-liturgical-active-language', language);

      if (title && nextTitle) {
        title.textContent = nextTitle;
        title.setAttribute('lang', htmlLang);
      }

      if (label && nextLabel) {
        label.textContent = nextLabel;
      }

      if (tone) {
        tone.textContent = nextTone;
        tone.hidden = nextTone === '';
      }

      if (meta) {
        meta.setAttribute('content', language);
      }

      if (updateUrl) {
        updateLanguageQuery(language);
      }

      if (documentTitleText && nextTitle && document.title.indexOf(documentTitleText) !== -1) {
        document.title = document.title.replace(documentTitleText, nextTitle);
      }
      documentTitleText = nextTitle || documentTitleText;
    };

    buttons.forEach(function (button) {
      button.addEventListener('click', function () {
        setLanguage(button.getAttribute('data-language') || '', true);
      });
    });
  }

  /**
   * Binds the no-reload font-size switcher on akathist and canon pages.
   *
   * @param {HTMLElement} switcher
   *   Font-size switcher element.
   */
  function bindLiturgicalFontSizeSwitcher(switcher) {
    const page = switcher.closest(LITURGICAL_TEXT_SELECTOR);
    if (!page) {
      return;
    }

    const buttons = Array.prototype.slice.call(switcher.querySelectorAll(LITURGICAL_FONT_SIZE_BUTTON_SELECTOR));
    const allowedFontSizes = ['1', '2', '3'];

    const getRequestedFontSize = function () {
      const url = new URL(window.location.href);
      const queryKeys = ['font_size', 'font-size', 'font', 'size'];
      let requestedFontSize = page.getAttribute('data-orthodox-liturgical-font-size') || '1';

      queryKeys.some(function (queryKey) {
        const value = url.searchParams.get(queryKey);
        if (allowedFontSizes.includes(value)) {
          requestedFontSize = value;
          return true;
        }

        return false;
      });

      return requestedFontSize;
    };

    const updateFontSizeQuery = function (fontSize) {
      if (!window.history || typeof window.history.replaceState !== 'function') {
        return;
      }

      const url = new URL(window.location.href);
      ['font_size', 'font-size', 'font', 'size'].forEach(function (queryKey) {
        url.searchParams.delete(queryKey);
      });

      if (fontSize && fontSize !== '1') {
        url.searchParams.set('font_size', fontSize);
      }

      window.history.replaceState(window.history.state, '', url.toString());
    };

    const setFontSize = function (fontSize, updateUrl) {
      if (!allowedFontSizes.includes(fontSize)) {
        fontSize = '1';
      }

      page.setAttribute('data-orthodox-liturgical-font-size', fontSize);
      buttons.forEach(function (button) {
        const isActive = button.getAttribute('data-font-size') === fontSize;
        button.classList.toggle('is-active', isActive);
        button.setAttribute('aria-pressed', isActive ? 'true' : 'false');
      });

      if (updateUrl) {
        updateFontSizeQuery(fontSize);
      }
    };

    buttons.forEach(function (button) {
      button.addEventListener('click', function () {
        setFontSize(button.getAttribute('data-font-size') || '1', true);
      });
    });

    setFontSize(getRequestedFontSize(), false);
  }

  /**
   * Returns the configured saint carousel settings.
   *
   * @returns {Object|null}
   *   Carousel settings or null when unavailable.
   */
  function getSaintCarouselSettings() {
    return drupalSettings && drupalSettings[SAINT_CAROUSEL_SETTINGS_KEY]
      ? drupalSettings[SAINT_CAROUSEL_SETTINGS_KEY]
      : null;
  }

  /**
   * Extracts the pathname from a URL-like string.
   *
   * @param {string} url
   *   URL or path.
   *
   * @returns {string}
   *   Normalized pathname.
   */
  function getPathname(url) {
    try {
      return new URL(url, window.location.origin).pathname;
    }
    catch (error) {
      return url;
    }
  }

  /**
   * Removes scriptable markup from server-rendered saint fragments.
   *
   * Attribute and URL safety decisions are delegated to the pure helpers in
   * day-page.helpers.js so they can be unit tested without a DOM.
   *
   * @param {ParentNode} root
   *   Parsed document or fragment root.
   */
  function sanitizeSaintPageMarkup(root) {
    root.querySelectorAll(UNSAFE_SAINT_MARKUP_SELECTOR).forEach(function (element) {
      element.remove();
    });

    root.querySelectorAll('*').forEach(function (element) {
      Array.prototype.slice.call(element.attributes).forEach(function (attribute) {
        if (shouldRemoveSaintMarkupAttribute(attribute.name, attribute.value)) {
          element.removeAttribute(attribute.name);
        }
      });
    });
  }

  /**
   * Creates a saint page element from rendered HTML.
   *
   * @param {string} html
   *   Rendered saint page HTML fragment.
   *
   * @returns {HTMLElement|null}
   *   Parsed saint page element or null.
   */
  function createSaintPageFromHtml(html) {
    const parser = new DOMParser();
    const documentFragment = parser.parseFromString(String(html || '').trim(), 'text/html');
    sanitizeSaintPageMarkup(documentFragment);
    const page = documentFragment.querySelector(SAINT_PAGE_SELECTOR);

    return page ? document.importNode(page, true) : null;
  }

  /**
   * Extracts the stable title template around the initial saint title.
   *
   * @param {string} initialSaintTitle
   *   Initially rendered saint title.
   * @param {string} initialDocumentTitle
   *   Initial document title.
   *
   * @returns {{prefix: string, suffix: string}|null}
   *   Title template or null when no stable pattern can be inferred.
   */
  function extractSaintTitleTemplate(initialSaintTitle, initialDocumentTitle) {
    if (!initialSaintTitle) {
      return null;
    }

    const titleIndex = initialDocumentTitle.indexOf(initialSaintTitle);
    if (titleIndex === -1) {
      return null;
    }

    return {
      prefix: initialDocumentTitle.slice(0, titleIndex),
      suffix: initialDocumentTitle.slice(titleIndex + initialSaintTitle.length),
    };
  }

  /**
   * Builds a document title for the provided saint title.
   *
   * @param {string} saintTitle
   *   Saint title to insert.
   * @param {{prefix: string, suffix: string}|null} titleTemplate
   *   Extracted title template.
   *
   * @returns {string}
   *   Updated document title.
   */
  function buildSaintDocumentTitle(saintTitle, titleTemplate) {
    if (!titleTemplate) {
      return saintTitle;
    }

    return `${titleTemplate.prefix}${saintTitle}${titleTemplate.suffix}`;
  }

  /**
   * Binds mobile-only carousel navigation to a saint page.
   *
   * @param {HTMLElement} page
   *   Saint page root element.
   */
  function bindSaintCarousel(page) {
    const settings = getSaintCarouselSettings();

    if (!settings || !settings.dataUrl || !settings.currentSaintId) {
      return;
    }

    const mediaQuery = window.matchMedia(
      settings.mobileQuery || '(max-width: 48rem)'
    );
    const state = {
      page: page,
      mediaQuery: mediaQuery,
      ready: false,
      active: false,
      isAnimating: false,
      isDragging: false,
      lockState: 'idle',
      startX: 0,
      startY: 0,
      startTime: 0,
      dragOffset: 0,
      currentSaintId: settings.currentSaintId,
      titleTemplate: extractSaintTitleTemplate(
        page.querySelector('.orthodox-calendar-saint-page__header h1')?.textContent.trim() || '',
        document.title
      ),
      stage: null,
      viewport: null,
      slides: {
        prev: null,
        current: null,
        next: null,
      },
      orderedIds: [],
      saintsById: {},
      urlToId: {},
    };

    const getCurrentItem = function () {
      return state.saintsById[state.currentSaintId] || null;
    };

    const getSaintIndex = function (saintId) {
      return state.orderedIds.indexOf(saintId);
    };

    const getAdjacentSaintId = function (direction) {
      const index = getSaintIndex(state.currentSaintId);
      if (index === -1) {
        return null;
      }

      return state.orderedIds[index + direction] || null;
    };

    const closeViewerIfOpen = function () {
      if (activeViewerState) {
        closeActiveViewer();
      }
    };

    const updateCurrentPageReference = function (pageElement) {
      state.page = pageElement;
      if (pageElement) {
        pageElement.orthodoxCalendarSaintCarousel = state;
      }
    };

    const syncStageHeight = function () {
      if (!state.stage || !state.slides.current) {
        return;
      }

      state.stage.style.height = `${state.slides.current.offsetHeight}px`;
    };

    const attachPageBehaviors = function (pageElement) {
      if (!pageElement) {
        return;
      }

      Drupal.attachBehaviors(pageElement, drupalSettings);
      window.requestAnimationFrame(syncStageHeight);

      pageElement.addEventListener('click', function (event) {
        if (event.target instanceof Element && event.target.closest(TRANSLATION_BTN_SELECTOR)) {
          window.requestAnimationFrame(syncStageHeight);
        }
      });

      pageElement.addEventListener('toggle', function () {
        window.requestAnimationFrame(syncStageHeight);
      }, true);

      Array.prototype.slice.call(pageElement.querySelectorAll('img')).forEach(function (image) {
        if (image.complete) {
          return;
        }

        image.addEventListener('load', syncStageHeight, { once: true });
      });
    };

    const createSlide = function (positionClass) {
      const slide = document.createElement('div');
      slide.className = `orthodox-calendar-saint-carousel__slide ${SAINT_CAROUSEL_SLIDE_CLASS} ${positionClass}`;
      slide.setAttribute('aria-hidden', 'true');

      return slide;
    };

    const setSlideInteractivity = function (slide, isCurrent) {
      slide.setAttribute('aria-hidden', isCurrent ? 'false' : 'true');
      if ('inert' in slide) {
        slide.inert = !isCurrent;
      }
    };

    const buildPageForSaint = function (saintId, preferExisting) {
      if (!saintId) {
        return null;
      }

      if (preferExisting && state.page && state.currentSaintId === saintId) {
        return state.page;
      }

      const item = state.saintsById[saintId];
      if (!item) {
        return null;
      }

      return createSaintPageFromHtml(item.html);
    };

    const renderSlides = function (preferExistingCurrent) {
      const prevId = getAdjacentSaintId(-1);
      const nextId = getAdjacentSaintId(1);
      const currentPage = buildPageForSaint(state.currentSaintId, preferExistingCurrent);
      const prevPage = buildPageForSaint(prevId, false);
      const nextPage = buildPageForSaint(nextId, false);

      state.slides.prev.replaceChildren();
      state.slides.current.replaceChildren();
      state.slides.next.replaceChildren();

      if (prevPage) {
        state.slides.prev.appendChild(prevPage);
      }

      if (currentPage) {
        state.slides.current.appendChild(currentPage);
        updateCurrentPageReference(currentPage);
        attachPageBehaviors(currentPage);
      }

      if (nextPage) {
        state.slides.next.appendChild(nextPage);
      }

      setSlideInteractivity(state.slides.prev, false);
      setSlideInteractivity(state.slides.current, true);
      setSlideInteractivity(state.slides.next, false);
      syncStageHeight();
    };

    const setSlidePositions = function (offsetPx, animate, duration) {
      const transition = animate ? `transform ${duration}ms cubic-bezier(0.22, 1, 0.36, 1)` : 'none';
      const stageWidth = state.stage ? state.stage.clientWidth : window.innerWidth;
      const positions = {
        prev: -stageWidth + offsetPx,
        current: offsetPx,
        next: stageWidth + offsetPx,
      };

      Object.keys(state.slides).forEach(function (key) {
        const slide = state.slides[key];
        if (!slide) {
          return;
        }

        slide.style.transition = transition;
        slide.style.transform = `translate3d(${positions[key]}px, 0, 0)`;
      });
    };

    const resetSlidePositions = function () {
      setSlidePositions(0, false, 0);
    };

    const replaceCurrentPageFromStore = function (saintId) {
      const item = state.saintsById[saintId];
      const replacement = buildPageForSaint(saintId, false);
      if (!item || !replacement || !state.page || !state.page.parentNode) {
        return;
      }

      state.page.parentNode.replaceChild(replacement, state.page);
      updateCurrentPageReference(replacement);
      attachPageBehaviors(replacement);
      state.currentSaintId = saintId;
      document.title = buildSaintDocumentTitle(item.title, state.titleTemplate);
    };

    const updateHistoryAndTitle = function (saintId, pushState) {
      const nextItem = state.saintsById[saintId];

      if (!nextItem) {
        return;
      }

      document.title = buildSaintDocumentTitle(nextItem.title, state.titleTemplate);

      if (pushState) {
        window.history.pushState({}, '', nextItem.url);
      }
    };

    const commitSaintChange = function (saintId, pushState) {
      if (!state.saintsById[saintId]) {
        return;
      }

      updateHistoryAndTitle(saintId, pushState);
      state.currentSaintId = saintId;

      if (state.active) {
        renderSlides(false);
        resetSlidePositions();
      }
      else {
        replaceCurrentPageFromStore(saintId);
      }

      window.scrollTo(0, 0);
    };

    const animateToSaint = function (direction, pushState) {
      const targetId = direction < 0 ? getAdjacentSaintId(-1) : getAdjacentSaintId(1);

      if (!targetId || state.isAnimating || !state.active) {
        setSlidePositions(0, true, window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : SAINT_TRANSITION_MS);
        return;
      }

      const duration = window.matchMedia('(prefers-reduced-motion: reduce)').matches
        ? 0
        : SAINT_TRANSITION_MS;
      const stageWidth = state.stage ? state.stage.clientWidth : window.innerWidth;
      state.isAnimating = true;

      setSlidePositions(direction < 0 ? stageWidth : -stageWidth, true, duration);
      window.setTimeout(function () {
        state.isAnimating = false;
        commitSaintChange(targetId, pushState);
      }, duration + 20);
    };

    const activateCarousel = function () {
      if (state.active || !state.ready || !state.mediaQuery.matches || !state.page || !state.page.parentNode) {
        return;
      }

      state.viewport = document.createElement('div');
      state.viewport.className = `orthodox-calendar-saint-carousel ${SAINT_CAROUSEL_VIEWPORT_CLASS}`;
      state.stage = document.createElement('div');
      state.stage.className = `orthodox-calendar-saint-carousel__stage ${SAINT_CAROUSEL_STAGE_CLASS}`;
      state.slides.prev = createSlide(SAINT_CAROUSEL_SLIDE_PREV_CLASS);
      state.slides.current = createSlide(SAINT_CAROUSEL_SLIDE_CURRENT_CLASS);
      state.slides.next = createSlide(SAINT_CAROUSEL_SLIDE_NEXT_CLASS);

      state.stage.appendChild(state.slides.prev);
      state.stage.appendChild(state.slides.current);
      state.stage.appendChild(state.slides.next);
      state.viewport.appendChild(state.stage);
      state.page.parentNode.replaceChild(state.viewport, state.page);
      state.active = true;

      renderSlides(true);
      resetSlidePositions();
      bindInteractionListeners(state.viewport);
    };

    const deactivateCarousel = function () {
      if (!state.active || !state.viewport || !state.stage || !state.slides.current) {
        return;
      }

      closeViewerIfOpen();

      const currentPage = state.slides.current.firstElementChild;
      if (currentPage && state.viewport.parentNode) {
        state.viewport.parentNode.replaceChild(currentPage, state.viewport);
        updateCurrentPageReference(currentPage);
      }

      state.viewport = null;
      state.stage = null;
      state.active = false;
      state.slides = {
        prev: null,
        current: null,
        next: null,
      };
    };

    const handleMediaChange = function () {
      if (state.mediaQuery.matches && state.ready) {
        activateCarousel();
        return;
      }

      if (!state.mediaQuery.matches) {
        deactivateCarousel();
      }
    };

    const handlePreloadSuccess = function (payload) {
      if (!payload || !payload.data || !Array.isArray(payload.data.saints)) {
        return;
      }

      payload.data.saints.forEach(function (saint) {
        state.saintsById[saint.id] = saint;
        state.urlToId[getPathname(saint.url)] = saint.id;
        state.orderedIds.push(saint.id);
      });

      if (!state.saintsById[state.currentSaintId]) {
        state.currentSaintId = payload.data.currentSaintId || state.orderedIds[0];
      }

      state.ready = state.orderedIds.length > 0;
      handleMediaChange();
    };

    const preloadSaints = function () {
      fetch(settings.dataUrl, {
        credentials: 'same-origin',
      })
        .then(function (response) {
          if (!response.ok) {
            throw new Error(`Saint preload failed: ${response.status}`);
          }

          return response.json();
        })
        .then(handlePreloadSuccess)
        .catch(function () {
          state.ready = false;
        });
    };

    const bindInteractionListeners = function (element) {
      if (!element || element.orthodoxCalendarSaintCarouselBound) {
        return;
      }

      element.orthodoxCalendarSaintCarouselBound = true;
      element.addEventListener('click', handleNavClick, true);
      element.addEventListener('touchstart', handleTouchStart, { passive: true });
      element.addEventListener('touchmove', handleTouchMove, { passive: false });
      element.addEventListener('touchend', handleTouchEnd, { passive: true });
    };

    const handleNavClick = function (event) {
      if (!state.ready || !state.mediaQuery.matches || !state.active || state.isAnimating) {
        return;
      }

      const navButton = event.target instanceof Element
        ? event.target.closest(SAINT_NAV_BUTTON_SELECTOR)
        : null;
      if (!navButton || navButton.classList.contains('orthodox-calendar-saint-page__saint-nav-btn--disabled')) {
        return;
      }

      const href = navButton.getAttribute('href');
      const targetId = href ? state.urlToId[getPathname(href)] : null;
      if (!targetId) {
        return;
      }

      event.preventDefault();
      animateToSaint(getSaintIndex(targetId) < getSaintIndex(state.currentSaintId) ? -1 : 1, true);
    };

    const handleTouchStart = function (event) {
      if (!state.ready || !state.mediaQuery.matches || !state.active || state.isAnimating) {
        return;
      }

      if (!event.changedTouches || event.changedTouches.length === 0) {
        return;
      }

      if (event.target instanceof Element && event.target.closest(SAINT_INTERACTIVE_IGNORE_SELECTOR)) {
        state.lockState = 'ignored';
        return;
      }

      state.isDragging = true;
      state.lockState = 'pending';
      state.startX = event.changedTouches[0].screenX;
      state.startY = event.changedTouches[0].screenY;
      state.startTime = Date.now();
      state.dragOffset = 0;
    };

    const handleTouchMove = function (event) {
      if (!state.isDragging || state.lockState === 'ignored' || !state.active || state.isAnimating) {
        return;
      }

      if (!event.changedTouches || event.changedTouches.length === 0) {
        return;
      }

      const deltaX = event.changedTouches[0].screenX - state.startX;
      const deltaY = event.changedTouches[0].screenY - state.startY;

      if (state.lockState === 'pending') {
        if (Math.abs(deltaY) >= SAINT_DRAG_LOCK_THRESHOLD && Math.abs(deltaY) > Math.abs(deltaX)) {
          state.lockState = 'vertical';
          state.isDragging = false;
          resetSlidePositions();
          return;
        }

        if (Math.abs(deltaX) < SAINT_DRAG_LOCK_THRESHOLD) {
          return;
        }

        if (Math.abs(deltaX) < Math.abs(deltaY) * SAINT_DRAG_RATIO) {
          state.lockState = 'vertical';
          state.isDragging = false;
          resetSlidePositions();
          return;
        }

        state.lockState = 'horizontal';
      }

      if (state.lockState !== 'horizontal') {
        return;
      }

      event.preventDefault();
      state.dragOffset = deltaX;

      if ((deltaX > 0 && !getAdjacentSaintId(-1)) || (deltaX < 0 && !getAdjacentSaintId(1))) {
        state.dragOffset *= SAINT_EDGE_RESISTANCE;
      }

      setSlidePositions(state.dragOffset, false, 0);
    };

    const handleTouchEnd = function (event) {
      if (!state.isDragging || state.lockState === 'ignored' || !state.active || state.isAnimating) {
        state.isDragging = false;
        state.lockState = 'idle';
        return;
      }

      if (!event.changedTouches || event.changedTouches.length === 0) {
        state.isDragging = false;
        state.lockState = 'idle';
        return;
      }

      const deltaX = event.changedTouches[0].screenX - state.startX;
      const elapsed = Math.max(Date.now() - state.startTime, 1);
      const velocity = deltaX / elapsed;
      const commitDistance = (state.stage ? state.stage.clientWidth : window.innerWidth) * SAINT_DRAG_COMMIT_RATIO;

      state.isDragging = false;

      if (state.lockState !== 'horizontal') {
        state.lockState = 'idle';
        resetSlidePositions();
        return;
      }

      state.lockState = 'idle';

      if (Math.abs(deltaX) >= commitDistance || Math.abs(velocity) >= SAINT_SWIPE_VELOCITY) {
        animateToSaint(deltaX > 0 ? -1 : 1, true);
        return;
      }

      setSlidePositions(0, true, window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 0 : SAINT_TRANSITION_MS);
    };

    const handlePopState = function () {
      const targetId = state.urlToId[getPathname(window.location.pathname)];
      if (!targetId || targetId === state.currentSaintId || !state.ready) {
        return;
      }

      if (state.mediaQuery.matches) {
        activateCarousel();
      }

      commitSaintChange(targetId, false);
    };

    if (mediaQuery.addEventListener) {
      mediaQuery.addEventListener('change', handleMediaChange);
    }
    else {
      mediaQuery.addListener(handleMediaChange);
    }

    window.addEventListener('popstate', handlePopState);
    preloadSaints();

    bindInteractionListeners(page);
  }

  /**
   * Enables day-page-specific desktop sticky layout when the sidebar block exists.
   */
  function enableStickySidebarLayout(sidebarBlock) {
    const hasCalendarContent = document.querySelector(DAY_PAGE_HEADER_SELECTOR) || document.querySelector(SAINT_PAGE_SELECTOR);

    if (!hasCalendarContent || !sidebarBlock) {
      return;
    }

    document.body.classList.add(STICKY_LAYOUT_CLASS);

    const layoutRow = sidebarBlock.closest('.row');
    if (layoutRow) {
      layoutRow.classList.add(STICKY_LAYOUT_ROW_CLASS);
    }
  }

  /**
   * Moves the Theotokos icon gallery out of the saints list and into the
   * sidebar, directly below the month-calendar block, so the icons share the
   * sidebar column and scroll together with the page content.
   *
   * @param {HTMLElement} sidebarBlock
   *   The month-calendar sidebar block the panel is inserted after.
   */
  function relocateTheotokosGalleryToSidebar(sidebarBlock) {
    if (!sidebarBlock) {
      return;
    }

    const theotokosCard = document.querySelector(THEOTOKOS_GALLERY_CARD_SELECTOR);
    const gallery = theotokosCard ? theotokosCard.closest(GALLERY_SELECTOR) : null;

    if (!gallery || gallery.closest('.orthodox-calendar-day-theotokos-panel')) {
      return;
    }

    const galleryItem = gallery.closest('.orthodox-calendar-day-saints__gallery');
    const headerItem = galleryItem ? galleryItem.previousElementSibling : null;
    const followingGroup = galleryItem ? galleryItem.nextElementSibling : null;
    const hasIconTextList = !!(
      followingGroup
      && followingGroup.classList.contains('orthodox-calendar-day-saints__group')
    );

    const panel = document.createElement('div');
    panel.className = 'orthodox-calendar-day-theotokos-panel';

    gallery.classList.add('icon-gallery--sidebar');
    panel.appendChild(gallery);

    // Move the icon name(s) — the saints group rendered right after the gallery
    // — into the panel as links beneath the carousel, preserving their hrefs.
    if (hasIconTextList) {
      followingGroup
        .querySelectorAll('.orthodox-calendar-day-saints__name')
        .forEach(function (nameEl) {
          const href = nameEl.tagName === 'A' ? nameEl.getAttribute('href') : null;
          const nameLink = document.createElement(href ? 'a' : 'span');
          nameLink.className = 'orthodox-calendar-day-theotokos-panel__name';
          if (href) {
            nameLink.setAttribute('href', href);
          }
          nameLink.textContent = nameEl.textContent.trim();
          panel.appendChild(nameLink);
        });
      followingGroup.remove();
    }

    if (galleryItem) {
      galleryItem.remove();
    }

    // The ornament header is now redundant — its gallery and names both moved.
    if (
      headerItem
      && headerItem.classList.contains('orthodox-calendar-day-saints__section-header')
    ) {
      headerItem.remove();
    }

    if (sidebarBlock.matches(MONTH_SIDEBAR_SELECTOR)) {
      sidebarBlock.appendChild(panel);
    }
    else {
      sidebarBlock.insertAdjacentElement('afterend', panel);
    }

    // The gallery now lives in a narrower column: recompute overflow + arrows.
    window.requestAnimationFrame(function () {
      window.dispatchEvent(new Event('resize'));
    });
  }

  /**
   * Updates arrow visibility and fade mask state for one gallery.
   *
   * @param {HTMLElement} gallery
   *   Gallery root element.
   */
  function updateGalleryState(gallery) {
    const track = gallery.querySelector(GALLERY_TRACK_SELECTOR);
    const wrapper = gallery.querySelector('.icon-gallery__track-wrapper');
    const leftArrow = gallery.querySelector(GALLERY_ARROW_LEFT_SELECTOR);
    const rightArrow = gallery.querySelector(GALLERY_ARROW_RIGHT_SELECTOR);

    if (!track || !wrapper) {
      return;
    }

    const hasOverflow = track.scrollWidth > wrapper.clientWidth + 4;
    const atStart = track.scrollLeft <= 10;
    const atEnd = track.scrollLeft + wrapper.clientWidth >= track.scrollWidth - 10;

    gallery.classList.toggle('is-overflowing', hasOverflow);
    wrapper.style.setProperty('--orthodox-icon-gallery-left-fade-opacity', hasOverflow && !atStart ? '1' : '0');
    wrapper.style.setProperty('--orthodox-icon-gallery-right-fade-opacity', hasOverflow && !atEnd ? '1' : '0');

    if (leftArrow) {
      leftArrow.disabled = !hasOverflow || atStart;
    }

    if (rightArrow) {
      rightArrow.disabled = !hasOverflow || atEnd;
    }
  }

  /**
   * Makes all caption boxes in one gallery match the tallest caption.
   *
   * @param {HTMLElement} gallery
   *   Gallery root element.
   */
  function updateGalleryCaptionHeights(gallery) {
    const captions = Array.prototype.slice.call(
      gallery.querySelectorAll(GALLERY_CAPTION_SELECTOR)
    );

    if (captions.length === 0) {
      return;
    }

    let maxHeight = 0;

    captions.forEach(function (caption) {
      caption.style.minHeight = '';
      maxHeight = Math.max(maxHeight, Math.ceil(caption.scrollHeight));
    });

    if (maxHeight === 0) {
      return;
    }

    captions.forEach(function (caption) {
      caption.style.minHeight = `${maxHeight}px`;
    });
  }

  /**
   * Keeps the feast carousel side previews pinned to the content edges.
   *
   * @param {HTMLElement} gallery
   *   Gallery root element.
   */
  function syncFeastGallerySpacing(gallery) {
    if (!gallery.classList.contains('icon-gallery--feast')) {
      return;
    }

    const wrapper = gallery.querySelector('.icon-gallery__track-wrapper');
    const card = gallery.querySelector(GALLERY_CARD_SELECTOR);

    if (!wrapper || !card) {
      return;
    }

    const cardWidth = card.getBoundingClientRect().width;
    const previewWidth = cardWidth / 3;
    const edgeGap = Math.max(14, (wrapper.clientWidth / 2) - (cardWidth / 2) - previewWidth);

    gallery.style.setProperty('--orthodox-icon-gallery-edge-gap-px', `${edgeGap}px`);
  }

  /**
   * Checks whether a gallery should snap each card into the visual centre.
   *
   * @param {HTMLElement} track
   *   Scrollable gallery track.
   *
   * @returns {boolean}
   *   TRUE when the gallery uses centred one-card framing.
   */
  function usesCenteredGallerySnap(track) {
    const gallery = track.closest(GALLERY_SELECTOR);

    return !!(
      gallery
      && (
        gallery.classList.contains('icon-gallery--feast')
        || gallery.classList.contains('icon-gallery--sidebar')
      )
    );
  }

  /**
   * Returns the next centred scroll position for a gallery track.
   *
   * @param {HTMLElement} track
   *   Scrollable gallery track.
   * @param {number} direction
   *   Scroll direction, where -1 moves left and 1 moves right.
   *
   * @returns {number}
   *   Target scrollLeft position.
   */
  function getCenteredGalleryScrollTarget(track, direction) {
    const cards = Array.prototype.slice.call(track.querySelectorAll(GALLERY_CARD_SELECTOR));
    const maxScrollLeft = Math.max(track.scrollWidth - track.clientWidth, 0);
    const scrollLeft = clamp(track.scrollLeft, 0, maxScrollLeft);
    const tolerance = Math.max(6, track.clientWidth * 0.025);

    if (cards.length === 0) {
      return direction < 0 ? 0 : maxScrollLeft;
    }

    const targets = cards.map(function (card) {
      return clamp(
        card.offsetLeft - ((track.clientWidth - card.offsetWidth) / 2),
        0,
        maxScrollLeft
      );
    });

    if (direction > 0) {
      const nextTarget = targets.find(function (target) {
        return target > scrollLeft + tolerance;
      });

      return typeof nextTarget === 'number' ? nextTarget : maxScrollLeft;
    }

    for (let i = targets.length - 1; i >= 0; i--) {
      if (targets[i] < scrollLeft - tolerance) {
        return targets[i];
      }
    }

    return 0;
  }

  /**
   * Returns the next snapped scroll position for a gallery track.
   *
   * @param {HTMLElement} track
   *   Scrollable gallery track.
   * @param {number} direction
   *   Scroll direction, where -1 moves left and 1 moves right.
   *
   * @returns {number}
   *   Target scrollLeft position.
   */
  function getGalleryScrollTarget(track, direction) {
    if (usesCenteredGallerySnap(track)) {
      return getCenteredGalleryScrollTarget(track, direction);
    }

    const cards = Array.prototype.slice.call(track.querySelectorAll(GALLERY_CARD_SELECTOR));
    const maxScrollLeft = Math.max(track.scrollWidth - track.clientWidth, 0);
    const scrollLeft = clamp(track.scrollLeft, 0, maxScrollLeft);
    const tolerance = Math.max(8, track.clientWidth * 0.04);

    if (cards.length === 0) {
      return direction < 0 ? 0 : maxScrollLeft;
    }

    if (direction > 0) {
      const nextCard = cards.find(function (card) {
        return card.offsetLeft > scrollLeft + tolerance;
      });

      return nextCard ? clamp(nextCard.offsetLeft, 0, maxScrollLeft) : maxScrollLeft;
    }

    const previousCards = cards.filter(function (card) {
      return card.offsetLeft < scrollLeft - tolerance;
    });
    const previousCard = previousCards.length ? previousCards[previousCards.length - 1] : null;

    return previousCard ? clamp(previousCard.offsetLeft, 0, maxScrollLeft) : 0;
  }

  /**
   * Scrolls one gallery track to the next snapped card.
   *
   * @param {HTMLElement} track
   *   Scrollable gallery track.
   * @param {number} direction
   *   Scroll direction, where -1 moves left and 1 moves right.
   */
  function scrollGalleryToCard(track, direction) {
    track.scrollTo({
      left: getGalleryScrollTarget(track, direction),
      behavior: 'smooth',
    });
  }

  /**
   * Binds scroll and arrow controls for one icon gallery.
   *
   * @param {HTMLElement} gallery
   *   Gallery root element.
   */
  function bindIconGallery(gallery) {
    const track = gallery.querySelector(GALLERY_TRACK_SELECTOR);
    const leftArrow = gallery.querySelector(GALLERY_ARROW_LEFT_SELECTOR);
    const rightArrow = gallery.querySelector(GALLERY_ARROW_RIGHT_SELECTOR);

    if (!track) {
      return;
    }

    const update = function () {
      syncFeastGallerySpacing(gallery);
      updateGalleryCaptionHeights(gallery);
      updateGalleryState(gallery);
    };

    if (leftArrow) {
      leftArrow.addEventListener('click', function () {
        scrollGalleryToCard(track, -1);
      });
    }

    if (rightArrow) {
      rightArrow.addEventListener('click', function () {
        scrollGalleryToCard(track, 1);
      });
    }

    track.addEventListener('keydown', function (event) {
      if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') {
        return;
      }

      event.preventDefault();
      scrollGalleryToCard(track, event.key === 'ArrowLeft' ? -1 : 1);
    });

    track.addEventListener('scroll', update, { passive: true });
    window.addEventListener('resize', update);
    update();
  }

  /**
   * Returns the active viewer controls for focus trapping.
   *
   * @param {HTMLElement} viewer
   *   Viewer root.
   *
   * @returns {HTMLElement[]}
   *   Focusable viewer controls.
   */
  function getViewerControls(viewer) {
    return [
      viewer.querySelector(VIEWER_CLOSE_SELECTOR),
      viewer.querySelector(VIEWER_PREV_SELECTOR),
      viewer.querySelector(VIEWER_NEXT_SELECTOR),
    ].filter(function (element) {
      return element && !element.classList.contains('is-hidden');
    });
  }

  /**
   * Updates one viewer slide image from card metadata.
   *
   * @param {HTMLImageElement|null} image
   *   Slide image element.
   * @param {HTMLElement|null} slide
   *   Slide wrapper element.
   * @param {HTMLButtonElement|null} card
   *   Source gallery card.
   */
  function clearViewerSlide(image, slide) {
    if (!image || !slide) {
      return;
    }

    image.removeAttribute('src');
    image.setAttribute('alt', '');
    slide.classList.add('is-empty');
    slide.classList.remove('is-loading', 'is-error');
    slide.removeAttribute('aria-busy');
    slide.removeAttribute('data-error-label');
    slide.removeAttribute('data-viewer-src');
  }

  /**
   * Returns the fullscreen viewer URL stored on one gallery card.
   *
   * @param {HTMLButtonElement|null} card
   *   Source gallery card.
   *
   * @returns {string}
   *   Fullscreen image URL or an empty string.
   */
  function getCardViewerSrc(card) {
    if (!card) {
      return '';
    }

    return card.getAttribute('data-viewer-src')
      || card.getAttribute('data-image-src')
      || '';
  }

  /**
   * Returns TRUE when one fullscreen image URL is already cached in memory.
   *
   * @param {string} src
   *   Fullscreen image URL.
   *
   * @returns {boolean}
   *   TRUE when the image was loaded successfully before.
   */
  function isViewerImageLoaded(src) {
    return viewerImageLoadCache.get(src)?.status === 'loaded';
  }

  /**
   * Updates aria-busy/loading state for one viewer slide.
   *
   * @param {HTMLElement|null} slide
   *   Slide wrapper element.
   * @param {boolean} isLoading
   *   Whether the slide is waiting for a fullscreen image.
   */
  function setViewerSlideLoading(slide, isLoading) {
    if (!slide) {
      return;
    }

    slide.classList.toggle('is-loading', isLoading);
    if (isLoading) {
      slide.setAttribute('aria-busy', 'true');
      return;
    }

    slide.removeAttribute('aria-busy');
  }

  /**
   * Preloads one fullscreen viewer image URL and caches the result.
   *
   * @param {string} src
   *   Fullscreen image URL.
   *
   * @returns {Promise<string>}
   *   Resolves with the image URL when loading succeeds.
   */
  function ensureViewerImageLoaded(src) {
    if (!src) {
      return Promise.reject(new Error('Missing viewer image source.'));
    }

    const cachedEntry = viewerImageLoadCache.get(src);
    if (cachedEntry?.status === 'loaded') {
      return Promise.resolve(src);
    }

    if (cachedEntry?.status === 'loading') {
      return cachedEntry.promise;
    }

    const loader = new Image();
    loader.decoding = 'async';

    const promise = new Promise(function (resolve, reject) {
      loader.addEventListener('load', function () {
        viewerImageLoadCache.set(src, {
          status: 'loaded',
          promise: Promise.resolve(src),
        });
        resolve(src);
      }, { once: true });

      loader.addEventListener('error', function () {
        viewerImageLoadCache.delete(src);
        reject(new Error(`Failed to load viewer image: ${src}`));
      }, { once: true });

      loader.src = src;
    });

    viewerImageLoadCache.set(src, {
      status: 'loading',
      promise: promise,
    });

    return promise;
  }

  /**
   * Synchronizes one adjacent slide from cache without showing a spinner.
   *
   * @param {HTMLImageElement|null} image
   *   Slide image element.
   * @param {HTMLElement|null} slide
   *   Slide wrapper element.
   * @param {HTMLButtonElement|null} card
   *   Source gallery card.
   */
  function syncViewerSlideFromCache(image, slide, card) {
    if (!image || !slide) {
      return;
    }

    if (!card) {
      clearViewerSlide(image, slide);
      return;
    }

    const viewerSrc = getCardViewerSrc(card);
    if (!viewerSrc) {
      clearViewerSlide(image, slide);
      return;
    }

    slide.classList.remove('is-empty', 'is-loading', 'is-error');
    slide.removeAttribute('aria-busy');
    slide.removeAttribute('data-error-label');
    slide.setAttribute('data-viewer-src', viewerSrc);
    image.setAttribute('alt', card.getAttribute('data-title') || '');

    if (isViewerImageLoaded(viewerSrc)) {
      image.setAttribute('src', viewerSrc);
      return;
    }

    image.removeAttribute('src');
  }

  /**
   * Loads the active fullscreen image with a visible spinner state.
   *
   * @param {HTMLImageElement|null} image
   *   Slide image element.
   * @param {HTMLElement|null} slide
   *   Slide wrapper element.
   * @param {HTMLButtonElement|null} card
   *   Source gallery card.
   *
   * @returns {Promise<void>}
   *   Resolves when the slide is ready for display.
   */
  function loadViewerSlide(image, slide, card) {
    if (!image || !slide) {
      return Promise.resolve();
    }

    if (!card) {
      clearViewerSlide(image, slide);
      return Promise.resolve();
    }

    const viewerSrc = getCardViewerSrc(card);
    if (!viewerSrc) {
      clearViewerSlide(image, slide);
      return Promise.resolve();
    }

    slide.classList.remove('is-empty', 'is-error');
    slide.removeAttribute('data-error-label');
    slide.setAttribute('data-viewer-src', viewerSrc);
    image.setAttribute('alt', card.getAttribute('data-title') || '');

    if (isViewerImageLoaded(viewerSrc)) {
      setViewerSlideLoading(slide, false);
      image.setAttribute('src', viewerSrc);
      return Promise.resolve();
    }

    image.removeAttribute('src');
    setViewerSlideLoading(slide, true);

    return ensureViewerImageLoaded(viewerSrc)
      .then(function () {
        if (slide.getAttribute('data-viewer-src') !== viewerSrc) {
          return;
        }

        image.setAttribute('src', viewerSrc);
        setViewerSlideLoading(slide, false);
      })
      .catch(function (error) {
        if (slide.getAttribute('data-viewer-src') !== viewerSrc) {
          return Promise.reject(error);
        }

        image.removeAttribute('src');
        setViewerSlideLoading(slide, false);
        slide.classList.add('is-error');
        slide.setAttribute('data-error-label', VIEWER_LOAD_ERROR_LABEL);

        return Promise.reject(error);
      });
  }

  /**
   * Silently preloads one adjacent fullscreen card image.
   *
   * @param {HTMLButtonElement|null} card
   *   Adjacent gallery card.
   *
   * @returns {Promise<void>}
   *   Resolves after preload attempt.
   */
  function preloadViewerCard(card) {
    const viewerSrc = getCardViewerSrc(card);
    if (!viewerSrc || isViewerImageLoaded(viewerSrc)) {
      return Promise.resolve();
    }

    return ensureViewerImageLoaded(viewerSrc)
      .then(function () {})
      .catch(function () {});
  }

  /**
   * Returns the current viewer viewport width.
   *
   * @param {HTMLElement} viewer
   *   Viewer root.
   *
   * @returns {number}
   *   Viewport width in pixels.
   */
  function getViewerViewportWidth(viewer) {
    const viewport = viewer.querySelector(VIEWER_VIEWPORT_SELECTOR);

    return viewport ? viewport.clientWidth : window.innerWidth;
  }

  /**
   * Applies the viewer track transform.
   *
   * @param {HTMLElement} viewer
   *   Viewer root.
   * @param {string} basePosition
   *   Target base transform percentage.
   * @param {number} offsetPx
   *   Pixel offset to add while dragging.
   * @param {boolean} animate
   *   Whether to animate the transform.
   * @param {number} duration
   *   Transition duration in milliseconds.
   */
  function setViewerTrackPosition(viewer, basePosition, offsetPx, animate, duration) {
    const track = viewer.querySelector(VIEWER_TRACK_SELECTOR);

    if (!track) {
      return;
    }

    track.style.transition = animate ? `transform ${duration}ms ${VIEWER_TRACK_EASING}` : 'none';
    track.style.transform = `translate3d(calc(${basePosition} + ${offsetPx}px), 0, 0)`;
  }

  /**
   * Calculates the remaining animation duration for a dragged slide.
   *
   * @param {HTMLElement} viewer
   *   Viewer root.
   * @param {number} dragOffset
   *   Current drag offset in pixels.
   * @param {number} velocity
   *   Gesture velocity in px/ms.
   *
   * @returns {number}
   *   Transition duration in milliseconds.
   */
  function getViewerAnimationDuration(viewer, dragOffset, velocity) {
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      return 0;
    }

    const viewerWidth = Math.max(getViewerViewportWidth(viewer), 1);
    const traveledRatio = Math.min(Math.abs(dragOffset) / viewerWidth, 1);
    let duration = Math.round((1 - traveledRatio) * VIEWER_TRANSITION_MS);

    duration = clamp(duration, 120, VIEWER_TRANSITION_MS);

    if (Math.abs(velocity) > VIEWER_SWIPE_VELOCITY) {
      duration = Math.max(120, Math.round(duration * 0.65));
    }

    return duration;
  }

  /**
   * Resets the viewer track to the centered slide.
   *
   * @param {HTMLElement} viewer
   *   Viewer root.
   */
  function resetViewerTrack(viewer) {
    window.requestAnimationFrame(function () {
      setViewerTrackPosition(viewer, VIEWER_TRACK_BASE, 0, false, 0);
    });
  }

  /**
   * Updates the active viewer after visual viewport changes.
   */
  function handleActiveViewerViewportChange() {
    if (!activeViewerState) {
      return;
    }

    syncViewerDeviceFixedLayout(activeViewerState.viewer);
    syncViewerImageTransform(activeViewerState.viewer);
  }

  /**
   * Returns one viewer zoom state bag.
   *
   * @param {HTMLElement} viewer
   *   Viewer root.
   *
   * @returns {object}
   *   Mutable zoom state.
   */
  function getViewerZoomState(viewer) {
    if (!viewerZoomState.has(viewer)) {
      viewerZoomState.set(viewer, {
        scale: VIEWER_MIN_ZOOM,
        x: 0,
        y: 0,
        isPinching: false,
        isPanning: false,
        pinchStartDistance: 0,
        pinchStartScale: VIEWER_MIN_ZOOM,
        pinchStartX: 0,
        pinchStartY: 0,
        pinchStartMidpointX: 0,
        pinchStartMidpointY: 0,
        pinchStartRect: null,
        panStartX: 0,
        panStartY: 0,
        panOriginX: 0,
        panOriginY: 0,
      });
    }

    return viewerZoomState.get(viewer);
  }

  /**
   * Returns TRUE when the active image is zoomed in.
   *
   * @param {HTMLElement} viewer
   *   Viewer root.
   *
   * @returns {boolean}
   *   TRUE when viewer image scale is above baseline.
   */
  function isViewerZoomed(viewer) {
    return getViewerZoomState(viewer).scale > VIEWER_MIN_ZOOM + VIEWER_ZOOM_EPSILON;
  }

  /**
   * Applies zoom and pan transforms to the active viewer image.
   *
   * @param {HTMLElement} viewer
   *   Viewer root.
   */
  function syncViewerImageTransform(viewer) {
    const state = getViewerZoomState(viewer);
    const image = viewer.querySelector(VIEWER_IMAGE_SELECTOR);
    const viewport = viewer.querySelector(VIEWER_VIEWPORT_SELECTOR);

    if (!image) {
      return;
    }

    state.scale = clamp(state.scale, VIEWER_MIN_ZOOM, VIEWER_MAX_ZOOM);

    if (!viewport || state.scale <= VIEWER_MIN_ZOOM + VIEWER_ZOOM_EPSILON) {
      state.scale = VIEWER_MIN_ZOOM;
      state.x = 0;
      state.y = 0;
    }
    else {
      const clampedPan = clampViewerPan(
        state.scale,
        state.x,
        state.y,
        image.offsetWidth,
        image.offsetHeight,
        viewport.clientWidth,
        viewport.clientHeight
      );
      state.x = clampedPan.x;
      state.y = clampedPan.y;
    }

    image.style.transform = state.scale <= VIEWER_MIN_ZOOM + VIEWER_ZOOM_EPSILON
      ? ''
      : `translate3d(${state.x}px, ${state.y}px, 0) scale(${state.scale})`;

    viewer.classList.toggle('is-zoomed', state.scale > VIEWER_MIN_ZOOM + VIEWER_ZOOM_EPSILON);
  }

  /**
   * Resets the active viewer image back to the baseline zoom.
   *
   * @param {HTMLElement} viewer
   *   Viewer root.
   */
  function resetViewerImageTransform(viewer) {
    const state = getViewerZoomState(viewer);

    state.scale = VIEWER_MIN_ZOOM;
    state.x = 0;
    state.y = 0;
    state.isPinching = false;
    state.isPanning = false;
    state.pinchStartRect = null;
    viewer.classList.remove('is-interacting');
    syncViewerImageTransform(viewer);
  }

  /**
   * Updates the viewer overlay so it stays usable after page pinch-zoom.
   *
   * @param {HTMLElement} viewer
   *   Viewer root.
   */
  function syncViewerDeviceFixedLayout(viewer) {
    if (!viewer || !window.visualViewport || !viewer.classList.contains('is-open')) {
      return;
    }

    const styles = getViewerDeviceFixedStyles(window.visualViewport);

    if (!styles) {
      return;
    }

    viewer.style.width = styles.width;
    viewer.style.height = styles.height;
    viewer.style.transform = styles.transform;
    viewer.style.transformOrigin = styles.transformOrigin;
  }

  /**
   * Clears device-fixed inline styles from one viewer.
   *
   * @param {HTMLElement} viewer
   *   Viewer root.
   */
  function resetViewerDeviceFixedLayout(viewer) {
    if (!viewer) {
      return;
    }

    viewer.style.width = '';
    viewer.style.height = '';
    viewer.style.transform = '';
    viewer.style.transformOrigin = '';
  }

  /**
   * Clears any pending delayed close callback for one viewer.
   *
   * @param {HTMLElement} viewer
   *   Viewer root.
   */
  function clearPendingViewerClose(viewer) {
    const closeTimer = viewerCloseTimers.get(viewer);

    if (!closeTimer) {
      return;
    }

    window.clearTimeout(closeTimer);
    viewerCloseTimers.delete(viewer);
  }

  /**
   * Animates the active viewer to another slide or back to center.
   *
   * @param {number} delta
   *   Direction delta (-1, 0, or 1).
   * @param {number} dragOffset
   *   Current drag offset in pixels.
   * @param {number} velocity
   *   Gesture velocity in px/ms.
   */
  function animateActiveViewer(delta, dragOffset, velocity) {
    if (!activeViewerState || activeViewerState.isAnimating) {
      return;
    }

    const viewer = activeViewerState.viewer;
    const track = viewer.querySelector(VIEWER_TRACK_SELECTOR);

    if (!track) {
      return;
    }

    if (delta === 0) {
      setViewerTrackPosition(
        viewer,
        VIEWER_TRACK_BASE,
        0,
        true,
        getViewerAnimationDuration(viewer, dragOffset, velocity)
      );
      return;
    }

    const targetIndex = activeViewerState.index + delta;
    if (targetIndex < 0 || targetIndex >= activeViewerState.cards.length) {
      animateActiveViewer(0, dragOffset, velocity);
      return;
    }

    activeViewerState.isAnimating = true;
    const duration = getViewerAnimationDuration(viewer, dragOffset, velocity);
    let finished = false;

    const finishTransition = function () {
      if (finished) {
        return;
      }

      finished = true;

      if (!activeViewerState || activeViewerState.viewer !== viewer) {
        return;
      }

      activeViewerState.index = targetIndex;
      activeViewerState.isAnimating = false;
      renderActiveViewerSlide();
    };

    const onTransitionEnd = function (event) {
      if (event.target !== track) {
        return;
      }

      track.removeEventListener('transitionend', onTransitionEnd);
      finishTransition();
    };

    track.addEventListener('transitionend', onTransitionEnd);
    window.setTimeout(function () {
      track.removeEventListener('transitionend', onTransitionEnd);
      finishTransition();
    }, duration + 50);

    setViewerTrackPosition(
      viewer,
      delta > 0 ? VIEWER_TRACK_NEXT : VIEWER_TRACK_PREV,
      0,
      true,
      duration
    );
  }

  /**
   * Renders the currently active viewer slide.
   */
  function renderActiveViewerSlide() {
    if (!activeViewerState) {
      return;
    }

    const currentCard = activeViewerState.cards[activeViewerState.index];
    const viewer = activeViewerState.viewer;
    const previousCard = activeViewerState.cards[activeViewerState.index - 1] || null;
    const nextCard = activeViewerState.cards[activeViewerState.index + 1] || null;
    const image = viewer.querySelector(VIEWER_IMAGE_SELECTOR);
    const currentSlide = viewer.querySelector(VIEWER_CURRENT_SLIDE_SELECTOR);
    const previousImage = viewer.querySelector(VIEWER_PREV_IMAGE_SELECTOR);
    const nextImage = viewer.querySelector(VIEWER_NEXT_IMAGE_SELECTOR);
    const previousSlide = viewer.querySelector(VIEWER_PREV_SLIDE_SELECTOR);
    const nextSlide = viewer.querySelector(VIEWER_NEXT_SLIDE_SELECTOR);
    const title = viewer.querySelector(VIEWER_TITLE_SELECTOR);
    const counter = viewer.querySelector(VIEWER_COUNTER_SELECTOR);
    const prev = viewer.querySelector(VIEWER_PREV_SELECTOR);
    const next = viewer.querySelector(VIEWER_NEXT_SELECTOR);
    const cardTitle = currentCard.getAttribute('data-title') || '';
    const renderToken = (activeViewerState.renderToken || 0) + 1;
    activeViewerState.renderToken = renderToken;

    if (!image || !currentSlide || !title || !counter || !prev || !next) {
      return;
    }

    syncViewerSlideFromCache(previousImage, previousSlide, previousCard);
    syncViewerSlideFromCache(nextImage, nextSlide, nextCard);
    title.textContent = cardTitle;
    counter.textContent = `${activeViewerState.index + 1} / ${activeViewerState.cards.length}`;
    prev.classList.toggle('is-hidden', activeViewerState.index === 0);
    next.classList.toggle('is-hidden', activeViewerState.index >= activeViewerState.cards.length - 1);
    resetViewerImageTransform(viewer);
    resetViewerTrack(viewer);

    loadViewerSlide(image, currentSlide, currentCard)
      .then(function () {
        if (!activeViewerState || activeViewerState.viewer !== viewer || activeViewerState.renderToken !== renderToken) {
          return;
        }

        window.requestAnimationFrame(function () {
          syncViewerImageTransform(viewer);
        });

        return Promise.all([
          preloadViewerCard(previousCard),
          preloadViewerCard(nextCard),
        ]).then(function () {
          if (!activeViewerState || activeViewerState.viewer !== viewer || activeViewerState.renderToken !== renderToken) {
            return;
          }

          syncViewerSlideFromCache(previousImage, previousSlide, previousCard);
          syncViewerSlideFromCache(nextImage, nextSlide, nextCard);
        });
      })
      .catch(function () {});
  }

  /**
   * Closes the currently open icon viewer.
   */
  function closeActiveViewer() {
    if (!activeViewerState) {
      return;
    }

    const viewer = activeViewerState.viewer;
    const trigger = activeViewerState.trigger;
    const previousOverflow = activeViewerState.previousBodyOverflow;

    setViewerTrackPosition(viewer, VIEWER_TRACK_BASE, 0, false, 0);
    resetViewerImageTransform(viewer);
    viewer.classList.remove('is-visible');
    clearPendingViewerClose(viewer);
    viewerCloseTimers.set(viewer, window.setTimeout(function () {
      viewer.classList.remove('is-open');
      viewer.hidden = true;
      resetViewerDeviceFixedLayout(viewer);
      viewerCloseTimers.delete(viewer);
    }, VIEWER_TRANSITION_MS));

    document.body.style.overflow = previousOverflow;
    activeViewerState = null;

    if (trigger) {
      trigger.focus();
    }
  }

  /**
   * Resolves the fullscreen viewer associated with a gallery card.
   *
   * @param {HTMLButtonElement} card
   *   Trigger button.
   *
   * @returns {HTMLElement|null}
   *   Viewer element or NULL when missing.
   */
  function getViewerForCard(card) {
    // Relocated cards (e.g. the Theotokos gallery moved into the sidebar) live
    // outside `.orthodox-calendar-day-page`; fall back to the document, since
    // the viewer is a singleton per day page.
    const page = card.closest('.orthodox-calendar-day-page');

    const viewerId = page ? page.getAttribute('data-icon-viewer-id') : null;
    if (viewerId) {
      return document.querySelector(`${VIEWER_SELECTOR}[data-icon-viewer-id="${viewerId}"]`);
    }

    return (page || document).querySelector(VIEWER_SELECTOR);
  }

  /**
   * Returns the shared tooltip associated with one gallery card.
   *
   * @param {HTMLButtonElement} card
   *   Trigger button.
   *
   * @returns {HTMLElement|null}
   *   Tooltip element or null.
   */
  function getTooltipForCard(card) {
    // Relocated cards live outside the day-page wrapper; the tooltip is a
    // singleton, so fall back to the document.
    const page = card.closest('.orthodox-calendar-day-page');

    return (page || document).querySelector(ICON_TOOLTIP_SELECTOR);
  }

  /**
   * Ensures one tooltip has a stable DOM id.
   *
   * @param {HTMLElement} tooltip
   *   Tooltip root.
   *
   * @returns {string}
   *   Tooltip id.
   */
  function ensureTooltipId(tooltip) {
    if (!tooltip.id) {
      tooltip.id = `orthodox-icon-tooltip-${Math.random().toString(36).slice(2, 10)}`;
    }

    return tooltip.id;
  }

  /**
   * Positions one tooltip above or below the trigger card.
   *
   * @param {HTMLElement} tooltip
   *   Tooltip root.
   * @param {HTMLButtonElement} card
   *   Trigger card.
   */
  function positionTooltip(tooltip, card) {
    const rect = card.getBoundingClientRect();
    const padding = 8;
    const tooltipRect = tooltip.getBoundingClientRect();
    let left = rect.left + rect.width / 2 - tooltipRect.width / 2;
    left = Math.max(padding, Math.min(left, window.innerWidth - tooltipRect.width - padding));
    let top = rect.top - tooltipRect.height - ICON_TOOLTIP_OFFSET;

    if (top < padding) {
      top = rect.bottom + ICON_TOOLTIP_OFFSET;
      tooltip.classList.add('is-below');
    }
    else {
      tooltip.classList.remove('is-below');
    }

    tooltip.style.left = `${left}px`;
    tooltip.style.top = `${top}px`;
  }

  /**
   * Returns the shared tooltip content element.
   *
   * @param {HTMLElement|null} tooltip
   *   Tooltip root.
   *
   * @returns {HTMLElement|null}
   *   Tooltip content element when present.
   */
  function getTooltipContent(tooltip) {
    if (!tooltip) {
      return null;
    }

    return tooltip.querySelector(ICON_TOOLTIP_CONTENT_SELECTOR);
  }

  /**
   * Hides the currently active icon tooltip.
   */
  function hideActiveIconTooltip() {
    if (!activeIconTooltipState) {
      return;
    }

    const { card, tooltip } = activeIconTooltipState;

    if (card) {
      card.removeAttribute('aria-describedby');
    }

    if (tooltip) {
      const content = getTooltipContent(tooltip);
      tooltip.classList.remove('is-visible', 'is-below');
      tooltip.setAttribute('aria-hidden', 'true');
      if (content) {
        content.textContent = '';
      }
      tooltip.style.left = '';
      tooltip.style.top = '';
    }

    activeIconTooltipState = null;
  }

  /**
   * Shows the shared tooltip for one icon card.
   *
   * @param {HTMLButtonElement} card
   *   Trigger card.
   */
  function showTooltipForCard(card) {
    const tooltip = getTooltipForCard(card);
    const label = card.getAttribute('data-tooltip') || card.getAttribute('data-title') || '';

    if (!tooltip || !label) {
      hideActiveIconTooltip();
      return;
    }

    if (activeIconTooltipState && activeIconTooltipState.card !== card) {
      hideActiveIconTooltip();
    }

    const content = getTooltipContent(tooltip);
    if (content) {
      content.textContent = label;
    }
    tooltip.classList.add('is-visible');
    tooltip.setAttribute('aria-hidden', 'false');
    card.setAttribute('aria-describedby', ensureTooltipId(tooltip));
    positionTooltip(tooltip, card);

    activeIconTooltipState = {
      card: card,
      tooltip: tooltip,
    };
  }

  /**
   * Hides the icon tooltip when the user clicks away from the trigger.
   *
   * @param {MouseEvent} event
   *   Click event.
   */
  function handleIconTooltipDismissClick(event) {
    if (!activeIconTooltipState) {
      return;
    }

    if (event.target.closest(GALLERY_CARD_SELECTOR) || event.target.closest(ICON_TOOLTIP_SELECTOR)) {
      return;
    }

    hideActiveIconTooltip();
  }

  /**
   * Hides the active icon tooltip after viewport changes.
   */
  function handleIconTooltipViewportChange() {
    hideActiveIconTooltip();
  }

  /**
   * Returns true when the current click follows a recent touchstart.
   *
   * @param {HTMLButtonElement} card
   *   Trigger card.
   *
   * @returns {boolean}
   *   Whether the interaction is touch-driven.
   */
  function isRecentTouchInteraction(card) {
    const lastTouchTime = Number(card.getAttribute('data-last-touch-time') || '0');
    return lastTouchTime > 0 && Date.now() - lastTouchTime < TOUCH_TOOLTIP_RESET_MS;
  }

  /**
   * Opens the viewer for one gallery card.
   *
   * @param {HTMLButtonElement} card
   *   Trigger button.
   */
  function openViewerForCard(card) {
    // Scope the sibling-card lookup to the card's own gallery so it works
    // whether the gallery is in the main column or relocated into the sidebar.
    const gallery = card.closest(GALLERY_SELECTOR);
    const viewer = getViewerForCard(card);
    const galleryId = card.getAttribute('data-gallery');

    if (!gallery || !viewer || !galleryId) {
      return;
    }

    const cards = Array.prototype.slice.call(
      gallery.querySelectorAll(`${GALLERY_CARD_SELECTOR}[data-gallery="${galleryId}"]`)
    );
    const index = cards.indexOf(card);

    if (cards.length === 0 || index === -1) {
      return;
    }

    hideActiveIconTooltip();

    clearPendingViewerClose(viewer);
    activeViewerState = {
      cards: cards,
      index: index,
      trigger: card,
      viewer: viewer,
      previousBodyOverflow: document.body.style.overflow || '',
      isAnimating: false,
    };

    renderActiveViewerSlide();
    viewer.hidden = false;
    viewer.classList.add('is-open');
    document.body.style.overflow = 'hidden';
    syncViewerDeviceFixedLayout(viewer);

    window.requestAnimationFrame(function () {
      syncViewerDeviceFixedLayout(viewer);
      viewer.classList.add('is-visible');
    });

    const closeButton = viewer.querySelector(VIEWER_CLOSE_SELECTOR);
    if (closeButton) {
      closeButton.focus();
    }
  }

  /**
   * Moves the active viewer to the adjacent slide.
   *
   * @param {number} delta
   *   Direction delta (-1 or 1).
   */
  function stepActiveViewer(delta) {
    if (!activeViewerState) {
      return;
    }

    animateActiveViewer(delta, 0, 0);
  }

  /**
   * Binds click and keyboard activation for one gallery card.
   *
   * @param {HTMLButtonElement} card
   *   Trigger button.
   */
  function bindIconCard(card) {
    card.addEventListener('mouseenter', function () {
      showTooltipForCard(card);
    });

    card.addEventListener('mouseleave', function () {
      if (activeIconTooltipState && activeIconTooltipState.card === card) {
        hideActiveIconTooltip();
      }
    });

    card.addEventListener('focus', function () {
      showTooltipForCard(card);
    });

    card.addEventListener('blur', function () {
      if (activeIconTooltipState && activeIconTooltipState.card === card) {
        hideActiveIconTooltip();
      }
    });

    card.addEventListener('touchstart', function () {
      card.setAttribute('data-last-touch-time', String(Date.now()));
    }, { passive: true });

    card.addEventListener('click', function (event) {
      if (isRecentTouchInteraction(card)) {
        if (!activeIconTooltipState || activeIconTooltipState.card !== card) {
          event.preventDefault();
          showTooltipForCard(card);
          return;
        }

        hideActiveIconTooltip();
      }

      openViewerForCard(card);
    });

    card.addEventListener('keydown', function (event) {
      if (event.key !== 'Enter' && event.key !== ' ') {
        return;
      }

      event.preventDefault();
      hideActiveIconTooltip();
      openViewerForCard(card);
    });
  }

  /**
   * Binds the shared viewer controls on one page.
   *
   * @param {HTMLElement} viewer
   *   Viewer root.
   */
  function bindIconViewer(viewer) {
    const page = viewer.closest('.orthodox-calendar-day-page');
    const closeButton = viewer.querySelector(VIEWER_CLOSE_SELECTOR);
    const backdrop = viewer.querySelector(VIEWER_BACKDROP_SELECTOR);
    const prevButton = viewer.querySelector(VIEWER_PREV_SELECTOR);
    const nextButton = viewer.querySelector(VIEWER_NEXT_SELECTOR);
    const viewport = viewer.querySelector(VIEWER_VIEWPORT_SELECTOR);
    let touchStartX = 0;
    let touchStartY = 0;
    let touchStartTime = 0;
    let touchDeltaX = 0;
    let isDraggingViewer = false;
    let isHorizontalGesture = false;

    if (page) {
      const viewerId = page.getAttribute('data-icon-viewer-id') || `orthodox-icon-viewer-${++viewerSequence}`;
      page.setAttribute('data-icon-viewer-id', viewerId);
      viewer.setAttribute('data-icon-viewer-id', viewerId);

      if (viewer.parentElement !== document.body) {
        document.body.appendChild(viewer);
      }
    }

    if (window.visualViewport && !viewerViewportListenersBound) {
      window.visualViewport.addEventListener('resize', handleActiveViewerViewportChange);
      window.visualViewport.addEventListener('scroll', handleActiveViewerViewportChange);
      viewerViewportListenersBound = true;
    }

    if (closeButton) {
      closeButton.addEventListener('click', closeActiveViewer);
    }

    if (backdrop) {
      backdrop.addEventListener('click', function (event) {
        if (event.target === backdrop) {
          closeActiveViewer();
        }
      });
    }

    if (prevButton) {
      prevButton.addEventListener('click', function () {
        stepActiveViewer(-1);
      });
    }

    if (nextButton) {
      nextButton.addEventListener('click', function () {
        stepActiveViewer(1);
      });
    }

    if (backdrop) {
      backdrop.addEventListener('touchstart', function (event) {
        if (!activeViewerState || activeViewerState.viewer !== viewer || activeViewerState.isAnimating) {
          return;
        }

        if (event.touches && event.touches.length > 1) {
          return;
        }

        if (isViewerZoomed(viewer)) {
          return;
        }

        if (!event.changedTouches || event.changedTouches.length === 0) {
          return;
        }

        if (event.target instanceof Element && event.target.closest(`${VIEWER_PREV_SELECTOR}, ${VIEWER_NEXT_SELECTOR}, ${VIEWER_CLOSE_SELECTOR}`)) {
          return;
        }

        touchStartX = event.changedTouches[0].screenX;
        touchStartY = event.changedTouches[0].screenY;
        touchStartTime = Date.now();
        touchDeltaX = 0;
        isDraggingViewer = true;
        isHorizontalGesture = false;
        setViewerTrackPosition(viewer, VIEWER_TRACK_BASE, 0, false, 0);
      }, { passive: true });

      backdrop.addEventListener('touchmove', function (event) {
        if (!isDraggingViewer || !activeViewerState || activeViewerState.viewer !== viewer || activeViewerState.isAnimating) {
          return;
        }

        if (event.touches && event.touches.length > 1) {
          return;
        }

        if (isViewerZoomed(viewer)) {
          isDraggingViewer = false;
          setViewerTrackPosition(viewer, VIEWER_TRACK_BASE, 0, false, 0);
          return;
        }

        if (!event.changedTouches || event.changedTouches.length === 0) {
          return;
        }

        const deltaX = event.changedTouches[0].screenX - touchStartX;
        const deltaY = event.changedTouches[0].screenY - touchStartY;

        if (!isHorizontalGesture) {
          if (Math.abs(deltaY) > Math.abs(deltaX) && Math.abs(deltaY) > 6) {
            isDraggingViewer = false;
            setViewerTrackPosition(viewer, VIEWER_TRACK_BASE, 0, false, 0);
            return;
          }

          if (Math.abs(deltaX) < 6) {
            return;
          }

          isHorizontalGesture = true;
        }

        event.preventDefault();
        touchDeltaX = deltaX;

        if ((activeViewerState.index === 0 && touchDeltaX > 0)
          || (activeViewerState.index >= activeViewerState.cards.length - 1 && touchDeltaX < 0)) {
          touchDeltaX *= VIEWER_EDGE_RESISTANCE;
        }

        setViewerTrackPosition(viewer, VIEWER_TRACK_BASE, touchDeltaX, false, 0);
      }, { passive: false });

      backdrop.addEventListener('touchend', function (event) {
        if (!isDraggingViewer || !activeViewerState || activeViewerState.viewer !== viewer || activeViewerState.isAnimating) {
          return;
        }

        if (!event.changedTouches || event.changedTouches.length === 0) {
          return;
        }

        const deltaX = event.changedTouches[0].screenX - touchStartX;
        const deltaY = event.changedTouches[0].screenY - touchStartY;
        const elapsed = Math.max(Date.now() - touchStartTime, 1);
        const velocity = deltaX / elapsed;
        const viewerWidth = Math.max(getViewerViewportWidth(viewer), 1);

        isDraggingViewer = false;

        if (!isHorizontalGesture || Math.abs(deltaY) > Math.abs(deltaX)) {
          animateActiveViewer(0, touchDeltaX, velocity);
          return;
        }

        if (Math.abs(deltaX) < VIEWER_SWIPE_THRESHOLD
          && Math.abs(deltaX) < viewerWidth * VIEWER_DRAG_THRESHOLD_RATIO
          && Math.abs(velocity) < VIEWER_SWIPE_VELOCITY) {
          animateActiveViewer(0, touchDeltaX, velocity);
          return;
        }

        animateActiveViewer(deltaX < 0 ? 1 : -1, touchDeltaX, velocity);
      }, { passive: true });
    }

    if (viewport) {
      viewport.addEventListener('touchstart', function (event) {
        if (!activeViewerState || activeViewerState.viewer !== viewer || activeViewerState.isAnimating) {
          return;
        }

        const state = getViewerZoomState(viewer);

        if (event.touches.length >= 2) {
          const rect = viewport
            ? viewport.getBoundingClientRect()
            : {
                left: 0,
                top: 0,
                width: window.innerWidth,
                height: window.innerHeight,
              };
          const midpoint = getTouchMidpointOffset(event.touches[0], event.touches[1], rect);

          state.isPinching = true;
          state.isPanning = false;
          state.pinchStartDistance = getTouchDistance(event.touches[0], event.touches[1]);
          state.pinchStartScale = state.scale;
          state.pinchStartX = state.x;
          state.pinchStartY = state.y;
          state.pinchStartMidpointX = midpoint.x;
          state.pinchStartMidpointY = midpoint.y;
          state.pinchStartRect = rect;
          viewer.classList.add('is-interacting');
          event.preventDefault();
          event.stopPropagation();
          return;
        }

        if (event.touches.length === 1 && isViewerZoomed(viewer)) {
          state.isPanning = true;
          state.panStartX = event.touches[0].clientX;
          state.panStartY = event.touches[0].clientY;
          state.panOriginX = state.x;
          state.panOriginY = state.y;
          viewer.classList.add('is-interacting');
          event.preventDefault();
          event.stopPropagation();
        }
      }, { passive: false });

      viewport.addEventListener('touchmove', function (event) {
        if (!activeViewerState || activeViewerState.viewer !== viewer || activeViewerState.isAnimating) {
          return;
        }

        const state = getViewerZoomState(viewer);

        if (event.touches.length >= 2 && state.isPinching) {
          const nextDistance = getTouchDistance(event.touches[0], event.touches[1]);
          const midpoint = getTouchMidpointOffset(
            event.touches[0],
            event.touches[1],
            state.pinchStartRect
          );

          if (!nextDistance || !state.pinchStartDistance) {
            return;
          }

          state.scale = clamp(
            state.pinchStartScale * (nextDistance / state.pinchStartDistance),
            VIEWER_MIN_ZOOM,
            VIEWER_MAX_ZOOM
          );
          Object.assign(state, getPinchZoomTransform({
            pinchStartScale: state.pinchStartScale,
            pinchStartX: state.pinchStartX,
            pinchStartY: state.pinchStartY,
            pinchStartMidpointX: state.pinchStartMidpointX,
            pinchStartMidpointY: state.pinchStartMidpointY,
            midpointX: midpoint.x,
            midpointY: midpoint.y,
            scale: state.scale,
          }));
          syncViewerImageTransform(viewer);
          event.preventDefault();
          event.stopPropagation();
          return;
        }

        if (event.touches.length === 1 && state.isPanning && isViewerZoomed(viewer)) {
          state.x = state.panOriginX + (event.touches[0].clientX - state.panStartX);
          state.y = state.panOriginY + (event.touches[0].clientY - state.panStartY);
          syncViewerImageTransform(viewer);
          event.preventDefault();
          event.stopPropagation();
        }
      }, { passive: false });

      viewport.addEventListener('touchend', function (event) {
        const state = getViewerZoomState(viewer);

        if (state.isPinching && event.touches.length < 2) {
          state.isPinching = false;
          state.pinchStartRect = null;
        }

        if (state.isPanning && event.touches.length === 0) {
          state.isPanning = false;
        }

        if (event.touches.length === 1 && isViewerZoomed(viewer)) {
          state.isPanning = true;
          state.panStartX = event.touches[0].clientX;
          state.panStartY = event.touches[0].clientY;
          state.panOriginX = state.x;
          state.panOriginY = state.y;
        }

        if (!state.isPinching && !state.isPanning) {
          viewer.classList.remove('is-interacting');
        }

        if (!state.isPinching && !state.isPanning && state.scale <= VIEWER_MIN_ZOOM + VIEWER_ZOOM_EPSILON) {
          resetViewerImageTransform(viewer);
        }
      }, { passive: true });

      viewport.addEventListener('touchcancel', function () {
        resetViewerImageTransform(viewer);
      }, { passive: true });

      viewport.addEventListener('dragstart', function (event) {
        event.preventDefault();
      });
    }
  }

  Drupal.behaviors.orthodoxCalendarDayPageGoldMotion = {
    attach: function (context) {
      if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
        return;
      }

      once('orthodox-calendar-gold-motion', PANEL_SELECTOR, context).forEach(function (panel) {
        bindPanelMotion(panel);
      });
    },
  };

  Drupal.behaviors.orthodoxCalendarSaintTranslationToggle = {
    attach: function (context) {
      once('orthodox-calendar-translation-btn', TRANSLATION_BTN_SELECTOR, context).forEach(function (button) {
        bindEntryTranslationToggle(button);
      });
    },
  };

  Drupal.behaviors.orthodoxCalendarLiturgicalLanguageSwitcher = {
    attach: function (context) {
      once('orthodox-calendar-liturgical-language-switcher', LITURGICAL_LANGUAGE_SWITCHER_SELECTOR, context).forEach(function (switcher) {
        bindLiturgicalLanguageSwitcher(switcher);
      });
    },
  };

  Drupal.behaviors.orthodoxCalendarLiturgicalFontSizeSwitcher = {
    attach: function (context) {
      once('orthodox-calendar-liturgical-font-size-switcher', LITURGICAL_FONT_SIZE_SWITCHER_SELECTOR, context).forEach(function (switcher) {
        bindLiturgicalFontSizeSwitcher(switcher);
      });
    },
  };

  Drupal.behaviors.orthodoxCalendarSaintCarousel = {
    attach: function (context) {
      once('orthodox-calendar-saint-carousel', SAINT_PAGE_SELECTOR, context).forEach(function (page) {
        if (shouldBindSaintCarousel(page)) {
          bindSaintCarousel(page);
        }
      });
    },
  };

  Drupal.behaviors.orthodoxCalendarIconGalleries = {
    attach: function (context) {
      once('orthodox-calendar-icon-gallery', GALLERY_SELECTOR, context).forEach(function (gallery) {
        bindIconGallery(gallery);
      });

      once('orthodox-calendar-icon-card', GALLERY_CARD_SELECTOR, context).forEach(function (card) {
        bindIconCard(card);
      });

      once('orthodox-calendar-icon-viewer', VIEWER_SELECTOR, context).forEach(function (viewer) {
        bindIconViewer(viewer);
      });

      once('orthodox-calendar-icon-viewer-keyboard', 'body', context).forEach(function (body) {
        body.addEventListener('keydown', function (event) {
          if (event.key === 'Escape' && activeIconTooltipState) {
            hideActiveIconTooltip();
          }

          if (!activeViewerState) {
            return;
          }

          if (event.key === 'Escape') {
            event.preventDefault();
            closeActiveViewer();
            return;
          }

          if (event.key === 'ArrowLeft') {
            event.preventDefault();
            stepActiveViewer(-1);
            return;
          }

          if (event.key === 'ArrowRight') {
            event.preventDefault();
            stepActiveViewer(1);
            return;
          }

          if (event.key !== 'Tab') {
            return;
          }

          const controls = getViewerControls(activeViewerState.viewer);
          if (controls.length === 0) {
            return;
          }

          const firstControl = controls[0];
          const lastControl = controls[controls.length - 1];
          const activeElement = document.activeElement;

          if (event.shiftKey && activeElement === firstControl) {
            event.preventDefault();
            lastControl.focus();
          }
          else if (!event.shiftKey && activeElement === lastControl) {
            event.preventDefault();
            firstControl.focus();
          }
        });
      });

      once('orthodox-calendar-icon-tooltip-dismiss', 'body', context).forEach(function (body) {
        body.addEventListener('click', handleIconTooltipDismissClick);

        window.addEventListener('resize', handleIconTooltipViewportChange);
        window.addEventListener('scroll', handleIconTooltipViewportChange, {
          capture: true,
          passive: true,
        });
      });
    },
  };

  Drupal.behaviors.orthodoxCalendarDayPageStickySidebar = {
    attach: function () {
      // The month block is only embedded in the day page itself when the
      // "day_page_embed_month_block" setting is on; otherwise it is a placed
      // block in the theme's sidebar region.
      const dayPageSettings = (drupalSettings && drupalSettings.orthodoxCalendarDayPage) || {};
      const sidebarSelector = dayPageSettings.embeddedMonthSidebar && document.querySelector(MONTH_SIDEBAR_SELECTOR)
        ? MONTH_SIDEBAR_SELECTOR
        : SIDEBAR_BLOCK_SELECTOR;
      const sidebarBlock = document.querySelector(sidebarSelector);
      const theotokosCard = document.querySelector(THEOTOKOS_GALLERY_CARD_SELECTOR);

      if (!sidebarBlock) {
        return;
      }

      once('orthodox-calendar-day-sticky-sidebar', sidebarSelector, document).forEach(function (sidebarBlock) {
        enableStickySidebarLayout(sidebarBlock);
      });

      if (!theotokosCard) {
        return;
      }

      once('orthodox-calendar-day-theotokos-relocation', theotokosCard).forEach(function () {
        relocateTheotokosGalleryToSidebar(sidebarBlock);
      });
    },
  };

  Drupal.behaviors.orthodoxCalendarLiturgicalTextIcon = {
    attach: function (context) {
      once('orthodox-calendar-liturgical-text-icon', '.orthodox-calendar-liturgical-text', context).forEach(function (page) {
        const sentinel = page.querySelector('.js-orthodox-liturgical-text-icon-sentinel');
        const stickyIcon = page.querySelector('.js-orthodox-liturgical-text-sticky-icon');
        const heroIcon = page.querySelector('.js-orthodox-liturgical-text-hero-icon');

        if (!sentinel || !stickyIcon || !heroIcon) {
          return;
        }

        if (!('IntersectionObserver' in window)) {
          page.classList.add('is-icon-sticky');
          return;
        }

        const observer = new IntersectionObserver(function (entries) {
          const entry = entries[0];
          page.classList.toggle('is-icon-sticky', !entry.isIntersecting);
        }, {
          threshold: 0,
          rootMargin: '-5rem 0px 0px 0px',
        });

        observer.observe(sentinel);
      });
    },
  };
})(Drupal, once, drupalSettings);
