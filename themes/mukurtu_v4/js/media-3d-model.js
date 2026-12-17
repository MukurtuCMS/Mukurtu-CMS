/**
 * @file
 * 3D model viewer (model-viewer) settings and controls.
 *
 * Visitors' pages print a Load 3D model button in place of the viewer
 * (see _model-3d-viewer.html.twig): model-viewer, about 290 KB compressed,
 * and the model, often several MB, download only when someone presses it.
 * Where there is no button, as on the add and edit forms, and in the
 * lightbox, which someone opened to see the model, the viewer loads at once.
 */
((Drupal, drupalSettings, once) => {
  // Without these, model-viewer downloads its Draco and Basis decoders from
  // gstatic.com, a third-party request the consent manager would have to gate.
  const paths = drupalSettings.mukurtuModelViewer || {};
  self.ModelViewerElement = self.ModelViewerElement || {};
  if (paths.dracoDecoderLocation) {
    self.ModelViewerElement.dracoDecoderLocation = paths.dracoDecoderLocation;
  }
  if (paths.ktx2TranscoderLocation) {
    self.ModelViewerElement.ktx2TranscoderLocation = paths.ktx2TranscoderLocation;
  }
  // Without this, model-viewer can't open GLB files compressed with meshopt,
  // such as gltfpack makes.
  if (paths.meshoptDecoderLocation) {
    self.ModelViewerElement.meshoptDecoderLocation = paths.meshoptDecoderLocation;
  }

  // Each rotate button does what an arrow key does with the viewer focused,
  // so a press turns by the same step, quick presses add up, and the
  // viewer's own limits apply.
  const KEYS = {
    'rotate-left': 'ArrowLeft',
    'rotate-right': 'ArrowRight',
    'rotate-up': 'ArrowUp',
    'rotate-down': 'ArrowDown',
  };
  // Each press of a zoom button counts as this many mouse wheel steps.
  // model-viewer's own Page Up and Page Down handling doesn't zoom.
  const ZOOM_STEPS = 3;

  const reducedMotion = () => window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  function hasWebGL() {
    try {
      const canvas = document.createElement('canvas');
      return !!(canvas.getContext('webgl2') || canvas.getContext('webgl'));
    }
    catch {
      return false;
    }
  }

  /**
   * Shows the message for a model that can't be shown, in place of the viewer.
   *
   * When it replaces a viewer already on the page, such as when a model fails
   * to load or convert, focus on the viewer or its buttons moves to the
   * message, and otherwise screen readers are told (WCAG 2.4.3, 4.1.3).
   */
  function showUnsupported(wrapper, replacesViewer = false) {
    const hadFocus = wrapper.contains(document.activeElement);
    wrapper.classList.add('media-3d-model--unsupported');
    const message = wrapper.querySelector('.media-3d-model__unsupported');
    if (!message) {
      return;
    }
    message.hidden = false;
    if (!replacesViewer) {
      return;
    }
    if (hadFocus) {
      message.tabIndex = -1;
      message.focus();
    }
    else if (Drupal.announce) {
      Drupal.announce(message.textContent.trim());
    }
  }

  const AZIMUTHS = ['front', 'right', 'back', 'left'];
  const POLARS = ['upper-', '', 'lower-'];

  /**
   * Announces the view a rotate or reset button leaves the model at.
   *
   * With the viewer focused, model-viewer announces this itself, but not
   * while focus is on a button. Same position names and maths as its own
   * announcements, using the translated text in its a11y attribute.
   */
  function announce(viewer) {
    const status = viewer.closest('.media-3d-model')?.querySelector('.media-3d-model__status');
    if (!status) {
      return;
    }
    clearTimeout(status.mukurtuTimer);
    // After the camera's move, and after any further quick presses.
    status.mukurtuTimer = setTimeout(() => {
      let labels;
      try {
        labels = JSON.parse(viewer.getAttribute('a11y') || '{}');
      }
      catch {
        return;
      }
      const { theta, phi } = viewer.getCameraOrbit();
      const tau = Math.PI * 2;
      const azimuth = (4 + Math.floor((((theta % tau) + Math.PI / 4) / (Math.PI / 2)))) % 4;
      const polar = Math.min(2, Math.max(0, Math.floor(phi / (Math.PI / 3))));
      const text = labels[POLARS[polar] + AZIMUTHS[azimuth]];
      if (text) {
        status.textContent = text;
      }
    }, reducedMotion() ? 100 : 800);
  }

  /**
   * Moves the camera for one control button press.
   *
   * The buttons are a single-pointer and keyboard alternative to dragging
   * and pinching the model (WCAG 2.5.1, 2.5.7).
   */
  function act(viewer, action) {
    if (action === 'reset') {
      viewer.cameraOrbit = viewer.getAttribute('camera-orbit') || 'auto auto auto';
      viewer.fieldOfView = viewer.getAttribute('field-of-view') || 'auto';
      if (reducedMotion()) {
        viewer.jumpCameraToGoal();
      }
      announce(viewer);
      return;
    }
    if (action === 'zoom-in' || action === 'zoom-out') {
      viewer.zoom(action === 'zoom-in' ? ZOOM_STEPS : -ZOOM_STEPS);
      if (reducedMotion()) {
        viewer.jumpCameraToGoal();
      }
      return;
    }
    const input = viewer.shadowRoot && viewer.shadowRoot.querySelector('.userInput');
    if (!input || !KEYS[action]) {
      return;
    }
    input.dispatchEvent(new KeyboardEvent('keydown', { key: KEYS[action], bubbles: true, composed: true }));
    if (reducedMotion()) {
      viewer.jumpCameraToGoal();
    }
    announce(viewer);
  }

  let viewerScript = null;

  /**
   * Imports model-viewer, once for the page.
   *
   * Resolves when the element is defined. A failed import can be tried
   * again.
   */
  function loadViewer() {
    if (!viewerScript) {
      const script = customElements.get('model-viewer') || !paths.viewer ? Promise.resolve() : import(paths.viewer);
      viewerScript = script.then(() => customElements.whenDefined('model-viewer'));
      viewerScript.catch(() => {
        viewerScript = null;
      });
    }
    return viewerScript;
  }

  /**
   * Moves keyboard focus into a viewer, where the arrow keys turn the model.
   *
   * Just after it's shown, the viewer doesn't always take focus, so this
   * tries again for a few frames, while focus is still lost: on the page, or
   * on the button that was hidden.
   */
  function focusViewer(viewer, button, tries = 30) {
    const input = viewer.shadowRoot && viewer.shadowRoot.querySelector('.userInput');
    if (input) {
      input.focus();
    }
    const lost = document.activeElement === document.body || document.activeElement === button;
    if (!(viewer.shadowRoot && viewer.shadowRoot.activeElement) && lost && tries > 0) {
      requestAnimationFrame(() => focusViewer(viewer, button, tries - 1));
    }
  }

  /**
   * Shows a model's viewer in place of its Load 3D model button.
   *
   * @param {Element} wrapper
   *   The .media-3d-model element.
   * @param {boolean} moveFocus
   *   Whether focus goes to the viewer, as after pressing the button.
   */
  function activate(wrapper, moveFocus) {
    const viewer = wrapper.querySelector('model-viewer');
    // A property, which GLightbox's clone doesn't copy, unlike an attribute.
    if (!viewer || wrapper.mukurtuActivating) {
      return;
    }
    wrapper.mukurtuActivating = true;
    const load = wrapper.querySelector('.media-3d-model__load');
    // The viewer builds the element that takes focus after it's defined, so
    // it swaps in once that's done.
    loadViewer().then(() => viewer.updateComplete).then(() => {
      const hadFocus = !!load && load.contains(document.activeElement);
      viewer.hidden = false;
      if (load) {
        load.hidden = true;
      }
      const controls = wrapper.querySelector('.media-3d-model__controls');
      if (controls && !viewer.matches('[data-model-src]')) {
        controls.hidden = false;
      }
      watchConversions(wrapper);
      if (moveFocus || hadFocus) {
        focusViewer(viewer, load && load.querySelector('button'));
      }
    }, () => {
      wrapper.mukurtuActivating = false;
      showUnsupported(wrapper, true);
      if (load) {
        load.hidden = true;
      }
    });
  }

  const guarded = new WeakSet();

  /**
   * Keeps Left and Right Arrow presses in the viewer from changing slides.
   *
   * The viewer turns the model on those keys, and GLightbox, listening on
   * window, would also move to the next slide. Stopped here, once the
   * viewer has handled the key on its way out of its shadow root. Added on
   * first focus, which also covers GLightbox's clone of the viewer.
   */
  function guardArrowKeys(viewer) {
    if (guarded.has(viewer)) {
      return;
    }
    guarded.add(viewer);
    viewer.addEventListener('keydown', (event) => {
      if (event.key === 'ArrowLeft' || event.key === 'ArrowRight') {
        event.stopPropagation();
      }
    });
  }

  // A model model-viewer can't read, such as a PLY or STL file, has its URL
  // in data-model-src, not src. It's converted to GLB in the browser when it
  // is about to be seen, once for all copies of it on the page.
  const conversions = new Map();
  const watched = new WeakSet();

  function convert(viewer) {
    const url = viewer.dataset.modelSrc;
    if (!conversions.has(url)) {
      conversions.set(url, import(paths.converter)
        .then((converter) => converter.toGlb(url, viewer.dataset.modelFormat))
        .then((glb) => URL.createObjectURL(glb)));
    }
    const copies = () => [...document.querySelectorAll('model-viewer[data-model-src]')].filter((copy) => copy.dataset.modelSrc === url);
    conversions.get(url).then(
      // The page's copies, and the lightbox's hidden one, so a lightbox
      // opened later starts with the model. As an attribute, which GLightbox
      // copies to its clone, as it doesn't the property.
      (src) => copies().forEach((copy) => {
        copy.setAttribute('src', src);
      }),
      () => copies().forEach((copy) => {
        const wrapper = copy.closest('.media-3d-model');
        if (wrapper) {
          showUnsupported(wrapper, true);
        }
      }),
    );
  }

  const visible = 'IntersectionObserver' in window ? new IntersectionObserver((entries) => {
    entries.forEach((entry) => {
      if (entry.isIntersecting) {
        visible.unobserve(entry.target);
        convert(entry.target);
      }
    });
  }, { rootMargin: '200px' }) : null;

  function watchConversions(root) {
    if (!paths.converter || !root.querySelectorAll) {
      return;
    }
    root.querySelectorAll('model-viewer[data-model-src]:not([src])').forEach((viewer) => {
      if (watched.has(viewer)) {
        return;
      }
      watched.add(viewer);
      if (visible) {
        visible.observe(viewer);
      }
      else {
        convert(viewer);
      }
    });
  }

  // Delegated, because GLightbox shows a clone of the hidden copy of the
  // viewer, made after behaviors have run.
  if (once('media-3d-model-controls', 'html').length) {
    document.addEventListener('click', (event) => {
      const load = event.target.closest('.media-3d-model__load-button');
      if (load) {
        const wrapper = load.closest('.media-3d-model');
        if (wrapper) {
          activate(wrapper, true);
        }
        return;
      }
      const button = event.target.closest('[data-model-viewer-action]');
      if (!button) {
        return;
      }
      const viewer = button.closest('.media-3d-model')?.querySelector('model-viewer');
      if (viewer && viewer.shadowRoot) {
        act(viewer, button.dataset.modelViewerAction);
      }
    });

    // Focus lands on an element inside the viewer's shadow root. The viewer
    // matches :focus-within for a click as well as for the keyboard, and
    // never matches :focus-visible, so copy the inner element's state.
    document.addEventListener('focusin', (event) => {
      const viewer = event.target;
      if (viewer instanceof Element && viewer.matches('model-viewer')) {
        const inner = viewer.shadowRoot && viewer.shadowRoot.activeElement;
        viewer.classList.toggle('media-3d-model__viewer--focus-visible', !!inner && inner.matches(':focus-visible'));
        guardArrowKeys(viewer);
      }
    });
    document.addEventListener('focusout', (event) => {
      if (event.target instanceof Element && event.target.matches('model-viewer')) {
        event.target.classList.remove('media-3d-model__viewer--focus-visible');
      }
    });

    // The viewer zooms on the mouse wheel and cancels the event, so a page
    // with a wide viewer could hardly be scrolled with a mouse wheel or a
    // trackpad. On the page, the wheel scrolls the page, and a pinch, which
    // browsers send as a wheel event with Ctrl held, or Ctrl or Command with
    // the wheel, zooms. Stopped here, before the event reaches the viewer's
    // listener in its shadow root. The Zoom buttons zoom with a wheel event
    // sent inside the shadow root, which never reaches the document. In the
    // lightbox there's no page to scroll, so the wheel zooms there.
    document.addEventListener('wheel', (event) => {
      const viewer = event.target;
      if (viewer instanceof Element && viewer.matches('model-viewer') && !event.ctrlKey && !event.metaKey && !viewer.closest('.glightbox-container')) {
        event.stopPropagation();
      }
    }, { capture: true, passive: true });

    // GLightbox's clone of a viewer: opening the lightbox asks for the
    // model, so it loads without the button. Or a viewer whose model wasn't
    // converted yet.
    new MutationObserver((mutations) => {
      mutations.forEach((mutation) => mutation.addedNodes.forEach((node) => {
        if (node instanceof Element && node.closest('.glightbox-container')) {
          const wrappers = [...node.querySelectorAll('.media-3d-model')];
          if (node.matches('.media-3d-model')) {
            wrappers.push(node);
          }
          wrappers.forEach((wrapper) => {
            const load = wrapper.querySelector('.media-3d-model__load');
            if (load && !load.hidden) {
              activate(wrapper, false);
            }
          });
          watchConversions(node);
        }
      }));
    }).observe(document.body, { childList: true, subtree: true });

    // model-viewer's load errors don't bubble.
    document.addEventListener('error', (event) => {
      if (event.target instanceof Element && event.target.matches('model-viewer')) {
        const wrapper = event.target.closest('.media-3d-model');
        if (wrapper) {
          showUnsupported(wrapper, true);
        }
      }
    }, true);

    // A converted model's controls show once it has loaded, as they do
    // nothing before. Delegated, as its load event doesn't bubble, and
    // GLightbox's clone has no listeners of its own.
    document.addEventListener('load', (event) => {
      if (event.target instanceof Element && event.target.matches('model-viewer[data-model-src]')) {
        const controls = event.target.closest('.media-3d-model')?.querySelector('.media-3d-model__controls');
        if (controls) {
          controls.hidden = false;
        }
      }
    }, true);
  }

  // The controls and the Load 3D model button start hidden, so they don't
  // show without JavaScript, when they would do nothing. This also runs on
  // the hidden lightbox copy, so GLightbox's clone of it is ready too.
  Drupal.behaviors.media3dModel = {
    attach(context) {
      const supported = hasWebGL();
      once('media-3d-model', '.media-3d-model', context).forEach((wrapper) => {
        if (!supported) {
          showUnsupported(wrapper);
          return;
        }
        const load = wrapper.querySelector('.media-3d-model__load');
        const viewer = wrapper.querySelector('model-viewer');
        if (load && viewer) {
          viewer.hidden = true;
          load.hidden = false;
          return;
        }
        activate(wrapper, false);
      });
    },
  };
})(Drupal, drupalSettings, once);
