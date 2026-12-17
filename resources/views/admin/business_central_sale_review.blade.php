@extends('layouts.app')

@section('title', 'Business Central sale review')

@section('css')
<style>
    .bc-review-page { min-height: calc(100vh - 60px); padding: 24px 0 36px; background: #f3f6fa; }
    .bc-review { max-width: 1380px; margin: 0 auto; color: #233247; }
    .bc-review-header { display: flex; flex-wrap: wrap; justify-content: space-between; gap: 18px; align-items: center; margin-bottom: 22px; padding: 22px 24px; border-radius: 16px; background: linear-gradient(135deg, #001f3e 0%, #0b4a78 100%); box-shadow: 0 14px 34px rgba(0, 31, 62, .16); color: #fff; }
    .bc-review-brand { display: flex; align-items: center; gap: 14px; }
    .bc-review-brand-icon { display: inline-flex; align-items: center; justify-content: center; flex: 0 0 48px; width: 48px; height: 48px; border: 1px solid rgba(255,255,255,.2); border-radius: 13px; background: rgba(255,255,255,.12); font-size: 22px; }
    .bc-review-header h1 { font-size: 26px; font-weight: 800; margin: 0 0 5px; color: #fff; }
    .bc-review-header p { margin: 0; color: rgba(255,255,255,.74); }
    .bc-review-header .btn { border-color: rgba(255,255,255,.45); background: #fff; color: #0b3f69; font-weight: 700; }
    .bc-review-muted { color: #64748b; }
    .bc-review-stats { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 14px; margin-bottom: 20px; }
    .bc-review-stat { display: flex; align-items: center; gap: 12px; padding: 15px 17px; border: 1px solid #dce5ef; border-radius: 12px; background: #fff; box-shadow: 0 5px 16px rgba(15,23,42,.04); }
    .bc-review-stat i { display: inline-flex; align-items: center; justify-content: center; width: 38px; height: 38px; border-radius: 10px; background: #e0f2fe; color: #0369a1; }
    .bc-review-stat strong { display: block; color: #172b4d; font-size: 20px; line-height: 1; }
    .bc-review-stat small { display: block; margin-top: 4px; color: #64748b; font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: .035em; }
    .bc-review-card { background: #fff; border: 1px solid #dce5ef; border-radius: 14px; box-shadow: 0 7px 22px rgba(15,23,42,.05); margin-bottom: 20px; overflow: hidden; }
    .bc-review-card-body { padding: 22px; }
    .bc-review-card h2 { font-size: 20px; font-weight: 800; margin: 0 0 8px; color: #172b4d; }
    .bc-review-card h3 { font-size: 15px; font-weight: 800; margin: 0 0 10px; color: #203752; }
    .bc-review-card-header { display: flex; align-items: flex-start; justify-content: space-between; gap: 16px; margin-bottom: 4px; }
    .bc-review-banner { display: flex; align-items: flex-start; gap: 12px; background: #fff7e6; border: 1px solid #f5d58a; padding: 15px 18px; margin-bottom: 20px; border-radius: 12px; color: #6b4b06; box-shadow: 0 4px 14px rgba(146,99,5,.05); }
    .bc-review-banner > i { margin-top: 2px; color: #c27a08; font-size: 18px; }
    .bc-review-banner strong { color: #6b4b06; }
    .bc-review-banner p { margin: 3px 0 0; }
    .bc-review-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 14px; margin: 18px 0; }
    .bc-review-tile { background: #f6f9fc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 13px 15px; min-width: 0; }
    .bc-review-tile small { display: block; color: #64748b; margin-bottom: 5px; font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; }
    .bc-review-tile strong { color: #233247; }
    .bc-review-reference { font-family: monospace; overflow-wrap: anywhere; word-break: break-word; }
    .bc-review-badge { display: inline-block; padding: 5px 10px; border-radius: 999px; font-size: 11px; font-weight: 800; background: #fff0cc; color: #805500; letter-spacing: .015em; }
    .bc-review-badge.is-pending { background: #e0f2fe; color: #075985; }
    .bc-review-badge.is-failed { background: #fee2e2; color: #991b1b; }
    .bc-review-guidance { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 11px; padding: 17px 19px; margin: 18px 0; }
    .bc-review-guidance ol { padding-left: 20px; margin: 0; }
    .bc-review-guidance li + li { margin-top: 8px; }
    .bc-review-table { margin-bottom: 0; }
    .bc-review-table > thead > tr > th { color: #64748b; font-size: 11px; font-weight: 800; letter-spacing: .04em; text-transform: uppercase; border-bottom: 1px solid #dfe6ee; background: #f8fafc; }
    .bc-review-table > tbody > tr > td, .bc-review-table > thead > tr > th { padding: 14px 18px; vertical-align: middle; }
    .bc-review-table > tbody > tr:hover { background: #f8fbff; }
    .bc-review details { margin-top: 14px; }
    .bc-review summary { cursor: pointer; color: #286090; font-weight: 600; }
    .bc-review-error { white-space: pre-wrap; overflow-wrap: anywhere; margin-top: 10px; }
    .bc-review-search { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 16px; padding: 10px; border: 1px solid #dce5ef; border-radius: 11px; background: #f8fafc; }
    .bc-review-search input { max-width: 560px; min-width: 220px; flex: 1; border-radius: 8px; }
    .bc-review-search .btn, .bc-review-card .btn { border-radius: 8px; font-weight: 700; }
    .bc-review-empty { padding: 42px 22px; text-align: center; color: #64748b; }
    .bc-review-empty i { display: block; margin-bottom: 10px; color: #16a34a; font-size: 30px; }
    #sale-details { scroll-margin-top: 85px; }
    @media (max-width: 767px) {
        .bc-review-page { padding-top: 12px; }
        .bc-review-card-body { padding: 16px; }
        .bc-review-header { padding: 18px; }
        .bc-review-header h1 { font-size: 21px; }
        .bc-review-stats { grid-template-columns: 1fr; gap: 8px; }
        .bc-review-search .btn { width: 100%; }
    }
</style>
@endsection

@section('content')
@php
    $statusLabels = [
        'pending' => 'Waiting to sync',
        'failed' => 'Sync failed',
        'held' => 'Needs review',
        'posting' => 'Posting in progress',
        'processing' => 'Processing',
    ];
    $displayReference = fn ($key) => \App\Services\BusinessCentralSaleSubmission::displayReference($key);
    $cashierName = function ($id) use ($cashiers) {
        $user = $cashiers->get($id);
        return $user ? (trim($user->surname.' '.$user->first_name.' '.$user->last_name) ?: $user->username) : 'User #'.$id;
    };
@endphp
<div class="bc-review-page"><section class="content bc-review">
    <div class="bc-review-header">
        <div class="bc-review-brand">
            <span class="bc-review-brand-icon"><i class="fab fa-microsoft"></i></span>
            <div>
                <h1>Business Central sale review</h1>
                <p>Reconcile sales, payments and posting holds safely.</p>
            </div>
        </div>
        <a class="btn btn-default" href="{{ route('admin.dashboard') }}"><i class="fas fa-arrow-left"></i> Back to dashboard</a>
    </div>

    <div class="bc-review-stats">
        <div class="bc-review-stat"><i class="fas fa-clipboard-list"></i><div><strong>{{ $guards->count() }}</strong><small>Sales to review</small></div></div>
        <div class="bc-review-stat"><i class="fas fa-pause-circle"></i><div><strong>{{ $guards->where('status', 'held')->count() }}</strong><small>Held sales</small></div></div>
        <div class="bc-review-stat"><i class="fas fa-exclamation-triangle"></i><div><strong>{{ $guards->where('status', 'failed')->count() }}</strong><small>Failed syncs</small></div></div>
    </div>

    <div class="bc-review-banner">
        <i class="fas fa-shield-alt"></i>
        <div><strong>Avoid duplicate sales</strong><p>Do not post the same sale again while its outcome is uncertain. Check both the BC invoice and its payments first.</p></div>
    </div>

    @if(session('bc_sale_resolution'))
        <div id="bc-sale-resolution" class="alert alert-success" role="status">{{ session('bc_sale_resolution') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger" role="alert">
            @foreach($errors->all() as $error)<p>{{ $error }}</p>@endforeach
        </div>
    @endif

    @if($selected)
        @php
            $savedSale = isset($selected->transaction_id);
            $paymentMismatch = !empty($selected->last_error) && stripos($selected->last_error, 'Payment Method Code must be equal to') !== false;
        @endphp
        <div class="bc-review-card" id="sale-details" tabindex="-1">
            <div class="bc-review-card-body">
                <span class="bc-review-badge {{ $selected->status === 'failed' ? 'is-failed' : (in_array($selected->status, ['pending', 'posting', 'processing'], true) ? 'is-pending' : '') }}">{{ $statusLabels[$selected->status] ?? 'Needs review' }}</span>
                <h2 style="margin-top: 12px;">{{ $savedSale ? 'POS sale '.$selected->invoice_no : 'Sale not saved in POS' }}</h2>
                <p class="bc-review-muted">
                    @if($savedSale)
                        This sale is saved in POS. Review its BC status and payments before taking action.
                    @else
                        No saved POS sale was found for this submission. An administrator must reconcile it manually.
                    @endif
                </p>
                <div class="bc-review-grid">
                    <div class="bc-review-tile"><small>Cashier</small><strong>{{ $cashierName($selected->user_id) }}</strong></div>
                    <div class="bc-review-tile"><small>Last updated</small><strong>{{ \Carbon\Carbon::parse($selected->updated_at)->format('d M Y, H:i') }}</strong></div>
                    <div class="bc-review-tile"><small>Recorded BC invoice</small><strong>{{ $selected->bc_number ?? 'Not recorded in POS' }}</strong></div>
                </div>
                <details>
                    <summary>Technical reference for support</summary>
                    <p class="bc-review-muted">This unique reference cannot be decoded. Share it in full if support asks for it.</p>
                    <strong class="bc-review-reference">{{ $displayReference($selected->posting_key) }}</strong>
                </details>

                @if(!empty($selected->last_error))
                    <div class="bc-review-guidance">
                        <h3><i class="fas fa-exclamation-circle"></i> {{ $paymentMismatch ? 'Payment method does not match in BC' : 'Last synchronization issue' }}</h3>
                        @if($paymentMismatch)
                            <p>BC found an existing payment with a different payment method from the one POS attempted to use. Check the original POS payment, BC payment entry and configured payment method together before making any correction.</p>
                        @else
                            <p>BC did not complete synchronization. Review the error details and check the sale and its payments in both systems.</p>
                        @endif
                        <details><summary>Show technical error</summary><div class="bc-review-error">{{ $selected->last_error }}</div></details>
                    </div>
                @endif

                <div class="bc-review-guidance">
                    <h3>Business Central check</h3>
                    @if($bcError)
                        <p>{{ $bcError }}</p>
                    @elseif(($bcStatus['success'] ?? false) !== true || !isset($bcStatus['found']) || !is_bool($bcStatus['found']))
                        <p>BC returned an unclear response. Check the connection and investigate the sale manually.</p>
                    @elseif(!$bcStatus['found'])
                        <p>No posting record was found for this reference in BC. <strong>This does not prove that an invoice was not posted or that it is safe to retry.</strong></p>
                    @elseif(($bcStatus['completed'] ?? null) === true)
                        <p>BC reports that posting completed
                            @if(!empty($bcStatus['postedInvoiceNumber']))
                                for invoice <strong>{{ $bcStatus['postedInvoiceNumber'] }}</strong>
                            @endif
                            . Check the invoice and its payments separately.</p>
                    @elseif(($bcStatus['completed'] ?? null) === false)
                        <p>BC reports that posting is not complete. It may still be processing or require investigation; do not retry.</p>
                    @else
                        <p>BC returned an unclear posting status. Investigate the sale manually before taking action.</p>
                    @endif
                </div>

                @if($paymentReview)
                    <div class="bc-review-guidance">
                        <h3>Review original payment codes</h3>
                        <p>This sale has no saved BC payment plan. Check the original invoice, every receipt and any cash refund in BC. Enter the original BC Payment Method Codes, not the current branch defaults. This approval does not verify BC or release an existing sale hold. Sales without a confirmed BC invoice remain held.</p>
                        <ul>
                            @foreach($paymentReview['lines'] as $line)
                                <li>POS {{ $line->is_return ? 'change' : $line->method }}: {{ $line->amount }} (payment #{{ $line->id }})</li>
                            @endforeach
                            @foreach($paymentReview['receipts'] as $receipt)
                                <li>M-Pesa receipt {{ $receipt->mpesa_receipt_number }}: {{ $receipt->amount }}</li>
                            @endforeach
                        </ul>
                        <form method="post" action="{{ route('admin.settings.business-central.payment-plan') }}">
                            @csrf
                            <input type="hidden" name="transaction_id" value="{{ $selected->transaction_id }}">
                            <input type="hidden" name="signature" value="{{ $paymentReview['signature'] }}">
                            @foreach($paymentReview['modes'] as $mode)
                                <label for="review-code-{{ $mode }}">Original {{ $mode }} BC Payment Method Code</label>
                                <input id="review-code-{{ $mode }}" class="form-control" name="methods[{{ $mode }}]" maxlength="10" required>
                            @endforeach
                            <label for="bc-payment-review-reason" class="mt-2">How were the invoice and payments checked?</label>
                            <textarea id="bc-payment-review-reason" name="reason" class="form-control" rows="2" minlength="15" maxlength="1000" required></textarea>
                            <label style="display:block; margin-top:10px;">
                                <input type="checkbox" name="confirmed" value="1" required>
                                I checked the BC invoice, every payment and any refund, and confirmed these are the original codes. Eligible waiting or failed sales may retry automatically after approval.
                            </label>
                            <button type="submit" class="btn btn-warning">Approve original payment plan</button>
                        </form>
                    </div>
                @endif

                @if($selected->status === 'held' && \Illuminate\Support\Facades\Schema::hasTable('bc_sale_guard_resolutions'))
                    <div class="bc-review-guidance">
                        <h3>Release a verified unposted sale</h3>
                        <p>Only release after confirming that BC posting has stopped and no invoice, shipment or payment was posted for this sale. An absent guard alone is not proof. Saved POS sales may sync automatically after release.</p>
                        @if(!$savedSale && $snapshot !== null)
                            <p>If another sale used the same invoice number, do not release this guard. After checking BC and cash collection, the original cashier, if an administrator, can <a href="{{ action([\App\Http\Controllers\SellPosController::class, 'create'], ['bc_recovery' => $selected->posting_key]) }}">recover this cash sale with a new reference</a>.</p>
                        @endif
                        <form id="bc-sale-release-form" method="post" action="{{ route('admin.settings.business-central.sale-release') }}">
                            @csrf
                            <input type="hidden" name="reference" value="{{ $selected->posting_key }}">
                            @if($savedSale)<input type="hidden" name="transaction_id" value="{{ $selected->transaction_id }}">@endif
                            <label for="bc-release-reason">How was the sale checked?</label>
                            <textarea id="bc-release-reason" name="reason" class="form-control" rows="2" minlength="15" maxlength="1000" required>{{ old('reason') }}</textarea>
                            <label style="display:block; margin-top:10px;">
                                <input type="checkbox" name="confirmed" value="1" required>
                                I confirmed posting has stopped and no invoice, shipment or payment was posted for this sale.
                            </label>
                            <button type="submit" class="btn btn-warning">Release verified unposted sale</button>
                        </form>
                    </div>
                @endif

                <div class="bc-review-guidance">
                    <h3>What to do next</h3>
                    <ol>
                        <li>Find the POS sale and compare its customer, total and payments with Business Central.</li>
                        <li>Search BC for the invoice and any related payment entries, including the recorded BC invoice above if available.</li>
                        <li>If anything is missing or different, ask the BC administrator to reconcile it. Do not create another sale or payment until the original outcome is confirmed.</li>
                    </ol>
                    <p class="bc-review-muted" style="margin: 12px 0 0;">Waiting and failed sales may be retried by the scheduler. Held sales require verification; an absent BC posting record alone is not enough to release them.</p>
                </div>

                @if($snapshot !== null)
                    <details>
                        <summary>Submitted sale details for investigation</summary>
                        <p class="bc-review-muted">These submitted values are not proof of final POS or BC entries. Card details are excluded; check payments separately.</p>
                        <h3>Submitted items</h3>
                        @if($submittedItems->isEmpty())
                            <p class="bc-review-muted">No item details were retained for this submission.</p>
                        @else
                            <p class="bc-review-muted">Names and codes come from the current product catalog and may have changed since submission. Quantities and prices are submitted values.</p>
                            <div class="table-responsive">
                                <table class="table bc-review-table">
                                    <thead><tr><th>Item</th><th>Code</th><th>Quantity</th><th>Unit</th><th>Unit price incl. tax</th></tr></thead>
                                    <tbody>
                                    @foreach($submittedItems as $item)
                                        <tr>
                                            <td>
                                                {{ $item['product']->name ?? (isset($item['submitted']['product_id']) ? 'Product #'.$item['submitted']['product_id'].' (not available)' : 'Item not available') }}
                                                @if(($item['product']->type ?? null) === 'variable' && $item['variation'])
                                                    — {{ $item['variation']->name }}
                                                @endif
                                            </td>
                                            <td>{{ $item['variation']->sub_sku ?? $item['product']->sku ?? 'Not available' }}</td>
                                            <td>{{ $item['submitted']['quantity'] ?? 'Not recorded' }}</td>
                                            <td>{{ $item['unit']->short_name ?? 'Not recorded' }}</td>
                                            <td>{{ $item['submitted']['unit_price_inc_tax'] ?? 'Not recorded' }}</td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif
                        @foreach($snapshot as $name => $value)
                            @if(is_array($value))
                                <h3>{{ ucfirst(str_replace('_', ' ', $name)) }}</h3>
                                @foreach($value as $item)
                                    @if(is_array($item))
                                        <ul>
                                            @foreach($item as $field => $fieldValue)
                                                @if(is_scalar($fieldValue))
                                                    <li><strong>{{ ucfirst(str_replace('_', ' ', $field)) }}:</strong> {{ $fieldValue }}</li>
                                                @endif
                                            @endforeach
                                        </ul>
                                    @endif
                                @endforeach
                            @elseif(is_scalar($value))
                                <p><strong>{{ ucfirst(str_replace('_', ' ', $name)) }}:</strong> {{ $value }}</p>
                            @endif
                        @endforeach
                    </details>
                @endif
            </div>
        </div>
    @endif

    <div class="bc-review-card">
        <div class="bc-review-card-body">
            <div class="bc-review-card-header">
                <div><h2>Sales requiring attention</h2><p class="bc-review-muted">Showing up to 100 recent sales. Select a sale for its status and next steps.</p></div>
                <span class="bc-review-badge">{{ $guards->count() }} shown</span>
            </div>
            <form class="bc-review-search" method="get" action="{{ route('admin.settings.business-central.sale-review') }}">
                <label class="sr-only" for="bc-review-reference">Full sale reference</label>
                <input class="form-control" id="bc-review-reference" name="reference" placeholder="Paste full sale reference" required>
                <button class="btn btn-primary" type="submit">Find reference</button>
            </form>
        </div>
        @if($guards->isEmpty())
            <div class="bc-review-empty"><i class="fas fa-check-circle"></i><strong>No unsynced or held sales were found.</strong></div>
        @else
            <div class="table-responsive">
                <table class="table table-hover bc-review-table">
                    <thead><tr><th>POS sale</th><th>Cashier</th><th>Status</th><th>Last updated</th><th><span class="sr-only">Action</span></th></tr></thead>
                    <tbody>
                    @foreach($guards as $guard)
                        <tr>
                            <td>
                                <strong>{{ $guard->invoice_no ?? 'Not saved in POS' }}</strong>
                                @if(empty($guard->invoice_no))
                                    <details><summary>Technical reference</summary><small class="bc-review-reference">{{ $displayReference($guard->posting_key) }}</small></details>
                                @endif
                            </td>
                            <td>{{ $cashierName($guard->user_id) }}</td>
                            <td><span class="bc-review-badge {{ $guard->status === 'failed' ? 'is-failed' : (in_array($guard->status, ['pending', 'posting', 'processing'], true) ? 'is-pending' : '') }}">{{ !empty($guard->payment_review_required) ? 'Payment review required' : ($statusLabels[$guard->status] ?? 'Needs review') }}</span></td>
                            <td>{{ \Carbon\Carbon::parse($guard->updated_at)->format('d M Y, H:i') }}</td>
                            <td><a class="btn btn-default btn-sm" href="{{ route('admin.settings.business-central.sale-review', ['reference' => $guard->posting_key]) }}#sale-details">{{ $selected && $selected->posting_key === $guard->posting_key ? 'Viewing details above' : 'Review' }} <span class="sr-only">{{ $guard->invoice_no ?? $displayReference($guard->posting_key) }}</span></a></td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</section></div>
@endsection

@section('javascript')
<script>
    $(function() {
        var notice = document.getElementById('bc-sale-resolution');
        if (notice && typeof window.showToast === 'function') {
            window.showToast('success', notice.textContent);
            notice.remove();
        }

        var form = document.getElementById('bc-sale-release-form');
        if (form) {
            var confirming = false;
            form.addEventListener('submit', function(event) {
                event.preventDefault();
                if (confirming) return;
                confirming = true;
                window.confirmAction('Release this verified unposted sale?').then(function(confirmed) {
                    if (confirmed) HTMLFormElement.prototype.submit.call(form);
                    else confirming = false;
                });
            });
        }
    });
</script>
@endsection
