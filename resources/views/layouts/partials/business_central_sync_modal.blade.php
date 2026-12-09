@if (auth()->user()->canSyncBusinessCentral((int) session('user.business_id')))
    <div class="modal fade" id="bc-user-sync-modal" tabindex="-1" role="dialog" aria-labelledby="bc-user-sync-title"
        data-messages="{{ json_encode([
            'starting' => __('payment.bc_sync_starting'), 'complete' => __('payment.bc_sync_complete'),
            'warning' => __('payment.bc_sync_warning'), 'failed' => __('payment.bc_sync_failed'),
            'skipped' => __('payment.bc_sync_skipped'),
            'requestFailed' => __('payment.bc_sync_request_failed'), 'invalid' => __('payment.bc_sync_invalid_response'),
            'startUnconfirmed' => __('payment.bc_sync_start_unconfirmed'),
            'stalled' => __('payment.bc_sync_stalled'), 'stillRunning' => __('payment.bc_sync_still_running'),
            'counts' => __('payment.bc_sync_counts'),
        ]) }}">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                <div class="modal-header">
                    <button type="button" class="close" data-dismiss="modal" aria-label="{{ __('messages.close') }}"><span aria-hidden="true">&times;</span></button>
                    <h4 class="modal-title" id="bc-user-sync-title">@lang('payment.bc_sync_progress')</h4>
                </div>
                <div class="modal-body" style="max-height:65vh;overflow-y:auto">
                    <p id="bc-user-sync-step" aria-live="polite"></p>
                    <div class="progress">
                        <div id="bc-user-sync-progress" class="progress-bar" role="progressbar" aria-valuemin="0" aria-valuemax="100" aria-valuenow="0" style="width:0%">0%</div>
                    </div>
                    <p id="bc-user-sync-message" style="white-space:pre-wrap;overflow-wrap:anywhere" role="status"></p>
                    <ul id="bc-user-sync-counts" class="list-unstyled"></ul>
                    <p class="help-block">@lang('payment.bc_sync_close_help')</p>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-default" data-dismiss="modal">@lang('messages.close')</button>
                </div>
            </div>
        </div>
    </div>
    <script src="{{ asset('js/business-central-sync.js?v=' . filemtime(public_path('js/business-central-sync.js'))) }}"></script>
@endif
