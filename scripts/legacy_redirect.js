/**
 * legacy_redirect.js: send a retired page to its new home.
 *
 * A classic (non-module) script, loaded synchronously in the old page's <head>:
 *   <script src="../scripts/legacy_redirect.js" data-to="manage_rules.html?tab=governance"></script>
 *   <noscript><meta http-equiv="refresh" content="0; url=manage_rules.html?tab=governance"></noscript>
 *
 * data-to is resolved against the old page's own address. Every query parameter
 * of the old address (groupId and the rest) is carried over, except one the new
 * home already sets in data-to: the new home's value wins (an old page's "tab"
 * means something else on the new page). The #hash is kept when data-to has none.
 * location.replace() keeps the retired page out of the back history.
 * Only a same-origin home is followed. The retired page file itself is kept
 * (project rule: never delete a page without the owner's sign-off).
 */
(function () {
  "use strict";
  var me = document.currentScript || document.querySelector("script[data-to]");
  var to = me ? me.getAttribute("data-to") : "";
  if (!to) return;

  var target;
  try {
    target = new URL(to, window.location.href);
  } catch (e) {
    return;
  }
  if (target.origin !== window.location.origin) return;

  // Keys the new home sets itself. Collected first so a repeated old key
  // (a=1&a=2) is carried over whole rather than cut to its first value.
  var own = {};
  target.searchParams.forEach(function (value, key) { own[key] = true; });
  new URLSearchParams(window.location.search).forEach(function (value, key) {
    if (!own[key]) target.searchParams.append(key, value);
  });
  if (!target.hash && window.location.hash) target.hash = window.location.hash;

  window.location.replace(target.href);
})();
