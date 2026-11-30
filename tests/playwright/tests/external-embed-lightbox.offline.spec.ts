import { test, expect, Page } from '@playwright/test';
import path = require('path');

/**
 * Issue #336: Sketchfab's embed code with "Fixed size" off has no height on
 * its iframe and adds a credit line of links under it. These check the 16:9
 * sizing on the page and in the lightbox, the lightbox Tab order through the
 * credit links and Klaro's consent notice, and the credit line's colors.
 *
 * Same approach as remote-video-lightbox.spec.ts: markup mirroring
 * media--external-embed--media-assets.html.twig, with the real GLightbox
 * library and the real compiled theme CSS and JS.
 */

const THEME_DIR = path.join(__dirname, '../../../themes/mukurtu_v4');

// The Full HTML filter keeps these attributes (see
// mukurtu_core_update_40232()); style attributes are stripped, so none here.
// src is about:blank so the test needs no network.
const IFRAME = '<iframe title="Bowl" frameborder="0" allowfullscreen allow="autoplay; fullscreen; xr-spatial-tracking" src="about:blank"></iframe>';
const CREDIT = '<p><a href="https://example.com/model" class="ext">Bowl</a> by <a href="https://example.com/author" class="ext">Author</a> on <a href="https://example.com/" class="ext">Sketchfab</a></p>';

// What Klaro leaves before consent: the iframe hidden in place, and a notice
// with a button and a link, in a placeholder named for the service.
const BLOCKED = `
  <div>
    <div data-type="placeholder" data-name="sketchfab">
      <div class="klaro cm-as-context-notice"><div class="context-notice">
        <p>Load external content supplied by Sketchfab?</p>
        <p class="cm-buttons"><button type="button" class="cm-btn cm-btn-success">Yes (this time)</button></p>
        <p class="cm-dialog-link"><a href="#" rel="open-consent-manager">Manage privacy settings</a></p>
      </div></div>
    </div>
    <iframe title="Bowl" frameborder="0" allowfullscreen allow="autoplay; fullscreen" data-src="about:blank" data-name="sketchfab" style="display: none"></iframe>
  </div>`;

// Stands in for Klaro on the page's own notice, which has Klaro's handlers:
// its button loads every copy of the embed and hides every copy of the
// notice, and its link opens Klaro's dialog. The lightbox's copy has none.
async function stubKlaro(page: Page) {
  await page.evaluate(() => {
    const original = document.querySelector('.media-asset--content [data-type="placeholder"]')!;
    original.querySelector('button')!.addEventListener('click', () => {
      (window as any).consented = true;
      document.querySelectorAll<HTMLIFrameElement>('iframe[data-name="sketchfab"]').forEach((iframe) => {
        iframe.src = iframe.dataset.src!;
        iframe.style.display = '';
      });
      document.querySelectorAll<HTMLElement>('[data-type="placeholder"][data-name="sketchfab"]').forEach((el) => {
        el.style.display = 'none';
      });
    });
    original.querySelector('a')!.addEventListener('click', (e) => {
      e.preventDefault();
      (window as any).dialogOpened = true;
    });
  });
}

function fixture(embed: string): string {
  const field = `<div class="field field--name-field-media-external-embed field__item"><div class="sketchfab-embed-wrapper">${embed}</div></div>`;
  return `
    <div class="media-asset--slide">
      <div class="media media--external_embed">
        <div class="media-asset--content">${field}</div>
        <div id="external-embed-1" class="media-asset--glightbox-inline">
          <div class="media media--external-embed">${field}</div>
        </div>
      </div>
      <div class="media-asset--actions">
        <a href="#external-embed-1" data-type="inline" class="media-asset--link button">Expand +</a>
      </div>
    </div>`;
}

