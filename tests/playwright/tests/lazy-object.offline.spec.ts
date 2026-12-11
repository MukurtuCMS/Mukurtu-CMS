import { test, expect, Page } from '@playwright/test';
import path = require('path');

/**
 * PDF embeds on item pages load only when they are about to be seen.
 *
 * <object> has no loading="lazy", so the item page templates put the PDF's
 * URL in data-mukurtu-lazy-data and lazy-object.js sets the real data
 * attribute when the embed nears the screen. The hidden copy the lightbox
 * clones never nears the screen, so media-asset-glightbox.js loads the
 * lightbox's copy when its slide opens.
 *
 * Runs against the real GLightbox and the theme's scripts; Drupal and once
 * are stubbed, and any PDF request is answered locally.
 */

const THEME_DIR = path.join(__dirname, '../../../themes/mukurtu_v4');

const EMBED = (id: string) => `<object data-mukurtu-lazy-data="/files/${id}.pdf#navpanes=0" type="application/pdf" title="Document: ${id}">
  <p>This PDF cannot be displayed inline.</p>
</object>`;

async function load(page: Page, body: string): Promise<void> {
  // Headless Chromium has no PDF viewer and may never request the file, so
  // the tests check the data attribute rather than counting requests.
  await page.route('**/*.pdf', (route) => route.fulfill({ status: 200, contentType: 'application/pdf', body: '%PDF-1.4\n%%EOF\n' }));
  await page.goto('http://localhost/fixture');
  await page.setContent(`<!DOCTYPE html><html><head><title>Lazy PDF fixture</title></head><body>${body}</body></html>`);
  await page.addStyleTag({ path: path.join(THEME_DIR, 'libraries/glightbox/glightbox.min.css') });
  await page.addStyleTag({ content: '.media-asset--glightbox-inline { display: none; }' });
  await page.addScriptTag({
    content: `
      window.Drupal = { behaviors: {} };
      window.once = function (id, selector, context) {
        var attr = 'data-once-' + id;
        var els = Array.prototype.filter.call((context || document).querySelectorAll(selector), function (el) {
          return !el.hasAttribute(attr);
        });
        els.forEach(function (el) { el.setAttribute(attr, ''); });
        return els;
      };
    `,
  });
  await page.addScriptTag({ path: path.join(THEME_DIR, 'js/lazy-object.js') });
  await page.addScriptTag({ path: path.join(THEME_DIR, 'libraries/glightbox/glightbox.min.js') });
  await page.addScriptTag({ path: path.join(THEME_DIR, 'js/media-stop.js') });
  await page.addScriptTag({ path: path.join(THEME_DIR, 'js/media-asset-glightbox.js') });
  await page.evaluate(() => {
    const { behaviors } = (window as any).Drupal;
    behaviors.mukurtuLazyObject.attach(document);
    behaviors.mediaAssetGLightbox.attach(document);
  });
  // Past the lightbox behavior's 100ms delay before it creates the lightbox.
  await page.waitForTimeout(250);
}

async function loaded(page: Page, selector: string): Promise<boolean> {
  return page.locator(selector).evaluate((el) => el.hasAttribute('data') && !el.hasAttribute('data-mukurtu-lazy-data'));
}

test.beforeEach(async ({ page }) => {
  await page.route('http://localhost/fixture', (route) => route.fulfill({ status: 200, contentType: 'text/html', body: '<!DOCTYPE html><title>x</title>' }));
});

test('An embed on screen loads; one far below waits until scrolled to', async ({ page }) => {
  await load(page, `
    <div id="near">${EMBED('near')}</div>
    <div style="block-size: 5000px"></div>
    <div id="far">${EMBED('far')}</div>
  `);

  await expect.poll(() => loaded(page, '#near object')).toBe(true);
  expect(await loaded(page, '#far object')).toBe(false);

  await page.locator('#far').scrollIntoViewIfNeeded();
  await expect.poll(() => loaded(page, '#far object')).toBe(true);
  expect(await page.locator('#far object').getAttribute('data')).toBe('/files/far.pdf#navpanes=0');
});

test('The hidden lightbox copy does not load until its slide opens', async ({ page }) => {
  await load(page, `
    <div class="media-asset--slide">
      <div class="media media--document">
        <div id="visible">${EMBED('doc')}</div>
        <div id="document-1" class="media-asset--glightbox-inline">
          <div class="media media--document">${EMBED('doc')}</div>
        </div>
      </div>
      <a href="#document-1" data-type="inline" class="media-asset--link button">Expand +</a>
    </div>
  `);

  await expect.poll(() => loaded(page, '#visible object')).toBe(true);
  await page.waitForTimeout(300);
  expect(await loaded(page, '.media-asset--slide #document-1 object')).toBe(false);

  await page.locator('a.media-asset--link').click();
  await expect(page.locator('.glightbox-container')).toBeVisible();
  const slideObject = '.glightbox-container .gslide.current object';
  await expect.poll(() => loaded(page, slideObject)).toBe(true);
  expect(await page.locator(slideObject).getAttribute('data')).toBe('/files/doc.pdf#navpanes=0');
  // The page's own hidden copy is still untouched.
  expect(await loaded(page, '.media-asset--slide #document-1 object')).toBe(false);
});
