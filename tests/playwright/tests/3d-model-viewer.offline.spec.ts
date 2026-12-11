import { test, expect, Page, Route } from '@playwright/test';
import fs = require('fs');
import path = require('path');

/**
 * Issue #336: the 3D Model media type's viewer.
 *
 * Markup mirroring media--3d-model--media-assets.html.twig, with the real
 * vendored model-viewer, GLightbox and the real compiled theme CSS and JS.
 * The page is served from a made-up origin, so the viewer can fetch the
 * model; every request to anywhere else is recorded and refused. The model
 * is fixtures/test-model.glb (see fixtures/make-test-model.py), or the same
 * box as a PLY or STL file, or compressed with meshopt (#2811).
 */

const THEME_DIR = path.join(__dirname, '../../../themes/mukurtu_v4');
const MEDIA_DIR = path.join(__dirname, '../../../modules/mukurtu_media');
const CORE_DIR = path.join(__dirname, '../../../modules/mukurtu_core');
const FIXTURES = path.join(__dirname, '../fixtures');
const MODEL = path.join(FIXTURES, 'test-model.glb');
const ORIGIN = 'https://fixture.test';

// Headless Chromium only offers WebGL through SwiftShader, and only when
// asked for it.
// It renders on the CPU. This file's tests run one after another in one
// worker, rather than all at once, and with other files' workers running a
// click can still take longer than the suite's 5 second action timeout.
test.describe.configure({ mode: 'default' });
test.use({
  launchOptions: { args: ['--use-gl=angle', '--use-angle=swiftshader', '--enable-unsafe-swiftshader'] },
  actionTimeout: 20000,
});

const A11Y = JSON.stringify({
  front: 'View from the front',
  right: 'View from the right',
  'upper-front': 'View from above the front',
  'interaction-prompt': 'Use a mouse, touch, the arrow keys, or the buttons below to move the model.',
});

const VIEWER = `
  <div class="media-3d-model">
    <model-viewer class="media-3d-model__viewer nodrag" src="/model.glb" alt="Test box"
      a11y='${A11Y}' camera-controls touch-action="pan-y" interaction-prompt="none"
      loading="lazy" ar ar-modes="webxr quick-look">
      <button type="button" slot="ar-button" class="button media-3d-model__ar">View in your space</button>
    </model-viewer>
    <p class="media-3d-model__unsupported" hidden>This 3D model can't be displayed. The file may be damaged, or your browser may not support 3D models.</p>
    <div class="media-3d-model__controls" role="group" aria-label="3D model controls" hidden>
      <div class="media-3d-model__controls-row">
        <button type="button" class="button" data-model-viewer-action="rotate-left">Rotate left</button>
        <button type="button" class="button" data-model-viewer-action="rotate-right">Rotate right</button>
        <button type="button" class="button" data-model-viewer-action="rotate-up">Rotate up</button>
        <button type="button" class="button" data-model-viewer-action="rotate-down">Rotate down</button>
      </div>
      <div class="media-3d-model__controls-row">
        <button type="button" class="button" data-model-viewer-action="zoom-in">Zoom in</button>
        <button type="button" class="button" data-model-viewer-action="zoom-out">Zoom out</button>
        <button type="button" class="button" data-model-viewer-action="reset">Reset view</button>
      </div>
      <div class="media-3d-model__status visually-hidden" aria-live="polite"></div>
    </div>
  </div>`;

const PAGE = `<!DOCTYPE html>
<html lang="en"><head><title>3D model fixture</title>
<link rel="stylesheet" href="/theme/libraries/glightbox/glightbox.min.css">
<link rel="stylesheet" href="/theme/css/style.css">
</head><body><main style="inline-size: 843px">
  <div class="media-asset--slide">
    <div class="media media--3d_model">
      <div class="media-asset--content">${VIEWER}</div>
      <div id="model-3d-1" class="media-asset--glightbox-inline">
        <div class="media media--3d-model">${VIEWER}</div>
      </div>
    </div>
    <div class="media-asset--actions">
      <a href="#model-3d-1" data-type="inline" class="media-asset--link button">Expand +<span class="visually-hidden"> 3D model: Test box</span></a>
    </div>
  </div>
</main>
<script>
  window.Drupal = { behaviors: {}, announce: function (text) { (window.announced = window.announced || []).push(text); } };
  window.drupalSettings = { mukurtuModelViewer: {
    dracoDecoderLocation: '/theme/libraries/model-viewer/draco/',
    ktx2TranscoderLocation: '/theme/libraries/model-viewer/basis/',
    meshoptDecoderLocation: '/theme/libraries/model-viewer/meshopt/meshopt_decoder.js',
    converter: '/theme/libraries/model-viewer/model-3d-convert.min.js'
  } };
  window.once = function (id, selector, context) {
    var attr = 'data-once-' + id;
    var root = context || document;
    var els = typeof selector === 'string'
      ? Array.prototype.slice.call((root.querySelectorAll ? root : document).querySelectorAll(selector))
      : [selector];
    if (typeof selector === 'string' && root.matches && root.matches(selector)) { els.unshift(root); }
    els = els.filter(function (el) { return !el.hasAttribute(attr); });
    els.forEach(function (el) { el.setAttribute(attr, ''); });
    return els;
  };
</script>
<script src="/theme/js/media-3d-model.js"></script>
<script type="module" src="/theme/libraries/model-viewer/model-viewer.min.js"></script>
<script src="/theme/libraries/glightbox/glightbox.min.js"></script>
<script src="/theme/js/media-stop.js"></script>
<script src="/theme/js/media-asset-glightbox.js"></script>
<script>
  Drupal.behaviors.media3dModel.attach(document);
  Drupal.behaviors.mediaAssetGLightbox.attach(document);
</script>
</body></html>`;

// A second media asset, so the lightbox has a next slide (/two).
// Mirrors media--3d-model.html.twig: a model embedded in body text, in
// each embed size, with no lightbox (/embed).
const EMBEDS = ['small', 'medium', 'large'].map((size) => `
  <div class="media media--3d_model media--3d-model-embed media--3d-model-embed--${size}" data-size="${size}">${VIEWER}</div>`).join('');

