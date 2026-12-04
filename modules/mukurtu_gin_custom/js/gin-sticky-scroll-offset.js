/**
 * @file
 * Keeps focused fields clear of Gin's sticky header (#2847).
 *
 * Gin pads the top of the page's scroll area with --gin-scroll-offset, so the
 * browser scrolls a focused field below its sticky header, which holds the
 * page title and the Save bar. The value is fixed (72px, or more with some
 * toolbars), but on a phone the Save bar wraps and the header grows: about
 * 245px at 320 by 568 pixels. Going back up a node form with Shift+Tab, the
 * browser scrolled each field only 72px clear of the top, behind the header
 * (WCAG 2.4.11).
 *
 * While the header is sticky, this measures it and raises the offset to its
 * height when that's more than Gin's. In a window 30em tall or less the header
 * scrolls with the page instead (#2759), and Gin's value is left alone.
 */
((Drupal, once) => {
  // Space between the header and a field scrolled up to it.
  const GAP = 8;

  Drupal.behaviors.mukurtuGinStickyScrollOffset = {
    attach(context) {
      once('mukurtu-gin-sticky-scroll-offset', '.region-sticky', context).forEach((header) => {
        const root = document.documentElement;

        const update = () => {
          // Read Gin's own value, without ours.
          root.style.removeProperty('--gin-scroll-offset');
          const style = getComputedStyle(header);
          if (style.position !== 'sticky') {
            return;
          }
          const covered = Math.ceil((parseFloat(style.top) || 0) + header.offsetHeight + GAP);
          const gin = parseFloat(getComputedStyle(root).getPropertyValue('--gin-scroll-offset')) || 0;
          if (covered > gin) {
            root.style.setProperty('--gin-scroll-offset', `${covered}px`);
          }
        };

        new ResizeObserver(update).observe(header);
        window.addEventListener('resize', update);
        update();
      });
    },
  };
})(Drupal, once);
