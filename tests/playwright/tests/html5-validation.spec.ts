import { expect, Locator, Page, test } from '@playwright/test';
import { auditPage } from '~helpers/axe';
import { ADMIN_STATE, MANAGER_STATE } from '~helpers/auth-state';
import { gotoReady } from '~helpers/preview';
import submitEntityForm from '~helpers/submit-entity-form';

/**
 * Forms still report errors once browser validation is off (#2468).
 *
 * Mukurtu sites set $settings['enable_html5_validation'] = FALSE, and so does
 * .tugboat/settings.tugboat.php. Core then adds novalidate to every form, so
 * an empty required field is no longer stopped by a browser pop-up: the form
 * is sent, and Drupal has to report the error itself. Each test here submits
 * a form with a required field empty and checks that:
 *
 * - the form has novalidate, which proves the preview runs with the setting;
 * - Drupal's error message names the field (WCAG 3.3.1);
 * - the field is marked aria-invalid (WCAG 1.3.1, 4.1.2).
 *
 * auditPage() then records an axe scan of the page in its error state. Like
 * every auditPage() call it reports and never fails the test.
 *
 * The public submission form is covered in submission-form.spec.ts, because
 * enabling it is a site-wide setting that only that file may toggle.
 */

/**
 * Asserts that a submitted form came back with a Drupal error for a field.
 */
async function expectServerError(page: Page, form: Locator, field: Locator, message: RegExp): Promise<void> {
  await expect(form).toHaveAttribute('novalidate', '');
  await expect(page.locator('[data-drupal-messages] .messages--error')).toContainText(message);
  await expect(field).toHaveAttribute('aria-invalid', 'true');
}

test.describe('Login form without browser validation', () => {
  test('an empty username is reported by Drupal', async ({ page }, testInfo) => {
    await gotoReady(page, '/user/login');
    const form = page.locator('form#user-login-form');
    const username = page.getByLabel('Username');
    await expect(username).toBeVisible({ timeout: 30000 });

    // Wait out Honeypot's time limit (5s, as in ~components/login). A
    // submit inside it is logged as a Honeypot failure, which lengthens the
    // limit for every later anonymous login from this address.
    await page.waitForTimeout(7000);
    // 30s, as in ~components/login: the click waits for the page it submits.
    await page.getByRole('button', { name: 'Log in' }).click({ timeout: 30000 });
    await page.waitForLoadState('domcontentloaded');

    await expectServerError(page, form, username, /Username field is required/);

    // The ALTCHA checkbox was left unticked too. It gets its own message
    // rather than the captcha module's "answer ... was not correct", and the
    // theme marks the checkbox, which the widget draws itself, as invalid.
    const altcha = page.locator('altcha-widget');
    if (await altcha.count() > 0) {
      await expect(page.locator('[data-drupal-messages] .messages--error'))
        .toContainText("Select the checkbox to confirm that you're not a robot.");
      await expect(altcha.locator('input[type="checkbox"]')).toHaveAttribute('aria-invalid', 'true');
    }
    await auditPage(page, testInfo, 'html5-validation-login');
  });
});

test.describe('Admin forms without browser validation', () => {
  test.use({ storageState: MANAGER_STATE });

  test('an empty title on a new digital heritage item is reported by Drupal', async ({ page }, testInfo) => {
    await gotoReady(page, '/node/add/digital_heritage');
    const form = page.locator('form.node-form');
    const title = page.locator('input[name="title[0][value]"]');
    await expect(title).toBeVisible({ timeout: 30000 });

    await submitEntityForm(page);
    await page.waitForLoadState('domcontentloaded');

    await expectServerError(page, form, title, /Title field is required/);
    await auditPage(page, testInfo, 'html5-validation-node-add');
  });

  test('an empty name on a new image is reported by Drupal', async ({ page }, testInfo) => {
    await gotoReady(page, '/admin/media/add/image');
    const form = page.locator('form.media-form');
    const name = page.locator('input[name="name[0][value]"]');
    await expect(name).toBeVisible({ timeout: 30000 });

    await submitEntityForm(page);
    await page.waitForLoadState('domcontentloaded');

    await expectServerError(page, form, name, /Name field is required/);
    await auditPage(page, testInfo, 'html5-validation-media-add');
  });
});

test.describe('Import wizard without browser validation', () => {
  // The import page needs the site-wide import permission, which the
  // community manager account doesn't have.
  test.use({ storageState: ADMIN_STATE });

  test('the import wizard reports a missing file', async ({ page }, testInfo) => {
    await gotoReady(page, '/admin/import');
    const form = page.locator('form#mukurtu-import-import');
    await expect(form).toBeVisible({ timeout: 30000 });

    // The upload field keeps the files of an import the admin started and
    // didn't finish, and then Next goes on to the next step (#3005). Reset
    // starts a new import first, with no files.
    // Gin moves the form's buttons into its sticky header, outside <form>,
    // and puts Reset in its "More actions" menu.
    await page.getByRole('button', { name: 'More actions', exact: true }).click({ timeout: 30000 });
    const resetDone = page.waitForResponse((response) => response.request().method() === 'POST'
      && new URL(response.url()).pathname === '/admin/import');
    await page.locator('#gin-sticky-edit-reset').click();
    await resetDone;
    await page.waitForLoadState('domcontentloaded');
    await expect(form).toBeVisible({ timeout: 30000 });
    await submitEntityForm(page, 'Next');
    await page.waitForLoadState('domcontentloaded');

    await expect(form).toHaveAttribute('novalidate', '');
    await expect(page.locator('[data-drupal-messages] .messages--error'))
      .toContainText(/You must upload at least one file to import/);
    await auditPage(page, testInfo, 'html5-validation-import-upload');
  });
});
