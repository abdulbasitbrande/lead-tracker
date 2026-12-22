{{--
    Keeps an open tab's page token (CSRF) in step with the session. Another tab can replace it (signing in or out
    somewhere), and a tab left in the background would then answer "419 Page expired". Coming back to the tab fetches
    the current token (route session.token) into the meta tag Livewire reads and every form's _token field. If a
    Livewire request still gets a 419, the token is fetched and the page reloads instead of showing the error box.
--}}
<script>
    (function () {
        var url = '{{ route('session.token') }}', busy = null, last = Date.now();
        function apply(token) {
            var meta = document.querySelector('meta[name="csrf-token"]');
            if (meta) { meta.setAttribute('content', token); }
            document.querySelectorAll('input[name="_token"]').forEach(function (input) { input.value = token; });
            document.querySelectorAll('[data-csrf]').forEach(function (el) { el.setAttribute('data-csrf', token); });
            if (window.livewireScriptConfig) { window.livewireScriptConfig.csrf = token; }
        }
        function refresh() {
            if (busy) { return busy; }
            busy = fetch(url, { credentials: 'same-origin', cache: 'no-store', headers: { 'Accept': 'application/json' } })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (d) { if (d && d.token) { apply(d.token); last = Date.now(); return d.token; } return null; })
                .catch(function () { return null; })
                .then(function (token) { busy = null; return token; });
            return busy;
        }
        window.refreshPageToken = refresh;

        // Back on the tab (or the window) after at least half a minute away
        var stale = function () { return Date.now() - last > 30000; };
        document.addEventListener('visibilitychange', function () { if (document.visibilityState === 'visible' && stale()) { refresh(); } });
        window.addEventListener('focus', function () { if (stale()) { refresh(); } });
        // A page restored from the browser's back/forward cache carries the token it had then
        window.addEventListener('pageshow', function (e) { if (e.persisted) { refresh(); } });

        function hook() {
            if (!window.Livewire || hook.done) { return; }
            hook.done = true;
            window.Livewire.hook('request', function (ctx) {
                ctx.fail(function (f) {
                    if (f.status !== 419) { return; }
                    f.preventDefault();
                    // Hidden (a background poll): the fresh token is enough, the next request works.
                    // Visible: reload, so what the person did is not silently lost (signed out: the sign-in page shows)
                    refresh().then(function (token) {
                        if (!token || document.visibilityState === 'visible') { window.location.reload(); }
                    });
                });
            });
        }
        document.addEventListener('livewire:init', hook);
        hook();
    })();
</script>
