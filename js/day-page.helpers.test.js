const test = require('node:test');
const assert = require('node:assert/strict');

const helpers = require('./day-page.helpers.js');

test('getViewerDeviceFixedStyles compensates visual viewport zoom', function () {
  const styles = helpers.getViewerDeviceFixedStyles({
    width: 512,
    height: 320,
    scale: 2,
    offsetLeft: 48,
    offsetTop: 24,
  });

  assert.equal(styles.width, '1024px');
  assert.equal(styles.height, '640px');
  assert.equal(styles.transform, 'translate(48px, 24px) scale(0.5)');
  assert.equal(styles.transformOrigin, 'top left');
});

test('clampViewerPan limits panning to visible image bounds', function () {
  const pan = helpers.clampViewerPan(2, 300, -220, 200, 100, 250, 140);

  assert.deepEqual(pan, {
    x: 75,
    y: -30,
  });
});

test('getTouchDistance returns Euclidean distance', function () {
  assert.equal(helpers.getTouchDistance(
    { clientX: 10, clientY: 10 },
    { clientX: 13, clientY: 14 }
  ), 5);
});

test('getTouchMidpointOffset returns midpoint relative to viewport center', function () {
  const midpoint = helpers.getTouchMidpointOffset(
    { clientX: 80, clientY: 70 },
    { clientX: 120, clientY: 130 },
    { left: 20, top: 30, width: 100, height: 80 }
  );

  assert.deepEqual(midpoint, {
    x: 30,
    y: 30,
  });
});

test('getPinchZoomTransform keeps the pinch midpoint anchored while scaling', function () {
  const nextTransform = helpers.getPinchZoomTransform({
    pinchStartScale: 1,
    pinchStartX: 0,
    pinchStartY: 0,
    pinchStartMidpointX: 50,
    pinchStartMidpointY: -30,
    midpointX: 50,
    midpointY: -30,
    scale: 2,
  });

  assert.deepEqual(nextTransform, {
    x: -50,
    y: 30,
  });
});

test('getPinchZoomTransform follows midpoint movement during pinch zoom', function () {
  const nextTransform = helpers.getPinchZoomTransform({
    pinchStartScale: 2,
    pinchStartX: 20,
    pinchStartY: -10,
    pinchStartMidpointX: 40,
    pinchStartMidpointY: 10,
    midpointX: 50,
    midpointY: 25,
    scale: 3,
  });

  assert.deepEqual(nextTransform, {
    x: 20,
    y: -5,
  });
});

test('isUnsafeUrl treats empty or whitespace values as safe', function () {
  assert.equal(helpers.isUnsafeUrl('', 'https://example.org'), false);
  assert.equal(helpers.isUnsafeUrl('   ', 'https://example.org'), false);
  assert.equal(helpers.isUnsafeUrl(null, 'https://example.org'), false);
  assert.equal(helpers.isUnsafeUrl(undefined, 'https://example.org'), false);
});

test('isUnsafeUrl flags scriptable protocols regardless of case or whitespace', function () {
  assert.equal(helpers.isUnsafeUrl('javascript:alert(1)', 'https://example.org'), true);
  assert.equal(helpers.isUnsafeUrl('JavaScript:alert(1)', 'https://example.org'), true);
  assert.equal(helpers.isUnsafeUrl('  vbscript:msgbox(1)', 'https://example.org'), true);
  assert.equal(helpers.isUnsafeUrl('data:text/html,<script>1</script>', 'https://example.org'), true);
});

test('isUnsafeUrl allows ordinary same-origin and well-known links', function () {
  assert.equal(helpers.isUnsafeUrl('/saints/john', 'https://example.org'), false);
  assert.equal(helpers.isUnsafeUrl('https://example.org/saints/john', 'https://example.org'), false);
  assert.equal(helpers.isUnsafeUrl('https://other.example/page', 'https://example.org'), false);
  assert.equal(helpers.isUnsafeUrl('mailto:hello@example.org', 'https://example.org'), false);
  assert.equal(helpers.isUnsafeUrl('#anchor', 'https://example.org'), false);
});

test('isUnsafeUrl defaults to a benign origin when none is supplied', function () {
  assert.equal(helpers.isUnsafeUrl('/relative/path'), false);
  assert.equal(helpers.isUnsafeUrl('javascript:alert(1)'), true);
});

test('shouldRemoveSaintMarkupAttribute strips event handlers and srcdoc', function () {
  assert.equal(helpers.shouldRemoveSaintMarkupAttribute('onclick', 'doEvil()', 'https://example.org'), true);
  assert.equal(helpers.shouldRemoveSaintMarkupAttribute('ONERROR', 'doEvil()', 'https://example.org'), true);
  assert.equal(helpers.shouldRemoveSaintMarkupAttribute('srcdoc', '<script>1</script>', 'https://example.org'), true);
});

test('shouldRemoveSaintMarkupAttribute strips URL attributes with unsafe protocols only', function () {
  assert.equal(helpers.shouldRemoveSaintMarkupAttribute('href', 'javascript:alert(1)', 'https://example.org'), true);
  assert.equal(helpers.shouldRemoveSaintMarkupAttribute('SRC', 'data:text/html,1', 'https://example.org'), true);
  assert.equal(helpers.shouldRemoveSaintMarkupAttribute('xlink:href', 'vbscript:1', 'https://example.org'), true);
  assert.equal(helpers.shouldRemoveSaintMarkupAttribute('href', '/saints/john', 'https://example.org'), false);
  assert.equal(helpers.shouldRemoveSaintMarkupAttribute('src', 'https://example.org/i.png', 'https://example.org'), false);
});

test('shouldRemoveSaintMarkupAttribute keeps safe non-URL attributes', function () {
  assert.equal(helpers.shouldRemoveSaintMarkupAttribute('class', 'saint-page', 'https://example.org'), false);
  assert.equal(helpers.shouldRemoveSaintMarkupAttribute('id', 'main', 'https://example.org'), false);
  assert.equal(helpers.shouldRemoveSaintMarkupAttribute('alt', 'Icon', 'https://example.org'), false);
});

test('shouldBindSaintCarousel skips pages owned by an existing carousel', function () {
  assert.equal(helpers.shouldBindSaintCarousel({}), true);
  assert.equal(helpers.shouldBindSaintCarousel({
    orthodoxCalendarSaintCarousel: {},
  }), false);
  assert.equal(helpers.shouldBindSaintCarousel(null), false);
});

test('UNSAFE_SAINT_MARKUP_SELECTOR targets scriptable container tags', function () {
  ['script', 'iframe', 'object', 'embed', 'base'].forEach(function (tag) {
    assert.ok(helpers.UNSAFE_SAINT_MARKUP_SELECTOR.includes(tag), tag + ' should be targeted');
  });
  assert.ok(helpers.UNSAFE_SAINT_MARKUP_SELECTOR.includes('meta[http-equiv="refresh"]'));
});
