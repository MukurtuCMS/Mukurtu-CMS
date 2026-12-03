/**
 * @file
 * Names a media item's contextual links button after the item (#2834).
 *
 * Core names the button "Open @title configuration options", taking @title
 * from the first <h2> in the region. Media templates have no heading, so it
 * was "Open  configuration options". MediaContextualTitleHooks puts the media
 * item's name on the region instead.
 */
(function ($) {
  $(document).on('drupalContextualLinkAdded', (event, data) => {
    if (data.model.title) {
      return;
    }
    const title = data.$region.attr('data-mukurtu-contextual-title');
    if (title) {
      data.model.title = title;
      data.model.render();
    }
  });
})(jQuery);
