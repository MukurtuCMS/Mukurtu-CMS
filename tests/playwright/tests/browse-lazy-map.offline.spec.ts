import { test, expect, Page } from '@playwright/test';
import path = require('path');

/**
 * The browse mode switches load the map only when someone picks Map.
 *
 * Browse pages render a placeholder where the map goes. The switch asks
 * Drupal.mukurtuLazyViewDisplay to load it, which replaces the placeholder
 * with the real map. These tests run the real switch scripts against a
 * stand-in loader that the test finishes by hand, so they can switch modes
 * while a load is under way.
 */

const MODULES = path.join(__dirname, '../../../modules');

const BROWSE = `
  <div class="browse-container">
    <div class="browse-links">
      <button data-browse-mode="grid">Grid</button>
      <button data-browse-mode="list">List</button>
      <button data-browse-mode="map">Map</button>
    </div>
    <div class="browse-content list">List results</div>
    <div class="browse-content grid">Grid results</div>
    <div class="browse-content map" data-mukurtu-lazy-view="t" data-mukurtu-lazy-view-url="/lazy"></div>
  </div>`;

const DICTIONARY = `
  <div class="dictionary">
    <div class="browse-links">
      <button data-browse-mode="list">List</button>
      <button data-browse-mode="map">Map</button>
    </div>
    <div class="dictionary-view-container">
      <div class="list">List results</div>
      <div class="map" data-mukurtu-lazy-view="t" data-mukurtu-lazy-view-url="/lazy"></div>
    </div>
  </div>`;

/**
 * Loads a fixture with a switch script and the stand-in loader.
 */
async function load(page: Page, body: string, script: string, savedMode: string, storageKey: string): Promise<void> {
  await page.route('http://localhost/fixture', (route) => route.fulfill({ status: 200, contentType: 'text/html', body: '<!DOCTYPE html><title>x</title>' }));
  await page.goto('http://localhost/fixture');
  await page.evaluate(([key, mode]) => localStorage.setItem(key, mode), [storageKey, savedMode]);
  await page.setContent(`<!DOCTYPE html><html><head><title>Lazy map fixture</title></head><body>${body}</body></html>`);
  await page.addScriptTag({
    content: `
      window.Drupal = { behaviors: {} };
      window.once = function (id, selector, context) {
        return Array.prototype.slice.call((context || document).querySelectorAll(selector));
      };
      window.loads = 0;
      Drupal.mukurtuLazyViewDisplay = {
        load(placeholder) {
          // Like the real loader, ignore anything already loaded.
          if (!placeholder || !placeholder.dataset.mukurtuLazyViewUrl) {
            return Promise.resolve();
          }
          window.loads++;
          return new Promise((resolve) => {
            // Replace the placeholder as the real response does.
            window.finishLoad = () => {
              const map = document.createElement('div');
              map.className = placeholder.className;
              map.id = 'real-map';
              map.textContent = 'Map results';
              placeholder.replaceWith(map);
              resolve();
            };
          });
        },
      };
    `,
  });
  await page.addScriptTag({ path: path.join(MODULES, script) });
  await page.evaluate(() => Object.values((window as any).Drupal.behaviors).forEach((b: any) => b.attach(document)));
}

const loads = (page: Page) => page.evaluate(() => (window as any).loads);
const finishLoad = (page: Page) => page.evaluate(() => (window as any).finishLoad());

const SWITCHES = [
  { name: 'Browse', body: BROWSE, script: 'mukurtu_browse/js/mukurtu-browse-view-switch.js', key: 'browseMode', list: '.list' },
  { name: 'Dictionary', body: DICTIONARY, script: 'mukurtu_dictionary/js/mukurtu-dictionary-view-switch.js', key: 'dictionaryBrowseMode', list: '.list' },
];

for (const { name, body, script, key, list } of SWITCHES) {
  test(`${name}: list mode does not load the map`, async ({ page }) => {
    await load(page, body, script, 'list', key);
    expect(await loads(page)).toBe(0);
    await expect(page.locator(list)).toBeVisible();
  });

  test(`${name}: switching to Map loads it once`, async ({ page }) => {
    await load(page, body, script, 'list', key);
    await page.click('[data-browse-mode=map]');
    expect(await loads(page)).toBe(1);
    await finishLoad(page);
    await expect(page.locator('#real-map')).toBeVisible();
    await expect(page.locator(list)).toBeHidden();

    await page.click('[data-browse-mode=list]');
    await expect(page.locator('#real-map')).toBeHidden();
    await page.click('[data-browse-mode=map]');
    await expect(page.locator('#real-map')).toBeVisible();
  });

  test(`${name}: a saved Map mode loads the map with the page`, async ({ page }) => {
    await load(page, body, script, 'map', key);
    expect(await loads(page)).toBe(1);
    await finishLoad(page);
    await expect(page.locator('#real-map')).toBeVisible();
  });

  test(`${name}: switching away while the map loads keeps it hidden`, async ({ page }) => {
    await load(page, body, script, 'list', key);
    await page.click('[data-browse-mode=map]');
    await page.click('[data-browse-mode=list]');
    await finishLoad(page);
    await expect(page.locator('#real-map')).toBeHidden();
    await expect(page.locator(list)).toBeVisible();
  });
}
