import { test, expect, Page } from '@playwright/test';
import { ADMIN_STATE } from '~helpers/auth-state';

/**
 * Text contrast of the "Powered by Klaro!" link in the consent window (#2835).
 *
 * Klaro colours it #777, which is 4.29:1 on the window's light background
 * and about 3.2:1 on its background in Gin's dark mode, under WCAG 1.4.3's
 * 4.5:1. mukurtu_v4 and mukurtu_gin_custom give it their secondary text
 * colours.
 */
test.describe('Klaro "Powered by" link contrast', () => {
  test.use({ storageState: ADMIN_STATE });

  /**
   * Opens the consent window and returns the link's contrast ratio.
   */
  async function poweredByContrast(page: Page, path: string): Promise<number> {
    await page.goto(path);
    expect(page.url(), 'still on the page, not redirected to login').not.toContain('/user/login');
    await page.locator('#klaro_toggle_dialog').click();
    const link = page.locator('.cm-powered-by a');
    await expect(link).toBeVisible();

    return link.evaluate((element) => {
      const luminance = (color: string) => {
        const [r, g, b] = (color.match(/[\d.]+/g) || []).slice(0, 3).map(Number).map((value) => {
          const channel = value / 255;
          return channel <= 0.03928 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
        });
        return 0.2126 * r + 0.7152 * g + 0.0722 * b;
      };
      // The nearest ancestor with a background colour.
      let backdrop: Element | null = element;
      while (backdrop && /rgba\(0, 0, 0, 0\)|transparent/.test(getComputedStyle(backdrop).backgroundColor)) {
        backdrop = backdrop.parentElement;
      }
      const text = luminance(getComputedStyle(element).color);
      const background = luminance(backdrop ? getComputedStyle(backdrop).backgroundColor : 'rgb(255, 255, 255)');
      return (Math.max(text, background) + 0.05) / (Math.min(text, background) + 0.05);
    });
  }

  test('meets 4.5:1 on public pages', async ({ page }) => {
    expect(await poweredByContrast(page, '/')).toBeGreaterThanOrEqual(4.5);
  });

  for (const colorScheme of ['light', 'dark'] as const) {
    test(`meets 4.5:1 on admin pages in ${colorScheme} mode`, async ({ page }) => {
      await page.emulateMedia({ colorScheme });
      expect(await poweredByContrast(page, '/node/add/digital_heritage')).toBeGreaterThanOrEqual(4.5);
    });
  }
});
