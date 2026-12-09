document.addEventListener('DOMContentLoaded', function () {
    var button = document.getElementById('bc-sync-launch');
    var modal = document.getElementById('bc-user-sync-modal');
    if (!button || !modal) return;
    var messages = JSON.parse(modal.dataset.messages);
    var step = document.getElementById('bc-user-sync-step');
    var progress = document.getElementById('bc-user-sync-progress');
    var detail = document.getElementById('bc-user-sync-message');
    var counts = document.getElementById('bc-user-sync-counts');
    var timer = null;
    var controller = null;
    var visible = false;
    var posting = false;
    var startedAt = 0;
    var run = 0;

    function stop() {
        clearTimeout(timer);
        timer = null;
    }

    function fail(message) {
        stop();
        step.textContent = messages.failed;
        detail.textContent = message;
        progress.classList.add('progress-bar-danger');
        button.disabled = false;
    }

    async function readResponse(response) {
        var data;
        try {
            data = await response.json();
        } catch (error) {
            if (error instanceof SyntaxError) throw new Error(messages.invalid);
            throw error;
        }
        if (!response.ok) throw new Error(data && typeof data.message === 'string' ? data.message : messages.requestFailed);
        return data;
    }

    function render(status) {
        if (!status || !['idle', 'starting', 'running', 'succeeded', 'warning', 'failed', 'skipped'].includes(status.state)
            || (status.progress !== undefined && (typeof status.progress !== 'number' || !Number.isFinite(status.progress)))) {
            throw new Error(messages.invalid);
        }
        var percent = Math.max(0, Math.min(100, status.progress === undefined ? 0 : status.progress));
        progress.style.width = percent + '%';
        progress.textContent = Math.round(percent) + '%';
        progress.setAttribute('aria-valuenow', percent);
        step.textContent = status.step || messages.starting;
        detail.textContent = status.message || '';
        counts.replaceChildren();
        Object.keys(status.counts || {}).forEach(function (key) {
            if (!Object.prototype.hasOwnProperty.call(messages.counts, key)) return;
            var row = document.createElement('li');
            row.textContent = messages.counts[key] + ': ' + status.counts[key];
            counts.appendChild(row);
        });
        if (['succeeded', 'warning', 'failed', 'skipped'].includes(status.state)) {
            stop();
            step.textContent = status.state === 'succeeded' ? messages.complete
                : status.state === 'warning' ? messages.warning
                : status.state === 'skipped' ? messages.skipped : messages.failed;
            progress.classList.toggle('progress-bar-success', status.state === 'succeeded');
            progress.classList.toggle('progress-bar-warning', status.state === 'warning' || status.state === 'skipped');
            progress.classList.toggle('progress-bar-danger', status.state === 'failed');
            button.disabled = false;
            return false;
        }
        if ((status.state === 'starting' || status.state === 'idle') && Date.now() - startedAt > 75000) {
            fail(messages.stalled);
            return false;
        }
        if (Date.now() - startedAt > 1800000) {
            stop();
            detail.textContent = messages.stillRunning;
            button.disabled = false;
            return false;
        }
        return true;
    }

    async function poll() {
        if (!visible) return;
        var requestRun = run;
        var requestController = new AbortController();
        controller = requestController;
        var requestTimeout = setTimeout(function () { requestController.abort(); }, 30000);
        try {
            var response = await fetch(button.dataset.statusUrl, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: requestController.signal,
            });
            var status = await readResponse(response);
            if (visible && requestRun === run && render(status)) timer = setTimeout(poll, 2500);
        } catch (error) {
            if (requestRun !== run) return;
            console.error('Business Central progress request failed:', error);
            fail(error.name === 'AbortError' ? messages.requestFailed : error.message || messages.requestFailed);
        } finally {
            clearTimeout(requestTimeout);
            if (controller === requestController) controller = null;
        }
    }

    button.addEventListener('click', async function () {
        if (posting) return;
        stop();
        posting = true;
        visible = true;
        var requestRun = ++run;
        startedAt = Date.now();
        button.disabled = true;
        progress.classList.remove('progress-bar-success', 'progress-bar-warning', 'progress-bar-danger');
        render({ state: 'starting', progress: 0 });
        $(modal).modal('show');
        var startController = new AbortController();
        var startTimeout = setTimeout(function () { startController.abort(); }, 30000);
        try {
            var response = await fetch(button.dataset.url, {
                method: 'POST',
                signal: startController.signal,
                headers: {
                    Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                },
            });
            var data = await readResponse(response);
            clearTimeout(startTimeout);
            if (!data || data.success !== true) throw new Error(data && typeof data.message === 'string' ? data.message : messages.invalid);
            if (visible && requestRun === run && render(data.status)) await poll();
        } catch (error) {
            if (requestRun !== run) return;
            console.error('Business Central synchronization request failed:', error);
            fail(error.name === 'AbortError' ? messages.startUnconfirmed : error.message || messages.requestFailed);
        } finally {
            clearTimeout(startTimeout);
            posting = false;
            if (!visible) button.disabled = false;
        }
    });

    $(modal).on('hidden.bs.modal', function () {
        visible = false;
        run++;
        stop();
        if (controller) controller.abort();
        if (!posting) button.disabled = false;
    });
});
