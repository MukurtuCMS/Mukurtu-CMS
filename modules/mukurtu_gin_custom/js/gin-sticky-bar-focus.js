/**
 * @file
 * Fixes the focus order around Gin's sticky Save bar (#2845).
 *
 * On forms with sticky actions, Gin adds two hidden links that move focus.
 * Tab past the form's last field lands on the first ("Moves focus to sticky
 * header actions"), which sends focus to the first control in the sticky bar
 * at the top of the page. Tab past the bar's last control lands on the second
 * ("Moves focus back to form"), added for the moment, which sends focus to
 * whatever follows the first link: the sidebar panel.
 *
 * Two things went wrong, and this fixes both:
 * - When the sidebar panel is closed it can't take focus, so focus fell to
 *   the page body for one Tab press, with nothing shown, and then jumped to
 *   the top of the page (WCAG 2.4.3, 2.4.7). Focus now goes on to the next
 *   control that can take it.
 * - Shift+Tab didn't reverse that order. Coming back to the first link from
 *   the panel, Gin sent focus forward to the bar's first control, and the next
 *   Shift+Tab went up into the toolbar, skipping the form (WCAG 2.4.3).
 *   Shift+Tab now goes from the panel back through the bar, last control
 *   first, and from the bar's first control to the form's last field.
 *
 * This file is appended to Gin's more_actions library in
 * mukurtu_gin_custom_library_info_alter(), so it loads only with the links.
 */
((Drupal, once) => {
  const TABBABLE = 'a[href], button, input:not([type="hidden"]), select, textarea, summary, [tabindex]';
  const HELPERS = '[gin-move-focus-to-sticky-bar], [gin-move-focus-to-end-of-form]';

  /**
   * The controls in an element that Tab stops on, in document order.
   */
  function tabStops(root) {
    return Array.from(root.querySelectorAll(TABBABLE))
      .filter((element) => element.tabIndex >= 0
        && !element.disabled
        && !element.matches(HELPERS)
        && !element.closest('[inert]')
        && element.checkVisibility({ visibilityProperty: true }));
  }

  /**
   * Whether an element comes after another in the document.
   */
  function isAfter(element, other) {
    return !!(other.compareDocumentPosition(element) & Node.DOCUMENT_POSITION_FOLLOWING);
  }

  Drupal.behaviors.mukurtuGinStickyBarFocus = {
    attach(context) {
      once('mukurtu-gin-sticky-bar-focus', '[gin-move-focus-to-sticky-bar]', context).forEach((toBar) => {
        // The same bar Gin's script moves focus to.
        const bar = document.querySelector('.gin-sticky-form-actions');
        if (!bar) {
          return;
        }
        // Whether focus came into the bar backward, from after the form.
        let backward = false;

        document.addEventListener('focus', (event) => {
          // Shift+Tab onto the first link, from the panel or later: go to the
          // bar's last control instead of letting Gin send focus to its first.
          if (event.target === toBar) {
            const controls = tabStops(bar);
            if (event.relatedTarget && isAfter(event.relatedTarget, toBar) && controls.length) {
              event.stopPropagation();
              controls[controls.length - 1].focus();
              backward = true;
            }
            return;
          }
          // Tab onto the second link: if Gin can't move focus on, go to the
          // next control that can take it. Added to the link now, this runs
          // right after Gin's own handler, so focus never rests on the page.
          if (event.target.matches?.('[gin-move-focus-to-end-of-form]')) {
            event.target.addEventListener('focus', () => {
              const active = document.activeElement;
              if (active && active !== document.body && active.isConnected) {
                return;
              }
              const stops = tabStops(document);
              const next = stops.find((element) => isAfter(element, toBar))
                || stops.find((element) => isAfter(element, bar) && !bar.contains(element));
              next?.focus();
            }, { once: true });
          }
        }, true);

        // Shift+Tab from the bar's first control, having come in backward,
        // goes on to the form's last field.
        bar.addEventListener('keydown', (event) => {
          if (!backward || event.key !== 'Tab' || !event.shiftKey || document.activeElement !== tabStops(bar)[0]) {
            return;
          }
          const fields = tabStops(toBar.parentElement)
            .filter((element) => isAfter(toBar, element) && !element.closest('.gin-sticky-form-actions'));
          if (fields.length) {
            event.preventDefault();
            fields[fields.length - 1].focus();
          }
        });

        bar.addEventListener('focusout', (event) => {
          if (!bar.contains(event.relatedTarget)) {
            backward = false;
          }
        });
      });
    },
  };
})(Drupal, once);
