import { test, expect, Page } from '@playwright/test';
import { ADMIN_STATE } from '~helpers/auth-state';

/**
 * Core's contextual.js gives every contextual (pencil) link a destination of
 * the page it sits on, so saving the menu form opened from the homepage went
 * back to the homepage instead of reloading the form. Configuration-form
 * links now drop the destination, so each form redirects as it does from the
 * admin pages. Other links keep core's behavior.
 *
 * Uses the main menu block, which every site ships, so it needs no seeded
 * content.
 */
test.describe('Contextual configuration links', () => {
  test.use({ storageState: ADMIN_STATE });

  const MAIN_MENU = '[data-contextual-id^="block:block=mukurtu_v4_main_menu"]';
  const BLOCK_FORM = '/admin/structure/block/manage/mukurtu_v4_main_menu';

  /**
   * Returns the href of a main menu contextual link, by the path it links to.
   *
   * The theme drops core's per-link list item classes, so match the href.
   */
  async function contextualHref(page: Page, path: string): Promise<URL> {
    const links = `${MAIN_MENU} .contextual-links a`;
    const link = page.locator(`${links}[href="${path}"], ${links}[href^="${path}?"]`);
    // Contextual links are rendered by JavaScript after page load.
    await link.waitFor({ state: 'attached' });
    return new URL(await link.getAttribute('href') ?? '', page.url());
  }

  test.beforeEach(async ({ page }) => {
    await page.goto('/');
    // Contextual links are cached in sessionStorage; start from a clean copy.
    await page.evaluate(() => window.sessionStorage.clear());
    await page.reload();
  });

  test('Configuration links have no destination', async ({ page }) => {
    const menu = await contextualHref(page, '/admin/structure/menu/manage/main');
    expect(menu.searchParams.has('destination')).toBe(false);

    const block = await contextualHref(page, BLOCK_FORM);
    expect(block.searchParams.has('destination')).toBe(false);
  });

  test('Other links keep the page as their destination', async ({ page }) => {
    const remove = await contextualHref(page, `${BLOCK_FORM}/delete`);
    // Core uses the page's internal path (the front page is /node/N), so
    // only check that it is not the form itself or another admin page.
    const destination = remove.searchParams.get('destination') ?? '';
    expect(destination).not.toBe('');
    expect(destination).not.toContain('/admin/');
  });

  test('The block form opened from its contextual link has a working Remove link', async ({ page }) => {
    const block = await contextualHref(page, BLOCK_FORM);
    await page.goto(block.pathname + block.search);
    // With a destination, core copied it onto this link, and deleting the
    // block then redirected to the deleted block's form.
    const remove = page.locator(`a[href^="${BLOCK_FORM}/delete"]`).first();
    const href = new URL(await remove.getAttribute('href') ?? '', page.url());
    expect(href.searchParams.has('destination')).toBe(false);
  });

  test('Saving the menu from its contextual link reloads the menu form', async ({ page }) => {
    const menu = await contextualHref(page, '/admin/structure/menu/manage/main');
    await page.goto(menu.pathname + menu.search);
    // Gin copies Save into a sticky bar that can cover the form's own button.
    await page.locator('[data-drupal-selector="edit-submit"]').first().evaluate((button: HTMLElement) => button.click());
    // Saving the main menu rebuilds menu caches, which can be slow.
    await expect(page).toHaveURL(/\/admin\/structure\/menu\/manage\/main$/, { timeout: 30000 });
  });
});