async function load(page: Page, embed: string) {
  await page.setContent(`<!DOCTYPE html><html><head><title>External embed lightbox fixture</title></head><body><main style="inline-size: 843px">${fixture(embed)}</main></body></html>`);
  await page.addStyleTag({ path: path.join(THEME_DIR, 'libraries/glightbox/glightbox.min.css') });
  await page.addStyleTag({ path: path.join(THEME_DIR, 'css/style.css') });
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
  await page.addScriptTag({ path: path.join(THEME_DIR, 'libraries/glightbox/glightbox.min.js') });
  await page.addScriptTag({ path: path.join(THEME_DIR, 'js/media-stop.js') });
  await page.addScriptTag({ path: path.join(THEME_DIR, 'js/media-asset-glightbox.js') });
  await page.evaluate(() => (window as any).Drupal.behaviors.mediaAssetGLightbox.attach(document));
  // Past the behavior's 100ms delay before it creates the lightbox.
  await page.waitForTimeout(250);
}

async function open(page: Page) {
  await page.locator('a.media-asset--link').click();
  await expect(page.locator('.glightbox-container')).toBeVisible();
}

async function active(page: Page): Promise<string> {
  return page.evaluate(() => {
    const el = document.activeElement as HTMLElement;
    return el.classList.contains('gclose') ? 'Close' : `${el.tagName} ${el.textContent!.trim()}`.trim();
  });
}

test('An embed without a height is 16:9 on the page, not 150px tall', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await load(page, IFRAME + CREDIT);

  const box = (await page.locator('.media-asset--content iframe').boundingBox())!;
  expect(box.width).toBeCloseTo(843, 0);
  expect(box.width / box.height).toBeCloseTo(16 / 9, 1);
});

for (const [width, height] of [[320, 640], [768, 1024], [1440, 900], [1440, 600]]) {
  test(`In the lightbox it is 16:9 and fits inside the slide at ${width}x${height}`, async ({ page }) => {
    await page.setViewportSize({ width, height });
    await load(page, IFRAME + CREDIT);
    await open(page);

    const iframe = page.locator('.glightbox-container iframe');
    // Measured once GLightbox's opening transition has settled.
    await expect(async () => {
      const box = (await iframe.boundingBox())!;
      expect(box.width / box.height).toBeCloseTo(16 / 9, 1);
    }).toPass({ timeout: 3000 });

    const fits = await iframe.evaluate((el) => {
      const r = el.getBoundingClientRect();
      const slide = el.closest('.ginlined-content')!.getBoundingClientRect();
      return r.left >= slide.left - 0.5 && r.right <= slide.right + 0.5 && r.bottom <= window.innerHeight;
    });
    expect(fits).toBe(true);
  });
}

test('Tab moves from the viewer through the credit links to Close', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await load(page, IFRAME + CREDIT);
  await open(page);

  await page.locator('.gclose').focus();
  await page.keyboard.press('Tab');
  expect(await active(page)).toBe('IFRAME');

  // Tab inside a cross-origin iframe is the embed's own, and when it leaves
  // the iframe the browser moves focus by its own rules: Chrome to the next
  // link, while Firefox on macOS skips links and buttons and left the
  // lightbox, after which Tab went back to the iframe. Every browser stops
  // on the guard after the iframe, which is what this does.
  await page.locator('.glightbox-container .media-asset--focus-guard[data-side="after"]').focus();
  const order: string[] = [await active(page)];
  for (let i = 0; i < 4; i++) {
    await page.keyboard.press('Tab');
    order.push(await active(page));
  }
  expect(order).toEqual(['A Bowl', 'A Author', 'A Sketchfab', 'Close', 'IFRAME']);

  await page.locator('.gclose').focus();
  await page.keyboard.press('Shift+Tab');
  expect(await active(page)).toBe('A Sketchfab');
});

test('Shift+Tab out of the viewer goes to Close, by the guard before it', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await load(page, IFRAME + CREDIT);
  await open(page);

  await page.locator('.gclose').focus();
  await page.keyboard.press('Tab');
  await page.locator('.glightbox-container .media-asset--focus-guard[data-side="before"]').focus();
  expect(await active(page)).toBe('Close');
});

