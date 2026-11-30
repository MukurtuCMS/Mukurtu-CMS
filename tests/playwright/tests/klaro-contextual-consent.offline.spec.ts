import { test, expect, Page } from '@playwright/test';
import fs = require('fs');
import path = require('path');

/**
 * Focus moves to an embed after it's accepted in Klaro's notice (#2803).
 *
 * Accepting hides the notice, with the button that had focus, so focus went
 * back to the top of the page.
 *
 * Runs the real klaro-keyboard.js. The Klaro library isn't available here,
 * so a stand-in does what Klaro does when a notice's accept button is used:
 * it hides the notice (a placeholder just before the embed, with the same
 * data-name) and, for an iframe, swaps in a new iframe with the real source.
 */

const REPO = path.join(__dirname, '../../..');
const BEHAVIOR = fs.readFileSync(path.join(REPO, 'modules/mukurtu_core/js/klaro-keyboard.js'), 'utf8');
const THEME_CSS = fs.readFileSync(path.join(REPO, 'themes/mukurtu_v4/css/style.css'), 'utf8');

const notice = (name: string) => `
  <div data-type="placeholder" data-name="${name}">
    <div class="klaro cm-as-context-notice">
      <div class="context-notice">
        <p>${name} is turned off.</p>
        <p class="cm-buttons">
          <button type="button" class="cm-btn cm-btn-success">Yes (this time)</button>
          <button type="button" class="cm-btn cm-btn-success-var">Yes (always)</button>
        </p>
        <p class="cm-dialog-link"><a href="#" rel="open-consent-manager">Manage privacy settings</a></p>
      </div>
    </div>
  </div>
`;

// An iframe embed, and a service whose embed is a wrapper with nothing
// focusable in it.
const FIXTURE = `
  <a href="#main-content" id="skip">Skip to main content</a>
  <main id="main-content">
    <a href="#" id="before">Before</a>
    ${notice('sketchfab')}
    <iframe data-name="sketchfab" data-src="about:blank" title="3D model" style="display:none"></iframe>
    ${notice('map')}
    <div data-name="map" id="map" style="display:none"><p>Map</p></div>
    <a href="#" id="after">After</a>
  </main>
`;

// Klaro's own click handler, on the button, after klaro-keyboard.js's
// capture-phase listener.
const FAKE_KLARO = `
  document.querySelectorAll('.cm-buttons button').forEach((button) => {
    button.addEventListener('click', () => {
      const placeholder = button.closest('[data-type="placeholder"]');
      placeholder.style.display = 'none';
      const embed = placeholder.nextElementSibling;
      if (embed.tagName === 'IFRAME') {
        const loaded = document.createElement('iframe');
        loaded.setAttribute('data-name', embed.dataset.name);
        loaded.title = embed.title;
        loaded.srcdoc = '<button id="play">Play</button>';
        embed.parentElement.insertBefore(loaded, embed);
        embed.remove();
      }
      else {
        embed.style.display = '';
      }
      if (window.klaroMovesFocus) {
        document.getElementById('after').focus();
      }
    });
  });
`;

test.beforeEach(async ({ page }) => {
  await page.setContent(FIXTURE);
  await page.addScriptTag({ content: 'window.Drupal = { behaviors: {} };' });
  await page.addScriptTag({ content: BEHAVIOR });
  await page.addScriptTag({ content: FAKE_KLARO });
  await page.evaluate(() => Drupal.behaviors.mukurtuKlaroKeyboard.attach(document));
});

const focused = (page: Page) => page.evaluate(() => {
  const active = document.activeElement;
  return active?.id || active?.tagName;
});

for (const label of ['Yes (this time)', 'Yes (always)']) {
  test(`"${label}" moves focus to the iframe that loaded`, async ({ page }) => {
    const button = page.locator('[data-name="sketchfab"] .cm-buttons button', { hasText: label });
    await button.focus();
    await page.keyboard.press('Enter');

    const iframe = page.locator('iframe[data-name="sketchfab"]');
    await expect(iframe).toBeFocused();
    // The next Tab reaches the embed's own controls, not the top of the page.
    await page.keyboard.press('Tab');
    await expect(page.frameLocator('iframe[data-name="sketchfab"]').locator('#play')).toBeFocused();
  });
}

test('focus moves to an embed with nothing focusable in it', async ({ page }) => {
  await page.locator('[data-name="map"] .cm-buttons button').first().focus();
  await page.keyboard.press('Enter');

  await expect(page.locator('#map')).toBeFocused();
  await expect(page.locator('#map')).toHaveAttribute('tabindex', '-1');
  await page.keyboard.press('Tab');
  expect(await focused(page)).toBe('after');
});

test('the embed shows a focus outline until focus leaves it (WCAG 2.4.7)', async ({ page }) => {
  await page.addStyleTag({ content: THEME_CSS });
  await page.locator('[data-name="sketchfab"] .cm-buttons button').first().focus();
  await page.keyboard.press('Enter');

  const iframe = page.locator('iframe[data-name="sketchfab"]');
  await expect(iframe).toBeFocused();
  await expect(iframe).toHaveCSS('outline-style', 'solid');

  await page.locator('#after').focus();
  await expect(iframe).not.toHaveAttribute('data-mukurtu-consent-focus');
  await expect(iframe).toHaveCSS('outline-style', 'none');
});

test('a mouse click moves focus too, without the keyboard focus outline', async ({ page }) => {
  await page.addStyleTag({ content: THEME_CSS });
  await page.locator('[data-name="sketchfab"] .cm-buttons button').first().click();
  const iframe = page.locator('iframe[data-name="sketchfab"]');
  await expect(iframe).toBeFocused();
  await expect(iframe).not.toHaveAttribute('data-mukurtu-consent-focus');
  await expect(iframe).toHaveCSS('outline-style', 'none');
});

test('focus that went somewhere else stays there', async ({ page }) => {
  await page.evaluate(() => { window.klaroMovesFocus = true; });
  await page.locator('[data-name="sketchfab"] .cm-buttons button').first().focus();
  await page.keyboard.press('Enter');

  // Give the deferred focus move its turn.
  await page.waitForTimeout(50);
  expect(await focused(page)).toBe('after');
});

test('a click made from script is left to that script', async ({ page }) => {
  // As the media lightbox does to pass its copy of a notice's click on.
  await page.evaluate(() => (document.querySelector('[data-name="sketchfab"] .cm-buttons button') as HTMLElement).click());
  await expect(page.locator('iframe[data-name="sketchfab"]')).toBeVisible();
  await page.waitForTimeout(50);
  expect(await focused(page)).toBe('BODY');
});

test('the "Manage privacy settings" link is left alone', async ({ page }) => {
  await page.locator('[data-name="sketchfab"] .cm-dialog-link a').click();
  await page.waitForTimeout(50);
  expect(await focused(page)).not.toBe('IFRAME');
});