// The same, with a caption: the figure the caption filter wraps it in
// (/embed-captioned).
const CAPTIONED = ['small', 'medium', 'large'].map((size) => `
  <figure role="group" class="align-${size === 'medium' ? 'right' : 'left'}" data-size="${size}">
    <div class="media media--3d_model media--3d-model-embed media--3d-model-embed--${size}">${VIEWER}</div>
    <figcaption>A caption for the ${size} model</figcaption>
  </figure>`).join('');

// A record with two 3D models: the media assets carousel and its
// thumbnails, run by the real Splide and media-asset-carousel.js (/splide).
function splidePage(): string {
  const start = PAGE.indexOf('<div class="media-asset--slide">');
  const slide = PAGE.slice(start, PAGE.indexOf('</main>'));
  const slides = [1, 2].map((n) => `<li class="field__item splide__slide">${slide.split('model-3d-1').join(`model-3d-${n}`)}</li>`).join('');
  const thumbs = [1, 2].map((n) => `<li class="splide__slide"><img src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" alt="Model ${n}" width="100" height="100"></li>`).join('');
  const carousels = `<div class="media-carousels">
    <section class="splide media-carousel" aria-label="Media Assets Carousel">
      <div class="field splide__track"><ul class="splide__list field__items">${slides}</ul></div>
    </section>
    <section class="splide thumbnail-carousel" aria-label="Thumbnail Carousel">
      <div class="splide__track"><ul class="splide__list">${thumbs}</ul></div>
    </section>
  </div>`;
  return PAGE.slice(0, start) + carousels + PAGE.slice(PAGE.indexOf('</main>'))
    .replace('<script src="/theme/js/media-asset-glightbox.js"></script>', '<script src="/theme/js/media-asset-glightbox.js"></script>\n<script src="/core/libraries/splide/splide.min.js"></script>\n<script src="/theme/js/media-asset-carousel.js"></script>')
    .replace('Drupal.behaviors.mediaAssetGLightbox.attach(document);', 'Drupal.behaviors.mediaAssetGLightbox.attach(document);\n  Drupal.behaviors.mediaAssetCarousel.attach(document);');
}

const SECOND = `
  <div class="media-asset--slide">
    <div id="second-1" class="media-asset--glightbox-inline"><div class="media"><p>Second slide</p></div></div>
    <div class="media-asset--actions">
      <a href="#second-1" data-type="inline" class="media-asset--link button">Expand second</a>
    </div>
  </div>`;

// Mirrors mukurtu-3d-model-capture.html.twig: the viewer on a 3D Model add
// or edit form, for capturing the thumbnail (#2809), with the form's hidden
// field (/capture). Drupal.t and once.remove stand in for core's.
const CAPTURE = `
  <form>
    <input type="hidden" name="thumbnail_capture" value="" data-mukurtu-3d-capture-value>
    <label>Thumbnail <input type="file" name="files[field_thumbnail_0]"></label>
    <div class="mukurtu-3d-capture" data-mukurtu-3d-capture>${VIEWER}
      <div class="mukurtu-3d-capture__actions" hidden>
        <button type="button" class="button" data-mukurtu-3d-capture-button>Use this view as the thumbnail</button>
        <p class="mukurtu-3d-capture__status" role="status"></p>
        <img class="mukurtu-3d-capture__preview" alt="Captured thumbnail" hidden>
      </div>
    </div>
  </form>`;

const CAPTURE_SCRIPTS = `
<link rel="stylesheet" href="/media/css/media-admin.css">
<script>
  Drupal.t = function (s) { return s; };
  once.remove = function (id, selector, context) {
    var attr = 'data-once-' + id;
    return Array.prototype.slice.call(context.querySelectorAll(selector)).filter(function (el) {
      var had = el.hasAttribute(attr);
      el.removeAttribute(attr);
      return had;
    });
  };
</script>
<script src="/media/js/3d-model-thumbnail-capture.js"></script>
<script>Drupal.behaviors.mukurtu3dModelThumbnailCapture.attach(document);</script>
</body>`;

function capturePage(value = ''): string {
  const form = CAPTURE.replace('value=""', `value="${value}"`);
  return PAGE.slice(0, PAGE.indexOf('<main')) + `<main style="inline-size: 640px">${form}</main>` + PAGE.slice(PAGE.indexOf('</main>') + '</main>'.length).replace('</body>', CAPTURE_SCRIPTS);
}

// Visitors' pages (#2911): model_load_on_click puts the Load 3D model
// button, over the poster, before the viewer, and model-viewer isn't on the
// page until media-3d-model.js imports it (/on-click). The poster is a 1x1
// GIF; /on-click-ply has a model converted in the browser.
const POSTER = 'data:image/gif;base64,R0lGODlhAQABAAAAACw=';

function onClickPage(model = 'src="/model.glb"'): string {
  const panel = `<div class="media-3d-model__load" hidden>
      <img class="media-3d-model__poster" src="${POSTER}" alt="" loading="lazy">
      <button type="button" class="button media-3d-model__load-button">Load 3D model<span class="visually-hidden">: Test box</span></button>
    </div>
    <model-viewer`;
  return PAGE
    .split('<model-viewer').join(panel)
    .split('src="/model.glb"').join(model)
    .replace('<script type="module" src="/theme/libraries/model-viewer/model-viewer.min.js"></script>', '')
    .replace("converter: '/theme/libraries/model-viewer/model-3d-convert.min.js'", "converter: '/theme/libraries/model-viewer/model-3d-convert.min.js',\n    viewer: '/theme/libraries/model-viewer/model-viewer.min.js?v=1'");
}

// A 2x1 PNG, as a capture kept when the form is shown again.
const KEPT = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAYAAAD0In+KAAAAEUlEQVR42mP8z8DwnwEIGAEAD/4C/vZkG/MAAAAASUVORK5CYII=';

const TYPES: Record<string, string> = {
  '.js': 'text/javascript',
  '.css': 'text/css',
  '.wasm': 'application/wasm',
  '.map': 'application/json',
};

