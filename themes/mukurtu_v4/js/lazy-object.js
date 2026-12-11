/**
 * @file
 * Loads <object> embeds (PDFs) only when they are about to be seen.
 *
 * Unlike <img> and <iframe>, <object> has no loading="lazy", so a PDF
 * embed downloads the whole file as soon as the page opens. Each item page
 * embeds every PDF twice: in its carousel slide and in the hidden copy the
 * lightbox clones. The templates put the URL in data-mukurtu-lazy-data
 * instead, and this sets the real data attribute once the embed is near the
 * screen, or when the lightbox opens its copy.
 */
((Drupal, once) => {
  const SELECTOR = 'object[data-mukurtu-lazy-data]';

  /**
   * Starts loading one embed.
   */
  function load(object) {
    const url = object.getAttribute('data-mukurtu-lazy-data');
    if (url) {
      object.removeAttribute('data-mukurtu-lazy-data');
      object.setAttribute('data', url);
    }
  }

  /**
   * Loads every embed waiting inside the given element.
   *
   * The lightbox calls this for the copy it has just put on screen.
   */
  Drupal.mukurtuLoadLazyObjects = (root) => {
    root.querySelectorAll(SELECTOR).forEach(load);
  };

  const observer = 'IntersectionObserver' in window
    ? new IntersectionObserver((entries) => {
      entries.forEach((entry) => {
        if (entry.isIntersecting) {
          observer.unobserve(entry.target);
          load(entry.target);
        }
      });
    }, { rootMargin: '200px' })
    : null;

  Drupal.behaviors.mukurtuLazyObject = {
    attach(context) {
      once('mukurtu-lazy-object', SELECTOR, context).forEach((object) => {
        if (observer) {
          observer.observe(object);
        }
        else {
          load(object);
        }
      });
    },
  };
})(Drupal, once);
