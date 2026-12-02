(function ($, Drupal, drupalSettings, once) {
  'use strict';

  Drupal.behaviors.membershipScroll = {
    attach(context) {
      // Target the wrapper element itself so this re-runs after each AJAX
      // rebuild (the wrapper is replaced, giving once() a fresh element).
      once('membership-scroll', '#membership-wrapper', context).forEach((el) => {
        if ((drupalSettings.mukurtuMembership || {}).scrollToTable) {
          el.scrollIntoView({ behavior: 'smooth', block: 'start' });
          const searchField = el.querySelector('.membership-add-row .form-autocomplete');
          if (searchField) requestAnimationFrame(() => searchField.focus());
        }
      });
    },
  };

  Drupal.behaviors.membershipAutocomplete = {
    attach(context) {
      once('membership-autocomplete', '.membership-add-row .form-autocomplete', context).forEach((input) => {
        const $input = $(input);
        const users = (drupalSettings.mukurtuMembership || {}).users || [];
        if (!users.length) return;

        // Tell screen readers the field opens a list of users, whether it's
        // showing, and where it is (WCAG 4.1.2, #2857).
        function addComboboxSemantics() {
          const $menu = $input.autocomplete('widget');
          if (!$menu.attr('id')) {
            $menu.attr('id', `${input.id}-suggestions`);
          }
          $input.attr({
            role: 'combobox',
            'aria-autocomplete': 'list',
            'aria-expanded': $menu.is(':visible') ? 'true' : 'false',
            'aria-controls': $menu.attr('id'),
          });
        }

        function applyLocalSource() {
          const instance = $input.autocomplete('instance');
          if (!instance) return;

          // Replace the AJAX source with local client-side filtering.
          $input.autocomplete('option', {
            source(request, response) {
              const term = request.term.toLowerCase();
              response(
                term
                  ? users.filter(u => u.label.toLowerCase().includes(term)).slice(0, 20)
                  : users.slice(0, 20)
              );
            },
            minLength: 0,
            // jQuery UI lines the list up with the field and sizes it to the
            // longest name, so on a phone it ran past the window's right
            // edge and the page scrolled sideways (WCAG 1.4.10, #2843).
            // "fit" moves it back inside the window sideways, and
            // membership-table.css caps its width. "none" keeps it below the
            // field, rather than moving it up over the field when it runs
            // past the bottom of the window.
            position: { my: 'left top', at: 'left bottom', collision: 'fit none' },
            // Core's search handler checks the minimum length shared by every
            // autocomplete field (1), not this field's 0, so it refused to
            // search an empty field: Down arrow couldn't reopen the full list
            // (#2858). Only hold back while an input method is composing.
            search() {
              return !(Drupal.autocomplete && Drupal.autocomplete.options.isComposing);
            },
            // jQuery UI's own wording, which can't be translated (#2857).
            messages: {
              noResults: Drupal.t('No search results.'),
              results: (count) => Drupal.formatPlural(
                count,
                '1 result is available, use up and down arrow keys to navigate.',
                '@count results are available, use up and down arrow keys to navigate.',
              ),
            },
          });
          // jQuery UI announces each suggestion as you move to it, reading
          // its aria-label or else its value, such as "Jane Smith (2)".
          // Give each one the label it shows, with the email address
          // (#2857). Set as text, not HTML.
          instance._renderItem = (ul, item) => $('<li>')
            .attr('aria-label', item.label)
            .append($('<a>').text(item.label))
            .appendTo(ul);
          $input.autocomplete('widget').addClass('membership-autocomplete-menu');
          addComboboxSemantics();
        }

        // Apply immediately if jQuery UI autocomplete is already initialised,
        // otherwise wait for it (avoids brittle setTimeout timing assumptions).
        if ($input.autocomplete('instance')) {
          applyLocalSource();
        }
        else {
          $input.one('autocompleteopen', applyLocalSource);
        }

        $input.on('autocompleteopen', () => $input.attr('aria-expanded', 'true'));
        $input.on('autocompleteclose', () => $input.attr('aria-expanded', 'false'));
        // jQuery UI keeps the highlighted user in view inside the list, but
        // when the field is near the bottom of the window, the list runs
        // past it, and the page can't be scrolled without leaving the field
        // (#2859). Scroll the page just enough to show the user.
        $input.on('autocompletefocus', () => {
          const active = $input.autocomplete('widget').find('.ui-state-active')[0];
          if (active) active.scrollIntoView({ block: 'nearest' });
        });

        $input.on('focus', () => {
          applyLocalSource();

          // Show all results immediately when the field is empty. A search,
          // unlike drawing the list directly, also announces how many users
          // it found (#2857), and resets the term jQuery UI puts back on
          // Escape, which still held the last user picked (#2858).
          if ($input.autocomplete('instance') && input.value === '') {
            $input.autocomplete('search', '');
          }
        });
      });
    },
  };
}(jQuery, Drupal, drupalSettings, once));
