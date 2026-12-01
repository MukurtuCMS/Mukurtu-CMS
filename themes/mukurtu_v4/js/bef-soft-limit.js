/**
 * @file
 * Accessible replacement for better_exposed_filters/js/bef_soft_limit.js.
 *
 * Same behavior as BEF 7.2.0, with these fixes (as in facets-soft-limit.js):
 * - The toggle is a real <button> rather than <a href="#">, so it has the
 *   right role and Space activates it (WCAG 4.1.2).
 * - The toggle reports its state with aria-expanded (WCAG 4.1.2).
 * - Expanding no longer moves focus into the list (WCAG 2.1.1).
 */

(function ($, once) {
  Drupal.behaviors.better_exposed_filters_soft_limit = {
    attach(context, settings) {
      if (
        settings.better_exposed_filters &&
        settings.better_exposed_filters.soft_limit
      ) {
        $.each(settings.better_exposed_filters.soft_limit, function (bef) {
          Drupal.better_exposed_filters.applySoftLimit(
            bef,
            settings.better_exposed_filters.soft_limit[bef],
          );
        });
      }
    },
  };

  Drupal.better_exposed_filters = Drupal.better_exposed_filters || {};

  /**
   * Applies the soft limit UI feature to a specific filter.
   *
   * @param {string} filterId
   *   The filter id.
   * @param {object} settings
   *   The soft limit settings for this filter.
   */
  Drupal.better_exposed_filters.applySoftLimit = function (filterId, settings) {
    const filterSelector = filterId.replace(/_/g, '-');
    const zeroBasedLimit = settings.limit - 1;
    // Exact match, so filters with similar name prefixes don't collide.
    const $befList = $(
      `[data-drupal-selector="edit-${filterSelector}"] ${settings.list_selector}`,
    );

    // In case of multiple instances of a filter, key them.
    if ($befList.length > 1) {
      $befList.each(function (key) {
        $(this).attr('data-drupal-filter-id', `${filterSelector}-${key}`);
      });
    }

    const onceKeyItems = `applySoftLimit-items-${filterId}`;
    const onceKeyLinks = `applySoftLimit-links-${filterId}`;
    const itemSelector = settings.item_selector;
    const showLessLabel = settings.show_less;
    const showMoreLabel = settings.show_more;

    // Checked items past the limit stay visible.
    const isActiveItem = function () {
      const $item = $(this);
      return (
        $item.is('.bef-link--selected, input:checked') ||
        $item.find('.bef-link--selected, input:checked').length > 0
      );
    };

    const getSoftLimitedItems = function ($bef) {
      return $bef
        .find(itemSelector)
        .slice(zeroBasedLimit + 1)
        .filter(function () {
          return !isActiveItem.call(this);
        });
    };

    // Hide inactive items over the limit.
    $befList.each(function () {
      $(once(onceKeyItems, getSoftLimitedItems($(this)))).hide();
    });

    // Add the "Show more" / "Show less" toggle.
    $(
      once(
        onceKeyLinks,
        $befList.filter(function () {
          return getSoftLimitedItems($(this)).length > 0;
        }),
      ),
    ).each(function () {
      const $bef = $(this);
      const $toggle = $(
        '<button type="button" class="bef-soft-limit-link" aria-expanded="false"></button>',
      );
      $toggle[0].textContent = showMoreLabel;

      $toggle
        .on('click', function () {
          // Keep the page where it is while the list grows or shrinks.
          const scrollTop = $(window).scrollTop();
          if (getSoftLimitedItems($bef).filter(':hidden').length > 0) {
            $bef.find(`${itemSelector}:gt(${zeroBasedLimit})`).slideDown();
            $(this)
              .attr('aria-expanded', 'true')
              .addClass('open')[0].textContent = showLessLabel;
          } else {
            getSoftLimitedItems($bef).slideUp();
            $(this)
              .attr('aria-expanded', 'false')
              .removeClass('open')[0].textContent = showMoreLabel;
          }
          setTimeout(function () {
            $(window).scrollTop(scrollTop);
          }, 0);
        })
        .insertAfter($bef);
    });
  };
})(jQuery, once);
