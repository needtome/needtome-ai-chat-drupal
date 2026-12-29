/**
 * @file
 * Adds the route CSRF token to the Connect window of the shared admin UI.
 */

(function (window, document) {
  'use strict';

  const originalOpen = window.open;

  window.open = function (url, target, features) {
    let address = null;
    try {
      address = url ? new URL(String(url), window.location.href) : null;
    }
    catch (error) {
      address = null;
    }
    const root = document.querySelector('[data-aiwc-connect-token]');
    if (
      root &&
      address &&
      address.origin === window.location.origin &&
      address.pathname.endsWith('/aiworker-chat/api/connect')
    ) {
      address.searchParams.set(
        'token',
        root.getAttribute('data-aiwc-connect-token'),
      );
      return originalOpen.call(window, address.href, target, features);
    }
    return originalOpen.call(window, url, target, features);
  };
})(window, document);
