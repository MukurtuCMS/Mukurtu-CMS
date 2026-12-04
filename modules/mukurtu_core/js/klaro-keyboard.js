/**
 * @file
 * Keyboard fixes for Klaro's consent settings (#2747).
 *
 * - Klaro adds its consent settings button as the first element of <body>,
 *   so it was the first Tab stop on every page, ahead of "Skip to main
 *   content". Move it to just after the skip link. It's fixed in place on
 *   screen, so it doesn't move there.
 * - Klaro's consent window is a modal dialog (aria-modal="true"), but Tab
 *   left it while it stayed open, it opened with focus partway down its
 *   list, and Escape didn't close it. Keep Tab inside it, start on its first
 *   control, close it on Escape, and return focus to whatever opened it.
 * - Accepting an embed in Klaro's notice on the embed itself hides the
 *   notice, with the button that had focus, so focus went back to the top
 *   of the page. Move it to the embed that loaded in the notice's place,
 *   with a visible outline after a keyboard accept (#2803).
 *
 * Appended to klaro/klaro by mukurtu_core_library_info_alter(), after
 * klaro.drupal.js, so this runs after Klaro has added the button.
 */
((Drupal) => {
  const WINDOW = '.klaro .cookie-modal .cm-modal';
  const FOCUSABLE =
    'a[href], button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])';

  /**
   * The window's controls that can take focus, in order.
   */
  function controlsOf(window) {
    return Array.from(window.querySelectorAll(FOCUSABLE)).filter(
      (element) => element.getClientRects().length > 0,
    );
  }

  /**
   * Puts the button after the skip link.
   */
  function orderButton() {
    const button = document.getElementById('klaro_toggle_dialog');
    const skipLink = document.querySelector('body > a[href="#main-content"]');
    if (button && skipLink && skipLink.nextElementSibling !== button) {
      skipLink.after(button);
    }
  }

  /**
   * Manages focus while the consent window is open.
   */
  function manageWindow() {
    // The element outside the window that last had focus opens it. That
    // can be inside Klaro, such as a blocked embed's "Manage privacy
    // settings" link.
    let lastOutside = null;
    let opener = null;
    let open = null;

    document.addEventListener('focusin', (event) => {
      if (!event.target.closest('.cookie-modal')) {
        if (open && open.isConnected) {
          // Focus can't leave an open modal dialog.
          controlsOf(open)[0]?.focus();
          return;
        }
        lastOutside = event.target;
      }
    });

    document.addEventListener('keydown', (event) => {
      if (!open || !open.isConnected) {
        return;
      }
      if (event.key === 'Escape' || event.key === 'Esc') {
        const close = open.querySelector('.hide');
        if (close) {
          event.preventDefault();
          close.click();
        }
        return;
      }
      if (event.key !== 'Tab') {
        return;
      }
      const controls = controlsOf(open);
      const first = controls[0];
      const last = controls[controls.length - 1];
      if (!first) {
        return;
      }
      if (event.shiftKey && document.activeElement === first) {
        event.preventDefault();
        last.focus();
      }
      else if (!event.shiftKey && document.activeElement === last) {
        event.preventDefault();
        first.focus();
      }
    }, true);

    // Klaro draws and removes the window itself, so watch for it.
    const check = () => {
      const current = document.querySelector(WINDOW);
      if (current && current !== open) {
        open = current;
        opener = lastOutside;
        // After Klaro's own focus, which lands partway down the list.
        setTimeout(() => controlsOf(current)[0]?.focus(), 0);
      }
      else if (!current && open) {
        open = null;
        const target = opener && opener.isConnected
          ? opener
          : document.getElementById('klaro_toggle_dialog');
        opener = null;
        target?.focus();
      }
    };
    new MutationObserver(check).observe(document.body, { childList: true, subtree: true });
  }

  /**
   * The element that replaced an accepted notice, ready to take focus.
   *
   * Klaro puts the notice just before the embed it blocks, with the same
   * data-name, and swaps in a new element for an iframe. Anything else that
   * isn't focusable, such as a wrapper div, gets tabindex="-1".
   */
  function embedAfter(notice) {
    let element = notice.nextElementSibling;
    while (element && element.dataset.name === notice.dataset.name) {
      if (element.dataset.type !== 'placeholder' && element.getClientRects().length > 0) {
        if (element.matches(FOCUSABLE) || element.tagName === 'IFRAME') {
          return element;
        }
        const inside = element.querySelector(`iframe, ${FOCUSABLE}`);
        if (inside) {
          return inside;
        }
        element.setAttribute('tabindex', '-1');
        return element;
      }
      element = element.nextElementSibling;
    }
    return null;
  }

  /**
   * Moves focus to an embed when its notice's accept button is used.
   */
  function focusAcceptedEmbeds() {
    // Capture phase, so this runs before Klaro's own click handler, which
    // hides the notice.
    document.addEventListener('click', (event) => {
      // Only a visitor's own click or key press. A click made from script,
      // such as the media lightbox passing its copy of a notice's click to
      // the notice on the page, leaves focus to the script that made it.
      if (!event.isTrusted) {
        return;
      }
      const button = event.target.closest('.cm-as-context-notice .cm-buttons button');
      const notice = button?.closest('[data-type="placeholder"][data-name]');
      if (!notice) {
        return;
      }
      // A click from Enter or Space has no click count.
      const byKeyboard = event.detail === 0;
      // Klaro swaps in the embed during the click.
      setTimeout(() => {
        // Only when focus was lost with the notice, so this never takes it
        // from somewhere else.
        const active = document.activeElement;
        if (active && active !== document.body && !notice.contains(active)) {
          return;
        }
        const embed = embedAfter(notice);
        if (!embed) {
          return;
        }
        // Browsers don't show a focus outline for focus moved this way, so
        // mukurtu_v4 draws one on this attribute until focus leaves. Not
        // after a mouse click, the same as :focus-visible.
        if (byKeyboard) {
          embed.setAttribute('data-mukurtu-consent-focus', '');
          embed.addEventListener('blur', () => embed.removeAttribute('data-mukurtu-consent-focus'), { once: true });
        }
        embed.focus();
      }, 0);
    }, true);
  }

  Drupal.behaviors.mukurtuKlaroKeyboard = {
    attach(context) {
      if (context !== document) {
        return;
      }
      orderButton();
      if (!document.body.dataset.mukurtuKlaroKeyboard) {
        document.body.dataset.mukurtuKlaroKeyboard = 'true';
        manageWindow();
        focusAcceptedEmbeds();
      }
    },
  };
})(Drupal);
