{{--
    Signs a team member out after config('auth.idle_timeout') minutes without using the mouse or keyboard, counted
    across all their open tabs (localStorage). A minute before, a notice offers "Stay signed in". While they are
    active it tells the server at most once a minute (route session.active), because working inside one page
    makes no page loads. The server enforces the same limit on its own (App\Http\Middleware\LogoutIdleUsers).
    Only for the team (guard "web"): a client signed in to their own dashboard gets no timer.
--}}
@auth('web')
@php($idleMinutes = (int) config('auth.idle_timeout', 20))
@if ($idleMinutes > 0)
<script>
    (function () {
        if (window.__idleLogout) { return; }
        window.__idleLogout = true;

        var LIMIT = {{ $idleMinutes }} * 60000, WARN = 60000, KEY = 'lead-tracker-last-activity';
        var activeUrl = '{{ route('session.active') }}', logoutUrl = '{{ route('logout') }}', loginUrl = '{{ route('lead-dashboards.login', ['idle' => 1]) }}';
        var lastMark = 0, lastPing = Date.now(), local = Date.now(), leaving = false, notice = null;

        function token() { var m = document.querySelector('meta[name="csrf-token"]'); return m ? m.getAttribute('content') : ''; }
        function store(t) { local = t; try { localStorage.setItem(KEY, String(t)); } catch (e) {} }
        function last() { var v = 0; try { v = parseInt(localStorage.getItem(KEY) || '0', 10) || 0; } catch (e) {} return Math.max(v, local); }

        function ping() {
            lastPing = Date.now();
            fetch(activeUrl, { method: 'POST', credentials: 'same-origin', headers: { 'X-CSRF-TOKEN': token(), 'Accept': 'application/json' } })
                .then(function (r) { if (r.status === 401) { goToLogin(); } else if (r.status === 419 && window.refreshPageToken) { window.refreshPageToken(); } })
                .catch(function () {});
        }

        function mark() {
            var t = Date.now();
            if (leaving || t - lastMark < 5000) { return; }
            lastMark = t;
            store(t);
            if (t - lastPing > 60000) { ping(); }
            hideNotice();
        }

        function goToLogin() { if (!leaving) { leaving = true; } window.location.href = loginUrl; }

        function signOut() {
            if (leaving) { return; }
            leaving = true;
            var fresh = window.refreshPageToken ? window.refreshPageToken() : Promise.resolve(null);
            fresh.then(function (t) {
                var body = new FormData();
                body.append('_token', t || token());
                return fetch(logoutUrl, { method: 'POST', credentials: 'same-origin', body: body });
            }).catch(function () {}).then(function () { window.location.href = loginUrl; });
        }

        function showNotice(seconds) {
            if (!notice) {
                notice = document.createElement('div');
                notice.setAttribute('role', 'alertdialog');
                notice.setAttribute('aria-live', 'assertive');
                notice.style.cssText = 'position:fixed;right:20px;bottom:20px;z-index:2147483000;max-width:340px;background:#1A1D23;color:#fff;border-radius:14px;padding:16px 18px;box-shadow:0 12px 32px rgba(0,0,0,.25);font:500 13px/1.45 system-ui,-apple-system,sans-serif';
                notice.innerHTML = '<p style="margin:0 0 10px"><strong>Still there?</strong><br><span data-idle-text></span></p>'
                    + '<button type="button" style="background:#4F46E5;color:#fff;border:0;border-radius:8px;padding:8px 14px;font-weight:700;cursor:pointer">Stay signed in</button>';
                notice.querySelector('button').addEventListener('click', function () { lastMark = 0; lastPing = 0; mark(); });
                document.body.appendChild(notice);
            }
            notice.querySelector('[data-idle-text]').textContent = 'For security you will be signed out in ' + seconds + ' seconds because of inactivity.';
        }
        function hideNotice() { if (notice) { notice.remove(); notice = null; } }

        function check() {
            if (leaving) { return; }
            var idle = Date.now() - last();
            if (idle >= LIMIT) { signOut(); }
            else if (idle >= LIMIT - WARN) { showNotice(Math.ceil((LIMIT - idle) / 1000)); }
            else { hideNotice(); }
        }

        store(Date.now());
        ['mousedown', 'mousemove', 'keydown', 'wheel', 'touchstart'].forEach(function (e) {
            window.addEventListener(e, mark, { passive: true, capture: true });
        });
        // Activity in another tab hides this tab's notice too
        window.addEventListener('storage', function (e) { if (e.key === KEY) { check(); } });
        setInterval(check, 5000);

        // The server signed this session out (idle, or elsewhere): go to the sign-in page instead of an error box
        function hook() {
            if (!window.Livewire || hook.done) { return; }
            hook.done = true;
            window.Livewire.hook('request', function (ctx) {
                ctx.fail(function (f) { if (f.status === 401) { f.preventDefault(); goToLogin(); } });
            });
        }
        document.addEventListener('livewire:init', hook);
        hook();
    })();
</script>
@endif
@endauth
