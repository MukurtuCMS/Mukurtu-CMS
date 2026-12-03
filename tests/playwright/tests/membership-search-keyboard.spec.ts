import { test, expect, Page } from '@playwright/test';
import { ADMIN_STATE } from '~helpers/auth-state';

/**
 * Keyboard and screen reader use of the membership user search on the
 * Community add form (#2856, #2857, #2858, #2859).
 *
 * Focusing the empty "Add a member" field opens a list of users, from
 * mukurtu_protocol's membership-autocomplete.js. The Protocol add form uses
 * the same field and script.
 */
test.describe('Membership user search keyboard and screen reader use', () => {
  test.use({ storageState: ADMIN_STATE });

  const visibleList = (page: Page) => page.locator('ul.ui-autocomplete:visible');

  /**
   * Opens the Community add form, adds users with long names and email
   * addresses to the field's list, and returns the field.
   */
  async function openForm(page: Page, extraUsers = 3) {
    await page.goto('/communities/community/add');
    expect(page.url(), 'still on the form, not redirected to login').not.toContain('/user/login');
    const search = page.locator('.membership-add-row .form-autocomplete');
    await expect(search).toBeAttached();
    await page.evaluate((count) => {
      const users = (window as any).drupalSettings.mukurtuMembership.users;
      for (let i = count - 1; i >= 0; i--) {
        users.unshift({
          label: `keyboard_test_user_${i} (keyboard.test.user.${i}@example-institution.org)`,
          value: `keyboard_test_user_${i} (0)`,
        });
      }
    }, extraUsers);
    return search;
  }

  /**
   * Text jQuery UI has put in the field's status region for screen readers.
   */
  async function announced(page: Page): Promise<string> {
    return page.evaluate(() => [...document.querySelectorAll('.ui-helper-hidden-accessible[role="status"]')]
      .map((region) => region.textContent)
      .join(' '));
  }

  // #2859
  test('The user list scrolls instead of running past the window on a phone', async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 640 });
    const search = await openForm(page, 20);
    await search.focus();
    const list = visibleList(page);
    await expect(list).toBeVisible();

    // Inside the list's border, which max-height doesn't include.
    const box = await list.evaluate((menu) => ({
      height: menu.clientHeight,
      scrollHeight: menu.scrollHeight,
      window: window.innerHeight,
    }));
    expect(box.height, 'no taller than half the window').toBeLessThanOrEqual(box.window / 2);
    expect(box.scrollHeight, 'the rest of the users are a scroll away').toBeGreaterThan(box.height);

    // Arrow down past the list's visible height: the highlighted user stays
    // in view inside the list.
    for (let i = 0; i < 12; i++) {
      await search.press('ArrowDown');
    }
    const active = list.locator('.ui-state-active');
    await expect(active).toContainText('keyboard_test_user_11');
    const inView = await active.evaluate((item) => {
      const itemBox = item.getBoundingClientRect();
      const listBox = item.closest('ul')!.getBoundingClientRect();
      return itemBox.top >= listBox.top - 1 && itemBox.bottom <= listBox.bottom + 1;
    });
    expect(inView, 'the highlighted user is scrolled into view').toBe(true);
  });

  // #2859: with the field near the bottom of the window, the list runs past
  // it, and arrowing down moved the highlighted user out of the window.
  for (const [width, height] of [[1280, 720], [320, 256]] as const) {
    test(`The highlighted user stays in a ${width} by ${height} window`, async ({ page }) => {
      await page.setViewportSize({ width, height });
      const search = await openForm(page, 20);
      await search.evaluate((field) => field.scrollIntoView({ block: 'end' }));
      await search.focus();
      await expect(visibleList(page)).toBeVisible();
      for (let i = 0; i < 12; i++) {
        await search.press('ArrowDown');
      }
      const active = visibleList(page).locator('.ui-state-active');
      await expect(active).toContainText('keyboard_test_user_11');

      const boxes = await active.evaluate((item) => {
        const field = document.querySelector('.membership-add-row .form-autocomplete')!.getBoundingClientRect();
        const box = item.getBoundingClientRect();
        return { top: box.top, bottom: box.bottom, fieldTop: field.top, window: window.innerHeight };
      });
      expect(boxes.top, 'the highlighted user is below the top of the window').toBeGreaterThanOrEqual(-1);
      expect(boxes.bottom, 'the highlighted user is above the bottom of the window').toBeLessThanOrEqual(boxes.window + 1);
    });
  }

  // #2856
  for (const colorScheme of ['light', 'dark'] as const) {
    test(`The highlighted user stands out from the list in ${colorScheme} mode`, async ({ page }) => {
      await page.emulateMedia({ colorScheme });
      const search = await openForm(page);
      await search.focus();
      await expect(visibleList(page)).toBeVisible();
      await search.press('ArrowDown');
      const active = visibleList(page).locator('.ui-state-active');
      await expect(active).toBeVisible();

      const ratio = await active.evaluate((item) => {
        const rgba = (color: string) => {
          const [r, g, b, a = 1] = (color.match(/[\d.]+/g) || []).map(Number);
          return [r, g, b, a];
        };
        // Gin's highlight was a 10% tint, so blend a see-through colour over
        // the colour behind it before measuring.
        const over = (color: string, backdrop: number[]) => {
          const [r, g, b, a] = rgba(color);
          return [r, g, b].map((channel, i) => channel * a + backdrop[i] * (1 - a));
        };
        const luminance = ([r, g, b]: number[]) => {
          const [lr, lg, lb] = [r, g, b].map((value) => {
            const channel = value / 255;
            return channel <= 0.03928 ? channel / 12.92 : ((channel + 0.055) / 1.055) ** 2.4;
          });
          return 0.2126 * lr + 0.7152 * lg + 0.0722 * lb;
        };
        const contrast = (x: number[], y: number[]) => {
          const [a, b] = [luminance(x), luminance(y)];
          return (Math.max(a, b) + 0.05) / (Math.min(a, b) + 0.05);
        };
        const list = rgba(getComputedStyle(item.closest('ul')!).backgroundColor).slice(0, 3);
        const highlight = over(getComputedStyle(item).backgroundColor, list);
        const text = over(getComputedStyle(item).color, highlight);
        return {
          highlight: contrast(highlight, list),
          text: contrast(text, highlight),
        };
      });
      expect(ratio.highlight, 'highlight against the list (1.4.11)').toBeGreaterThanOrEqual(3);
      expect(ratio.text, 'highlighted text (1.4.3)').toBeGreaterThanOrEqual(4.5);
    });
  }

  // #2857
  test('Screen readers are told the list opened, and hear the label shown', async ({ page }) => {
    const search = await openForm(page);
    await expect(search).toHaveAttribute('role', 'combobox');
    await expect(search).toHaveAttribute('aria-expanded', 'false');

    await search.focus();
    const list = visibleList(page);
    await expect(list).toBeVisible();
    await expect(search).toHaveAttribute('aria-expanded', 'true');
    expect(await search.getAttribute('aria-controls')).toBe(await list.getAttribute('id'));
    await expect.poll(() => announced(page)).toMatch(/results? (are|is) available/);

    await search.press('ArrowDown');
    await expect.poll(() => announced(page)).toContain('keyboard.test.user.0@example-institution.org');

    await search.press('Escape');
    await expect(list).toBeHidden();
    await expect(search).toHaveAttribute('aria-expanded', 'false');
  });

  // #2858
  test('Escape on a cleared field does not bring back the user picked before', async ({ page }) => {
    const search = await openForm(page);
    await search.focus();
    await expect(visibleList(page)).toBeVisible();
    await search.press('ArrowDown');
    await search.press('Enter');
    await expect(search).toHaveValue('keyboard_test_user_0 (0)');

    await search.fill('');
    await search.blur();
    await search.focus();
    await expect(visibleList(page)).toBeVisible();
    await search.press('Escape');
    await expect(search).toHaveValue('');
  });

  // #2858
  test('Down arrow reopens the full list on an empty field', async ({ page }) => {
    const search = await openForm(page);
    await search.focus();
    await expect(visibleList(page)).toBeVisible();
    await search.press('Escape');
    await expect(visibleList(page)).toBeHidden();

    await search.press('ArrowDown');
    await expect(visibleList(page)).toBeVisible();
    await expect(visibleList(page)).toContainText('keyboard_test_user_0');
  });
});
