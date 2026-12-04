import { test, expect, Page } from '@playwright/test';
import { ADMIN_STATE } from '~helpers/auth-state';

/**
 * WCAG 2.4.11 Focus Not Obscured on admin forms (issue #2759).
 *
 * Gin's sticky header region holds the page title and the Save bar. At 320
 * by 256 pixels (a 1280 by 1024 window at 400% zoom) the Save bar wraps onto
 * several lines, the region is about 245px tall, and every field on a node
 * form scrolled behind it when focused. modules/mukurtu_gin_custom makes the
 * region scroll with the page in a window 30em tall or less.
 */
test.describe('Focus not obscured (admin)', () => {
  test.use({ storageState: ADMIN_STATE, reducedMotion: 'reduce' });

  /**
   * The share of the focused element that is on screen and not behind the
   * sticky region, or null when focus is in the region itself.
   */
  const visibleShare = (page: Page) => page.evaluate(() => {
    const active = document.activeElement as HTMLElement | null;
    if (!active || active === document.body || active.closest('.region-sticky')) {
      return null;
    }
    const box = active.getBoundingClientRect();
    if (!box.height) {
      return null;
    }
    const region = document.querySelector('.region-sticky');
    const covered = region && getComputedStyle(region).position === 'sticky'
      ? Math.max(0, region.getBoundingClientRect().bottom)
      : 0;
    const top = Math.max(box.top, covered);
    const bottom = Math.min(box.bottom, window.innerHeight);
    return {
      share: Math.max(0, bottom - top) / box.height,
      name: active.id || active.getAttribute('name') || active.tagName,
    };
  });

  for (const path of ['/node/add/digital_heritage', '/node/add/collection', '/node/add/dictionary_word']) {
    test(`Focus not obscured: no field is hidden by the sticky header at 400% zoom on ${path}`, async ({ page }) => {
      await page.setViewportSize({ width: 320, height: 256 });
      await page.goto(path);
      expect(page.url(), 'still on the form, not redirected to login').not.toContain('/user/login');

      const title = page.locator('#edit-title-0-value');
      await expect(title).toBeAttached();
      await title.focus();

      const hidden: string[] = [];
      let checked = 0;
      for (let i = 0; i < 25; i++) {
        await page.keyboard.press('Tab');
        const result = await visibleShare(page);
        if (!result) {
          continue;
        }
        checked++;
        if (result.share === 0) {
          hidden.push(result.name);
        }
      }
      expect(checked, 'Tab reached fields outside the sticky header').toBeGreaterThan(5);
      expect(hidden, 'focused fields entirely hidden').toEqual([]);
    });
  }

  /**
   * The share of the focused element that is on screen and not under the
   * sticky header, or null when focus is in the header, sidebar or toolbar.
   * Only the header's own box counts as covered, so the breadcrumb above it at
   * the top of the page is not.
   */
  const shareClearOfHeader = (page: Page) => page.evaluate(() => {
    const active = document.activeElement as HTMLElement | null;
    const header = document.querySelector('.region-sticky') as HTMLElement;
    if (!active || active === document.body || header.contains(active) || active.closest('#gin_sidebar, .admin-toolbar, #toolbar-administration')) {
      return null;
    }
    const box = active.getBoundingClientRect();
    if (!box.height) {
      return null;
    }
    const top = Math.max(box.top, 0);
    const bottom = Math.min(box.bottom, window.innerHeight);
    const headerBox = header.getBoundingClientRect();
    const overlap = getComputedStyle(header).position === 'sticky'
      ? Math.max(0, Math.min(bottom, headerBox.bottom) - Math.max(top, headerBox.top))
      : 0;
    return {
      share: Math.max(0, bottom - top - overlap) / box.height,
      name: active.id || active.getAttribute('name') || active.textContent?.trim().slice(0, 30) || active.tagName,
    };
  });

  // On a phone the Save bar wraps and the sticky header is about 245px tall.
  // Going back up the form, fields scrolled into view only 72px from the top,
  // behind it (#2847).
  for (const [width, height, path] of [[320, 568, '/node/add/digital_heritage'], [320, 568, '/node/add/page'], [375, 667, '/node/add/digital_heritage']] as const) {
    test(`Focus not obscured: Shift+Tab up ${path} at ${width} by ${height} keeps fields clear of the sticky header`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.goto(path);
      expect(page.url(), 'still on the form, not redirected to login').not.toContain('/user/login');
      await expect(page.locator('.region-sticky')).toHaveCSS('position', 'sticky');

      // Start a dozen stops below the title, then go back up.
      await page.locator('#edit-title-0-value').focus();
      for (let i = 0; i < 12; i++) {
        await page.keyboard.press('Tab');
      }
      const hidden: string[] = [];
      let checked = 0;
      for (let i = 0; i < 30; i++) {
        await page.keyboard.press('Shift+Tab');
        const result = await shareClearOfHeader(page);
        if (!result) {
          continue;
        }
        checked++;
        if (result.share === 0) {
          hidden.push(result.name);
        }
      }
      expect(checked, 'Shift+Tab reached fields outside the sticky header').toBeGreaterThan(5);
      expect(hidden, 'focused fields entirely hidden').toEqual([]);
    });
  }

  test('Focus not obscured: the header scrolls with the page in a short window', async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 256 });
    await page.goto('/node/add/digital_heritage');
    await expect(page.locator('.region-sticky')).toHaveCSS('position', 'static');
  });

  // The fix must not reach ordinary windows, where the sticky Save bar is
  // small and useful.
  for (const [width, height] of [[1280, 720], [800, 600], [1280, 512]]) {
    test(`Focus not obscured: the header stays sticky at ${width} by ${height}`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.goto('/node/add/digital_heritage');
      await expect(page.locator('.region-sticky')).toHaveCSS('position', 'sticky');
    });
  }

  // Klaro's consent button floats over the bottom right corner. While the
  // sticky header stuck at 320 by 256 pixels, the button covered part of the
  // Save bar's controls (#2844). With the header scrolling with the page
  // (#2759), it covers none of them. A large focusable wrapper can still
  // touch it at its edge, so a sliver is allowed.
  test('Focus not obscured: Klaro\'s consent button covers no focused control at 400% zoom', async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 256 });
    await page.goto('/node/add/digital_heritage');
    expect(page.url(), 'still on the form, not redirected to login').not.toContain('/user/login');
    await expect(page.locator('#klaro_toggle_dialog')).toBeVisible();

    const covered: string[] = [];
    for (let i = 0; i < 60; i++) {
      await page.keyboard.press('Tab');
      const result = await page.evaluate(() => {
        const active = document.activeElement as HTMLElement;
        const toggle = document.querySelector('#klaro_toggle_dialog') as HTMLElement;
        if (active === document.body || active === toggle) {
          return null;
        }
        const a = active.getBoundingClientRect();
        const t = toggle.getBoundingClientRect();
        const width = Math.max(0, Math.min(a.right, t.right) - Math.max(a.left, t.left));
        const height = Math.max(0, Math.min(a.bottom, t.bottom) - Math.max(a.top, t.top));
        if (!width || !height || !a.width || !a.height) {
          return null;
        }
        return {
          name: active.id || active.textContent?.trim().slice(0, 30) || active.tagName,
          share: (width * height) / (a.width * a.height),
        };
      });
      if (result && result.share > 0.1) {
        covered.push(`${result.name} (${Math.round(result.share * 100)}%)`);
      }
    }
    expect(covered, 'focused controls covered by the consent button').toEqual([]);
  });
});
