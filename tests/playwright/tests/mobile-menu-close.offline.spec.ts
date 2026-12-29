import { test, expect, Page } from '@playwright/test';
import fs = require('fs');
import path = require('path');

/**
 * The mobile menu's close button over a header or page background image.
 *
 * - Under the light treatment the header's white text colour reached the
 *   button while the menu was open, so the close X was white on the drawer's
 *   white panel and phone users had no visible way to close the menu.
 * - The open button was absolutely positioned, so on a site whose header is
 *   positioned (Custom CSS overlaying the header on a hero) it left the strip
 *   at the top of the drawer and, logged in, took the toolbar offset twice.
 *
 * Runs the real compiled theme CSS against a fixture that mirrors
 * page.html.twig and block--mukurtu-v4-main-menu.html.twig, with the classes
 * navigation.js sets when the menu opens. No site needed, so it runs in the
 * `offline` project.
 */

const THEME_DIR = path.join(__dirname, '../../../themes/mukurtu_v4');
const THEME_CSS = fs.readFileSync(path.join(THEME_DIR, 'css/style.css'), 'utf8');

const WHITE = 'rgb(255, 255, 255)';
const BLACK = 'rgb(0, 0, 0)';

// The image itself is irrelevant, but an unset custom property would make the
// whole background-image declaration invalid.
const IMAGE = "url('data:image/gif;base64,R0lGODlhAQABAAAAACw=')";

// Height of a stand-in for the admin toolbar. Drupal.displace publishes the
// toolbar's height as --drupal-displace-offset-top; Gin's two bars come to 87px
// at phone width.
const TOOLBAR = 87;

type Options = {
  where: 'header' | 'page';
  treatment: 'light' | 'dark';
  open?: boolean;
  toolbar?: boolean;
  positionedHeader?: boolean;
};

function fixture({ where, treatment, open = true, toolbar = false, positionedHeader = false }: Options): string {
  const pageClasses = where === 'page' ? ` page--has-background page--text-${treatment}` : '';
  const pageStyle = where === 'page' ? ` style="--mukurtu-page-background-image: ${IMAGE};"` : '';
  const headerClasses = where === 'header' ? ` site-header--has-background site-header--text-${treatment}` : '';
  const headerStyle = where === 'header' ? ` style="--mukurtu-header-background-image: ${IMAGE};"` : '';
  const bodyClasses = open ? 'is-overlay-active is-fixed' : '';
  const htmlStyle = toolbar ? ` style="--drupal-displace-offset-top: ${TOOLBAR}px;"` : '';
  const bodyStyle = toolbar ? ` style="padding-block-start: 39px;"` : '';
  // Stand-in toolbar with a z-index like Gin's, so it covers anything that
  // strays under it.
  const toolbarEl = toolbar
    ? `<div id="toolbar" style="position: fixed; inset: 0 0 auto 0; block-size: ${TOOLBAR}px; z-index: 502; background: #111;"></div>`
    : '';
  // The kind of rule a site adds to overlay its header on a front-page hero.
  const extraCss = positionedHeader ? '.site-header { position: absolute; inset-inline: 0; z-index: 10; }' : '';

  return `<!DOCTYPE html><html lang="en"${htmlStyle}><head><meta charset="utf-8"><title>Mobile menu fixture</title>
<style>${THEME_CSS}</style><style>${extraCss}</style></head>
<body class="${bodyClasses}"${bodyStyle}>${toolbarEl}
<div class="layout-container${pageClasses}"${pageStyle}>
  <header id="header" class="site-header header${headerClasses}"${headerStyle} role="banner">
    <div class="header__logo"><a href="#">Site</a></div>
    <div class="header-nav-overlay"></div>
    <div class="mobile-buttons">
      <button class="mobile-nav-button" aria-label="Main Menu" aria-controls="header-nav" aria-expanded="${open}">
        <span class="mobile-nav-button__label">Menu</span>
        <span class="mobile-nav-button__icon"></span>
      </button>
    </div>
    <div id="header-nav" class="header-nav${open ? ' is-active' : ''}">
      <div class="header__main-nav"><nav><ul><li><a href="#">Communities</a></li><li><a href="#">Browse</a></li></ul></nav></div>
    </div>
  </header>
  <main><p>Content</p></main>
</div></body></html>`;
}

