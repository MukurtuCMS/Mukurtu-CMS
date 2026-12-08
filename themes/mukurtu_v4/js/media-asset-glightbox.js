/**
 * @file
 * Initialize GLightbox.
 */

/* global GLightbox */

((Drupal, once) => {
  "use strict";

  const ZOOM_SELECTOR = '.ginlined-content .media--image img';
  // Zoom (and, below, keyboard reachability of the zoomable image) is
  // disabled below this width - matches the breakpoint GLightbox itself
  // uses for its own native zoom, since hover-to-pan has no touch
  // equivalent and pinch-zoom isn't implemented here.
  const MOBILE_BREAKPOINT = 768;
  // Elements inside the current slide that get a stop in the lightbox's Tab
  // cycle (see manageLightboxTabOrder).
  const SLIDE_FOCUSABLE_SELECTOR = 'video, audio, iframe, model-viewer, a[href], button, input, select, textarea, [tabindex]:not([tabindex="-1"])';
  // Catch focus as it leaves an embed's iframe (see guardIframes).
  const FOCUS_GUARD_SELECTOR = '.media-asset--focus-guard';
  // Klaro's consent dialog, while it's open.
  const KLARO_DIALOG_SELECTOR = '.klaro .cookie-modal';

  function clamp(value, min, max) {
    return Math.min(max, Math.max(min, value));
  }

  function panBounds(img) {
    // The visible viewport to pan within is the outer .gslide-inline box
    // (fixed by max-width/max-height + overflow: hidden, see _glightbox.scss).
    // .ginlined-content itself is NOT a stable reference: it's auto-sized to
    // fit its content, so once the image grows to native size on zoom, that
    // element grows right along with it, making pan bounds computed against
    // it collapse toward zero and leaving parts of the image unreachable.
    const container = img.closest('.gslide-inline');
    const cRect = container.getBoundingClientRect();
    const iRect = img.getBoundingClientRect();
    // The image's untransformed position isn't flush with the container's
    // edges - .media--image and .ginlined-content each add their own
    // padding/centering, and the exact offset isn't worth hardcoding here.
    // Recover it by subtracting the currently-applied pan (translate3d only
    // shifts position, never size) from the current rect, then measure how
    // far the image can move in each direction before its edge would pass
    // the container's edge and start exposing blank space.
    const x = parseFloat(img.dataset.zoomX) || 0;
    const y = parseFloat(img.dataset.zoomY) || 0;
    const naturalLeft = iRect.left - x;
    const naturalTop = iRect.top - y;
    return {
      minX: cRect.right - (naturalLeft + iRect.width),
      maxX: cRect.left - naturalLeft,
      minY: cRect.bottom - (naturalTop + iRect.height),
      maxY: cRect.top - naturalTop,
    };
  }

  function setPan(img, x, y) {
    img.style.transform = `translate3d(${x}px, ${y}px, 0)`;
    img.dataset.zoomX = x;
    img.dataset.zoomY = y;
  }

  function initGLightbox() {
    const lightbox = new GLightbox({
      selector: 'a.media-asset--link',
      loop: true,
      autoplayVideos: false,
      width: '92vw',
      height: '92vh',
    });

    // When a video or remote-video (iframe) slide is active, block arrow keys
    // from reaching GLightbox's document-level bubble-phase handler. We use
    // the capture phase so the event is intercepted before it bubbles at all.
    // Cross-origin iframes prevent attaching listeners inside them, so a
    // capture-phase document listener is the only reliable approach for both
    // native <video> and <iframe> embeds.
    let lightboxOpen = false;

    function blockArrowsOnMediaSlide(e) {
      if (!lightboxOpen) return;
      if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight' && e.key !== 'ArrowUp' && e.key !== 'ArrowDown') return;
      const focused = document.activeElement;
      if (!focused) return;

      // A zoomed-in image handles its own arrow-key panning below; stop the
      // event here (capture phase, before GLightbox's own bubble-phase
      // handler sees it) so panning doesn't also change slides.
      if (focused.matches?.(ZOOM_SELECTOR) && focused.classList.contains('media-asset--zoomed')) {
        e.preventDefault();
        e.stopPropagation();
        const step = 40;
        let dx = 0;
        let dy = 0;
        if (e.key === 'ArrowLeft') dx = step;
        else if (e.key === 'ArrowRight') dx = -step;
        else if (e.key === 'ArrowUp') dy = step;
        else if (e.key === 'ArrowDown') dy = -step;
        const bounds = panBounds(focused);
        const x = clamp((parseFloat(focused.dataset.zoomX) || 0) + dx, bounds.minX, bounds.maxX);
        const y = clamp((parseFloat(focused.dataset.zoomY) || 0) + dy, bounds.minY, bounds.maxY);
        setPan(focused, x, y);
        return;
      }

      if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
      // Only block when a video/audio/iframe element actually has focus.
      // For native <video>/<audio>, document.activeElement is the element
      // itself, and native controls already use the left/right arrows to
      // seek. For cross-origin <iframe>, document.activeElement is the
      // iframe. Without this, arrow keys would both seek/pan the focused
      // media and change slides at the same time.
      if (focused.tagName === 'VIDEO' || focused.tagName === 'AUDIO' || focused.tagName === 'IFRAME') {
        e.stopPropagation();
      }
    }

    document.addEventListener('keydown', blockArrowsOnMediaSlide, true);

    // GLightbox's own Tab handling (core/keyboard-navigation.js) cycles
    // focus only through .gnext/.gprev/.gclose - it has no notion of the
    // zoomable image (reimplemented entirely in our own JS, see
    // setupImageZoom below) and never checks e.shiftKey, so Shift+Tab
    // doesn't reverse-cycle either. Rather than patching that one-directional,
    // image-blind cycle, take over Tab handling for the open lightbox
    // entirely here, in capture phase, so GLightbox's own window-level
    // bubble-phase handler never runs (same technique as
    // blockArrowsOnMediaSlide above).
    function lightboxStops(container) {
      const currentSlide = container.querySelector('.gslide.current');
      let zoomableImg = (currentSlide && window.innerWidth > MOBILE_BREAKPOINT)
        ? currentSlide.querySelector(ZOOM_SELECTOR)
        : null;
      // An undismissed content warning marks the image inert (see
      // mukurtu_content_warnings/js/content-warnings.js's setMediaInert()),
      // which makes .focus() below a silent no-op - the browser doesn't
      // move focus, so the next Tab press would recompute the same index
      // and get stuck here forever. This is re-evaluated fresh on every
      // Tab press, so once the warning is dismissed and inert is removed,
      // the very next Tab press picks the image back up automatically.
      if (zoomableImg && zoomableImg.closest('[inert]')) {
        zoomableImg = null;
      }

      // The active slide's own playable element (native <video>/<audio>
      // controls, or a remote-video/external-embed <iframe>) was previously
      // left out of the tab cycle entirely: Tab could never move focus onto
      // it, only a mouse click could, leaving keyboard users with no way to
      // play/pause, seek, or reach captions once the lightbox is open.
      //
      // Every other focusable element in the slide is a stop too, in page
      // order: Klaro's consent notice (its button and link replace an
      // embed that has not been consented to yet, while the iframe itself
      // stays in the DOM hidden) and links that come with an embed code,
      // such as Sketchfab's credit line. Leaving them out trapped focus:
      // focusing a hidden iframe is a silent no-op.
      //
      // The zoomable image is handled above, so it is left out here, also
      // where zoom is off, and so are the focus guards around iframes (see
      // guardIframes()). Hidden and inert elements are skipped, the latter
      // because an undismissed content warning marks the media inert (see
      // content-warnings.js's setMediaInert()), which would make .focus()
      // below a silent no-op too.
      let slideStops = currentSlide
        ? Array.from(currentSlide.querySelectorAll(SLIDE_FOCUSABLE_SELECTOR))
          .filter((el) => !el.matches(ZOOM_SELECTOR) && !el.matches(FOCUS_GUARD_SELECTOR) && el.getClientRects().length && !el.closest('[inert]'))
        : [];

      // An undismissed content warning covers the slide's media, so its
      // dismiss button replaces the media as the first stop. Without it,
      // keyboard users could not reach the warning inside the lightbox.
      const warningButton = currentSlide
        ? currentSlide.querySelector('.mukurtu-content-warnings:not(.dismissed) .mukurtu-content-warnings__dismiss')
        : null;
      if (warningButton) {
        zoomableImg = null;
        slideStops = [];
      }

      // Preserves the original gnext/gprev/gclose order for other slides;
      // the zoomable image or the slide's own focusable elements simply
      // come first.
      return [warningButton, zoomableImg, ...slideStops, container.querySelector('.gnext'), container.querySelector('.gprev'), container.querySelector('.gclose')]
        .filter((el) => el && !el.classList.contains('disabled'));
    }

    function focusStop(container, stop) {
      // Replicates GLightbox's own .focused bookkeeping (its CSS gives
      // .gbtn.focused a visible outline) since we're bypassing its handler.
      container.querySelectorAll('.focused').forEach((el) => el.classList.remove('focused'));
      stop.classList.add('focused');
      // A 3D model viewer's focusable element is inside its shadow root;
      // focusing the host element itself does nothing. While focus is in
      // there, document.activeElement is the host, so indexOf() in
      // manageLightboxTabOrder() still finds it.
      const target = stop.matches('model-viewer')
        ? (stop.shadowRoot && stop.shadowRoot.querySelector('.userInput')) || stop
        : stop;
      target.focus();
    }

    // The stop after (or before) an element that isn't a stop itself, in
    // page order, wrapping around. The page behind the lightbox comes before
    // it, so from there Tab goes to the first stop and Shift+Tab to the last.
    function nearestStop(stops, el, backwards) {
      const after = (stop) => el.compareDocumentPosition(stop) & Node.DOCUMENT_POSITION_FOLLOWING;
      if (backwards) {
        const before = stops.filter((stop) => !after(stop));
        return before.length ? before[before.length - 1] : stops[stops.length - 1];
      }
      return stops.find(after) || stops[0];
    }

    function manageLightboxTabOrder(e) {
      if (!lightboxOpen || e.key !== 'Tab') return;
      // Klaro's dialog, opened from a consent notice in the lightbox, has
      // its own Tab order. GLightbox's handler would move focus back to its
      // own buttons, so it doesn't get the event either.
      if (document.querySelector(KLARO_DIALOG_SELECTOR)) {
        e.stopPropagation();
        return;
      }

      const container = document.querySelector('.glightbox-container');
      if (!container) return;

      guardIframes(container);
      const stops = lightboxStops(container);
      if (!stops.length) return;

      e.preventDefault();
      e.stopPropagation();

      const currentIndex = stops.indexOf(document.activeElement);
      const step = e.shiftKey ? -1 : 1;
      const next = currentIndex === -1
        ? nearestStop(stops, document.activeElement, e.shiftKey)
        : stops[(currentIndex + step + stops.length) % stops.length];
      focusStop(container, next);
    }

    document.addEventListener('keydown', manageLightboxTabOrder, true);

    // Tab inside an embed's iframe is the embed's own, and when it leaves
    // the iframe, the browser moves focus by its own rules, which this
    // script never sees. Firefox on macOS, for example, skips links and
    // buttons unless the system's keyboard navigation setting is on, so it
    // skipped the credit links and Close and left the lightbox, and Tab
    // from there went back to the iframe. Every browser stops on an element
    // with tabindex="0", so a guard on each side of the iframe catches focus
    // as it leaves, and passes it to the stop after (or before) the iframe.
    function guardIframes(container) {
      const currentSlide = container.querySelector('.gslide.current');
      if (!currentSlide) return;
      currentSlide.querySelectorAll('iframe').forEach((iframe) => {
        if (iframe.previousElementSibling?.matches(FOCUS_GUARD_SELECTOR)) return;
        ['beforebegin', 'afterend'].forEach((where) => {
          const guard = document.createElement('span');
          guard.className = 'media-asset--focus-guard';
          guard.tabIndex = 0;
          guard.dataset.side = where === 'beforebegin' ? 'before' : 'after';
          iframe.insertAdjacentElement(where, guard);
        });
      });
    }

    document.addEventListener('focusin', (e) => {
      if (!lightboxOpen || !e.target.matches?.(FOCUS_GUARD_SELECTOR)) return;
      const container = document.querySelector('.glightbox-container');
      if (!container) return;
      const backwards = e.target.dataset.side === 'before';
      const iframe = backwards ? e.target.nextElementSibling : e.target.previousElementSibling;
      const stops = lightboxStops(container);
      if (!stops.length) return;
      const index = stops.indexOf(iframe);
      const next = index === -1
        ? nearestStop(stops, e.target, backwards)
        : stops[(index + (backwards ? -1 : 1) + stops.length) % stops.length];
      focusStop(container, next);
    }, true);

    // GLightbox renders nav buttons with SVG only — no text. Inject accessible
    // names so screen readers can identify the controls. Called on both open
    // and slide_changed because some GLightbox builds re-render nav buttons
    // between slides, which would clear previously injected labels.
    function injectLightboxLabels() {
      const container = document.querySelector('.glightbox-container');
      if (!container) return;
      container.querySelector('.gprev')?.setAttribute('aria-label', 'Previous');
      container.querySelector('.gnext')?.setAttribute('aria-label', 'Next');
      container.querySelector('.gclose')?.setAttribute('aria-label', 'Close');
    }

    // GLightbox only pauses its own players, and our slides are inline
    // content, so stop the page's copy of the media when the lightbox opens
    // and stop a slide's media when the viewer moves on from it. Closing
    // needs nothing: GLightbox removes the whole lightbox from the DOM.
    //
    // Only media assets are stopped on open, never other iframes on the page
    // (a form embedded in a body field would lose what was typed into it).
    // Inactive carousel slides are skipped too: the carousel already stopped
    // them, and reloading their embeds again would only add requests.
    lightbox.on('open', () => {
      lightboxOpen = true;
      injectLightboxLabels();
      guardCurrentSlide();
      document.querySelectorAll('.media-asset--content').forEach((content) => {
        if (content.closest('.glightbox-container, .splide__slide:not(.is-active)')) return;
        Drupal.mukurtuStopMedia(content);
      });
    });

    lightbox.on('slide_before_change', ({ prev }) => {
      Drupal.mukurtuStopMedia(prev.slideNode);
    });

    lightbox.on('slide_changed', injectLightboxLabels);

    function guardCurrentSlide() {
      const container = document.querySelector('.glightbox-container');
      if (container) guardIframes(container);
    }
    lightbox.on('slide_after_load', guardCurrentSlide);
    // The lightbox copy of a PDF embed waits for the slide to open
    // (see lazy-object.js).
    lightbox.on('slide_after_load', ({ slideNode }) => {
      Drupal.mukurtuLoadLazyObjects?.(slideNode);
    });
    lightbox.on('slide_changed', guardCurrentSlide);

    lightbox.on('close', () => { lightboxOpen = false; });

    // GLightbox copies slide HTML (including data-once attributes) so
    // once()-guarded behaviors never attach to the cloned nodes. Delegated
    // capture-phase listeners on document sidestep this entirely.
    function dismissWarningInLightbox(e) {
      if (!lightboxOpen) return;
      const warning = e.target.closest('.mukurtu-content-warnings');
      if (!warning) return;

      // Only handle warnings inside the lightbox itself. Carousel warnings
      // behind the overlay must not be dismissed by lightbox interactions.
      const lightboxContainer = document.querySelector('.glightbox-container');
      if (!lightboxContainer?.contains(warning)) return;

      // Stop propagation so content-warnings.js's bubble-phase listener does
      // not also call dismissContentWarning() and create a double-dismiss.
      e.stopPropagation();
      e.preventDefault();

      // Dismiss the lightbox clone AND all carousel/inline copies for this
      // media item. The user explicitly acknowledged the warning in the lightbox.
      Drupal.behaviors.contentWarnings?.dismissContentWarning(warning);
    }
    document.addEventListener('click', dismissWarningInLightbox, true);
    document.addEventListener('keydown', (e) => {
      if (e.key !== 'Enter' && e.key !== ' ') return;
      dismissWarningInLightbox(e);
    }, true);

    // Klaro's consent notice in the lightbox is a copy, without Klaro's
    // handlers, so its button and link did nothing. Each passes the click to
    // the same control in the original notice on the page. Klaro then loads
    // every copy of the embed, the lightbox's included, and hides every copy
    // of the notice. Focus moves to the embed, since the button it was on
    // is gone.
    function passConsentClickToPage(e) {
      if (!lightboxOpen) return;
      const control = e.target.closest?.('.cm-as-context-notice button, .cm-as-context-notice a');
      const container = document.querySelector('.glightbox-container');
      if (!control || !container?.contains(control)) return;
      const placeholder = control.closest('[data-type="placeholder"][data-name]');
      if (!placeholder) return;
      const name = placeholder.dataset.name;
      const original = Array.from(document.querySelectorAll(`[data-type="placeholder"][data-name="${CSS.escape(name)}"]`))
        .find((el) => !container.contains(el));
      const index = Array.from(placeholder.querySelectorAll('.cm-as-context-notice button, .cm-as-context-notice a')).indexOf(control);
      const originalControl = original?.querySelectorAll('.cm-as-context-notice button, .cm-as-context-notice a')[index];
      if (!originalControl) return;

      e.preventDefault();
      e.stopPropagation();
      originalControl.click();

      if (control.tagName !== 'BUTTON') return;
      const iframe = placeholder.parentElement.querySelector(`iframe[data-name="${CSS.escape(name)}"]`);
      requestAnimationFrame(() => {
        if (iframe?.getClientRects().length) {
          guardIframes(container);
          focusStop(container, iframe);
        }
      });
    }
    document.addEventListener('click', passConsentClickToPage, true);

    setupImageZoom(lightbox);
  }

  // Click-to-zoom for lightbox images.
  //
  // GLightbox's own zoom only attaches to native `type:"image"` slides.
  // Mukurtu uses `data-type="inline"` for every media type so the content
  // warning overlay can be shared across images/audio/video/documents, so
  // GLightbox never wires its zoom up here. This reimplements click-to-zoom
  // to native size; while zoomed, moving the mouse anywhere over the slide
  // pans proportionally to cursor position (no need to hold a button down).
  // Disabled below the same 768px breakpoint GLightbox itself uses for zoom,
  // since hover-to-pan has no touch equivalent and pinch-zoom isn't
  // implemented.
  function setupImageZoom(lightbox) {
    let zoomed = null;

    function zoomIn(img) {
      if (window.innerWidth <= MOBILE_BREAKPOINT) return;
      if (zoomed && zoomed !== img) zoomOut(zoomed);
      img.classList.add('media-asset--zoomed');
      setPan(img, 0, 0);
      img.setAttribute('aria-pressed', 'true');
      zoomed = img;
      // GLightbox's own drag-to-navigate handler calls preventDefault() on
      // the same mousedown that triggers this click, which suppresses the
      // browser's default click-to-focus behavior. Focus explicitly so
      // arrow-key panning (keyed off document.activeElement below) works
      // immediately after a mouse-driven zoom, not just after Tab+Enter.
      img.focus();
    }

    function zoomOut(img) {
      img.classList.remove('media-asset--zoomed');
      img.style.transform = '';
      delete img.dataset.zoomX;
      delete img.dataset.zoomY;
      img.setAttribute('aria-pressed', 'false');
      if (zoomed === img) zoomed = null;
    }

    function toggleZoom(img) {
      if (img.classList.contains('media-asset--zoomed')) {
        zoomOut(img);
      } else {
        zoomIn(img);
      }
    }

    document.addEventListener('click', (e) => {
      const img = e.target.closest(ZOOM_SELECTOR);
      if (!img) return;
      toggleZoom(img);
    });

    // Arrow-key panning while zoomed is handled by blockArrowsOnMediaSlide
    // above (capture phase, so it can also stop GLightbox's own bubble-phase
    // slide navigation from firing on the same arrow-key press).
    document.addEventListener('keydown', (e) => {
      if (e.key !== 'Enter' && e.key !== ' ') return;
      const img = document.activeElement;
      if (!img || typeof img.matches !== 'function' || !img.matches(ZOOM_SELECTOR)) return;
      e.preventDefault();
      toggleZoom(img);
    });

    document.addEventListener('mousemove', (e) => {
      if (!zoomed) return;
      // Map cursor position within the slide's visible viewport to a pan
      // offset: cursor at the left/top edge aligns the image's left/top edge
      // with the container (bounds.maxX/maxY), cursor at the right/bottom
      // edge aligns the image's right/bottom edge (bounds.minX/minY).
      const container = zoomed.closest('.gslide-inline');
      const rect = container.getBoundingClientRect();
      const fracX = clamp((e.clientX - rect.left) / rect.width, 0, 1);
      const fracY = clamp((e.clientY - rect.top) / rect.height, 0, 1);
      const bounds = panBounds(zoomed);
      setPan(
        zoomed,
        bounds.maxX - fracX * (bounds.maxX - bounds.minX),
        bounds.maxY - fracY * (bounds.maxY - bounds.minY)
      );
    });

    function resetZoom() {
      if (zoomed) zoomOut(zoomed);
    }
    lightbox.on('slide_changed', resetZoom);
    lightbox.on('close', resetZoom);
  }

  const ZOOM_HINT_ID = 'media-asset-glightbox-zoom-hint';

  // A single shared, visually-hidden hint that every zoomable image points
  // to via aria-describedby. Using aria-label here instead would replace
  // each image's own (content-authored) alt text as its accessible name,
  // leaving screen reader users with a generic "Zoom image" label and no
  // way to hear the photo's actual description - describedby supplements
  // the name instead of overwriting it.
  function ensureZoomHint() {
    if (document.getElementById(ZOOM_HINT_ID)) return;
    const hint = document.createElement('span');
    hint.id = ZOOM_HINT_ID;
    hint.className = 'visually-hidden';
    hint.textContent = 'Press Enter to zoom. While zoomed, use arrow keys to pan.';
    (document.getElementById('main-content') || document.body).appendChild(hint);
  }

  // Drupal behavior
  Drupal.behaviors.mediaAssetGLightbox = {
    attach(context) {
      // Initialize GLightbox globally once
      once("mediaGLightboxGlobal", "body", context).forEach(() => {
        ensureZoomHint();
        // Small delay to ensure media is fully rendered
        setTimeout(() => {
          initGLightbox();
        }, 100);
      });

      // Mark the source images as zoomable so GLightbox's cloneNode(true)
      // carries these attributes into the lightbox clone automatically.
      once('mediaAssetZoomable', '.media-asset--glightbox-inline .media--image img', context).forEach((img) => {
        img.setAttribute('tabindex', '0');
        img.setAttribute('role', 'button');
        img.setAttribute('aria-pressed', 'false');
        img.setAttribute('aria-describedby', ZOOM_HINT_ID);
      });

      // Size the source oEmbed iframe (remote video) explicitly so
      // GLightbox's cloneNode(true) carries it into the lightbox clone,
      // same mechanism as the zoomable marking above.
      //
      // Unlike <img>/<video>, browsers don't derive an intrinsic aspect
      // ratio from an <iframe>'s width/height attributes, so aspect-ratio
      // is set explicitly from those same attributes - without it, a
      // width:auto/height:auto pairing wouldn't scale proportionally.
      //
      // A computed width is also needed, not just the ratio: .gslide-media
      // (GLightbox's own bundled CSS) is `display: flex; width: auto` and
      // is itself a flex item of .gslide, so it shrinks to whatever
      // "natural" size its content contributes rather than stretching to
      // fill the available space - and neither a percentage width (can't
      // contribute a natural size to a shrink-wrap chain) nor width: auto
      // (nothing left to resolve against once height is also auto) gives
      // it one; both collapse instead of filling the lightbox. Compute an
      // explicit width directly: whichever is smaller of the 92vw cap
      // used elsewhere in this file, or the width implied by the 92vh cap
      // at this video's own aspect ratio (mirroring the max-height
      // formula in _glightbox.scss: 2rem for .gslide-inline's own
      // padding, 40px for GLightbox's .ginlined-content padding).
      once('mediaAssetOembedSize', '.media-asset--glightbox-inline iframe.media-oembed-content[width][height]', context).forEach((iframe) => {
        const width = iframe.getAttribute('width');
        const height = iframe.getAttribute('height');
        iframe.style.aspectRatio = `${width} / ${height}`;
        iframe.style.width = `min(92vw, calc((92vh - 2rem - 40px) * ${width} / ${height}))`;
      });
    }
  };

})(Drupal, once);
