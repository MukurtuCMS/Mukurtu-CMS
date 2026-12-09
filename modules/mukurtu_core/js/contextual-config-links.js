/**
 * @file
 * Drops the destination from configuration-form contextual links.
 *
 * Core's contextual.js sets ?destination=<current page> on every contextual
 * link. For links marked by ContextualConfigLinkHooks, this removes it, so
 * the form redirects the way it does when opened from the admin pages.
 */
(($, Drupal) => {
  $(document).on('drupalContextualLinkAdded', (event, data) => {
    data.$el.find('a[data-mukurtu-drop-destination]').each((index, link) => {
      const url = new URL(link.getAttribute('href'), window.location.origin);
      url.searchParams.delete('destination');
      link.setAttribute('href', url.pathname + url.search + url.hash);
    });
  });
})(jQuery, Drupal);