async function load(p: Page, options: Options): Promise<void> {
  await p.setViewportSize({ width: 390, height: 844 });
  await p.setContent(fixture(options));
}

// Colour of the X's bars. The middle bar goes transparent when open, so read
// one of the two that form the X.
async function barColor(p: Page): Promise<string> {
  return p.locator('.mobile-nav-button__icon').evaluate((el) => getComputedStyle(el, '::before').borderTopColor);
}

// Relative luminance contrast between an rgb() colour and white.
function contrastWithWhite(rgb: string): number {
  const [r, g, b] = rgb.match(/\d+/g)!.slice(0, 3).map((v) => {
    const c = Number(v) / 255;
    return c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4;
  });
  const l = 0.2126 * r + 0.7152 * g + 0.0722 * b;
  return 1.05 / (l + 0.05);
}

// Whether the button is the element actually under its own centre, so a tap
// there reaches it rather than the drawer or the toolbar.
async function buttonIsOnTop(p: Page): Promise<boolean> {
  return p.locator('.mobile-nav-button').evaluate((btn) => {
    const r = btn.getBoundingClientRect();
    const hit = document.elementFromPoint(r.left + r.width / 2, r.top + r.height / 2);
    return hit !== null && (hit === btn || btn.contains(hit));
  });
}

for (const where of ['header', 'page'] as const) {
  for (const treatment of ['light', 'dark'] as const) {
    test.describe(`${where} background, ${treatment} treatment`, () => {
      test('the open X is visible on the drawer', async ({ page }) => {
        await load(page, { where, treatment });

        const color = await barColor(page);
        // Non-text contrast: the X is the control's only visual (1.4.11).
        expect(contrastWithWhite(color)).toBeGreaterThanOrEqual(3);
        expect(await buttonIsOnTop(page)).toBe(true);
      });

      test('the closed button keeps the treatment colour', async ({ page }) => {
        await load(page, { where, treatment, open: false });

        expect(await barColor(page)).toBe(treatment === 'light' ? WHITE : BLACK);
      });

      test('logged in, the open X sits below the toolbar', async ({ page }) => {
        await load(page, { where, treatment, toolbar: true });

        const box = (await page.locator('.mobile-nav-button').boundingBox())!;
        expect(box.y).toBeGreaterThanOrEqual(TOOLBAR);
        expect(await buttonIsOnTop(page)).toBe(true);
      });
    });
  }
}

test.describe('A site that positions its header', () => {
  for (const toolbar of [false, true]) {
    test(`the open X stays in the drawer's top strip${toolbar ? ' below the toolbar' : ''}`, async ({ page }) => {
      await load(page, { where: 'page', treatment: 'light', toolbar, positionedHeader: true });

      // The drawer's top border is the strip left for the button.
      const strip = await page.locator('.header-nav').evaluate((el) => parseFloat(getComputedStyle(el).borderTopWidth));
      const box = (await page.locator('.mobile-nav-button').boundingBox())!;
      expect(box.y).toBeGreaterThanOrEqual(toolbar ? TOOLBAR : 0);
      expect(box.y + box.height).toBeLessThanOrEqual(strip);
      expect(await buttonIsOnTop(page)).toBe(true);
    });
  }
});

test('the open button closes the menu on a click', async ({ page }) => {
  await load(page, { where: 'header', treatment: 'light', toolbar: true });
  await page.evaluate(() => {
    const btn = document.querySelector('.mobile-nav-button')!;
    btn.addEventListener('click', () => btn.setAttribute('aria-expanded', 'false'));
  });

  // A real click, so it fails if anything covers the button.
  await page.locator('.mobile-nav-button').click({ timeout: 2000 });
  await expect(page.locator('.mobile-nav-button')).toHaveAttribute('aria-expanded', 'false');
});
