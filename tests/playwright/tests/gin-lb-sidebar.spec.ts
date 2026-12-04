import { test, expect, Page } from '@playwright/test';
import { ADMIN_STATE } from '~helpers/auth-state';

/**
 * Keyboard focus and gin_lb's sidebar in Layout Builder (#2846).
 *
 * The sidebar holds Save, the revision log and more.
 * - Closed, it only slid past the edge of the window, so Tab reached its
 *   controls where nobody could see them.
 * - Open, it lay over the right side of the layout at every width.
 *
 * mukurtu_gin_custom hides it when closed, makes room for it from 1024px,
 * and below that treats it as a modal dialog, with
 * js/gin-sidebar-focus.js.
 */
test.describe('Layout Builder sidebar focus', () => {
  test.use({ storageState: ADMIN_STATE, reducedMotion: 'reduce' });

  const trigger = (page: Page) => page.locator('.meta-sidebar__trigger').first();
  const panel = (page: Page) => page.locator('#gin_sidebar');

  /**
   * Opens the front page's layout, with the sidebar closed.
   */
  async function openLayout(page: Page, width: number, height: number) {
    await page.setViewportSize({ width, height });
    // The front page is the landing page the install creates. Its edit link
    // gives the node's path.
    await page.goto('/');
    const editLink = page.locator('a[href$="/edit"][href*="/node/"]').first();
    await expect(editLink, 'the front page links to its edit form').toBeAttached();
    await page.goto((await editLink.getAttribute('href'))!.replace(/\/edit$/, '/layout'));
    expect(page.url(), 'still on the layout, not redirected to login').not.toContain('/user/login');
    await expect(panel(page)).toHaveClass(/glb-sidebar/);
    await expect(trigger(page)).toBeVisible();
    // Gin remembers the sidebar's state.
    if (await trigger(page).getAttribute('aria-expanded') === 'true') {
      await trigger(page).click();
      await expect(trigger(page)).toHaveAttribute('aria-expanded', 'false');
    }
  }

  async function openSidebar(page: Page) {
    await trigger(page).focus();
    await page.keyboard.press('Enter');
    await expect(trigger(page)).toHaveAttribute('aria-expanded', 'true');
  }

  /**
   * Tabs through the page, returning whether focus ever landed in the
   * sidebar, and whether it ever left the sidebar and its toggle.
   */
  async function tabThrough(page: Page, stops: number, key = 'Tab') {
    let inSidebar = false;
    let outside = false;
    for (let i = 0; i < stops; i++) {
      await page.keyboard.press(key);
      const where = await page.evaluate(() => {
        const active = document.activeElement;
        if (!active || active === document.body) {
          return 'none';
        }
        if (active.closest('#gin_sidebar')) {
          return 'sidebar';
        }
        return active.matches('.meta-sidebar__trigger') ? 'toggle' : 'page';
      });
      inSidebar ||= where === 'sidebar';
      outside ||= where === 'page';
    }
    return { inSidebar, outside };
  }

  for (const [width, height] of [[1280, 720], [568, 320]] as const) {
    test(`Tab skips the closed sidebar's controls in a ${width} by ${height} window`, async ({ page }) => {
      await openLayout(page, width, height);
      await expect(panel(page)).toBeHidden();
      await page.locator('body').focus();

      const { inSidebar } = await tabThrough(page, 60);
      expect(inSidebar, 'focus never lands on the hidden sidebar\'s controls').toBe(false);
    });
  }

  // At 1000px, Drupal's Navigation sidebar comes between the toggle and the
  // sidebar in the page's Tab order.
  for (const [width, height] of [[568, 320], [1000, 700]] as const) {
    test(`In a ${width} by ${height} window, the open sidebar is a modal dialog`, async ({ page }) => {
      await openLayout(page, width, height);
      await openSidebar(page);
      await expect(panel(page)).toHaveAttribute('role', 'dialog');
      await expect(panel(page)).toHaveAttribute('aria-modal', 'true');
      await expect.poll(() => page.evaluate(() => !!document.activeElement?.closest('#gin_sidebar'))).toBe(true);

      const forward = await tabThrough(page, 30);
      expect(forward.outside, 'Tab stays in the sidebar and its toggle').toBe(false);
      const back = await tabThrough(page, 30, 'Shift+Tab');
      expect(back.outside, 'Shift+Tab stays in the sidebar and its toggle').toBe(false);
      await expect(trigger(page), 'the sidebar is still open').toHaveAttribute('aria-expanded', 'true');

      await page.keyboard.press('Escape');
      await expect(trigger(page)).toHaveAttribute('aria-expanded', 'false');
      await expect(trigger(page)).toBeFocused();
      await expect(panel(page)).not.toHaveAttribute('role');
    });
  }

  test('In a narrow window, a click beside the open sidebar closes it', async ({ page }) => {
    await openLayout(page, 1000, 700);
    await openSidebar(page);
    await expect(panel(page)).toHaveAttribute('role', 'dialog');
    const box = (await page.locator('#layout-builder').boundingBox())!;
    await page.mouse.click(box.x + 20, box.y + 20);

    await expect(trigger(page)).toHaveAttribute('aria-expanded', 'false');
    await expect(panel(page)).not.toHaveAttribute('role');
    expect(await page.locator('[inert]').count(), 'the page is usable again').toBe(0);
  });

  test('In a wide window, the open sidebar covers neither the layout nor the consent button', async ({ page }) => {
    await openLayout(page, 1280, 720);
    await openSidebar(page);
    await expect(panel(page)).not.toHaveAttribute('role');
    // Measure once the sidebar has slid in, not while it's still at the edge
    // of the window, where nothing could be under it.
    await expect.poll(() => panel(page).evaluate((sidebar) => Math.round(sidebar.getBoundingClientRect().right)))
      .toBe(1280);
    await expect.poll(() => panel(page).evaluate((sidebar) => sidebar.getBoundingClientRect().left))
      .toBeLessThan(1280 - 200);

    const edges = await page.evaluate(() => ({
      sidebar: document.getElementById('gin_sidebar')!.getBoundingClientRect().left,
      layout: document.querySelector('#layout-builder')!.getBoundingClientRect().right,
      klaro: document.getElementById('klaro_toggle_dialog')?.getBoundingClientRect().right ?? 0,
    }));
    expect(edges.layout, 'the layout ends where the sidebar starts').toBeLessThanOrEqual(edges.sidebar + 1);
    expect(edges.klaro, 'the consent button is left of the sidebar').toBeLessThanOrEqual(edges.sidebar + 1);
  });

  // gin_lb pins its sidebar to the right in right-to-left languages too, so
  // the room for it isn't made on the left there.
  test('In a right-to-left language, the open sidebar adds no room on the left', async ({ page }) => {
    await openLayout(page, 1280, 720);
    await page.evaluate(() => document.documentElement.setAttribute('dir', 'rtl'));
    await openSidebar(page);
    const margin = await page.locator('.dialog-off-canvas-main-canvas').evaluate((canvas) => getComputedStyle(canvas).marginLeft);
    expect(margin).toBe('0px');
  });
});
