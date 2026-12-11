/**
 * @file
 * Loads a view display into its placeholder when a browse page needs it.
 *
 * @see \Drupal\mukurtu_core\LazyViewDisplay
 */
((Drupal) => {
  const requests = new Map();

  Drupal.mukurtuLazyViewDisplay = {
    /**
     * Replaces a placeholder with its view display.
     *
     * The request carries the page's query string, so the display uses the
     * same search, facets and sort as the rest of the page. Calling this
     * again while a load is under way returns the same promise.
     *
     * @param {HTMLElement|null} placeholder
     *   The placeholder. Anything else is left alone.
     *
     * @return {Promise}
     *   Settles once the display is on the page, or the load failed.
     */
    load(placeholder) {
      const url = placeholder?.dataset.mukurtuLazyViewUrl;
      if (!url) {
        return Promise.resolve();
      }
      const token = placeholder.dataset.mukurtuLazyView;
      if (requests.has(token)) {
        return requests.get(token);
      }

      const requestUrl = new URL(url, window.location.href);
      new URLSearchParams(window.location.search).forEach((value, key) => {
        if (!requestUrl.searchParams.has(key)) {
          requestUrl.searchParams.append(key, value);
        }
      });

      placeholder.setAttribute('aria-busy', 'true');
      const request = Promise.resolve(
        Drupal.ajax({
          url: requestUrl.toString(),
          httpMethod: 'GET',
          progress: { type: 'fullscreen' },
        }).execute(),
      ).catch(() => {
        // Let a later switch to this mode try again.
        placeholder.removeAttribute('aria-busy');
        requests.delete(token);
      });
      requests.set(token, request);
      return request;
    },
  };
})(Drupal);
