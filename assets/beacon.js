/**
 * Cartright — storefront beacon.
 *
 * Fires only in a REAL browser that executes JS. It (1) ensures a stable first-party
 * session id (cartright_sid cookie) so the pageview/interaction signals correlate with the
 * later add-to-cart, (2) asks the server to mint a session-bound token = proof of JS
 * execution, and (3) reports the first genuine page render + human interaction. A bot
 * POSTing straight to add-to-cart never runs this, so it has no cartright_sid, no token, no
 * pageview → it lands in the "suspicious" bucket, out of the headline metric + mail.
 */
(function () {
  if (typeof window.CARTRIGHT === 'undefined') return;

  var api = window.CARTRIGHT.rest;
  var nonce = window.CARTRIGHT.nonce;

  // 0. Stable first-party session id — correlates beacon signals with add-to-cart.
  function getCookie(name) {
    var m = document.cookie.match('(^|;)\\s*' + name + '\\s*=\\s*([^;]+)');
    return m ? m.pop() : '';
  }
  if (!getCookie('cartright_sid')) {
    var sid = 'cartright_' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
    document.cookie = 'cartright_sid=' + sid + ';path=/;max-age=2592000;SameSite=Lax';
  }

  function post(path, body) {
    return fetch(api + path, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': nonce },
      credentials: 'same-origin',
      body: JSON.stringify(body || {}),
    }).catch(function () {});
  }

  var token = null;

  // 1. Mint the JS-execution-proof token, then 2. report this as a real pageview.
  post('/token', {})
    .then(function (r) { return r ? r.json() : null; })
    .then(function (data) {
      token = data && data.token ? data.token : null;
      post('/beacon', { pageview: true, token: token });
    });

  // 3. Report the first genuine human interaction (once).
  var reported = false;
  function onInteract() {
    if (reported) return;
    reported = true;
    post('/beacon', { interaction: true, token: token });
    ['scroll', 'mousemove', 'keydown', 'touchstart', 'focus'].forEach(function (ev) {
      window.removeEventListener(ev, onInteract, true);
    });
  }
  ['scroll', 'mousemove', 'keydown', 'touchstart', 'focus'].forEach(function (ev) {
    window.addEventListener(ev, onInteract, true);
  });
})();
