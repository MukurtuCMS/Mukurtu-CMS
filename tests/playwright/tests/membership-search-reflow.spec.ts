import { test, expect } from '@playwright/test';
import { ADMIN_STATE } from '~helpers/auth-state';

/**
 * Reflow of the membership user search on the Community add form (#2843).
 *
 * Focusing the empty "Add a member" field opens a list of users. jQuery UI
 * lined the list up with the field and sized it to the longest name, so at
 * 320 pixels wide it ran past the window's right edge and the page scrolled
 * sideways (WCAG 1.4.10). mukurtu_protocol's membership-autocomplete.js and
 * membership-table.css keep it inside the window.
 */
test.describe('Membership user search reflow', () => {
  test.use({ storageState: ADMIN_STATE });

  for (const width of [320, 1280]) {
    test(`The user list stays inside the window at ${width} pixels wide`, async ({ page }) => {
      await page.setViewportSize({ width, height: 640 });
      await page.goto('/communities/community/add');
      expect(page.url(), 'still on the form, not redirected to login').not.toContain('/user/login');

      const search = page.locator('.membership-add-row .form-autocomplete');
      await expect(search).toBeAttached();
      // The list comes from drupalSettings. Add a long name and email to it,
      // so it is wider than the window whatever users the site has.
      await page.evaluate(() => {
        (window as any).drupalSettings.mukurtuMembership.users.unshift({
          label: 'averyveryverylongusername_for_reflow (averyveryverylongemailaddress.for.reflow@example-institution.org)',
          value: 'averyveryverylongusername_for_reflow (0)',
        });
      });
      await search.focus();

      const menu = page.locator('ul.ui-autocomplete:visible');
      await expect(menu).toBeVisible();
      await expect(menu).toContainText('averyveryverylongusername_for_reflow');

      const sizes = await page.evaluate(() => {
        const box = [...document.querySelectorAll('ul.ui-autocomplete')].find((list) => list.checkVisibility())!.getBoundingClientRect();
        return {
          overflow: document.documentElement.scrollWidth - document.documentElement.clientWidth,
          left: box.left,
          right: box.right,
          window: document.documentElement.clientWidth,
        };
      });
      expect(sizes.overflow, 'the page does not scroll sideways').toBeLessThanOrEqual(0);
      expect(sizes.left).toBeGreaterThanOrEqual(0);
      expect(sizes.right).toBeLessThanOrEqual(sizes.window);
    });
  }

  // Keeping the list inside the window sideways must not move it up over the
  // field when it runs past the bottom of the window, as on a phone with the
  // on-screen keyboard open, or at 400% zoom.
  for (const [width, height] of [[320, 256], [375, 667]] as const) {
    test(`The user list opens below the field near the bottom of a ${width} by ${height} window`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      await page.goto('/communities/community/add');
      expect(page.url(), 'still on the form, not redirected to login').not.toContain('/user/login');

      const search = page.locator('.membership-add-row .form-autocomplete');
      await expect(search).toBeAttached();
      // Enough long entries that the list is taller than the window.
      await page.evaluate(() => {
        const users = (window as any).drupalSettings.mukurtuMembership.users;
        for (let i = 0; i < 20; i++) {
          users.unshift({
            label: `averyveryverylongusername_for_reflow_${i} (averyveryverylongemailaddress.${i}@example-institution.org)`,
            value: `averyveryverylongusername_for_reflow_${i} (0)`,
          });
        }
      });
      await search.evaluate((field) => field.scrollIntoView({ block: 'end' }));
      await search.focus();
      await expect(page.locator('ul.ui-autocomplete:visible')).toBeVisible();

      const boxes = await page.evaluate(() => {
        const field = document.querySelector('.membership-add-row .form-autocomplete')!.getBoundingClientRect();
        const list = [...document.querySelectorAll('ul.ui-autocomplete')].find((menu) => menu.checkVisibility())!.getBoundingClientRect();
        return { fieldBottom: field.bottom, listTop: list.top };
      });
      expect(boxes.listTop, 'the list starts below the field, not over it').toBeGreaterThanOrEqual(boxes.fieldBottom - 1);
    });
  }
});