async function serve(page: Page): Promise<string[]> {
  const outside: string[] = [];
  await page.route('**/*', async (route: Route) => {
    const url = new URL(route.request().url());
    if (url.origin !== ORIGIN) {
      outside.push(url.href);
      return route.abort();
    }
    if (url.pathname === '/') {
      return route.fulfill({ contentType: 'text/html', body: PAGE });
    }
    if (url.pathname === '/embed' || url.pathname === '/embed-captioned') {
      const embeds = url.pathname === '/embed' ? EMBEDS : CAPTIONED;
      const body = PAGE.slice(0, PAGE.indexOf('<main')) + `<main style="inline-size: 1200px">${embeds}</main>` + PAGE.slice(PAGE.indexOf('</main>') + '</main>'.length);
      return route.fulfill({ contentType: 'text/html', body });
    }
    if (url.pathname === '/capture' || url.pathname === '/capture-kept') {
      return route.fulfill({ contentType: 'text/html', body: capturePage(url.pathname === '/capture-kept' ? KEPT : '') });
    }
    if (url.pathname.startsWith('/media/')) {
      const file = path.join(MEDIA_DIR, url.pathname.slice('/media/'.length));
      if (fs.existsSync(file)) {
        return route.fulfill({ contentType: TYPES[path.extname(file)] ?? 'application/octet-stream', body: fs.readFileSync(file) });
      }
    }
    // The slide in a carousel of media assets, as a record with two or
    // more shows it.
    if (url.pathname === '/carousel') {
      const body = PAGE
        .replace('<div class="media-asset--slide">', '<section class="splide media-carousel"><ul class="splide__list"><li class="splide__slide is-active"><div class="media-asset--slide">')
        .replace('</main>', '</li></ul></section></main>');
      return route.fulfill({ contentType: 'text/html', body });
    }
    if (url.pathname === '/on-click') {
      return route.fulfill({ contentType: 'text/html', body: onClickPage() });
    }
    if (url.pathname === '/on-click-ply') {
      return route.fulfill({ contentType: 'text/html', body: onClickPage('data-model-src="/model.ply" data-model-format="ply"') });
    }
    if (url.pathname === '/two') {
      return route.fulfill({ contentType: 'text/html', body: PAGE.replace('</main>', SECOND + '</main>') });
    }
    if (url.pathname === '/model.glb') {
      return route.fulfill({ contentType: 'model/gltf-binary', body: fs.readFileSync(MODEL) });
    }
    // The same page, with the viewer's model in another format (#2811).
    if (url.pathname.startsWith('/format/')) {
      const name = url.pathname.slice('/format/'.length);
      const model = name === 'meshopt' ? 'src="/model-meshopt.glb"' : `data-model-src="/model.${name}" data-model-format="${name === 'broken' ? 'ply' : name}"`;
      return route.fulfill({ contentType: 'text/html', body: PAGE.split('src="/model.glb"').join(model) });
    }
    if (url.pathname === '/model.ply' || url.pathname === '/model.stl' || url.pathname === '/model-meshopt.glb') {
      return route.fulfill({ contentType: 'application/octet-stream', body: fs.readFileSync(path.join(FIXTURES, 'test-' + url.pathname.slice(1))) });
    }
    if (url.pathname === '/model.broken') {
      return route.fulfill({ contentType: 'application/octet-stream', body: 'ply\nformat ascii 1.0\nnot a model' });
    }
    if (url.pathname === '/splide') {
      return route.fulfill({ contentType: 'text/html', body: splidePage() });
    }
    if (url.pathname.startsWith('/core/')) {
      const file = path.join(CORE_DIR, url.pathname.slice('/core/'.length));
      if (fs.existsSync(file)) {
        return route.fulfill({ contentType: TYPES[path.extname(file)] ?? 'application/octet-stream', body: fs.readFileSync(file) });
      }
    }
    if (url.pathname.startsWith('/theme/')) {
      const file = path.join(THEME_DIR, url.pathname.slice('/theme/'.length));
      if (fs.existsSync(file)) {
        return route.fulfill({ contentType: TYPES[path.extname(file)] ?? 'application/octet-stream', body: fs.readFileSync(file) });
      }
    }
    return route.fulfill({ status: 404, body: '' });
  });
  return outside;
}

async function load(page: Page, selector = '.media-asset--content model-viewer', pathname = '/') {
  if (!selector.startsWith('.glightbox-container')) {
    await page.goto(ORIGIN + pathname);
  }
  await page.locator(selector).scrollIntoViewIfNeeded();
  await page.waitForFunction((s) => (document.querySelector(s) as any)?.loaded === true, selector, { timeout: 20000 });
}

function orbit(page: Page, selector = '.media-asset--content model-viewer') {
  return page.evaluate((s) => {
    const viewer = document.querySelector(s) as any;
    const o = viewer.getCameraOrbit();
    return { theta: o.theta, phi: o.phi, radius: o.radius };
  }, selector);
}

async function active(page: Page): Promise<string> {
  return page.evaluate(() => {
    const el = document.activeElement as HTMLElement;
    if (el.classList.contains('gclose')) return 'Close';
    if (el.matches('model-viewer')) return 'VIEWER';
    return `${el.tagName} ${el.textContent!.trim()}`;
  });
}

test('The model loads from the site, with no request anywhere else', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  const outside = await serve(page);
  await load(page);

  await expect(page.locator('.media-asset--content .media-3d-model__controls')).toBeVisible();
  const box = (await page.locator('.media-asset--content model-viewer').boundingBox())!;
  expect(box.width / box.height).toBeCloseTo(16 / 9, 1);

  // The translated instructions reach the viewer's accessible name.
  const label = await page.evaluate(() => (document.querySelector('.media-asset--content model-viewer') as any)
    .shadowRoot.querySelector('.userInput').getAttribute('aria-label'));
  expect(label).toBe('Test box. Use a mouse, touch, the arrow keys, or the buttons below to move the model.');

  expect(outside).toEqual([]);
});

