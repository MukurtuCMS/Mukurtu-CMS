import { test, expect, Page } from '@playwright/test';
import fs = require('fs');
import path = require('path');

/**
 * BC Sans subsets (#2911, item G).
 *
 * Each BC Sans face is split into a main file (Latin, IPA and combining marks)
 * and smaller Canadian Aboriginal Syllabics and Greek files, which the
 * browser should download only when a page uses those characters.
 *
 * Offline: a stand-in page from a fake origin with the real @font-face rules
 * from the compiled style.css and the real font files.
 */

const THEME_DIR = path.join(__dirname, '../../../themes/mukurtu_v4');
const ORIGIN = 'http://fonts.test';

// The real @font-face rules, pointed at the fake origin.
const FONT_FACES = (fs.readFileSync(path.join(THEME_DIR, 'css/style.css'), 'utf8').match(/@font-face\s*{[^}]*}/g) ?? [])
  .join('\n')
  .replace(/url\("\.\.\/fonts\//g, `url("${ORIGIN}/fonts/`);

/**
 * Opens a page with the given body and returns the font files it downloads.
 */
async function openPage(page: Page, body: string): Promise<string[]> {
  const downloaded: string[] = [];
  await page.route(`${ORIGIN}/fonts/*`, async (route) => {
    const file = path.basename(new URL(route.request().url()).pathname);
    downloaded.push(file);
    await route.fulfill({ body: fs.readFileSync(path.join(THEME_DIR, 'fonts', file)), contentType: 'font/woff2' });
  });
  await page.route(`${ORIGIN}/`, (route) => route.fulfill({
    contentType: 'text/html; charset=utf-8',
    body: `<!DOCTYPE html><html lang="en"><head><style>${FONT_FACES} body { font-family: BCSans, sans-serif; }</style></head><body>${body}</body></html>`,
  }));
  await page.goto(`${ORIGIN}/`);
  await page.evaluate(() => document.fonts.ready);
  return downloaded;
}

/**
 * Returns the font families Chromium actually used to draw an element.
 */
async function usedFonts(page: Page, selector: string): Promise<string[]> {
  const cdp = await page.context().newCDPSession(page);
  await cdp.send('DOM.enable');
  await cdp.send('CSS.enable');
  const { root } = await cdp.send('DOM.getDocument');
  const { nodeId } = await cdp.send('DOM.querySelector', { nodeId: root.nodeId, selector });
  const { fonts } = await cdp.send('CSS.getPlatformFontsForNode', { nodeId });
  return fonts.map((font) => font.familyName);
}

test.describe('BC Sans subsets', () => {
  test('the stylesheet has a main, Syllabics and Greek file for each face', () => {
    for (const face of ['Regular', 'Italic', 'Bold', 'BoldItalic']) {
      for (const part of ['main', 'syllabics', 'greek']) {
        expect(FONT_FACES).toContain(`BCSans-${face}-${part}.woff2`);
        expect(fs.existsSync(path.join(THEME_DIR, 'fonts', `BCSans-${face}-${part}.woff2`))).toBe(true);
      }
    }
  });

  test('the stylesheet ranges match the ranges the subset script cuts', () => {
    const script = fs.readFileSync(path.join(__dirname, '../../../scripts/fonts/subset-bc-sans.py'), 'utf8');
    for (const part of ['syllabics', 'greek']) {
      const pairs = [...(script.match(new RegExp(`'${part}': \\[([^\\]]*)\\]`))?.[1] ?? '').matchAll(/0x([0-9A-F]+), 0x([0-9A-F]+)/g)];
      const expected = pairs.map(([, start, end]) => `U+${start}-${end}`).join(', ');
      expect(expected).not.toBe('');
      for (const face of ['Regular', 'Italic', 'Bold', 'BoldItalic']) {
        const rule = FONT_FACES.match(new RegExp(`@font-face\\s*{[^}]*BCSans-${face}-${part}\\.woff2[^}]*}`))?.[0] ?? '';
        expect(rule).toContain(`unicode-range: ${expected};`);
      }
    }
  });

  test('a Latin page downloads only the main files', async ({ page }) => {
    const downloaded = await openPage(page, '<p>Mukurtu <b>archive</b> <i>stories</i></p>');
    expect(downloaded.sort()).toEqual(['BCSans-Bold-main.woff2', 'BCSans-Italic-main.woff2', 'BCSans-Regular-main.woff2']);
  });

  test('Syllabic text downloads the Syllabics file and renders in BC Sans', async ({ page }) => {
    const downloaded = await openPage(page, '<p>Cree <span id="text">ᓀᐦᐃᔭᐍᐏᐣ</span></p>');
    expect(downloaded).toContain('BCSans-Regular-syllabics.woff2');
    expect(downloaded).not.toContain('BCSans-Regular-greek.woff2');
    expect(await usedFonts(page, '#text')).toEqual(['BC Sans']);
  });

  test('Greek text downloads the Greek file and renders in BC Sans', async ({ page }) => {
    const downloaded = await openPage(page, '<p>Greek <span id="text">Ελληνικά</span></p>');
    expect(downloaded).toContain('BCSans-Regular-greek.woff2');
    expect(downloaded).not.toContain('BCSans-Regular-syllabics.woff2');
    expect(await usedFonts(page, '#text')).toEqual(['BC Sans']);
  });

  test('letters with combining marks render from one BC Sans file', async ({ page }) => {
    // Marks only sit correctly on a letter drawn from the same font file.
    const downloaded = await openPage(page, '<p id="text">ƛ̓ x̌ʷ ʔəɬ q̓ʷ x̱ʼ ḵ</p>');
    expect(downloaded).toEqual(['BCSans-Regular-main.woff2']);
    expect(await usedFonts(page, '#text')).toEqual(['BC Sans']);
  });
});
