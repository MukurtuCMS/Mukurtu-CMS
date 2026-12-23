import { test, expect } from '@playwright/test';
import { Login } from '~components/login';
import { adminAccount } from '~helpers/a11y-credentials';

/**
 * The "Save as" moderation state select in Gin's sticky header.
 *
 * Gin renders its sticky header outside the node form's <form> element, so
 * the select is only submitted because Gin gives it a form attribute naming
 * that form. Without it, the node saves with the workflow's default state
 * instead of the one the editor chose. Mukurtu did this itself until Gin
 * 5.0.18 took it over, so this pins Gin's behavior.
 *
 * Gin also hides the select's label, which mukurtu_gin_custom undoes. Only
 * one copy of the widget may exist: a duplicate id breaks the label's
 * association for assistive technology.
 */
test.describe('Moderation state select in the sticky header', () => {
  test.beforeEach(async ({ page }) => {
    const account = adminAccount();
    const login = new Login(page);
    await login.login(account.username, account.password);
  });

  for (const path of ['/node/add/digital_heritage', '/node/add/dictionary_word']) {
    test(`is labeled "Save as" and submitted with the node form on ${path}`, async ({ page }) => {
      await page.goto(path);

      const select = page.locator('.gin-sticky-form-actions .field--name-moderation-state select');
      await expect(select).toHaveCount(1);
      await expect(select).toBeVisible();
      await expect(page.getByLabel('Save as', { exact: true })).toBeVisible();

      // The select's focus outline must not touch its label.
      const id = await select.getAttribute('id');
      const labelBox = await page.locator(`label[for="${id}"]`).boundingBox();
      const selectBox = await select.boundingBox();
      expect(selectBox!.x - (labelBox!.x + labelBox!.width), 'gap between the label and the select').toBeGreaterThanOrEqual(6);

      const formOf = (el: Element) => (el as HTMLInputElement | HTMLSelectElement).form?.id ?? null;
      const nodeFormId = await page.locator('[name="title[0][value]"]').evaluate(formOf);
      expect(nodeFormId, 'the title field belongs to the node form').not.toBeNull();
      expect(await select.evaluate(formOf), 'the select is submitted with the node form').toBe(nodeFormId);

      await expect(page.locator('.field--name-moderation-state')).toHaveCount(1);
    });
  }
});
