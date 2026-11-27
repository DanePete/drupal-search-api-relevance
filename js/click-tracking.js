/**
 * @file
 * Counts clicks on Search API results without identifying the visitor.
 *
 * A click sends the index, the query and the result's position, nothing
 * else: no cookie is read or set and the request carries no identifier.
 */

((Drupal, once) => {
  /**
   * Reads the current search keys for a result container.
   *
   * @param {HTMLElement} container
   *   The element wrapping the result rows.
   * @param {string[]} names
   *   The exposed fulltext filter identifiers.
   *
   * @return {string}
   *   The keys, or an empty string.
   */
  function readKeys(container, names) {
    const view = container.closest('[class*="js-view-dom-id-"]');
    const params = new URLSearchParams(window.location.search);
    for (let i = 0; i < names.length; i++) {
      const name = names[i];
      // An exposed form inside the view is current even after AJAX paging;
      // the URL is the fallback for exposed forms placed in a block.
      const input = view
        ? view.querySelector(`input[name="${CSS.escape(name)}"]`)
        : null;
      const value = input && input.value ? input.value : params.get(name);
      if (value && value.trim() !== '') {
        return value.trim();
      }
    }
    return '';
  }

  /**
   * Sends one click without delaying navigation.
   *
   * @param {URLSearchParams} body
   *   The beacon body.
   */
  function send(body) {
    const url = Drupal.url('search-api-relevance/click');
    if (navigator.sendBeacon && navigator.sendBeacon(url, body)) {
      return;
    }
    fetch(url, {
      method: 'POST',
      body,
      keepalive: true,
      credentials: 'same-origin',
    }).catch(() => {});
  }

  /**
   * Finds the zero-based index of the result row a link belongs to.
   *
   * A row is, in order of preference: an element a theme marked with
   * data-search-api-relevance-row, a Views row (.views-row), or the
   * outermost ancestor of the link that has siblings of its own kind (the
   * rows of a list, table or grid). When nothing repeats, the page holds a
   * single result and the link is in its first row.
   *
   * @param {HTMLElement} container
   *   The element wrapping the result rows.
   * @param {HTMLAnchorElement} link
   *   The clicked link.
   *
   * @return {number}
   *   The row's index among the rows, starting at 0.
   */
  function rowIndex(container, link) {
    const marked = link.closest('[data-search-api-relevance-row], .views-row');
    let row = marked && container.contains(marked) ? marked : null;
    if (!row) {
      for (
        let el = link;
        el && el !== container && el.parentElement;
        el = el.parentElement
      ) {
        const siblings = Array.from(el.parentElement.children).filter(
          (child) => child.tagName === el.tagName,
        );
        if (siblings.length > 1) {
          // Keep climbing: the outermost repeating ancestor is the row.
          row = el;
        }
      }
    }
    if (!row) {
      return 0;
    }
    const peers = Array.from(row.parentElement.children).filter((child) =>
      row.matches('[data-search-api-relevance-row], .views-row')
        ? child.matches('[data-search-api-relevance-row], .views-row')
        : child.tagName === row.tagName,
    );
    return Math.max(0, peers.indexOf(row));
  }

  /**
   * Handles a click or middle-click inside the result rows.
   *
   * @param {HTMLElement} container
   *   The element wrapping the result rows.
   * @param {MouseEvent} event
   *   The event.
   */
  function handle(container, event) {
    if (event.type === 'auxclick' && event.button !== 1) {
      return;
    }
    const link = event.target.closest('a[href]');
    if (!link || !container.contains(link)) {
      return;
    }
    const names = (container.dataset.searchApiRelevanceKeys || '')
      .split(' ')
      .filter(Boolean);
    const keys = readKeys(container, names);
    if (keys === '') {
      return;
    }
    // The position is the clicked result's row, not its link: a teaser with
    // a title, an author and tag links is one result, however many links it
    // holds, and the page offset the server sends counts rows too.
    const offset =
      parseInt(container.dataset.searchApiRelevanceOffset || '0', 10) || 0;
    const position = rowIndex(container, link) + 1 + offset;
    send(
      new URLSearchParams({
        index: container.dataset.searchApiRelevanceResults || '',
        keys: keys.slice(0, 512),
        position: String(Math.min(position, 1000)),
      }),
    );
  }

  /**
   * Attaches click counting to Search API result rows.
   *
   * @type {Drupal~behavior}
   *
   * @prop {Drupal~behaviorAttach} attach
   *   Listens for clicks inside every marked result container.
   */
  Drupal.behaviors.searchApiRelevanceClickTracking = {
    attach(context) {
      once(
        'search-api-relevance-click',
        '[data-search-api-relevance-results]',
        context,
      ).forEach((container) => {
        container.addEventListener('click', (event) =>
          handle(container, event),
        );
        container.addEventListener('auxclick', (event) =>
          handle(container, event),
        );
      });
    },
  };
})(Drupal, once);
