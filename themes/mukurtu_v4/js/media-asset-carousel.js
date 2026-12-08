/**
 * @file
 * Initialize Splide carousel for DH nodes that have multiple media assets.
 */

  ((Drupal, once) => {

    /**
     * Set block-size on the track to match the target slide's scrollHeight.
     *
     * scrollHeight reads through the block-size: 0 rule on inactive slides,
     * so we get each slide's true content height without any DOM manipulation.
     * targetIndex defaults to the current active slide; pass the incoming
     * index on 'move' so the height animates in sync with the fade transition.
     * The track value is cleared first so a shrinking viewport can reduce the
     * height rather than being locked to a stale larger value.
     */
    function updateTrackHeight(splideInstance) {
      const track = splideInstance.root.querySelector('.splide__track');
      track.style.minBlockSize = '';

      requestAnimationFrame(() => {
        const activeSlide = splideInstance.Components.Slides.getAt(splideInstance.index);
        if (activeSlide) {
          const height = activeSlide.slide.scrollHeight;
          if (height > 0) {
            track.style.minBlockSize = height + 'px';
          }
        }
      });
    }

    /**
     * In a Layout Builder carousel block, align the thumbnail carousel's
     * arrows with the rendered edges of the main image.
     */
    function alignArrowsToImage(mainSplide, thumbSplide) {
      const block = mainSplide.root.closest('.block--media-carousel-block');
      if (!block) return;

      const update = () => {
        const img = mainSplide.root.querySelector('.splide__slide img');
        if (!img) return;
        const splideW = thumbSplide.root.offsetWidth;
        const imgW = img.getBoundingClientRect().width;
        if (splideW <= 0 || imgW <= 0) return;
        const offset = Math.max(0, (splideW - imgW) / 2);
        thumbSplide.root.style.setProperty('--carousel-arrow-offset', offset + 'px');
      };

      const img = mainSplide.root.querySelector('.splide__slide img');
      if (img && img.complete && img.naturalWidth > 0) {
        update();
      }
      else if (img) {
        img.addEventListener('load', update, { once: true });
      }

      window.addEventListener('resize', update);
    }

    /**
     * Wraps each thumbnail slide's existing content in a real <button>,
     * mirroring the button-in-presentation-li pattern Splide's own
     * Pagination component uses for its dot indicators (see
     * createPagination() in Splide's Pagination component). Splide's
     * isNavigation feature instead puts role="button" directly on the <li>
     * itself, which is invalid ARIA -- a <li> whose <ul> parent has the
     * implicit list role must not carry a role override (ARIA-in-HTML
     * spec). slideFocus: false (below) stops Splide from doing that; this
     * fills in the equivalent real-button markup afterward. No slides are
     * cloned for this carousel (clones only exist for type: 'loop', and
     * this uses rewind instead), so every slide is handled exactly once.
     */
    function wrapThumbnailSlidesInButtons(thumbEl) {
      thumbEl.querySelectorAll('.splide__slide').forEach((slide) => {
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'thumbnail-carousel__slide-button';

        const ariaControls = slide.getAttribute('aria-controls');
        const ariaLabel = slide.getAttribute('aria-label');
        if (ariaControls) button.setAttribute('aria-controls', ariaControls);
        if (ariaLabel) button.setAttribute('aria-label', ariaLabel);

        while (slide.firstChild) {
          button.appendChild(slide.firstChild);
        }
        slide.appendChild(button);

        // Splide's own focusableNodes handling (default: 'a, button, ...')
        // keeps managing this button's tabindex on move/hide the same as
        // it would for any other interactive element found inside a slide.
        slide.setAttribute('role', 'presentation');
        slide.removeAttribute('aria-controls');
        slide.removeAttribute('aria-label');
        slide.removeAttribute('aria-roledescription');
      });
    }

    /**
     * Initialize the carousels.
     */
    function init(el) {
      const mediaEl = el.querySelector('.splide.media-carousel');
      const thumbEl = el.querySelector('.splide.thumbnail-carousel');
      if (!mediaEl || !thumbEl) return;

      const main = new Splide(mediaEl, {
        type: 'fade',
        rewind: true,
        pagination: false,
        arrows: false,
        // Dragging a 3D model turns it. Without this, letting go also moved
        // to the next slide. Splide matches this against the element the
        // drag starts on, which for anything in the viewer is the viewer.
        noDrag: 'model-viewer',
        // Splide takes these out of the tab order on hidden slides. Its
        // list, plus the 3D viewer, which can take focus.
        focusableNodes: 'a, button, textarea, input, select, iframe, model-viewer',
      } );

      const thumbnails = new Splide(thumbEl, {
        autoWidth: true,
        fixedHeight: '106px',
        gap: '10px',
        rewind: true,
        pagination: false,
        isNavigation: true,
        slideFocus: false,
        breakpoints: {
          600: {
            fixedWidth : 60,
            fixedHeight: 44,
          },
        },
      } );

      main.on('mounted moved resized', () => updateTrackHeight(main));

      // Stop media on the slide being left, so it doesn't keep playing
      // behind the next one.
      main.on('move', (newIndex, prevIndex) => {
        const prev = main.Components.Slides.getAt(prevIndex);
        if (prev) Drupal.mukurtuStopMedia(prev.slide);
      });

      main.sync( thumbnails );
      main.mount();
      thumbnails.mount();

      wrapThumbnailSlidesInButtons(thumbEl);

      alignArrowsToImage(main, thumbnails);
    }

    Drupal.behaviors.mediaAssetCarousel = {
      attach(context) {
        once("mediaAssets", ".media-carousels", context).forEach(init);
      }
    };
  })(Drupal, once);