test('Each control button moves the camera, and Reset view puts it back (WCAG 2.5.7)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await serve(page);
  await load(page);
  const controls = page.locator('.media-asset--content .media-3d-model__controls');
  const start = await orbit(page);

  await controls.getByRole('button', { name: 'Rotate left' }).click();
  await expect.poll(async () => (await orbit(page)).theta).toBeGreaterThan(start.theta + 0.1);

  await controls.getByRole('button', { name: 'Rotate right' }).click();
  await controls.getByRole('button', { name: 'Rotate right' }).click();
  await expect.poll(async () => (await orbit(page)).theta).toBeLessThan(start.theta - 0.1);

  // Up and down match the Up and Down Arrow keys: Up tips the model's front
  // upward, which moves the camera down.
  await controls.getByRole('button', { name: 'Rotate up' }).click();
  await expect.poll(async () => (await orbit(page)).phi).toBeGreaterThan(start.phi + 0.1);

  await controls.getByRole('button', { name: 'Rotate down' }).click();
  await controls.getByRole('button', { name: 'Rotate down' }).click();
  await expect.poll(async () => (await orbit(page)).phi).toBeLessThan(start.phi - 0.1);

  // How much of the scene is in view: zooming moves the camera in, then
  // narrows its field of view, and either shrinks this.
  const view = () => page.evaluate(() => {
    const viewer = document.querySelector('.media-asset--content model-viewer') as any;
    return viewer.getCameraOrbit().radius * Math.tan((viewer.getFieldOfView() * Math.PI) / 360);
  });
  const startView = await view();
  await controls.getByRole('button', { name: 'Zoom in' }).click();
  await expect.poll(view).toBeLessThan(startView * 0.98);
  const zoomedView = await view();
  await controls.getByRole('button', { name: 'Zoom out' }).click();
  await expect.poll(view).toBeGreaterThan(zoomedView * 1.02);

  await controls.getByRole('button', { name: 'Reset view' }).click();
  await expect.poll(async () => (await orbit(page)).theta).toBeCloseTo(start.theta, 2);
  await expect.poll(async () => (await orbit(page)).phi).toBeCloseTo(start.phi, 2);

  // Quick presses add up: three steps, not one step started three times.
  const step = Math.PI / 8;
  const rotateLeft = controls.getByRole('button', { name: 'Rotate left' });
  await rotateLeft.click();
  await rotateLeft.click();
  await rotateLeft.click();
  await expect.poll(async () => (await orbit(page)).theta).toBeCloseTo(start.theta + 3 * step, 1);
});

test('On the page the wheel scrolls past the viewer, and Ctrl with the wheel or a pinch zooms; in the lightbox the wheel zooms', async ({ page }) => {
  // Short, so the page scrolls.
  await page.setViewportSize({ width: 1440, height: 500 });
  await serve(page);
  await load(page);

  const view = (selector: string) => page.evaluate((s) => {
    const viewer = document.querySelector(s) as any;
    return viewer.getCameraOrbit().radius * Math.tan((viewer.getFieldOfView() * Math.PI) / 360);
  }, selector);
  const onPage = '.media-asset--content model-viewer';

  // The wheel over the viewer scrolls the page and leaves the model alone.
  await page.evaluate(() => window.scrollTo(0, 0));
  const box = (await page.locator(onPage).boundingBox())!;
  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
  const startView = await view(onPage);
  await page.mouse.wheel(0, 200);
  await expect.poll(() => page.evaluate(() => window.scrollY)).toBeGreaterThan(0);
  await page.waitForTimeout(300);
  expect(await view(onPage)).toBeCloseTo(startView, 5);

  // With Ctrl held, as a trackpad pinch is sent, it zooms instead.
  const now = (await page.locator(onPage).boundingBox())!;
  await page.mouse.move(now.x + now.width / 2, now.y + now.height / 2);
  await page.keyboard.down('Control');
  await page.mouse.wheel(0, -200);
  await page.keyboard.up('Control');
  await expect.poll(() => view(onPage)).toBeLessThan(startView * 0.98);

  // In the lightbox the wheel zooms.
  await page.locator('a.media-asset--link').click();
  const inLightbox = '.glightbox-container model-viewer';
  await load(page, inLightbox);
  const lb = (await page.locator(inLightbox).boundingBox())!;
  await page.mouse.move(lb.x + lb.width / 2, lb.y + lb.height / 2);
  const lbStart = await view(inLightbox);
  await page.mouse.wheel(0, -200);
  await expect.poll(() => view(inLightbox)).toBeLessThan(lbStart * 0.98);
});

test('In the lightbox, Tab goes from the viewer through the controls to Close (WCAG 2.1.1)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await serve(page);
  await page.goto(ORIGIN + '/');
  await page.waitForTimeout(250);
  await page.locator('a.media-asset--link').click();
  await load(page, '.glightbox-container model-viewer');

  await page.locator('.gclose').focus();
  const order: string[] = [];
  for (let i = 0; i < 9; i++) {
    await page.keyboard.press('Tab');
    order.push(await active(page));
  }
  expect(order).toEqual([
    'VIEWER',
    'BUTTON Rotate left',
    'BUTTON Rotate right',
    'BUTTON Rotate up',
    'BUTTON Rotate down',
    'BUTTON Zoom in',
    'BUTTON Zoom out',
    'BUTTON Reset view',
    'Close',
  ]);

  // The buttons' ring is white against the dark backdrop (WCAG 1.4.11).
  // Focus is on Close, so two presses: the viewer, then Rotate left.
  await page.keyboard.press('Tab');
  await page.keyboard.press('Tab');
  expect(await active(page)).toBe('BUTTON Rotate left');
  await expect(page.locator('.glightbox-container [data-model-viewer-action="rotate-left"]')).toHaveCSS('outline-color', 'rgb(255, 255, 255)');

  // With the viewer focused, the arrow keys turn the model. The lightbox
  // moves focus with a script, which still shows the keyboard ring.
  await page.locator('.gclose').focus();
  await page.keyboard.press('Tab');
  await expect(page.locator('.glightbox-container model-viewer')).toHaveClass(/media-3d-model__viewer--focus-visible/);

  // The viewer keeps the page's white on the dark backdrop, so a dark
  // model stays visible, and its inset ring is dark on that white.
  await expect(page.locator('.glightbox-container model-viewer')).toHaveCSS('background-color', 'rgb(255, 255, 255)');
  await expect(page.locator('.glightbox-container model-viewer')).not.toHaveCSS('outline-color', 'rgb(255, 255, 255)');

  const selector = '.glightbox-container model-viewer';
  const before = (await orbit(page, selector)).theta;
  await page.keyboard.press('ArrowLeft');
  await expect.poll(async () => (await orbit(page, selector)).theta).toBeGreaterThan(before + 0.1);
});

test('The rotate and reset buttons announce the view they leave (WCAG 4.1.3)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await serve(page);
  await load(page);
  const controls = page.locator('.media-asset--content .media-3d-model__controls');
  const status = page.locator('.media-asset--content .media-3d-model__status');
  await expect(status).toHaveAttribute('aria-live', 'polite');

  const rotateLeft = controls.getByRole('button', { name: 'Rotate left' });
  await rotateLeft.click();
  await rotateLeft.click();
  await rotateLeft.click();
  await expect(status).toHaveText('View from the right');

  await controls.getByRole('button', { name: 'Reset view' }).click();
  await expect(status).toHaveText('View from the front');
});

