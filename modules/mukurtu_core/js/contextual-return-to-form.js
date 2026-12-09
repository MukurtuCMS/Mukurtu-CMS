/**
 * @file
 * Points configuration-form contextual links back at the form itself.
 *
 * Core's contextual.js sets ?destination=<current page> on every contextual
 * link. For links marked by ContextualConfigLinkHooks, this replaces that
 * destination with the link's own path, so saving the form reloads it.
 */
(($, Drupal) => {
  $(document).on('drupalContextualLinkAdded', (event, data) => {
    data.$el.find('a[data-mukurtu-return-to-form]').each((index, link) => {
      const url = new URL(link.getAttribute('href'), window.location.origin);
      url.searchParams.set('destination', url.pathname);
      link.setAttribute('href', url.pathname + url.search + url.hash);
    });
  });
})(jQuery, Drupal);
