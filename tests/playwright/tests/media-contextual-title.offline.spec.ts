import { test, expect } from '@playwright/test';
import fs = require('fs');
import path = require('path');

/**
 * A media item's contextual links button is named after the item (#2834).
 *
 * Core names the button "Open @title configuration options", taking @title
 * from the first <h2> in the region, and media templates have none. Runs the
 * real media-contextual-title.js. jQuery and core's contextual links aren't
 * available here, so small stand-ins deliver core's drupalContextualLinkAdded
 * event, with a model whose render() labels the button the way core's does.
 */

const REPO = path.join(__dirname, '../../..');
const SCRIPT = fs.readFileSync(path.join(REPO, 'modules/mukurtu_media/js/media-contextual-title.js'), 'utf8');

const FIXTURE = `
  <div class="contextual-region media" id="named" data-mukurtu-contextual-title="A video about weaving">
    <div class="contextual"><button class="trigger" type="button"></button></div>
  </div>
  <div class="contextual-region media" id="unnamed">
    <div class="contextual"><button class="trigger" type="button"></button></div>
  </div>
  <div class="contextual-region block" id="headed" data-mukurtu-contextual-title="Not this">
    <h2>Recent items</h2>
    <div class="contextual"><button class="trigger" type="button"></button></div>
  </div>
`;

test.beforeEach(async ({ page }) => {
  await page.setContent(FIXTURE);
  await page.addScriptTag({
    content: `
      window.handlers = {};
      window.jQuery = (target) => ({
        on: (name, handler) => { window.handlers[name] = handler; },
      });
      // What core's contextual.js does for each region: take the first <h2>,
      // render the button, then announce the new links.
      window.addLinks = (id) => {
        const region = document.getElementById(id);
        const heading = region.querySelector('h2');
        const model = {
          title: heading ? heading.textContent.trim() : '',
          render() {
            region.querySelector('.trigger').textContent = 'Open ' + this.title + ' configuration options';
          },
        };
        model.render();
        window.handlers.drupalContextualLinkAdded?.({}, {
          model,
          $region: { attr: (name) => region.getAttribute(name) },
        });
      };
    `,
  });
  await page.addScriptTag({ content: SCRIPT });
});

const trigger = (page, id: string) => page.locator(`#${id} .trigger`);

test('A media item\'s button is named after the item', async ({ page }) => {
  await page.evaluate(() => (window as any).addLinks('named'));
  await expect(trigger(page, 'named')).toHaveText('Open A video about weaving configuration options');
});

test('A region without a name keeps core\'s label', async ({ page }) => {
  await page.evaluate(() => (window as any).addLinks('unnamed'));
  await expect(trigger(page, 'unnamed')).toHaveText('Open  configuration options');
});

test('A region with a heading keeps the heading\'s name', async ({ page }) => {
  await page.evaluate(() => (window as any).addLinks('headed'));
  await expect(trigger(page, 'headed')).toHaveText('Open Recent items configuration options');
});