test('Keyboard focus on the viewer shows an inset ring, and a click shows none (WCAG 2.4.7)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await serve(page);
  await load(page);
  const viewer = page.locator('.media-asset--content model-viewer');

  await viewer.click();
  await expect(viewer).not.toHaveClass(/media-3d-model__viewer--focus-visible/);
  await expect(viewer).toHaveCSS('outline-style', 'none');

  await page.locator('.media-asset--content .media-3d-model__controls button').first().focus();
  await page.keyboard.press('Shift+Tab');
  expect(await active(page)).toBe('VIEWER');
  await expect(viewer).toHaveClass(/media-3d-model__viewer--focus-visible/);
  await expect(viewer).toHaveCSS('outline-width', '3px');
  await expect(viewer).toHaveCSS('outline-offset', '-3px');

  await page.keyboard.press('Tab');
  await expect(viewer).not.toHaveClass(/media-3d-model__viewer--focus-visible/);
});

test('In a lightbox with more slides, Left and Right turn the model and stay on its slide (WCAG 2.1.1)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await serve(page);
  await page.goto(ORIGIN + '/two');
  await page.waitForTimeout(250);
  await page.locator('a.media-asset--link').first().click();
  const selector = '.glightbox-container model-viewer';
  await load(page, selector);

  await page.locator('.gclose').focus();
  await page.keyboard.press('Tab');
  expect(await active(page)).toBe('VIEWER');
  const before = (await orbit(page, selector)).theta;
  // One press: with two slides and looping, a second would come back.
  await page.keyboard.press('ArrowRight');
  await expect.poll(async () => (await orbit(page, selector)).theta).toBeLessThan(before - 0.2);
  // GLightbox changes slides after an animation, so give it the time.
  await page.waitForTimeout(1000);
  const current = await page.evaluate(() => [...document.querySelectorAll('.glightbox-container .gslide')]
    .findIndex((slide) => slide.classList.contains('current')));
  expect(current).toBe(0);
  expect(await active(page)).toBe('VIEWER');
});

test('Dragging the model in the lightbox turns it, and leaves the slide where it is', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await serve(page);
  await page.goto(ORIGIN + '/');
  await page.waitForTimeout(250);
  await page.locator('a.media-asset--link').click();
  const selector = '.glightbox-container model-viewer';
  await load(page, selector);

  // GLightbox moves the slide's inner container, so measure something in it.
  const slide = page.locator('.glightbox-container .media-3d-model__controls');
  const slideBefore = (await slide.boundingBox())!;
  const box = (await page.locator(selector).boundingBox())!;
  const before = (await orbit(page, selector)).theta;
  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
  await page.mouse.down();
  await page.mouse.move(box.x + box.width / 2 + 250, box.y + box.height / 2, { steps: 10 });
  // Still held: GLightbox moves the slide with the pointer while it drags.
  const slideDuring = (await slide.boundingBox())!;
  await page.mouse.up();

  expect(Math.abs(slideDuring.x - slideBefore.x)).toBeLessThan(1);
  await expect(page.locator('.glightbox-container')).toBeVisible();
  await expect.poll(async () => Math.abs((await orbit(page, selector)).theta - before)).toBeGreaterThan(0.2);
});

for (const [width, height, ratio] of [[1440, 900, 16 / 9], [768, 1024, 1], [390, 844, 1]]) {
  test(`In the lightbox the viewer and its controls fit at ${width}x${height}`, async ({ page }) => {
    await page.setViewportSize({ width, height });
    await serve(page);
    await page.goto(ORIGIN + '/');
    await page.waitForTimeout(250);
    await page.locator('a.media-asset--link').click();
    await load(page, '.glightbox-container model-viewer');

    await expect(async () => {
      const fit = await page.evaluate(() => {
        const viewer = document.querySelector('.glightbox-container model-viewer')!.getBoundingClientRect();
        const slide = document.querySelector('.glightbox-container .ginlined-content')!.getBoundingClientRect();
        const controls = document.querySelector('.glightbox-container .media-3d-model__controls')!.getBoundingClientRect();
        return {
          ratio: viewer.width / viewer.height,
          inside: viewer.left >= slide.left - 0.5 && viewer.right <= slide.right + 0.5,
          controlsOnScreen: controls.bottom <= window.innerHeight,
        };
      });
      expect(fit.ratio).toBeCloseTo(ratio, 1);
      expect(fit.inside).toBe(true);
      expect(fit.controlsOnScreen).toBe(true);
    }).toPass({ timeout: 3000 });
  });
}

test('Embedded in body text, the viewer works at each size, with no lightbox (#2810)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await serve(page);
  await page.goto(ORIGIN + '/embed');
  await expect(page.locator('a.media-asset--link')).toHaveCount(0);

  for (const [size, max] of [['small', 320], ['medium', 480], ['large', 900]] as const) {
    const embed = page.locator(`[data-size="${size}"]`);
    const viewer = embed.locator('model-viewer');
    await viewer.scrollIntoViewIfNeeded();
    await page.waitForFunction((s) => (document.querySelector(`[data-size="${s}"] model-viewer`) as any)?.loaded === true, size, { timeout: 20000 });
    await expect(embed.locator('.media-3d-model__controls')).toBeVisible();

    const box = (await viewer.boundingBox())!;
    expect(box.width).toBeCloseTo(max, 0);
    expect(box.width / box.height).toBeCloseTo(16 / 9, 1);
  }

  // Narrow embeds lay their buttons out two to a line, by the viewer's own
  // width rather than the screen's: Rotate up sits below Rotate left.
  const small = page.locator('[data-size="small"] .media-3d-model__controls');
  const left = (await small.getByRole('button', { name: 'Rotate left' }).boundingBox())!;
  const up = (await small.getByRole('button', { name: 'Rotate up' }).boundingBox())!;
  expect(up.y).toBeGreaterThan(left.y + left.height - 1);
  const large = page.locator('[data-size="large"] .media-3d-model__controls');
  const largeLeft = (await large.getByRole('button', { name: 'Rotate left' }).boundingBox())!;
  const largeDown = (await large.getByRole('button', { name: 'Rotate down' }).boundingBox())!;
  expect(largeDown.y).toBeCloseTo(largeLeft.y, 0);
});

