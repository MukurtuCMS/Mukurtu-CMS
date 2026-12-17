import { test, expect, type Page } from '@playwright/test';
import { ADMIN_STATE } from '~helpers/auth-state';
import { gotoReady } from '~helpers/preview';

/**
 * On Gin pages, the Tagify suggestion picked with the arrow keys was marked
 * only by its background, which forced colors removes, so it looked like the
 * others (WCAG 2.4.7, #2744). It now uses the system highlight colors.
 *
 * The term merge form's picker lists every category term on Down Arrow. The
 * highlighted one must use the system Highlight and HighlightText colors.
 * Comparing it with the other suggestions isn't enough: in dark mode
 * Chromium reports different background values that forced colors paints
 * the same.
 */

const MERGE_URL = '/admin/structure/taxonomy/manage/category/merge';
const SLOW = { timeout: 20000 };

async function colorsOf(page: Page) {
  const textbox = page.locator('tags.tagify .tagify__input');
  const active = page.locator('.tagify__dropdown .tagify__dropdown__item--active');

  await textbox.focus();
  await page.keyboard.press('ArrowDown');
  await expect(active, 'the list opens with the first term highlighted').toBeVisible(SLOW);

  const style = (element: Element) => {
    const computed = getComputedStyle(element);
    return { background: computed.backgroundColor, color: computed.color };
  };
  // What the system colors resolve to on this page.
  const system = await page.evaluate(() => {
    const probe = document.createElement('div');
    probe.style.cssText = 'forced-color-adjust: none; background: Highlight; color: HighlightText;';
    document.body.append(probe);
    const computed = getComputedStyle(probe);
    const colors = { background: computed.backgroundColor, color: computed.color };
    probe.remove();
    return colors;
  });
  return { active: await active.evaluate(style), system };
}

test.describe('Gin Tagify highlight in forced colors', () => {
  test.use({ storageState: ADMIN_STATE });

  for (const dark of [false, true]) {
    test(`The highlighted suggestion stands out (${dark ? 'dark' : 'light'} mode)`, async ({ page }) => {
      await page.emulateMedia({ forcedColors: 'active' });
      await gotoReady(page, MERGE_URL);
      await page.waitForLoadState('networkidle');
      await expect(page.locator('body')).toHaveAttribute('data-gin-layout-density');
      if (dark) {
        await page.evaluate(() => document.documentElement.classList.add('gin--dark-mode'));
      }

      const { active, system } = await colorsOf(page);
      expect(system.background).not.toBe(system.color);
      expect(active).toEqual(system);
    });
  }
});

/**
 * Without forced colors, Tagify 2.0.7 marks the highlighted suggestion with a
 * 14% tint of the primary color, about 1.2:1 against the list (WCAG 1.4.11,
 * 2.4.7). mukurtu_gin_custom paints it in Gin's primary color with its button
 * text instead.
 */
test.describe('Gin Tagify highlight', () => {
  test.use({ storageState: ADMIN_STATE });

  for (const dark of [false, true]) {
    test(`The highlighted suggestion stands out from the list (${dark ? 'dark' : 'light'} mode)`, async ({ page }) => {
      await gotoReady(page, MERGE_URL);
      await page.waitForLoadState('networkidle');
      await expect(page.locator('body')).toHaveAttribute('data-gin-layout-density');
      if (dark) {
        await page.evaluate(() => document.documentElement.classList.add('gin--dark-mode'));
      }

      const textbox = page.locator('tags.tagify .tagify__input');
      const active = page.locator('.tagify__dropdown .tagify__dropdown__item--active');
      await textbox.focus();
      await page.keyboard.press('ArrowDown');
      await expect(active, 'the list opens with the first term highlighted').toBeVisible(SLOW);

      // Resolves each color, including color-mix() and transparency, to sRGB
      // by painting it over the one behind it.
      const colors = await active.evaluate((element) => {
        const canvas = document.createElement('canvas');
        canvas.width = 1;
        canvas.height = 1;
        const context = canvas.getContext('2d', { willReadFrequently: true })!;
        const paint = (...layers: string[]) => {
          context.clearRect(0, 0, 1, 1);
          for (const layer of ['#fff', ...layers]) {
            context.fillStyle = layer;
            context.fillRect(0, 0, 1, 1);
          }
          return [...context.getImageData(0, 0, 1, 1).data].slice(0, 3);
        };
        const list = getComputedStyle(element.closest('.tagify__dropdown__wrapper')!).backgroundColor;
        const highlight = getComputedStyle(element).backgroundColor;
        return {
          list: paint(list),
          highlight: paint(list, highlight),
          text: paint(list, highlight, getComputedStyle(element).color),
        };
      });

      const luminance = (rgb: number[]) => {
        const [r, g, b] = rgb.map((value) => {
          const channel = value / 255;
          return channel <= 0.03928 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
        });
        return 0.2126 * r + 0.7152 * g + 0.0722 * b;
      };
      const contrast = (a: number[], b: number[]) => {
        const [light, darker] = [luminance(a), luminance(b)].sort((x, y) => y - x);
        return (light + 0.05) / (darker + 0.05);
      };

      expect(contrast(colors.highlight, colors.list), `highlight against the list: ${JSON.stringify(colors)}`).toBeGreaterThanOrEqual(3);
      expect(contrast(colors.text, colors.highlight), `text against the highlight: ${JSON.stringify(colors)}`).toBeGreaterThanOrEqual(4.5);
    });
  }
});
