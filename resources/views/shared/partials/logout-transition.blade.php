<div id="logoutTransitionOverlay" class="sr-generic-loader" role="status" aria-live="polite" aria-atomic="true" aria-hidden="true">
    <div class="sr-generic-loader-card">
        <div class="sr-generic-loader-mark" aria-hidden="true">
            <img src="{{ asset($systemLogo ?? 'img/logo.png') }}" alt="">
        </div>
        <h4 class="sr-generic-loader-title">Signing you out...</h4>
        <p class="sr-generic-loader-copy">Ending your session securely.</p>
    </div>
</div>

@auth
<script src="{{ asset('js/shared/interview-audio-cache.js?v=1') }}"></script>
@endauth
<script>
    (function () {
        var audioCache = window.SpeakReadyInterviewAudioCache;
        var audioUserPrefix = @json(auth()->check() ? 'user:'.auth()->id().':' : null);
        if (audioCache && audioUserPrefix) {
            Promise.all([audioCache.clearOtherUsers(audioUserPrefix), audioCache.prune()]).catch(function () {});
        }
        function showLogoutTransition(form) {
            var overlay = document.getElementById('logoutTransitionOverlay');
            if (!overlay || form?.dataset?.srLogoutTransitionShown === 'true') return;
            if (form) form.dataset.srLogoutTransitionShown = 'true';
            overlay.classList.add('active', 'is-active');
            overlay.setAttribute('aria-hidden', 'false');
            document.body.classList.add('sr-generic-loader-active');
        }

        function bindLogoutForms() {
            document.querySelectorAll('form[action="{{ route('logout') }}"], form[data-account-delete-form]').forEach(function (form) {
                if (form.dataset.srAudioCleanupBound === 'true') return;
                form.dataset.srAudioCleanupBound = 'true';
                form.addEventListener('submit', function (event) {
                    if (!audioCache || !audioUserPrefix || form.dataset.srAudioCleanupDone === 'true' || !form.checkValidity()) return;
                    event.preventDefault();
                    event.stopImmediatePropagation();
                    if (form.dataset.srAudioCleanupBusy === 'true') return;
                    form.dataset.srAudioCleanupBusy = 'true';
                    var submitter = event.submitter;
                    Promise.race([
                        audioCache.clearUser(audioUserPrefix),
                        new Promise(function (resolve) { setTimeout(resolve, 2000); })
                    ]).catch(function () {
                    }).finally(function () {
                        form.dataset.srAudioCleanupDone = 'true';
                        form.dataset.srAudioCleanupBusy = 'false';
                        if (typeof form.requestSubmit === 'function') form.requestSubmit(submitter || undefined);
                        else HTMLFormElement.prototype.submit.call(form);
                    });
                }, { capture: true });
            });
            document.querySelectorAll('form[action="{{ route('logout') }}"]').forEach(function (form) {
                if (form.dataset.srLogoutTransitionBound === 'true') return;
                form.dataset.srLogoutTransitionBound = 'true';
                form.addEventListener('submit', function () { showLogoutTransition(form); });
            });
        }

        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', bindLogoutForms, { once: true });
        else bindLogoutForms();
    }());
</script>
