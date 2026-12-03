import { expect, test } from '@playwright/test';
import { auditPage } from '~helpers/axe';
import {
  checkReflow,
  checkTextZoom,
  checkFocusVisible,
  checkLinkText,
  checkKeyboardTrap,
} from '~helpers/automated-checks';
import { openForAudit, skipOrFailCoverage } from '~helpers/page-inventory';
import {
  SUBMISSION_FORM_PATH,
  SUBMISSION_THANK_YOU_PATH,
  SubmissionFormState,
  enableSubmissionForm,
  restoreSubmissionForm,
  submissionFormIsReachable,
} from '~helpers/submissions';

async function runAutomatedChecks(page: import('@playwright/test').Page, testInfo: import('@playwright/test').TestInfo, slug: string): Promise<void> {
  await checkLinkText(page, testInfo, slug);
  await checkFocusVisible(page, testInfo, slug);
  await checkKeyboardTrap(page, testInfo, slug);
  // Reflow/zoom resize the viewport/fonts, so run them last.
  await checkReflow(page, testInfo, slug);
  await checkTextZoom(page, testInfo, slug);
}

/**
 * The public submission form (mukurtu_submissions).
 *
 * Kept out of anonymousPages because it ships disabled: the suite has to
 * turn it on before it can be scanned, and turn it back off afterwards.
 * See ~helpers/submissions for why this is driven through the admin UI
 * rather than drush.
 *
 * This page gets its own file combining both the axe-core scan
 * (accessibility.spec.ts elsewhere) and the automated checks
 * (accessibility-automated-checks.spec.ts elsewhere), rather than living in
 * either of those. Both of those files used to carry an identical "public
 * submission form" describe block, each with its own beforeAll/afterAll
 * enabling and restoring the same site-wide setting. With
 * playwright.config.ts's fullyParallel:true, the two files' blocks always
 * ran concurrently in separate workers, each independently logging in and
 * toggling the same shared setting -- a login timeout every run.
 * Consolidating into one describe block in one file removes the double
 * execution: there is exactly one beforeAll/afterAll pair for this setting
 * across the whole suite.
 */
test.describe('Public submission form', () => {
  // Serial, so all four tests below share one worker and run in the order
  // written. beforeAll/afterAll run once per worker, and fullyParallel is
  // on: without this, Playwright could still schedule these tests onto
  // different workers, each running its own beforeAll/afterAll against the
  // same shared setting -- the failure mode this file exists to eliminate.
  test.describe.configure({ mode: 'serial' });

  let previousState: SubmissionFormState = null;

  test.beforeAll(async ({ browser }) => {
    previousState = await enableSubmissionForm(browser);
  });

  test.afterAll(async ({ browser }) => {
    await restoreSubmissionForm(browser, previousState);
  });

  test('axe scan: submission-form', async ({ page }, testInfo) => {
    const reachable = await submissionFormIsReachable(page);
    test.skip(!reachable, `${SUBMISSION_FORM_PATH} is not reachable. Submission forms ship disabled and this account could not enable one.`);
    await auditPage(page, testInfo, 'submission-form');
  });

  test('axe scan: submission-thank-you', async ({ page }, testInfo) => {
    const blocked = await openForAudit(page, SUBMISSION_THANK_YOU_PATH);
    skipOrFailCoverage('submission-thank-you', blocked !== null, blocked ?? '');
    await auditPage(page, testInfo, 'submission-thank-you');
  });

  test('automated checks: submission-form', async ({ page }, testInfo) => {
    const reachable = await submissionFormIsReachable(page);
    test.skip(!reachable, `${SUBMISSION_FORM_PATH} is not reachable. Submission forms ship disabled and this account could not enable one.`);
    await runAutomatedChecks(page, testInfo, 'submission-form');
  });

  test('automated checks: submission-thank-you', async ({ page }, testInfo) => {
    const blocked = await openForAudit(page, SUBMISSION_THANK_YOU_PATH);
    skipOrFailCoverage('submission-thank-you', blocked !== null, blocked ?? '');
    await runAutomatedChecks(page, testInfo, 'submission-thank-you');
  });

  // Browser validation is off (enable_html5_validation is FALSE, #2468), so
  // an empty required field reaches Drupal, which has to report it itself.
  // Lives here rather than in html5-validation.spec.ts because only this
  // describe block may toggle the submission form. See the comment above.
  test('an empty title is reported by Drupal', async ({ page }, testInfo) => {
    const reachable = await submissionFormIsReachable(page);
    test.skip(!reachable, `${SUBMISSION_FORM_PATH} is not reachable. Submission forms ship disabled and this account could not enable one.`);
    const title = page.locator('input[name="title[0][value]"]');
    const form = page.locator('form', { has: title });

    await page.getByRole('button', { name: 'Submit', exact: true }).click({ timeout: 30000 });
    await page.waitForLoadState('domcontentloaded');

    await expect(form).toHaveAttribute('novalidate', '');
    const errors = page.locator('[data-drupal-messages] .messages--error');
    await expect(errors).toContainText(/field is required/);
    // The entity's own "not null" violation must not repeat the same error.
    await expect(errors).not.toContainText('should not be null');
    await expect(title).toHaveAttribute('aria-invalid', 'true');
    await auditPage(page, testInfo, 'html5-validation-submission-form');
  });
});
