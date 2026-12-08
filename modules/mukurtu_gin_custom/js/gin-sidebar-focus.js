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
 * It also tells screen readers the panel is a modal dialog, and makes the
 * page content behind it inert, so their reading keys can't reach what the
 * overlay hides (#2849). The admin toolbar stays above the overlay and can
 * still be used with a pointer, so it isn't made inert; using it closes the
 * panel instead.
 *
 * gin_lb's sidebar in Layout Builder has the same ID. Below 1024px it covers
 * the page too, and gets the same treatment (#2846).
 *
 * Gin marks the panel's state on <body data-meta-sidebar>, so this watches
 * that instead of hooking into Gin's script.
 */
((Drupal, once) => {
  const FOCUSABLE =
    'a[href], button:not([disabled]), input:not([disabled]):not([type="hidden"]), select:not([disabled]), textarea:not([disabled]), summary, [tabindex]:not([tabindex="-1"])';

  // Below Gin's 1024px breakpoint.
  const narrow = window.matchMedia('(max-width: 63.99em)');

  /**
   * Whether the panel is gin_lb's, in Layout Builder (#2846).
   *
   * It has the same ID, but no overlay and no Close button, and it lies over
   * the page at every width. From 1024px, mukurtu-gin-custom.css makes room
   * for it beside the page; below that, it's treated as a modal here.
   */
  function isLayoutBuilderPanel(panel) {
    return panel.classList.contains('glb-sidebar');
  }

  /**
   * Whether the panel is open and covering the page.
   */
  function covering(panel) {
    if (document.body.dataset.metaSidebar !== 'open' || !panel.checkVisibility()) {
      return false;
    }
    if (isLayoutBuilderPanel(panel)) {
      return narrow.matches;
    }
    return !!document.querySelector('.meta-sidebar__overlay')?.checkVisibility();
  }

  /**
   * The page content around the panel and its overlay.
   *
   * Walks down from the page wrapper, keeping the panel, the overlay (a tap
   * on it closes the panel) and the elements that contain them. Also takes
   * the skip link, whose target is now inert, and Klaro's "Manage consents"
   * button, which the panel covers.
   */
  function surroundings(panel) {
    const kept = [panel, document.querySelector('.meta-sidebar__overlay')].filter(Boolean);
    const around = [];
    const visit = (element) => {
      Array.from(element.children).forEach((child) => {
        if (kept.includes(child) || child.tagName === 'SCRIPT') {
          return;
        }
        if (kept.some((keep) => child.contains(keep))) {
          visit(child);
        }
        else {
          around.push(child);
        }
      });
    };
    visit(panel.closest('.dialog-off-canvas-main-canvas') || document.body);
    around.push(...document.querySelectorAll('body > .skip-link, #klaro_toggle_dialog'));
    return around;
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
   * The controls Tab cycles through while the panel is a modal dialog.
   *
   * gin_lb's panel has no Close button. Its toggle in the toolbar above it
   * closes it, so Tab takes that in too.
   */
  function trapControls(panel) {
    const controls = controlsOf(panel);
    const toggle = isLayoutBuilderPanel(panel) ? document.querySelector('.meta-sidebar__trigger') : null;
    return toggle?.checkVisibility() ? [toggle, ...controls] : controls;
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

        // The elements made inert while the panel is a modal dialog.
        let inerted = null;

        /**
         * Makes the panel a modal dialog while it covers the page, and undoes
         * that when it doesn't.
         */
        const setModal = () => {
          const modal = covering(panel);
          if (modal && !inerted) {
            inerted = surroundings(panel).filter((element) => !element.inert);
            inerted.forEach((element) => {
              element.inert = true;
            });
            panel.setAttribute('role', 'dialog');
            panel.setAttribute('aria-modal', 'true');
            panel.setAttribute('aria-label', Drupal.t('Sidebar panel'));
          }
          else if (!modal && inerted) {
            inerted.forEach((element) => {
              element.inert = false;
            });
            inerted = null;
            panel.removeAttribute('role');
            panel.removeAttribute('aria-modal');
            panel.removeAttribute('aria-label');
          }
        };

        // Above 1024px Gin can leave the panel open beside the form.
        window.addEventListener('resize', setModal);
        setModal();

        // The admin toolbar stays above the overlay. Using it closes the
        // panel, as a tap on the overlay does, so its menus don't open over
        // a panel that's still modal.
        const closeFromToolbar = (event) => {
          if (covering(panel) && event.target.closest?.('#toolbar-administration, .admin-toolbar')) {
            Drupal.ginSidebar?.collapseSidebar();
          }
        };
        document.addEventListener('pointerdown', closeFromToolbar, true);
        document.addEventListener('focusin', closeFromToolbar, true);

        // gin_lb's panel has no overlay, and the inert page beside it ignores
        // clicks. A click there closes the panel, as a tap on Gin's overlay
        // does.
        document.addEventListener('pointerdown', (event) => {
          if (isLayoutBuilderPanel(panel)
            && covering(panel)
            && !panel.contains(event.target)
            && !event.target.closest?.('.meta-sidebar__trigger')) {
            Drupal.ginSidebar?.collapseSidebar();
          }
        }, true);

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
            // gin_lb's panel has no Close button, and its first control can
            // still count as hidden for a frame or so after it opens, so look
            // again each frame, for up to a second.
            const focusFirst = (started = performance.now()) => {
              const target = panel.querySelector('.meta-sidebar__close') || controlsOf(panel)[0];
              if (target && covering(panel)) {
                focusWhenShown(panel, target);
              }
              else if (!target && covering(panel) && performance.now() - started < 1000) {
                requestAnimationFrame(() => focusFirst(started));
              }
            };
            requestAnimationFrame(() => {
              setModal();
              focusFirst();
            });
            return;
          }
          // Before focus goes back, since an inert element can't take it.
          setModal();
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
          const controls = trapControls(panel);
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
          else if (isLayoutBuilderPanel(panel)) {
            // The toggle isn't next to the panel in the page's Tab order.
            // From about 976px, Drupal's Navigation sidebar comes between
            // them, so move focus here instead of leaving it to the browser.
            event.preventDefault();
            const next = index + (event.shiftKey ? -1 : 1);
            controls[(next + controls.length) % controls.length].focus();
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
