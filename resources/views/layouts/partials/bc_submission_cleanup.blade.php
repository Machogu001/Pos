<script>
    (function () {
        var match = location.hash.match(/^#bc-sale-completed=([0-9a-f]{32})(?:&return=(.*))?$/i);
        if (!match) return;
        try {
            var storageKey = @json('bc_sale_submission_'.session('user.business_id').'_'.session('user.id'));
            if (sessionStorage.getItem(storageKey) === match[1]) {
                sessionStorage.removeItem(storageKey);
            }
            var originalHash = match[2] ? '#' + decodeURIComponent(match[2]) : '';
            history.replaceState(history.state, '', location.pathname + location.search + originalHash);
        } catch (error) {
            console.error('Unable to clear the completed Business Central sale identity.', error);
            alert('The sale was saved, but this tab could not clear its sale reference. Check the sale before starting another.');
        }
    })();
</script>
