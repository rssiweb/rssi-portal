<?php
/*
 * "Are you still working?" for a portal page – included by each portal's inactive_session_expire_check.php.
 *
 *   - Activity in ANY tab of the portal counts for all of them (shared through localStorage), so a tab left in the
 *     background no longer signs you out while you work in another one.
 *   - While you are active, the page tells the server every few minutes (session_ping.php), so the login on the server
 *     (util/session_store.php, SS_LIFETIME) and this timer always agree. "Yes" on the warning does the same.
 *   - If the login has already ended (signed out in another tab, or it ran out), the page says so with a
 *     "Sign in again" button instead of silently jumping to the login page.
 */
require_once __DIR__ . '/session_store.php';

function sk_render(string $portal, string $loginUrl = 'index.php', string $logoutUrl = 'logout.php', string $pingUrl = 'session_ping.php'): void
{
    $cfg = json_encode(['portal' => $portal, 'life' => SS_LIFETIME, 'warn' => 300, 'pingEvery' => 240,
        'login' => $loginUrl, 'logout' => $logoutUrl, 'ping' => $pingUrl], JSON_HEX_TAG | JSON_UNESCAPED_SLASHES);
    ?>
  <div class="modal fade" id="myModal_session" tabindex="-1" aria-labelledby="skTitle" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content" style="border-radius:14px">
        <div class="modal-header border-0 pb-0"><h5 class="modal-title" id="skTitle">Are you still working?</h5></div>
        <div class="modal-body pt-2"><p class="mb-0">You haven't done anything for a while. For your safety you'll be signed out in <b id="remainingTime"></b>.</p></div>
        <div class="modal-footer border-0">
          <button type="button" class="btn btn-light" id="signOutButton">Sign out</button>
          <button type="button" class="btn btn-primary" id="continueButton">Yes, keep me signed in</button>
        </div>
      </div>
    </div>
  </div>
  <div class="modal fade" id="skEnded" tabindex="-1" aria-labelledby="skEndedTitle" aria-hidden="true" data-bs-backdrop="static" data-bs-keyboard="false">
    <div class="modal-dialog modal-dialog-centered">
      <div class="modal-content" style="border-radius:14px">
        <div class="modal-header border-0 pb-0"><h5 class="modal-title" id="skEndedTitle">You've been signed out</h5></div>
        <div class="modal-body pt-2"><p class="mb-0">Your login has ended – you signed out in another tab, or it was idle for too long. Anything you haven't saved on this page wasn't sent.</p></div>
        <div class="modal-footer border-0"><a class="btn btn-primary" id="skSignIn" href="#">Sign in again</a></div>
      </div>
    </div>
  </div>
  <script>
    (function() {
      const C = <?= $cfg ?>;
      const KEY = 'rssi-activity-' + C.portal;
      const now = () => Date.now();
      const store = { get() { try { return +localStorage.getItem(KEY) || 0; } catch (e) { return 0; } },
                      set(v) { try { localStorage.setItem(KEY, String(v)); } catch (e) {} } };
      let last = now(), lastPing = now(), activeSincePing = false, warnShown = false, ended = false;
      store.set(Math.max(store.get(), last));
      const $ = id => document.getElementById(id);
      const modal = id => (window.bootstrap && bootstrap.Modal) ? bootstrap.Modal.getOrCreateInstance($(id)) : null;
      const fmt = s => { const m = Math.floor(s / 60), x = Math.floor(s % 60); return (m ? m + ' minute' + (m !== 1 ? 's' : '') + ' ' : '') + x + ' second' + (x !== 1 ? 's' : ''); };

      function activity() {
        if (ended) return;
        last = now(); activeSincePing = true;
        if (last - store.get() > 1000) store.set(last);
      }
      function ping(force) {
        if (ended) return Promise.resolve();
        if (!force && (!activeSincePing || now() - lastPing < C.pingEvery * 1000)) return Promise.resolve();
        lastPing = now(); activeSincePing = false;
        return fetch(C.ping, { credentials: 'same-origin', cache: 'no-store', headers: { 'X-Requested-With': 'fetch' } })
          .then(r => { if (r.status === 401) showEnded(); })
          .catch(() => {});   // offline for a moment: try again later
      }
      function showEnded() {
        if (ended) return;
        ended = true;
        const w = modal('myModal_session'); if (w) w.hide();
        $('skSignIn').href = C.login;
        const m = modal('skEnded'); if (m) m.show(); else { alert('You have been signed out. Please sign in again.'); location.href = C.login; }
      }
      function tick() {
        if (ended) return;
        const shared = Math.max(last, store.get());          // the newest activity in any tab
        const remaining = Math.max(0, C.life - (now() - shared) / 1000);
        $('remainingTime').textContent = fmt(remaining);
        if (remaining <= 0) { location.href = C.logout; return; }
        if (remaining <= C.warn && !warnShown) { warnShown = true; const w = modal('myModal_session'); if (w) w.show(); }
        if (remaining > C.warn && warnShown) { warnShown = false; const w = modal('myModal_session'); if (w) w.hide(); }   // active in another tab
        ping(false);
      }

      let deb;
      ['mousemove', 'mousedown', 'touchstart', 'click', 'keydown', 'scroll'].forEach(t =>
        document.addEventListener(t, () => { clearTimeout(deb); deb = setTimeout(activity, 300); }, { passive: true, capture: true }));
      $('continueButton').addEventListener('click', () => { activity(); store.set(now()); warnShown = false; const w = modal('myModal_session'); if (w) w.hide(); ping(true); });
      $('signOutButton').addEventListener('click', () => { location.href = C.logout; });
      // back to this tab: is the login still there?
      document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') { tick(); ping(true); } });
      setInterval(tick, 1000);
    })();
  </script>
    <?php
}

/** session_ping.php of a portal: 200 while the login is there (and keeps it alive), 401 once it has ended. */
function sk_ping(string $sessionKey): void
{
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    if (empty($_SESSION[$sessionKey])) {
        http_response_code(401);
        echo json_encode(['ok' => false]);
        exit;
    }
    $_SESSION['sk_seen'] = time();       // a change, so the session is saved and its time moves on
    echo json_encode(['ok' => true, 'life' => SS_LIFETIME]);
    exit;
}
