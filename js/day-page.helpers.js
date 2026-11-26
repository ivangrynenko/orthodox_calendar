/**
 * @file
 * Pure helpers for Orthodox Calendar day page touch interactions.
 */

(function (root, factory) {
  if (typeof module === 'object' && module.exports) {
    module.exports = factory();
    return;
  }

  root.OrthodoxCalendarDayPageHelpers = factory();
}(typeof globalThis !== 'undefined' ? globalThis : this, function () {
  'use strict';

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
   * Returns the distance between two touch points.
   *
   * @param {{ clientX: number, clientY: number }} pointA
   *   First touch point.
   * @param {{ clientX: number, clientY: number }} pointB
   *   Second touch point.
   *
   * @returns {number}
   *   Distance in CSS pixels.
   */
  function getTouchDistance(pointA, pointB) {
    if (!pointA || !pointB) {
      return 0;
    }

    const deltaX = pointB.clientX - pointA.clientX;
    const deltaY = pointB.clientY - pointA.clientY;

    return Math.hypot(deltaX, deltaY);
  }

  /**
   * Returns the touch midpoint relative to the viewport center.
   *
   * @param {{ clientX: number, clientY: number }} pointA
   *   First touch point.
   * @param {{ clientX: number, clientY: number }} pointB
   *   Second touch point.
   * @param {{ left: number, top: number, width: number, height: number }} rect
   *   Viewport bounding rectangle.
   *
   * @returns {{ x: number, y: number }}
   *   Midpoint coordinates relative to viewport center.
   */
  function getTouchMidpointOffset(pointA, pointB, rect) {
    if (!pointA || !pointB || !rect) {
      return { x: 0, y: 0 };
    }

    const midpointX = (pointA.clientX + pointB.clientX) / 2;
    const midpointY = (pointA.clientY + pointB.clientY) / 2;

    return {
      x: midpointX - (rect.left + rect.width / 2),
      y: midpointY - (rect.top + rect.height / 2),
    };
  }

  /**
   * Calculates pan offsets needed to zoom around the pinch midpoint.
   *
   * @param {{
   *   pinchStartScale: number,
   *   pinchStartX: number,
   *   pinchStartY: number,
   *   pinchStartMidpointX: number,
   *   pinchStartMidpointY: number,
   *   midpointX: number,
   *   midpointY: number,
   *   scale: number
   * }} state
   *   Pinch start and current pinch geometry.
   *
   * @returns {{ x: number, y: number }}
   *   Pan offsets that keep the pinch midpoint anchored.
   */
  function getPinchZoomTransform(state) {
    const pinchStartScale = Math.max(Number(state?.pinchStartScale) || 1, 0.000001);
    const pinchStartX = Number(state?.pinchStartX) || 0;
    const pinchStartY = Number(state?.pinchStartY) || 0;
    const pinchStartMidpointX = Number(state?.pinchStartMidpointX) || 0;
    const pinchStartMidpointY = Number(state?.pinchStartMidpointY) || 0;
    const midpointX = Number(state?.midpointX) || 0;
    const midpointY = Number(state?.midpointY) || 0;
    const scale = Number(state?.scale) || pinchStartScale;
    const scaleRatio = scale / pinchStartScale;

    return {
      x: midpointX - scaleRatio * (pinchStartMidpointX - pinchStartX),
      y: midpointY - scaleRatio * (pinchStartMidpointY - pinchStartY),
    };
  }

  /**
   * Returns the styles needed to simulate a device-fixed fullscreen overlay.
   *
   * @param {{ width: number, height: number, scale: number, offsetLeft: number, offsetTop: number }} viewport
   *   Current visual viewport values.
   *
   * @returns {{ width: string, height: string, transform: string, transformOrigin: string }}
   *   Device-fixed styles.
   */
  function getViewerDeviceFixedStyles(viewport) {
    const scale = clamp(Number(viewport?.scale) || 1, 1, 8);
    const width = Math.max((Number(viewport?.width) || 0) * scale, 0);
    const height = Math.max((Number(viewport?.height) || 0) * scale, 0);
    const offsetLeft = Number(viewport?.offsetLeft) || 0;
    const offsetTop = Number(viewport?.offsetTop) || 0;

    return {
      width: `${width}px`,
      height: `${height}px`,
      transform: `translate(${offsetLeft}px, ${offsetTop}px) scale(${1 / scale})`,
      transformOrigin: 'top left',
    };
  }

  /**
   * Returns the maximum allowed pan offset for one zoomed image.
   *
   * @param {number} scale
   *   Current zoom scale.
   * @param {number} baseWidth
   *   Untransformed image width.
   * @param {number} baseHeight
   *   Untransformed image height.
   * @param {number} viewportWidth
   *   Viewport width.
   * @param {number} viewportHeight
   *   Viewport height.
   *
   * @returns {{ x: number, y: number }}
   *   Max pan offset per axis.
   */
  function getViewerPanBounds(scale, baseWidth, baseHeight, viewportWidth, viewportHeight) {
    const safeScale = Math.max(scale, 1);
    const horizontalOverflow = Math.max(baseWidth * safeScale - viewportWidth, 0);
    const verticalOverflow = Math.max(baseHeight * safeScale - viewportHeight, 0);

    return {
      x: horizontalOverflow / 2,
      y: verticalOverflow / 2,
    };
  }

  /**
   * Restricts pan coordinates so the image remains reachable inside the viewer.
   *
   * @param {number} scale
   *   Current zoom scale.
   * @param {number} x
   *   Requested horizontal offset.
   * @param {number} y
   *   Requested vertical offset.
   * @param {number} baseWidth
   *   Untransformed image width.
   * @param {number} baseHeight
   *   Untransformed image height.
   * @param {number} viewportWidth
   *   Viewport width.
   * @param {number} viewportHeight
   *   Viewport height.
   *
   * @returns {{ x: number, y: number }}
   *   Clamped pan coordinates.
   */
  function clampViewerPan(scale, x, y, baseWidth, baseHeight, viewportWidth, viewportHeight) {
    const bounds = getViewerPanBounds(scale, baseWidth, baseHeight, viewportWidth, viewportHeight);

    return {
      x: clamp(x, -bounds.x, bounds.x),
      y: clamp(y, -bounds.y, bounds.y),
    };
  }

  /**
   * CSS selector for elements that must never survive in saint fragments.
   *
   * @type {string}
   */
  const UNSAFE_SAINT_MARKUP_SELECTOR = 'script, iframe, object, embed, base, meta[http-equiv="refresh"]';

  /**
   * URL-bearing attributes that may carry a scriptable protocol.
   *
   * @type {string[]}
   */
  const SAINT_URL_ATTRIBUTES = ['href', 'src', 'xlink:href', 'action', 'formaction'];

  /**
   * Protocols that can execute script when resolved from an attribute.
   *
   * @type {string[]}
   */
  const UNSAFE_URL_PROTOCOLS = ['javascript:', 'data:', 'vbscript:'];

  /**
   * Determines whether a URL-bearing attribute can execute script.
   *
   * @param {string} value
   *   Raw attribute value.
   * @param {string} [origin]
   *   Base origin used to resolve relative URLs. Defaults to a benign origin
   *   so that relative paths parse successfully outside the browser.
   *
   * @returns {boolean}
   *   True when the URL should be stripped from parsed markup.
   */
  function isUnsafeUrl(value, origin) {
    if (typeof value !== 'string' || value.trim() === '') {
      return false;
    }

    try {
      const url = new URL(value, origin || 'http://localhost');
      return UNSAFE_URL_PROTOCOLS.includes(url.protocol.toLowerCase());
    }
    catch (error) {
      return true;
    }
  }

  /**
   * Decides whether an attribute must be removed from parsed saint markup.
   *
   * @param {string} name
   *   Attribute name.
   * @param {string} value
   *   Attribute value.
   * @param {string} [origin]
   *   Base origin used to resolve relative URLs.
   *
   * @returns {boolean}
   *   True when the attribute should be removed.
   */
  function shouldRemoveSaintMarkupAttribute(name, value, origin) {
    const normalised = String(name || '').toLowerCase();

    if (normalised.startsWith('on') || normalised === 'srcdoc') {
      return true;
    }

    return SAINT_URL_ATTRIBUTES.includes(normalised) && isUnsafeUrl(value, origin);
  }

  /**
   * Checks whether a saint page still needs its carousel state attached.
   *
   * @param {object|null} page
   *   Saint page element.
   *
   * @returns {boolean}
   *   True when the page exists and has no owning carousel state.
   */
  function shouldBindSaintCarousel(page) {
    return Boolean(page && !page.orthodoxCalendarSaintCarousel);
  }

  return {
    clamp: clamp,
    clampViewerPan: clampViewerPan,
    getPinchZoomTransform: getPinchZoomTransform,
    getTouchDistance: getTouchDistance,
    getTouchMidpointOffset: getTouchMidpointOffset,
    getViewerDeviceFixedStyles: getViewerDeviceFixedStyles,
    getViewerPanBounds: getViewerPanBounds,
    isUnsafeUrl: isUnsafeUrl,
    shouldBindSaintCarousel: shouldBindSaintCarousel,
    shouldRemoveSaintMarkupAttribute: shouldRemoveSaintMarkupAttribute,
    UNSAFE_SAINT_MARKUP_SELECTOR: UNSAFE_SAINT_MARKUP_SELECTOR,
  };
}));