test('With a caption, an embedded viewer keeps its size and its buttons (#2810)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await serve(page);
  await page.goto(ORIGIN + '/embed-captioned');

  for (const [size, max] of [['small', 320], ['medium', 480], ['large', 900]] as const) {
    const figure = page.locator(`figure[data-size="${size}"]`);
    const viewer = figure.locator('model-viewer');
    await viewer.scrollIntoViewIfNeeded();
    await page.waitForFunction((s) => (document.querySelector(`figure[data-size="${s}"] model-viewer`) as any)?.loaded === true, size, { timeout: 20000 });

    // The figure takes the embed's width, rather than shrinking around a
    // viewer that gives it none, so the buttons and caption stay inside.
    const box = (await figure.boundingBox())!;
    expect(box.width).toBeCloseTo(max, 0);
    expect((await viewer.boundingBox())!.width).toBeCloseTo(max, 0);
    for (const part of [figure.locator('.media-3d-model__controls'), figure.locator('figcaption')]) {
      const inner = (await part.boundingBox())!;
      expect(inner.x).toBeGreaterThanOrEqual(box.x - 1);
      expect(inner.x + inner.width).toBeLessThanOrEqual(box.x + box.width + 1);
    }
  }
});

test('In a carousel of media assets, the viewer is as wide as its slide', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await serve(page);
  await page.goto(ORIGIN + '/carousel');
  const slide = (await page.locator('.media-asset--slide').boundingBox())!;
  const viewer = (await page.locator('.media-asset--content model-viewer').boundingBox())!;
  expect(slide.width).toBeGreaterThan(400);
  expect(viewer.width).toBeCloseTo(slide.width, 0);
});

test('Dragging a model in a carousel of media assets turns it, and stays on its slide', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await serve(page);
  await load(page, '.splide__slide.is-active .media-asset--content model-viewer', '/splide');
  const selector = '.splide__slide.is-active .media-asset--content model-viewer';
  const active = () => page.evaluate(() => document.querySelector('.media-carousel .splide__slide.is-active')!.id);
  const slide = await active();

  const box = (await page.locator(selector).boundingBox())!;
  const before = (await orbit(page, selector)).theta;
  await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2);
  await page.mouse.down();
  await page.mouse.move(box.x + box.width / 2 - 250, box.y + box.height / 2, { steps: 10 });
  await page.mouse.up();

  await expect.poll(async () => Math.abs((await orbit(page, selector)).theta - before)).toBeGreaterThan(0.2);
  await page.waitForTimeout(1000);
  expect(await active()).toBe(slide);
});

test('Tab skips the viewer on a hidden slide of a carousel of media assets', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await serve(page);
  await load(page, '.splide__slide.is-active .media-asset--content model-viewer', '/splide');

  // Each stop on the way through the page: which slide's viewer it is, if
  // any, and whether it's on a slide hidden from screen readers.
  const tabThrough = async () => {
    await page.evaluate(() => (document.activeElement as HTMLElement)?.blur());
    const stops: { viewer: string | null, hidden: boolean }[] = [];
    for (let i = 0; i < 40; i++) {
      await page.keyboard.press('Tab');
      stops.push(await page.evaluate(() => {
        const focused = document.activeElement!;
        return {
          viewer: focused.localName === 'model-viewer' ? focused.closest('.splide__slide')!.id : null,
          hidden: !!focused.closest('[aria-hidden="true"]'),
        };
      }));
    }
    expect(stops.filter((stop) => stop.hidden)).toEqual([]);
    return [...new Set(stops.map((stop) => stop.viewer).filter(Boolean))];
  };
  const slides = await page.locator('.media-carousel .splide__slide').evaluateAll((all) => all.map((slide) => slide.id));
  expect(await tabThrough()).toEqual([slides[0]]);

  // On the second slide, its viewer is the one Tab reaches.
  await page.locator('.thumbnail-carousel__slide-button').nth(1).click();
  await expect(page.locator('.media-carousel .splide__slide.is-active')).toHaveId(slides[1]);
  expect(await tabThrough()).toEqual([slides[1]]);
});

test('Without WebGL, a message replaces the viewer and its controls', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.addInitScript(() => {
    const original = HTMLCanvasElement.prototype.getContext;
    HTMLCanvasElement.prototype.getContext = function (type: string, ...rest: any[]) {
      return /webgl/.test(type) ? null : (original as any).call(this, type, ...rest);
    } as any;
  });
  await serve(page);
  await page.goto(ORIGIN + '/');

  const inline = page.locator('.media-asset--content');
  await expect(inline.locator('.media-3d-model__unsupported')).toBeVisible();
  await expect(inline.locator('.media-3d-model__controls')).toBeHidden();
  await expect(inline.locator('model-viewer')).toBeHidden();
});

for (const format of ['ply', 'stl']) {
  test(`A model in ${format.toUpperCase()} format is converted, from this site only, and its controls work (#2811)`, async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 });
    const outside = await serve(page);
    await load(page, undefined, '/format/' + format);

    const viewer = page.locator('.media-asset--content model-viewer');
    expect(await viewer.getAttribute('src')).toMatch(/^blob:/);
    // The lightbox's hidden copy gets the converted model too.
    expect(await page.locator('.media-asset--glightbox-inline model-viewer').getAttribute('src')).toMatch(/^blob:/);

    const before = await orbit(page);
    await page.locator('.media-asset--content').getByRole('button', { name: 'Rotate left' }).click();
    await expect.poll(async () => (await orbit(page)).theta).not.toBeCloseTo(before.theta, 2);

    // Across the box's pixels: how colorful the most colorful one is, and
    // the range of brightness. The PLY keeps its colors, and the STL is
    // grey. Each face the camera sees is lit differently, which shows the
    // STL's normals were worked out: with its zero normals, it's all one
    // shade.
    const pixels = await page.evaluate(async () => {
      const blob = await (document.querySelector('.media-asset--content model-viewer') as any).toBlob({ mimeType: 'image/png' });
      const bitmap = await createImageBitmap(blob);
      const canvas = new OffscreenCanvas(bitmap.width, bitmap.height);
      const context = canvas.getContext('2d')!;
      context.drawImage(bitmap, 0, 0);
      const data = context.getImageData(0, 0, bitmap.width, bitmap.height).data;
      let colorful = 0;
      let darkest = 255;
      let brightest = 0;
      for (let i = 0; i < data.length; i += 4) {
        if (data[i + 3] < 255) {
          continue;
        }
        const [r, g, b] = [data[i], data[i + 1], data[i + 2]];
        colorful = Math.max(colorful, Math.max(r, g, b) - Math.min(r, g, b));
        darkest = Math.min(darkest, (r + g + b) / 3);
        brightest = Math.max(brightest, (r + g + b) / 3);
      }
      return { colorful, range: brightest - darkest };
    });
    if (format === 'ply') {
      expect(pixels.colorful).toBeGreaterThan(60);
    }
    else {
      expect(pixels.colorful).toBeLessThan(15);
      // About 29, and 10 when the normals are left at zero.
      expect(pixels.range).toBeGreaterThan(17);
    }

    expect(outside).toEqual([]);
  });
}

