import { test, expect, Page } from '@playwright/test';
import fs = require('fs');
import path = require('path');

/**
 * Issue #3051: a long unbroken word in a text field, usually a URL pasted as
 * plain text, made the whole page scroll sideways on a narrow screen (WCAG
 * 1.4.10 Reflow). Text fields now break such a word mid-word when it can't
 * fit, including inside External Links' no-wrap span, and fixed-width
 * iframes shrink to the field. Table cells only break a word too long for
 * the cell, so table columns keep their widths. The Digital Heritage External
 * Links field, a link field, gets the same no-wrap span fix.
 *
 * Tests against the real compiled theme CSS with a static fixture that
 * mirrors a Digital Heritage item's full page, so it needs no site content
 * and runs in the `offline` project.
 */

const THEME_DIR = path.join(__dirname, '../../../themes/mukurtu_v4');
const THEME_CSS = fs.readFileSync(path.join(THEME_DIR, 'css/style.css'), 'utf8');

// The rule External Links (extlink.css) puts on the span it wraps around a
// link's last word and icon (extlink.js). It isn't in this repository.
const EXTLINK_CSS = '.extlink-nobreak { white-space: nowrap; }';

const URL = 'https://www.example.org/reviews/showrev.php?id=1234567890123456789012345678901234567890';

// Every field type the fix covers, as field.html.twig renders it.
const FIELD_TYPES = ['text', 'text-long', 'text-with-summary', 'string', 'string-long'];

const field = (name: string, type: string, body: string, label = '') => `
  <div class="field field--name-${name} field--type-${type} field--label-${label ? 'above' : 'hidden'}">
    ${label ? `<div class="field__label">${label}</div>` : ''}
    <div class="field__item">${body}</div>
  </div>`;

// A linked URL as External Links leaves it: the URL is the link's only, and
// so last, word, and the span holds it together with the icon.
const EXTLINK = `<a href="${URL}" class="ext"><span class="extlink-nobreak">${URL}<svg focusable="false" width="1em" height="1em" class="ext" role="img" aria-label="(link is external)"></svg></span></a>`;

// Mirrors node--digital-heritage--full.html.twig: Description in the main
// column, and Rights and Usage (plain long text) and External Links with a
// bare URL as its text in the sidebar.
const DH_PAGE = `
  <div class="layout-container"><main role="main">
    <article><div class="full-node"><div class="full-node__grid">
      <div class="full-node__main"><div class="full-node__content">
        ${field('field-description', 'text-long', `
          <p id="plain">Source: ${URL}</p>
          <p id="linked">Linked: ${EXTLINK}</p>
          <p id="ordinary">The <span id="word">Passamaquoddy</span> petition was written in English.</p>
          <p><iframe id="embed" width="640" height="360" title="Video" src="about:blank"></iframe></p>
        `, 'Description')}
      </div></div>
      <div class="full-node__list"><aside class="full-node__sidebar"><div class="sidebar-section">
        ${field('field-rights-and-usage', 'string-long', `Rights: ${URL}`, 'Rights and Usage')}
        ${field('field-external-links', 'link', EXTLINK, 'External Links')}
      </div></aside></div>
    </div></div></article>
  </main></div>`;

function html(main: string): string {
  return `<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Text field reflow fixture</title><style>${THEME_CSS}</style><style>${EXTLINK_CSS}</style></head><body>${main}</body></html>`;
}

async function open(p: Page, main: string, width: number): Promise<void> {
  await p.setViewportSize({ width, height: 800 });
  await p.setContent(html(main));
}

async function pageWidth(p: Page): Promise<number> {
  return p.evaluate(() => document.documentElement.scrollWidth);
}

