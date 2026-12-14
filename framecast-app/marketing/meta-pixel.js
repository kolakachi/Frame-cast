/*
 * Meta Pixel for wyvstudio.com and app.wyvstudio.com (owner, 2026-12-14). The same file is in marketing/ and
 * web/public/; keep the two copies the same.
 *
 * The pixel belongs to the business behind our ad account (Desmond's), which shares it with us. Until PIXEL_ID is
 * filled in, this file does nothing.
 *
 * It follows the cookie notice the way google-ads.js does. Until the visitor presses "Allow", consent stays revoked,
 * so Meta gets nothing and sets no cookies. "Allow" grants consent, and the page's events go out then. Load it after
 * google-ads.js: it wraps the window.wyvConsent defined there.
 *
 * Events: PageView on every page (the pixel also counts the app's in-page route changes), and CompleteRegistration on
 * a new account (web/src/services/metaPixel.js).
 */
(function () {
  var PIXEL_ID = '';
  if (!PIXEL_ID) return;

  var choice = null;
  try { var m = document.cookie.match(/(?:^|;\s*)wyv_consent=(all|essential)/); choice = m ? m[1] : null; } catch (e) {}
  if (!choice) {
    try { var rec = JSON.parse(localStorage.getItem('wyv_cookie_notice_v2') || 'null'); choice = rec && rec.choice; } catch (e) {}
  }

  // Meta's standard loader.
  !function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');

  fbq('consent', choice === 'all' ? 'grant' : 'revoke');
  fbq('init', PIXEL_ID);
  fbq('track', 'PageView');

  // Sends one standard event. With an email, the pixel hashes it in the browser before sending (advanced matching).
  window.wyvMeta = function (event, params, email) {
    try {
      if (email) fbq('init', PIXEL_ID, { em: String(email).trim().toLowerCase() });
      fbq('track', event, params || {});
    } catch (e) { /* tracking never breaks the page */ }
  };

  var previous = window.wyvConsent;
  window.wyvConsent = function (all) {
    if (typeof previous === 'function') previous(all);
    try { fbq('consent', all ? 'grant' : 'revoke'); } catch (e) {}
  };
})();
