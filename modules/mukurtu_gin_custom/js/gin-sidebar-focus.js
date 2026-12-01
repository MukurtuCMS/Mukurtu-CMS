/**
 * @file
 * Keeps keyboard focus in Gin's sidebar panel while it covers the page (#2842).
 *
 * On node forms, Gin's sidebar panel holds Revision information, URL alias,
 * Menu settings and the rest. In windows narrower than 1024px it opens over
 * the form, with an overlay behind it, but focus stayed on the button that
 * opened it, and Tab went on to the form fields hidden behind the panel
 * (WCAG 2.4.3, 2.4.11).
 *
 * While the panel covers the page, this moves focus to its Close button when
 * it opens, keeps Tab inside it, closes it on Escape, and returns focus to
 * the button that opened it when it closes. On wider windows the panel sits
 * beside the form, and none of this applies.
 *
 * Gin marks the panel's state on <body data-meta-sidebar>, so this watches
 * that instead of hooking into Gin's script.
 */
((Drupal, once) => {
  const FOCUSABLE =
    'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), summary, [tabindex]:not([tabindex="-1"])';

  /**
   * Whether the panel is open and covering the page.
   */
  function covering(panel) {
    return document.body.dataset.metaSidebar === 'open'
      && !!document.querySelector('.meta-sidebar__overlay')?.checkVisibility()
      && panel.checkVisibility();
  }

  /**
   * The panel's controls that Tab stops on, in order.
   *
   * Leaves out controls Tab skips: hidden ones, ones with tabindex -1, and
   * radio buttons other than the one Tab lands on in each group.
   */
  function controlsOf(panel) {
    return Array.from(panel.querySelectorAll(FOCUSABLE))
      .filter((element) => element.tabIndex >= 0
        && element.checkVisibility({ visibilityProperty: true })
        && tabStopInGroup(element));
  }

  /**
   * Whether Tab stops on a control, given its radio group.
   *
   * In a group, Tab stops on the checked radio button, or on the first one
   * when none is checked.
   */
  function tabStopInGroup(element) {
    if (element.type !== 'radio' || !element.name || !element.form) {
      return true;
    }
    const group = Array.from(element.form.elements)
      .filter((radio) => radio.type === 'radio' && radio.name === element.name && !radio.disabled);
    const checked = group.find((radio) => radio.checked);
    return element === (checked || group[0]);
  }

  /**
   * Focuses an element in the panel once it can take focus.
   *
   * Gin fades the panel in with a transition that includes visibility, and
   * it stays hidden for the first frame or so, when focus() does nothing.
   * Try each frame until focus takes, for up to a second.
   */
  function focusWhenShown(panel, element, started = performance.now()) {
    element.focus();
    if (document.activeElement !== element && covering(panel) && performance.now() - started < 1000) {
      requestAnimationFrame(() => focusWhenShown(panel, element, started));
    }
  }

  Drupal.behaviors.mukurtuGinSidebarFocus = {
    attach(context) {
      once('mukurtu-gin-sidebar-focus', '#gin_sidebar', context).forEach((panel) => {
        // Where focus goes back to when the panel closes.
        let opener = null;
        let wasOpen = document.body.dataset.metaSidebar === 'open';

        const trigger = () => document.querySelector('.meta-sidebar__trigger');

        new MutationObserver(() => {
          const open = document.body.dataset.metaSidebar === 'open';
          if (open === wasOpen) {
            return;
          }
          wasOpen = open;
          if (open) {
            const active = document.activeElement;
            opener = active && active !== document.body && !panel.contains(active) ? active : trigger();
            // After Gin's own click handler.
            requestAnimationFrame(() => {
              const target = panel.querySelector('.meta-sidebar__close') || panel.querySelector(FOCUSABLE);
              if (target && covering(panel)) {
                focusWhenShown(panel, target);
              }
            });
            return;
          }
          // Only when focus was in the panel, or lost when it closed.
          const active = document.activeElement;
          if (!active || active === document.body || panel.contains(active)) {
            const target = opener && opener.isConnected && opener.checkVisibility() ? opener : trigger();
            target?.focus();
          }
          opener = null;
        }).observe(document.body, { attributes: true, attributeFilter: ['data-meta-sidebar'] });

        // Escape is handled after controls in the panel have seen it, so it
        // closes an open autocomplete list first, not the panel. Escape that
        // ends typing in an input method editor is ignored.
        document.addEventListener('keydown', (event) => {
          if ((event.key !== 'Escape' && event.key !== 'Esc')
            || event.defaultPrevented
            || event.isComposing
            || !covering(panel)) {
            return;
          }
          event.preventDefault();
          Drupal.ginSidebar?.collapseSidebar();
        });

        document.addEventListener('keydown', (event) => {
          if (event.key !== 'Tab' || !covering(panel)) {
            return;
          }
          const controls = controlsOf(panel);
          if (!controls.length) {
            // The panel is still fading in. Keep Tab from moving to the page
            // behind it; focus moves to the Close button once it's shown.
            event.preventDefault();
            return;
          }
          const first = controls[0];
          const last = controls[controls.length - 1];
          const index = controls.indexOf(document.activeElement);
          if (index === -1) {
            // Focus is outside the panel's controls, such as on the panel
            // itself, so bring it back in.
            event.preventDefault();
            (event.shiftKey ? last : first).focus();
          }
          else if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
          }
          else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
          }
        }, true);
      });
    },
  };
})(Drupal, once);
