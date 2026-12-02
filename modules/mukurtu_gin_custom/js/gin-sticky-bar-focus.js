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
 *   first, and from the bar's first control to the form's last field. That
 *   holds whichever way focus came into the bar through the link, and Tab
 *   from the bar's last control goes on to the panel again.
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
        // How focus came into the bar through the first link: 'forward' from
        // the form's last field, 'backward' from the panel or later, or null.
        let entered = null;

        /**
         * The control after the form: the panel's, when it can take focus.
         */
        const afterForm = () => {
          const stops = tabStops(document);
          return stops.find((element) => isAfter(element, toBar))
            || stops.find((element) => isAfter(element, bar) && !bar.contains(element));
        };

        document.addEventListener('focus', (event) => {
          if (event.target === toBar) {
            const controls = tabStops(bar);
            if (!event.relatedTarget || !controls.length) {
              return;
            }
            // Shift+Tab onto the link, from the panel or later: go to the
            // bar's last control instead of letting Gin send focus to its
            // first.
            if (isAfter(event.relatedTarget, toBar)) {
              event.stopPropagation();
              controls[controls.length - 1].focus();
              entered = 'backward';
            }
            // Tab onto the link from the form: Gin moves focus to the bar.
            else {
              entered = 'forward';
            }
            return;
          }
          // Tab onto the second link: if Gin can't move focus on, go to the
          // next control that can take it. Added to the link now, this runs
          // right after Gin's own handler, so focus never rests on the page.
          if (event.target.matches?.('[gin-move-focus-to-end-of-form]')) {
            event.target.addEventListener('focus', () => {
              const active = document.activeElement;
              if (!active || active === document.body || !active.isConnected) {
                afterForm()?.focus();
              }
            }, { once: true });
          }
        }, true);

        bar.addEventListener('keydown', (event) => {
          if (!entered || event.key !== 'Tab') {
            return;
          }
          const controls = tabStops(bar);
          // Shift+Tab from the bar's first control goes back to the form's
          // last field, the way Tab came in.
          if (event.shiftKey && document.activeElement === controls[0]) {
            const fields = tabStops(toBar.parentElement)
              .filter((element) => isAfter(toBar, element) && !element.closest('.gin-sticky-form-actions'));
            if (fields.length) {
              event.preventDefault();
              // Gin's second link, if it added one, is no longer needed.
              const toForm = bar.querySelector('[gin-move-focus-to-end-of-form]');
              (toForm?.parentElement === bar ? toForm : toForm?.parentElement)?.remove();
              fields[fields.length - 1].focus();
            }
          }
          // Tab from the bar's last control, having come in backward (Gin
          // added no second link then), goes on past the form.
          else if (!event.shiftKey && entered === 'backward' && document.activeElement === controls[controls.length - 1]) {
            const next = afterForm();
            if (next) {
              event.preventDefault();
              next.focus();
            }
          }
        });

        bar.addEventListener('focusout', (event) => {
          if (!bar.contains(event.relatedTarget)) {
            entered = null;
          }
        });
      });
    },
  };
})(Drupal, once);
