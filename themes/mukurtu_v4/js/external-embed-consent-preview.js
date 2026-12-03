/**
 * @file
 * Shows an external embed's thumbnail behind its Klaro consent notice.
 *
 * Klaro does this itself only for oEmbed fields, such as YouTube, using the
 * same styles as here. The thumbnail URL comes from
 * mukurtu_v4_preprocess_media(). The lightbox's copy of the notice is made
 * from the page's, so it gets the preview too.
 */
((Drupal, once) => {
  Drupal.behaviors.mukurtuExternalEmbedConsentPreview = {
    attach(context) {
      once('mukurtu-consent-preview', '[data-consent-preview] .klaro.cm-as-context-notice', context).forEach((notice) => {
        const placeholder = notice.parentElement;
        // Klaro already set a preview.
        if (!placeholder || placeholder.style.backgroundImage) {
          return;
        }
        const url = notice.closest('[data-consent-preview]').dataset.consentPreview;
        placeholder.style.backgroundImage = `url(${JSON.stringify(url)})`;
        placeholder.style.backgroundSize = 'cover';
        placeholder.style.backgroundPosition = 'center';
        if (notice.firstElementChild) {
          notice.firstElementChild.style.backgroundColor = 'rgba(250, 250, 250, 0.75)';
        }
      });
    },
  };
})(Drupal, once);
