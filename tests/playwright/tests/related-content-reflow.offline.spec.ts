import { test, expect, Page } from '@playwright/test';
import fs = require('fs');
import path = require('path');

/**
 * Related Content cards on a full content page made the page scroll
 * sideways on a phone (WCAG 1.4.10 Reflow) when a card's image hadn't
 * loaded. Below md the grid had a single bare `1fr` column, which is
 * `minmax(auto, 1fr)` and so can't shrink below its content's min-content
 * width. A broken image shows its alt text instead, and migrated images
 * often use the file name as alt text, a single word too wide for a phone.
 * A card title that is one long word, such as a file name or a URL, spilled
 * out of its card the same way.
 *
 * Tests against the real compiled theme CSS with a static fixture that
 * mirrors mukurtu-related-content-grouped.html.twig inside a Digital
 * Heritage page, so it needs no site content and runs in the `offline`
 * project.
 */

const THEME_DIR = path.join(__dirname, '../../../themes/mukurtu_v4');
const THEME_CSS = fs.readFileSync(path.join(THEME_DIR, 'css/style.css'), 'utf8');

// The card image as the image style renders it: no width or height, and
// the file name as its alt text, as on migrated content.
const ALT = '1684.09.19.00_page1petitions_masa_na_45X_0030_0058_0001.jpg';
const IMG: Record<string, string> = {
  // An image that fails, such as a missing source file.
  broken: `<img loading="lazy" src="https://layout.test/broken.jpg" alt="${ALT}">`,
  // An image that hasn't arrived yet.
  pending: `<img loading="lazy" src="https://layout.test/pending.jpg" alt="${ALT}">`,
  // A loaded 480px image, the image style's width.
  loaded: `<img loading="lazy" src="data:image/svg+xml,${encodeURIComponent("<svg xmlns='http://www.w3.org/2000/svg' width='480' height='360'><rect width='100%' height='100%' fill='%23865'/></svg>")}" alt="${ALT}">`,
};

const card = (title: string, img: string) => `
  <div class="field__item" data-source="other" data-vocabulary="">
    <article>
      <div class="featured-item__media">
        <div class="media media--image">
          <div class="field field--name-field-media-image field--type-image field--label-hidden field__item">${img}</div>
        </div>
      </div>
      <div class="featured-item__body">
        <div class="featured-item__type">Digital Heritage</div>
        <h3><a href="#" class="featured-item__title-link">${title}</a></h3>
      </div>
    </article>
  </div>`;

const html = (img: string, titles = ['Copy of Petition of Captain Tom and Other Indians to the Massachusetts General Court', 'Letter']) => `<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Related content fixture</title><style>${THEME_CSS}</style></head><body>
  <div class="layout-container"><main role="main">
    <article><div class="full-node"><div class="full-node__grid">
      <div class="full-node__main"><div class="full-node__content"><div><div class="related-content">
        <div class="field--name-field-all-related-content"><div class="field__items">
          ${titles.map((t) => card(t, img)).join('')}
        </div></div>
      </div></div></div></div>
    </div></div></article>
  </main></div>
</body></html>`;

async function open(p: Page, img: string, width: number, titles?: string[]): Promise<void> {
  await p.setViewportSize({ width, height: 800 });
  await p.route('https://layout.test/broken.jpg', (route) => route.fulfill({ status: 404, body: '' }));
  // Never answered, so the image stays loading.
  await p.route('https://layout.test/pending.jpg', () => {});
  await p.route('https://layout.test/', (route) => route.fulfill({ status: 200, contentType: 'text/html', body: html(img, titles) }));
  await p.goto('https://layout.test/', { waitUntil: 'domcontentloaded' });
  await p.locator('.field--name-field-all-related-content img').first().scrollIntoViewIfNeeded();
  // Wait until each image has loaded or failed, except the one that never
  // answers, so a broken image is showing its alt text before measuring.
  await p.waitForFunction(() => [...document.images].every((i) => i.complete || i.src.endsWith('/pending.jpg')));
}

for (const [state, img] of Object.entries(IMG)) {
  for (const width of [320, 412, 600]) {
    test(`Related Content cards with a ${state} image fit ${width}px`, async ({ page }) => {
      await open(page, img, width);
      expect(await page.evaluate(() => document.documentElement.scrollWidth), 'the page does not scroll sideways').toBeLessThanOrEqual(width);

      const items = page.locator('.field--name-field-all-related-content .field__items');
      const box = (await items.boundingBox())!;
      for (const article of await page.locator('.field__items > .field__item > article').all()) {
        const a = (await article.boundingBox())!;
        expect(a.x + a.width, 'the card ends inside its grid').toBeLessThanOrEqual(box.x + box.width + 0.5);
      }

      // Still one card per row on a phone.
      const tops = await page.locator('.field__items > .field__item').evaluateAll((els) => els.map((e) => Math.round(e.getBoundingClientRect().top)));
      expect(new Set(tops).size, 'cards stack in one column').toBe(tops.length);
    });
  }
}

// Titles that are one long word, as migrated content often has.
const LONG_TITLES = [
  'Copy_of_Petition_of_Captain_Tom_and_Other_Indians_Massachusetts.jpg',
  'https://www.example.org/reviews/showrev.php?id=1234567890123456789012345678901234567890',
  'Letter',
  'Deed',
];

for (const width of [320, 1280]) {
  test(`A Related Content card title that is one long word stays in its card at ${width}px`, async ({ page }) => {
    await open(page, IMG.loaded, width, LONG_TITLES);
    expect(await page.evaluate(() => document.documentElement.scrollWidth), 'the page does not scroll sideways').toBeLessThanOrEqual(width);
    for (const item of await page.locator('.field__items > .field__item').all()) {
      const card = (await item.boundingBox())!;
      const title = (await item.locator('.featured-item__title-link').evaluate((el) => {
        const rects = [...el.getClientRects()];
        return { left: Math.min(...rects.map((r) => r.left)), right: Math.max(...rects.map((r) => r.right)) };
      }));
      expect(title.right, 'the title ends inside its card').toBeLessThanOrEqual(card.x + card.width + 0.5);
      expect(title.left, 'the title starts inside its card').toBeGreaterThanOrEqual(card.x - 0.5);
    }
  });
}

test('Ordinary card titles still break only between words', async ({ page }) => {
  await open(page, IMG.loaded, 1280, ['Petition of the Mashpee Proprietors', 'Letter', 'Deed', 'Map']);
  const word = await page.locator('.featured-item__title-link').first().evaluate((el) => {
    // "Proprietors" is the longest word; it must stay on one line.
    const text = el.firstChild as Text;
    const start = text.data.indexOf('Proprietors');
    const range = document.createRange();
    range.setStart(text, start);
    range.setEnd(text, start + 'Proprietors'.length);
    return new Set([...range.getClientRects()].map((r) => Math.round(r.top))).size;
  });
  expect(word, '"Proprietors" stays on one line').toBe(1);
});