test('Tab from something that is not a stop goes on from there, not back to the start', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await load(page, IFRAME + CREDIT);
  await open(page);

  // Something focusable between the viewer and the credit links.
  await page.evaluate(() => {
    const span = document.createElement('span');
    span.id = 'between';
    span.tabIndex = -1;
    span.textContent = 'between';
    document.querySelector('.glightbox-container iframe')!.after(span);
  });
  await page.locator('#between').focus();
  await page.keyboard.press('Tab');
  expect(await active(page)).toBe('A Bowl');

  await page.locator('#between').focus();
  await page.keyboard.press('Shift+Tab');
  expect(await active(page)).toBe('IFRAME');
});

test('In the lightbox, the consent button loads the embed and focus moves to it (WCAG 2.1.1, 2.4.3)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await load(page, BLOCKED + CREDIT);
  await stubKlaro(page);
  await open(page);

  const lightbox = page.locator('.glightbox-container');
  await lightbox.getByRole('button', { name: 'Yes (this time)' }).focus();
  await page.keyboard.press('Enter');

  expect(await page.evaluate(() => (window as any).consented)).toBe(true);
  await expect(lightbox.locator('iframe')).toBeVisible();
  await expect(lightbox.locator('.cm-as-context-notice')).toBeHidden();
  await expect.poll(() => active(page)).toBe('IFRAME');
});

test('In the lightbox, Manage privacy settings opens Klaro\'s dialog', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await load(page, BLOCKED + CREDIT);
  await stubKlaro(page);
  await open(page);

  await page.locator('.glightbox-container').getByRole('link', { name: 'Manage privacy settings' }).click();
  expect(await page.evaluate(() => (window as any).dialogOpened)).toBe(true);
});

test('Before consent, Tab reaches the consent notice and Close (WCAG 2.1.1)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await load(page, BLOCKED + CREDIT);
  await open(page);

  await page.locator('.gclose').focus();
  const order: string[] = [];
  for (let i = 0; i < 6; i++) {
    await page.keyboard.press('Tab');
    order.push(await active(page));
  }
  expect(order).toEqual([
    'BUTTON Yes (this time)',
    'A Manage privacy settings',
    'A Bowl',
    'A Author',
    'A Sketchfab',
    'Close',
  ]);
});

test('The consent notice shows the embed\'s thumbnail behind it, on the page and in the lightbox', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await load(page, BLOCKED + CREDIT);
  // What mukurtu_v4_preprocess_media() adds for an external embed with a
  // thumbnail. A data URL, so the test needs no network.
  const thumbnail = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAYAAAD0In+KAAAAEUlEQVR42mP8z8DwnwEIGAEAD/4C/vZkG/MAAAAASUVORK5CYII=';
  await page.evaluate((url) => {
    document.querySelectorAll('.media--external_embed, .media--external-embed').forEach((el) => el.setAttribute('data-consent-preview', url));
  }, thumbnail);
  await page.addScriptTag({ path: path.join(THEME_DIR, 'js/external-embed-consent-preview.js') });
  await page.evaluate(() => (window as any).Drupal.behaviors.mukurtuExternalEmbedConsentPreview.attach(document));
  await open(page);

  for (const root of ['.media-asset--content', '.glightbox-container']) {
    const placeholder = page.locator(`${root} [data-type="placeholder"]`);
    await expect(placeholder).toHaveCSS('background-image', /data:image\/png/);
    await expect(placeholder.locator('.context-notice')).toHaveCSS('background-color', 'rgba(250, 250, 250, 0.75)');
  }
});

test('The credit line is white in the lightbox, and Klaro keeps its own colors (WCAG 1.4.3)', async ({ page }) => {
  await page.setViewportSize({ width: 1440, height: 900 });
  await load(page, BLOCKED + CREDIT);
  await open(page);

  const slide = page.locator('.glightbox-container .ginlined-content');
  for (const el of await slide.locator(':scope .sketchfab-embed-wrapper > p, :scope .sketchfab-embed-wrapper > p a').all()) {
    await expect(el).toHaveCSS('color', 'rgb(255, 255, 255)');
  }
  await expect(slide.locator('.klaro p').first()).not.toHaveCSS('color', 'rgb(255, 255, 255)');
});
