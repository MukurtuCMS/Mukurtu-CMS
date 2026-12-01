import { test, expect, Page } from '@playwright/test';
import { ADMIN_STATE } from '~helpers/auth-state';

/**
 * Keyboard focus in Gin's sidebar panel on node forms (issue #2842).
 *
 * In windows narrower than 1024px the panel opens over the form, but focus
 * stayed on the button that opened it, and Tab went on to the form fields
 * hidden behind the panel. modules/mukurtu_gin_custom/js/gin-sidebar-focus.js
 * moves focus into the panel, keeps it there, closes it on Escape, and
 * returns focus to the button.
 */
test.describe('Gin sidebar panel focus', () => {
  test.use({ storageState: ADMIN_STATE, reducedMotion: 'reduce' });

  const trigger = (page: Page) => page.locator('.meta-sidebar__trigger').first();
  const panel = (page: Page) => page.locator('#gin_sidebar');
  const close = (page: Page) => panel(page).locator('.meta-sidebar__close');

  const focusInPanel = (page: Page) => page.evaluate(() => !!document.activeElement?.closest('#gin_sidebar'));

  /**
   * Opens the node form with the panel closed.
   */
  async function openForm(page: Page, width: number, height: number) {
    await page.setViewportSize({ width, height });
    await page.goto('/node/add/digital_heritage');
    expect(page.url(), 'still on the form, not redirected to login').not.toContain('/user/login');
    await expect(trigger(page)).toBeVisible();
    // Gin remembers the panel's state on wide screens.
    if (await trigger(page).getAttribute('aria-expanded') === 'true') {
      await trigger(page).click();
      await expect(trigger(page)).toHaveAttribute('aria-expanded', 'false');
    }
  }

  /**
   * Opens the panel from the keyboard.
   */
  async function openPanel(page: Page) {
    await trigger(page).focus();
    await page.keyboard.press('Enter');
    await expect(trigger(page)).toHaveAttribute('aria-expanded', 'true');
  }

  test('Opening the panel over a narrow screen moves focus to its Close button', async ({ page }) => {
    await openForm(page, 375, 667);
    await openPanel(page);
    await expect(close(page)).toBeFocused();
  });

  test('Tab and Shift+Tab stay inside the panel while it covers the page', async ({ page }) => {
    await openForm(page, 375, 667);
    await openPanel(page);
    await expect(close(page)).toBeFocused();

    for (let i = 0; i < 25; i++) {
      await page.keyboard.press('Tab');
      expect(await focusInPanel(page), `Tab ${i + 1}`).toBe(true);
    }
    for (let i = 0; i < 25; i++) {
      await page.keyboard.press('Shift+Tab');
      expect(await focusInPanel(page), `Shift+Tab ${i + 1}`).toBe(true);
    }
  });

  test('Tab right after opening, while the panel fades in, stays out of the page behind it', async ({ page }) => {
    await openForm(page, 375, 667);
    await trigger(page).focus();
    // Open the panel and press Tab in the same task, before a frame is drawn.
    const stopped = await page.evaluate(() => {
      (document.querySelector('.meta-sidebar__trigger') as HTMLElement).click();
      const tab = new KeyboardEvent('keydown', { key: 'Tab', bubbles: true, cancelable: true });
      document.activeElement?.dispatchEvent(tab);
      return tab.defaultPrevented;
    });
    expect(stopped, 'Tab is stopped').toBe(true);
    await expect(close(page)).toBeFocused();
  });

  test('Escape closes the panel and returns focus to the button', async ({ page }) => {
    await openForm(page, 375, 667);
    await openPanel(page);
    await page.keyboard.press('Tab');
    await page.keyboard.press('Escape');

    await expect(trigger(page)).toHaveAttribute('aria-expanded', 'false');
    await expect(trigger(page)).toBeFocused();
  });

  test('Escape closes an open autocomplete list before the panel', async ({ page }) => {
    await openForm(page, 375, 667);
    await openPanel(page);

    const author = panel(page).locator('#edit-uid-0-target-id');
    const details = panel(page).locator('details').filter({ has: page.locator('#edit-uid-0-target-id') });
    if (await details.getAttribute('open') === null) {
      await details.locator('summary').first().click();
    }
    // The field holds the current user, such as "admin (1)".
    const name = (await author.inputValue()).replace(/\s*\(\d+\)$/, '');
    await author.fill('');
    await author.pressSequentially(name.slice(0, 2));
    const list = page.locator('ul.ui-autocomplete:visible');
    // The suggestions come from the server, which can be slow under load.
    await expect(list).toBeVisible({ timeout: 15000 });

    await page.keyboard.press('Escape');
    await expect(list).toHaveCount(0);
    await expect(trigger(page)).toHaveAttribute('aria-expanded', 'true');
    await expect(author).toBeFocused();

    await page.keyboard.press('Escape');
    await expect(trigger(page)).toHaveAttribute('aria-expanded', 'false');
    await expect(trigger(page)).toBeFocused();
  });

  test('The Close button returns focus to the button', async ({ page }) => {
    await openForm(page, 375, 667);
    await openPanel(page);
    await expect(close(page)).toBeFocused();
    await page.keyboard.press('Enter');

    await expect(trigger(page)).toHaveAttribute('aria-expanded', 'false');
    await expect(trigger(page)).toBeFocused();
  });

  // Beside the form, the panel is part of the page's ordinary tab order.
  test('On a wide screen, opening the panel leaves focus on the button', async ({ page }) => {
    await openForm(page, 1280, 800);
    await openPanel(page);
    await expect(trigger(page)).toBeFocused();
    await page.keyboard.press('Escape');
    await expect(trigger(page)).toHaveAttribute('aria-expanded', 'true');
  });

  /**
   * Which parts of the page are inert (#2849).
   */
  const inertness = (page: Page) => page.evaluate(() => {
    const inert = (selector: string) => !!document.querySelector(selector)?.closest('[inert]');
    return {
      title: inert('#edit-title-0-value'),
      header: inert('.region-sticky'),
      skipLink: inert('body > .skip-link'),
      panel: inert('#gin_sidebar'),
      overlay: inert('.meta-sidebar__overlay'),
      toolbar: inert('#toolbar-administration') || inert('#admin-toolbar'),
      count: document.querySelectorAll('[inert]').length,
    };
  });

  test('While the panel covers the page, it is a modal dialog and the page behind it is inert', async ({ page }) => {
    await openForm(page, 375, 667);
    await openPanel(page);
    await expect(close(page)).toBeFocused();

    await expect(page.getByRole('dialog', { name: 'Sidebar panel' })).toHaveAttribute('id', 'gin_sidebar');
    await expect(panel(page)).toHaveAttribute('aria-modal', 'true');
    expect(await inertness(page)).toMatchObject({
      title: true,
      header: true,
      skipLink: true,
      panel: false,
      overlay: false,
      toolbar: false,
    });
  });

  test('Closing the panel removes the dialog role and makes the page usable again', async ({ page }) => {
    await openForm(page, 375, 667);
    await openPanel(page);
    await expect(close(page)).toBeFocused();
    // A tap on the overlay still closes the panel.
    await page.locator('.meta-sidebar__overlay').click({ position: { x: 10, y: 300 } });

    await expect(trigger(page)).toHaveAttribute('aria-expanded', 'false');
    await expect(trigger(page)).toBeFocused();
    await expect(panel(page)).not.toHaveAttribute('role');
    await expect(panel(page)).not.toHaveAttribute('aria-modal');
    expect((await inertness(page)).count).toBe(0);
  });

  test('Using the admin toolbar closes the panel, so its menus never open over it', async ({ page }) => {
    await openForm(page, 375, 667);
    await openPanel(page);
    await expect(close(page)).toBeFocused();
    const url = page.url();
    // "Manage" opens the administration menu.
    await page.locator('#toolbar-administration .toolbar-icon-menu').click();
    expect(page.url(), 'still on the form').toBe(url);

    await expect(trigger(page)).toHaveAttribute('aria-expanded', 'false');
    await expect(panel(page)).not.toHaveAttribute('role');
    expect((await inertness(page)).count).toBe(0);
  });

  test('Widening the window with the panel open makes the page usable again', async ({ page }) => {
    await openForm(page, 375, 667);
    await openPanel(page);
    await expect(close(page)).toBeFocused();
    // Gin reopens the panel beside the form if it was open there before, so
    // the panel stays open and only the window's width changes.
    await page.evaluate(() => localStorage.setItem('Drupal.gin.sidebarExpanded.desktop', 'true'));
    await page.setViewportSize({ width: 1280, height: 800 });

    await expect(trigger(page)).toHaveAttribute('aria-expanded', 'true');
    await expect(panel(page)).not.toHaveAttribute('role');
    await expect.poll(async () => (await inertness(page)).count).toBe(0);
  });

  test('On a wide screen, the open panel is not a dialog', async ({ page }) => {
    await openForm(page, 1280, 800);
    await openPanel(page);
    await expect(panel(page)).not.toHaveAttribute('role');
    expect((await inertness(page)).count).toBe(0);
  });
});
