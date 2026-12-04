import { test, expect, Page } from '@playwright/test';
import { ADMIN_STATE } from '~helpers/auth-state';

/**
 * Text contrast of Klaro's notice over a blocked embed (#2862).
 *
 * The notice ("Load external content supplied by YouTube?") takes its
 * background from Klaro's --light1, which the Klaro module's Gin styles set to
 * Gin's secondary text colour. In Gin's light mode that put #222330 text on
 * #545560, about 2.1:1, under WCAG 1.4.3's 4.5:1. mukurtu_gin_custom gives the
 * notice Gin's layer background.
 *
 * The test adds a YouTube iframe the way the Klaro module marks one up, then
 * has Klaro render its notice over it, so no real video is needed.
 */
test.describe('Klaro blocked-embed notice contrast', () => {
  test.use({ storageState: ADMIN_STATE });

  /**
   * Shows the notice and returns the lowest contrast ratio of its text.
   */
  async function noticeContrast(page: Page, path: string): Promise<number> {
    await page.goto(path);
    expect(page.url(), 'still on the page, not redirected to login').not.toContain('/user/login');
    await page.evaluate(() => {
      const wrapper = document.createElement('div');
      wrapper.innerHTML = '<iframe data-name="youtube" data-src="https://www.youtube.com/embed/x" width="560" height="315"></iframe>';
      (document.querySelector('main') || document.body).prepend(wrapper);
      const klaro = (window as any).klaro;
      klaro.render(klaro.getManager().config, {});
    });
    const notice = page.locator('.context-notice').first();
    await expect(notice).toBeVisible();

    return notice.evaluate((element) => {
      const luminance = (color: string) => {
        const [r, g, b] = (color.match(/[\d.]+/g) || []).slice(0, 3).map(Number).map((value) => {
          const channel = value / 255;
          return channel <= 0.03928 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
        });
        return 0.2126 * r + 0.7152 * g + 0.0722 * b;
      };
      const background = luminance(getComputedStyle(element).backgroundColor);
      const ratios = Array.from(element.querySelectorAll('p'))
        .filter((paragraph) => paragraph.textContent?.trim())
        .map((paragraph) => {
          const text = luminance(getComputedStyle(paragraph).color);
          return (Math.max(text, background) + 0.05) / (Math.min(text, background) + 0.05);
        });
      return ratios.length ? Math.min(...ratios) : 0;
    });
  }

  test('meets 4.5:1 on public pages', async ({ page }) => {
    expect(await noticeContrast(page, '/')).toBeGreaterThanOrEqual(4.5);
  });

  for (const colorScheme of ['light', 'dark'] as const) {
    test(`meets 4.5:1 on admin pages in ${colorScheme} mode`, async ({ page }) => {
      await page.emulateMedia({ colorScheme });
      expect(await noticeContrast(page, '/node/add/digital_heritage')).toBeGreaterThanOrEqual(4.5);
    });
  }
});