for (const width of [320, 412]) {
  test(`Digital Heritage page with long URLs fits ${width}px`, async ({ page }) => {
    await open(page, DH_PAGE, width);
    expect(await pageWidth(page), 'the page does not scroll sideways').toBeLessThanOrEqual(width);

    for (const id of ['plain', 'linked', 'embed']) {
      const box = (await page.locator(`#${id}`).boundingBox())!;
      expect(box.x + box.width, `#${id} ends inside the screen`).toBeLessThanOrEqual(width);
    }
    for (const name of ['rights-and-usage', 'external-links']) {
      const box = (await page.locator(`.field--name-field-${name} .field__item`).boundingBox())!;
      expect(box.x + box.width, `${name} ends inside the screen`).toBeLessThanOrEqual(width);
      // The text itself must fit, not just its box.
      const overflow = await page.locator(`.field--name-field-${name} .field__item`).evaluate((el) => el.scrollWidth - el.clientWidth);
      expect(overflow, `${name} text fits its box`).toBeLessThanOrEqual(0);
    }

    // An ordinary word that fits on a line still isn't broken.
    const lines = await page.locator('#word').evaluate((el) => el.getClientRects().length);
    expect(lines, 'an ordinary word stays on one line').toBe(1);
  });
}

for (const type of FIELD_TYPES) {
  test(`A long URL in a ${type} field fits 320px`, async ({ page }) => {
    await open(page, `<main>${field('field-test', type, `<span id="url">${URL}</span>`)}</main>`, 320);
    expect(await pageWidth(page), 'the page does not scroll sideways').toBeLessThanOrEqual(320);
  });
}

test('A long URL in a field type the fix leaves alone still overflows', async ({ page }) => {
  // Guards the test itself: if the fixture stopped producing an overflow,
  // the tests above would pass without proving anything.
  await open(page, `<main>${field('field-test', 'link', `<span id="url">${URL}</span>`)}</main>`, 320);
  expect(await pageWidth(page)).toBeGreaterThan(320);
});

test('Digital Heritage page with long URLs fits a desktop window', async ({ page }) => {
  await open(page, DH_PAGE, 1280);
  // Before the fix the sidebar's URL pushed even a desktop page wider.
  expect(await pageWidth(page), 'the page does not scroll sideways').toBeLessThanOrEqual(1280);
  const lines = await page.locator('#ordinary').evaluate((el) => {
    const lh = parseFloat(getComputedStyle(el).lineHeight);
    return Math.round(el.getBoundingClientRect().height / lh);
  });
  expect(lines, 'a short paragraph stays on one line').toBe(1);
});

// Mirrors a migrated table of contents: a narrow date column beside long
// link text. Breaking words anywhere in cells would squeeze the date column
// and split "September" even on a wide screen.
const row = (date: string, title: string, page: number) =>
  `<tr><td><span class="date">${date}</span></td><td><a href="#">${title}</a></td><td>${page}</td></tr>`;
const TABLE_PAGE = `<main>${field('body', 'text-with-summary', `
  <table><tbody>
    ${row('September 18', 'Contract of the Corporation of Harvard College with the Overseers of the Plantation and Its Proprietors', 2)}
    ${row('November 25', 'Copy of a letter from the President of the Corporation to the Overseers regarding the Meeting House', 9)}
    ${row('December 10', 'Representation to the Corporation of Harvard College on behalf of the Proprietors of the Plantation', 100)}
  </tbody></table>`)}</main>`;

for (const width of [1280, 768]) {
  test(`Table cells keep whole words at ${width}px`, async ({ page }) => {
    await open(page, TABLE_PAGE, width);
    for (const date of await page.locator('.date').all()) {
      const lines = await date.evaluate((el) => {
        // One line box per word, so a word split across lines shows up as
        // a fragment that starts mid-word.
        const range = document.createRange();
        range.selectNodeContents(el);
        return new Set([...range.getClientRects()].map((r) => Math.round(r.top))).size;
      });
      const words = (await date.textContent())!.split(' ').length;
      expect(lines, `"${await date.textContent()}" breaks only between words`).toBeLessThanOrEqual(words);
    }
    const lastPage = page.locator('td').last();
    const pageLines = await lastPage.evaluate((el) => {
      const range = document.createRange();
      range.selectNodeContents(el);
      return new Set([...range.getClientRects()].map((r) => Math.round(r.top))).size;
    });
    expect(pageLines, 'a page number stays on one line').toBe(1);
  });
}