test('The lightbox shows a converted model (#2811)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await serve(page);
  await page.goto(ORIGIN + '/format/ply');
  await page.getByRole('link', { name: 'Expand + 3D model: Test box' }).click();
  await load(page, '.glightbox-container model-viewer');
  expect(await page.locator('.glightbox-container model-viewer').getAttribute('src')).toMatch(/^blob:/);
});

/**
 * Holds back the model file until the returned function is called.
 */
async function holdModel(page: Page, pathname: string, broken = false): Promise<() => void> {
  let release!: () => void;
  const held = new Promise<void>((resolve) => {
    release = resolve;
  });
  await page.route(ORIGIN + pathname, async (route) => {
    await held;
    await (broken ? route.fulfill({ contentType: 'model/gltf-binary', body: 'not a model' }) : route.fallback());
  });
  return release;
}

test('A model that can\'t be converted shows the message, and screen readers are told (#2811)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await serve(page);
  await page.goto(ORIGIN + '/format/broken');
  const inline = page.locator('.media-asset--content');
  const message = inline.locator('.media-3d-model__unsupported');
  await expect(message).toBeVisible({ timeout: 20000 });
  await expect(inline.locator('.media-3d-model__controls')).toBeHidden();
  // Once, though the lightbox has a hidden copy of the viewer.
  expect(await page.evaluate(() => (window as any).announced)).toEqual(["This 3D model can't be displayed. The file may be damaged, or your browser may not support 3D models."]);
});

test('Focus on the controls of a model that fails to load moves to the message (WCAG 2.4.3, #2811)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await serve(page);
  const release = await holdModel(page, '/model.glb', true);
  await page.goto(ORIGIN + '/');
  const rotate = page.locator('.media-asset--content').getByRole('button', { name: 'Rotate left' });
  await rotate.scrollIntoViewIfNeeded();
  await rotate.focus();
  release();

  const message = page.locator('.media-asset--content .media-3d-model__unsupported');
  await expect(message).toBeVisible({ timeout: 20000 });
  await expect(message).toBeFocused();
  // Focus there, the message is read out, so it isn't announced as well.
  expect(await page.evaluate(() => (window as any).announced)).toBeUndefined();
});

test('A converted model\'s controls show once it has loaded (#2811)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await serve(page);
  const release = await holdModel(page, '/model.ply');
  await page.goto(ORIGIN + '/format/ply');
  const controls = page.locator('.media-asset--content .media-3d-model__controls');
  await page.waitForTimeout(500);
  await expect(controls).toBeHidden();
  release();
  await expect(controls).toBeVisible({ timeout: 20000 });
});

test('A GLB compressed with meshopt loads, with the decoder from this site (#2811)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  const outside = await serve(page);
  await load(page, undefined, '/format/meshopt');
  expect(outside).toEqual([]);
});

test('On the add and edit forms, the current view can be captured as the thumbnail, by keyboard (#2809)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  const outside = await serve(page);
  await page.goto(ORIGIN + '/capture');
  const button = page.getByRole('button', { name: 'Use this view as the thumbnail' });
  await expect(button).toBeVisible({ timeout: 20000 });

  // model-viewer lowers its resolution on a slow device. A slower CPU and
  // a few seconds of turning get it there.
  const cdp = await page.context().newCDPSession(page);
  await cdp.send('Emulation.setCPUThrottlingRate', { rate: 20 });
  for (let i = 0; i < 6; i++) {
    await page.getByRole('button', { name: 'Rotate right' }).click();
    await page.waitForTimeout(500);
  }
  await button.focus();
  await page.keyboard.press('Enter');

  const preview = page.getByRole('img', { name: 'Captured thumbnail' });
  await expect(preview).toBeVisible();
  // model-viewer has a status region of its own, in its shadow root.
  const status = page.locator('.mukurtu-3d-capture__status');
  await expect(status).toHaveAttribute('role', 'status');
  await expect(status).toHaveText('The thumbnail will be this view when you save.');
  const value = await page.locator('[data-mukurtu-3d-capture-value]').inputValue();
  expect(value).toMatch(/^data:image\/png;base64,/);

  // The whole view, at full resolution, not the part a lower resolution
  // leaves.
  const sizes = await page.evaluate(() => {
    const viewer = document.querySelector('model-viewer')!;
    const img = document.querySelector('.mukurtu-3d-capture__preview') as HTMLImageElement;
    return { width: img.naturalWidth, height: img.naturalHeight, viewerWidth: viewer.clientWidth, viewerHeight: viewer.clientHeight };
  });
  expect(sizes.width).toBeGreaterThanOrEqual(sizes.viewerWidth - 1);
  expect(sizes.height).toBeGreaterThanOrEqual(sizes.viewerHeight - 1);

  expect(outside).toEqual([]);
});

test('A capture kept when the form is shown again is shown, and removing the model drops it (#2809)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await serve(page);
  await page.goto(ORIGIN + '/capture-kept');
  await expect(page.getByRole('img', { name: 'Captured thumbnail' })).toBeVisible();
  await expect(page.locator('[data-mukurtu-3d-capture-value]')).toHaveValue(KEPT);

  // What Drupal does when the Remove button's response replaces the widget.
  await page.evaluate(() => (window as any).Drupal.behaviors.mukurtu3dModelThumbnailCapture.detach(document.querySelector('form'), {}, 'unload'));
  await expect(page.locator('[data-mukurtu-3d-capture-value]')).toHaveValue('');
});

