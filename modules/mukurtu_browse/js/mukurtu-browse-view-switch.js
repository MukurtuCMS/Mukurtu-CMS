// JS functionality to toggle active class on map/grid/list buttons
// and toggle visibility of map/list/grid contents.

((Drupal, once) => {
  "use strict";

  const browseModes = ["list", "grid", "map"];
  const DEFAULT_BROWSE_MODE = "list";

  function getBrowseMode() {
    const browseMode = localStorage.getItem("browseMode");
    if (browseModes.includes(browseMode)) {
      return browseMode;
    }
    return DEFAULT_BROWSE_MODE;
  }

  function setBrowseMode(mode) {
    if (!browseModes.includes(mode)) {
      mode = DEFAULT_BROWSE_MODE;
    }
    localStorage.setItem("browseMode", mode);
  }

  // Toggling `hidden` off a column-count masonry grid doesn't reliably make
  // the browser recompute column balance (especially once the grid has
  // already been balanced once before, e.g. on a prior grid->list->grid
  // switch), leaving stale, overlapping column layout. Briefly collapsing to
  // a single column and forcing a reflow before restoring it fixes that.
  function forceMasonryReflow(el) {
    const previousColumnCount = el.style.columnCount;
    el.style.columnCount = "1";
    void el.offsetHeight;
    el.style.columnCount = previousColumnCount;
  }

  // Each `.browse-container` on the page (e.g. the /browse page and a
  // Leaflet map popup rendering a Collection's own item browser) gets its
  // own independent set of elements and state, so switching modes in one
  // container never affects another container elsewhere on the same page.
  function init(browseContainer) {
    // The map starts as a placeholder that is replaced once it loads, so
    // look the content elements up each time instead of keeping them.
    const content = (mode) => browseContainer.querySelector(`.${mode}`);
    const browseLinks = browseContainer.querySelector(".browse-links");

    function toggleBrowseMode(browseMode) {
      setBrowseMode(browseMode);
      const mode = getBrowseMode();

      browseModes.forEach((other) => {
        const link = browseContainer.querySelector(`[data-browse-mode=${other}]`);
        const otherContent = content(other);
        link?.classList.toggle("active-toggle", other === mode);
        if (otherContent) {
          otherContent.hidden = other !== mode;
        }
      });

      if (mode === "grid") {
        forceMasonryReflow(content("grid"));
      }

      if (mode === "map") {
        // Build the map the first time it is shown. Apply the current mode
        // again once it arrives, in case someone switched away meanwhile.
        Drupal.mukurtuLazyViewDisplay?.load(content("map")).then(() => {
          const map = content("map");
          if (map) {
            map.hidden = getBrowseMode() !== "map";
          }
        });
      }
    }

    browseLinks.addEventListener("click", (e) => {
      if (e.target.dataset.browseMode) {
        toggleBrowseMode(e.target.dataset.browseMode);
      }
    });
    toggleBrowseMode(getBrowseMode());
  }

  Drupal.behaviors.mukurtuBrowseSwitch = {
    attach(context) {
      once("browseContainer", ".browse-container", context).forEach(init);
    },
  };

})(Drupal, once);
