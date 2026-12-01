import { test, expect, Page } from '@playwright/test';
import { ADMIN_STATE } from '~helpers/auth-state';

/**
 * Focus order around Gin's sticky Save bar (issue #2845).
 *
 * Gin adds hidden links that move focus from the form's last field to the
 * sticky bar at the top of the page, and from the bar on to the sidebar
 * panel. With the panel closed, focus fell to the page body for one Tab
 * press, and Shift+Tab from the panel skipped the form.
 * modules/mukurtu_gin_custom/js/gin-sticky-bar-focus.js fixes both.
 */
test.describe('Gin sticky bar focus', () => {
  test.use({ storageState: ADMIN_STATE, reducedMotion: 'reduce' });

  const trigger = (page: Page) => page.locator('.meta-sidebar__trigger').first();

  /**
   * Opens the node form, with the sidebar panel open or closed.
   */
  async function openForm(page: Page, width: number, height: number, panelOpen: boolean) {
    await page.setViewportSize({ width, height });
    await page.goto('/node/add/digital_heritage');
    expect(page.url(), 'still on the form, not redirected to login').not.toContain('/user/login');
    await expect(trigger(page)).toBeVisible();
    const expanded = String(panelOpen);
    if (await trigger(page).getAttribute('aria-expanded') !== expanded) {
      await trigger(page).click();
      await expect(trigger(page)).toHaveAttribute('aria-expanded', expanded);
    }
  }

  /**
   * Focuses the form's last field, the stop before Gin's first hidden link.
   */
  const focusLastField = (page: Page) => page.evaluate(() => {
    const main = document.querySelector('.layout-region-node-main') as HTMLElement;
    const fields = Array.from(main.querySelectorAll<HTMLElement>('a[href], button, input:not([type="hidden"]), select, textarea, summary'))
      .filter((element) => element.tabIndex >= 0
        && element.checkVisibility({ visibilityProperty: true })
        && !element.closest('.gin-sticky-form-actions')
        && !element.hasAttribute('gin-move-focus-to-sticky-bar'));
    fields[fields.length - 1].focus();
  });

  /**
   * Describes the focused element, and whether it can be seen.
   */
  const focused = (page: Page) => page.evaluate(() => {
    const active = document.activeElement as HTMLElement;
    const box = active.getBoundingClientRect();
    return {
      id: active === document.body ? 'body' : (active.id || active.textContent?.trim().slice(0, 30) || active.tagName),
      shown: active !== document.body && box.width > 1 && box.height > 1 && !active.classList.contains('visually-hidden'),
    };
  });

  test('With the panel closed, Tab past the Save bar never leaves focus on the page itself', async ({ page }) => {
    await openForm(page, 375, 667, false);
    await focusLastField(page);

    const stops: string[] = [];
    for (let i = 0; i < 8; i++) {
      await page.keyboard.press('Tab');
      const stop = await focused(page);
      stops.push(stop.id);
      expect(stop.shown, `Tab ${i + 1} (${stops.join(' > ')}) shows focus`).toBe(true);
    }
    expect(stops, 'Tab went through the Save bar').toContain('gin-sticky-edit-submit');
  });

  test('With the panel open, Shift+Tab from the panel retraces Tab back to the form', async ({ page }) => {
    await openForm(page, 1280, 800, true);
    await focusLastField(page);
    const start = (await focused(page)).id;

    // Forward: last field, the Save bar, then into the panel.
    const forward = [start];
    while (forward.length < 10 && forward[forward.length - 1] !== 'gin_sidebar') {
      await page.keyboard.press('Tab');
      forward.push((await focused(page)).id);
    }
    expect(forward[forward.length - 1], `Tab reached the panel (${forward.join(' > ')})`).toBe('gin_sidebar');

    // Backward: the same stops in reverse.
    const backward = ['gin_sidebar'];
    while (backward.length < forward.length) {
      await page.keyboard.press('Shift+Tab');
      backward.push((await focused(page)).id);
    }
    expect(backward).toEqual([...forward].reverse());
  });

  for (const panelOpen of [false, true]) {
    test(`Shift+Tab from the Save bar goes back to the form's last field (panel ${panelOpen ? 'open' : 'closed'})`, async ({ page }) => {
      await openForm(page, 1280, 800, panelOpen);
      await focusLastField(page);
      const start = (await focused(page)).id;

      await page.keyboard.press('Tab');
      expect(await page.evaluate(() => !!document.activeElement?.closest('.gin-sticky-form-actions')), 'Tab went to the Save bar').toBe(true);
      await page.keyboard.press('Shift+Tab');
      expect((await focused(page)).id).toBe(start);
    });
  }

  test('Tab after coming back into the Save bar from the panel returns to the panel', async ({ page }) => {
    await openForm(page, 1280, 800, true);
    await page.locator('#gin_sidebar').focus();

    await page.keyboard.press('Shift+Tab');
    await expect(trigger(page)).toBeFocused();
    await page.keyboard.press('Tab');
    expect((await focused(page)).id).toBe('gin_sidebar');
  });
});