test('A thumbnail uploaded after a capture replaces the capture (#2809)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await serve(page);
  await page.goto(ORIGIN + '/capture-kept');
  await expect(page.getByRole('img', { name: 'Captured thumbnail' })).toBeVisible();

  await page.getByLabel('Thumbnail').setInputFiles({ name: 'basket.png', mimeType: 'image/png', buffer: Buffer.from(KEPT.split(',')[1], 'base64') });
  await expect(page.locator('[data-mukurtu-3d-capture-value]')).toHaveValue('');
  await expect(page.getByRole('img', { name: 'Captured thumbnail' })).toBeHidden();
  await expect(page.locator('.mukurtu-3d-capture__status')).toHaveText('');
});

/**
 * Requests for the viewer's script, the converter and the model files.
 */
function heavyRequests(page: Page): string[] {
  const seen: string[] = [];
  page.on('request', (request) => {
    const name = new URL(request.url()).pathname.split('/').pop()!;
    if (/^model(-viewer\.min|-3d-convert\.min)?\.(js|glb|ply)$/.test(name)) {
      seen.push(name);
    }
  });
  return seen;
}

test('Until Load 3D model is pressed, neither the viewer nor the model downloads (#2911)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  const outside = await serve(page);
  const heavy = heavyRequests(page);
  await page.goto(ORIGIN + '/on-click');

  const inline = page.locator('.media-asset--content');
  const button = inline.getByRole('button', { name: /^Load 3D model ?: Test box$/ });
  await button.scrollIntoViewIfNeeded();
  await expect(button).toBeVisible();
  await expect(inline.locator('.media-3d-model__poster')).toBeVisible();
  await expect(inline.locator('model-viewer')).toBeHidden();
  await expect(inline.locator('.media-3d-model__controls')).toBeHidden();
  await page.waitForTimeout(1500);
  expect(heavy).toEqual([]);
  expect(await page.evaluate(() => !!customElements.get('model-viewer'))).toBe(false);

  // The button takes the viewer's 16:9 box, so nothing moves when it loads.
  const before = (await inline.locator('.media-3d-model__load').boundingBox())!;
  expect(before.width / before.height).toBeCloseTo(16 / 9, 1);
  await button.click();
  await page.waitForFunction(() => (document.querySelector('.media-asset--content model-viewer') as any)?.loaded === true, null, { timeout: 20000 });
  const after = (await inline.locator('model-viewer').boundingBox())!;
  expect(after.y).toBeCloseTo(before.y, 0);
  expect(after.height).toBeCloseTo(before.height, 0);

  expect(heavy.sort()).toEqual(['model-viewer.min.js', 'model.glb']);
  expect(outside).toEqual([]);
});

test('Pressing Load 3D model by keyboard shows the viewer and its controls, with focus in the viewer (WCAG 2.1.1, 2.4.3)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await serve(page);
  await page.goto(ORIGIN + '/on-click');

  const inline = page.locator('.media-asset--content');
  await inline.getByRole('button', { name: /^Load 3D model ?: Test box$/ }).focus();
  await page.keyboard.press('Enter');
  await expect(inline.locator('model-viewer')).toBeVisible();
  await expect(inline.locator('.media-3d-model__load')).toBeHidden();
  await expect(inline.locator('.media-3d-model__controls')).toBeVisible();
  await expect.poll(() => active(page)).toBe('VIEWER');

  // The arrow keys turn the model straight away.
  await page.waitForFunction(() => (document.querySelector('.media-asset--content model-viewer') as any)?.loaded === true, null, { timeout: 20000 });
  const start = await orbit(page);
  await page.keyboard.press('ArrowLeft');
  await expect.poll(async () => (await orbit(page)).theta).not.toBeCloseTo(start.theta, 2);
});

test('Opening the lightbox loads the model there, with no button to press (#2911)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await serve(page);
  const heavy = heavyRequests(page);
  await page.goto(ORIGIN + '/on-click');
  await page.waitForTimeout(250);

  await page.locator('a.media-asset--link').click();
  await load(page, '.glightbox-container model-viewer');
  await expect(page.locator('.glightbox-container .media-3d-model__load')).toBeHidden();
  await expect(page.locator('.glightbox-container .media-3d-model__controls')).toBeVisible();
  // The page's copy still waits for its button.
  await expect(page.locator('.media-asset--content .media-3d-model__load-button')).toBeAttached();
  await expect(page.locator('.media-asset--content model-viewer')).toBeHidden();
  expect(heavy.sort()).toEqual(['model-viewer.min.js', 'model.glb']);
});

test('A model converted in the browser is converted only after Load 3D model (#2911, #2811)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await serve(page);
  const heavy = heavyRequests(page);
  await page.goto(ORIGIN + '/on-click-ply');

  const button = page.locator('.media-asset--content').getByRole('button', { name: /^Load 3D model ?: Test box$/ });
  await button.scrollIntoViewIfNeeded();
  await page.waitForTimeout(1500);
  expect(heavy).toEqual([]);

  await button.click();
  await page.waitForFunction(() => (document.querySelector('.media-asset--content model-viewer') as any)?.loaded === true, null, { timeout: 20000 });
  expect(await page.locator('.media-asset--content model-viewer').getAttribute('src')).toMatch(/^blob:/);
  await expect(page.locator('.media-asset--content .media-3d-model__controls')).toBeVisible();
  expect(heavy.sort()).toEqual(['model-3d-convert.min.js', 'model-viewer.min.js', 'model.ply']);
});

test('Without WebGL, the message shows in place of the Load 3D model button (#2911)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await page.addInitScript(() => {
    const original = HTMLCanvasElement.prototype.getContext;
    HTMLCanvasElement.prototype.getContext = function (type: string, ...rest: any[]) {
      return /webgl/.test(type) ? null : (original as any).call(this, type, ...rest);
    } as any;
  });
  await serve(page);
  await page.goto(ORIGIN + '/on-click');

  const inline = page.locator('.media-asset--content');
  await expect(inline.locator('.media-3d-model__unsupported')).toBeVisible();
  await expect(inline.locator('.media-3d-model__load')).toBeHidden();
  await expect(inline.locator('model-viewer')).toBeHidden();
});
