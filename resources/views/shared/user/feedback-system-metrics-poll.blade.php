<script>
document.addEventListener('DOMContentLoaded', function () {
    const container = document.getElementById('feedbackSystemMetrics');
    if (!container) return;

    const endpoint = @json(route('user.feedback.metrics'));
    let loading = false;

    async function refreshMetrics() {
        if (loading || document.hidden) return;
        loading = true;
        try {
            const response = await fetch(endpoint, {
                credentials: 'same-origin',
                cache: 'no-store',
                headers: { 'Accept': 'application/json', 'X-Requested-With': 'XMLHttpRequest' }
            });
            if (!response.ok) return;
            const result = await response.json();
            if (typeof result.html === 'string' && container.innerHTML.trim() !== result.html.trim()) {
                container.innerHTML = result.html;
            }
        } catch (error) {
            // Keep the last measured snapshot visible until the next refresh.
        } finally {
            loading = false;
        }
    }

    window.setInterval(refreshMetrics, 30000);
    document.addEventListener('visibilitychange', function () {
        if (!document.hidden) refreshMetrics();
    });
});
</script>
