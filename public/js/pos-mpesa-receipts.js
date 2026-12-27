document.addEventListener('DOMContentLoaded', function () {
    var modal = document.getElementById('modal_payment');
    if (!modal) return;
    var messages = JSON.parse(modal.dataset.receiptMessages);
    var approvalState = null;

    window.posClearMpesaChangeApproval = function (form) {
        $(form).find('input[name="mpesa_change_approval"], input[name="mpesa_change_given"], input[name="mpesa_excess_retained"]').remove();
        approvalState = null;
    };

    function approvalSnapshot(form) {
        return JSON.stringify([modal.dataset.bcRetainMpesaExcess, $(form).serializeArray().filter(function (field) {
            return /^payment\[/.test(field.name) || ['contact_id', 'location_id', 'final_total', 'change_return', 'change_return_id'].includes(field.name);
        })]);
    }

    window.posApproveMpesaChange = function (form) {
        var total = Math.round(__read_number($('#final_total_input')) * 100);
        var paid = 0;
        var cash = 0;
        var manual = 0;
        $('#payment_rows_div .payment_row').each(function () {
            var row = $(this);
            var amount = Math.round(__read_number(row.find('.payment-amount').first()) * 100);
            paid += amount;
            if (row.find('.payment_types_dropdown').first().val() === 'cash') cash += amount;
            if (row.find('.payment_types_dropdown').first().val() === 'mpesa'
                && (row.find('.mpesa_payment_id').val()
                    || (row.find('.mpesa_receipt_number').val() && !row.find('.checkout_request_id').val()))) manual += amount;
        });
        if (manual <= 0 || paid - total - cash <= 0) {
            window.posClearMpesaChangeApproval(form);
            return true;
        }
        var snapshot = approvalSnapshot(form);
        if (approvalState && approvalState.snapshot === snapshot && approvalState.approved) return true;
        if (approvalState && approvalState.pending) return false;
        window.posClearMpesaChangeApproval(form);
        if (typeof Swal === 'undefined' || typeof Swal.fire !== 'function' || typeof window.__pos_supervisor_approval !== 'function') {
            toastr.error(messages.approvalUnavailable);
            return false;
        }
        approvalState = { snapshot: snapshot, pending: true };
        var details = {};
        $(form).serializeArray().forEach(function (field) {
            if (/^payment\[/.test(field.name) || field.name === 'change_return_id') details[field.name] = field.value;
        });
        details.contact_id = $('#customer_id').val();
        details.final_total = __read_number($('#final_total_input'));
        var retainExcess = modal.dataset.bcRetainMpesaExcess === '1';
        details.change_return = (retainExcess ? Math.min(paid - total, cash) : paid - total) / 100;
        var confirmation = retainExcess ? Promise.resolve({ isConfirmed: true }) : Swal.fire({
            target: $(modal).hasClass('in') ? modal : document.body,
            title: messages.giveChange.replace(':amount', __currency_trans_from_en((paid - total) / 100, true)),
            showCancelButton: true,
            confirmButtonText: messages.yes,
            cancelButtonText: messages.no,
        });
        confirmation.then(function (answer) {
            if (!answer.isConfirmed) return null;
            if (approvalSnapshot(form) !== snapshot) {
                toastr.error(messages.approvalChanged);
                return null;
            }
            $('#change_return_method').val('cash').trigger('change');
            details['payment[change_return][method]'] = 'cash';
            snapshot = approvalSnapshot(form);
            return window.__pos_supervisor_approval('mpesa_overpayment', null, null, $('#location_id').val(), details);
        }).then(function (approval) {
            if (!approval || !approval.success || !approval.token) {
                window.posClearMpesaChangeApproval(form);
                return;
            }
            if (approvalSnapshot(form) !== snapshot) {
                window.posClearMpesaChangeApproval(form);
                toastr.error(messages.approvalChanged);
                return;
            }
            $('<input>', { type: 'hidden', name: 'mpesa_change_approval', value: approval.token }).appendTo(form);
            $('<input>', { type: 'hidden', name: retainExcess ? 'mpesa_excess_retained' : 'mpesa_change_given', value: '1' }).appendTo(form);
            approvalState = { snapshot: snapshot, approved: true };
            $(form).submit();
        }).catch(function (error) {
            window.posClearMpesaChangeApproval(form);
            console.error('M-Pesa supervisor approval failed:', error);
            toastr.error(messages.approvalUnavailable);
        });
        return false;
    };

    window.posEnsureMpesaCheckout = function (form) {
        var pendingRows = Array.from(form.querySelectorAll('.payment_row')).filter(function (row) {
            var method = row.querySelector('.payment_types_dropdown');
            var amount = row.querySelector('.payment-amount');
            if (!method || method.value !== 'mpesa' || !amount || __read_number($(amount)) <= 0) return false;
            var selectedReceipt = row.querySelector('.mpesa_payment_id')?.value
                && row.querySelector('.mpesa_receipt_number')?.value;
            var confirmedStk = row.querySelector('.checkout_request_id')?.value
                && row.querySelector('.mpesa_status')?.value === 'paid'
                && row.querySelector('.mpesa_receipt_number')?.value;
            return !selectedReceipt && !confirmedStk;
        });
        if (pendingRows.length === 0) return true;

        var initiated = false;
        pendingRows.forEach(function (row) {
            var send = row.querySelector('.send-mpesa-stk');
            var checkout = row.querySelector('.checkout_request_id')?.value;
            var status = row.querySelector('.mpesa_status')?.value;
            if (send && (!checkout || ['failed', 'error'].includes(status)) && !send.disabled
                && row.dataset.mpesaFinalizeInitiated !== '1') {
                row.dataset.mpesaFinalizeInitiated = '1';
                initiated = true;
                send.click();
            }
        });
        if (!initiated) {
            toastr.info(messages.waiting || 'Wait for M-Pesa payment confirmation before finalizing.');
        }
        return false;
    };

    function selectReceipt(row, receipt, automatic) {
        var checkout = row.querySelector('.checkout_request_id')?.value;
        var status = row.querySelector('.mpesa_status')?.value;
        if (row.dataset.mpesaRequestActive === '1' || (checkout && !['failed', 'error'].includes(status))) {
            toastr.info(messages.stkInProgress);
            return;
        }
        var duplicate = Array.from(modal.querySelectorAll('.mpesa_payment_id')).some(function (input) {
            return input !== row.querySelector('.mpesa_payment_id') && input.value === String(receipt.id);
        });
        if (duplicate) {
            toastr.error(messages.used);
            return;
        }
        window.resetMpesaRowState(row, { clearPhone: false });
        row.querySelector('.mpesa_payment_id').value = receipt.id;
        row.querySelector('.mpesa_receipt_number').value = receipt.mpesa_receipt_number;
        row.querySelector('.mpesa_status').value = 'paid';
        row.querySelector('.mpesa-phone').value = receipt.phone_number || '';
        var amount = row.querySelector('.payment-amount');
        __write_number($(amount), Number(receipt.amount));
        amount.readOnly = true;
        row.querySelector('.check-mpesa-status').disabled = true;
        row.querySelector('.mpesa-status-badge').textContent = messages.confirmed + ' - ' + receipt.mpesa_receipt_number;
        var payer = row.querySelector('.mpesa-payer-details');
        if (payer) {
            payer.textContent = receipt.payer_name && String(receipt.payer_name).trim()
                ? messages.payerName + ': ' + String(receipt.payer_name).trim() + (automatic ? ' — ' + messages.autoMatched : '')
                : messages.payerUnknown;
        }
        row.querySelector('.clear-mpesa-receipt')?.classList.remove('hide');
        if (automatic) row.dataset.c2bAutoSelected = '1';
        row.querySelector('.mpesa-receipt-picker').classList.add('hide');
        $(amount).trigger('change');
        calculate_balance_due();
    }

    var autoScanActive = false;
    var autoScanGeneration = 0;
    var autoScanTimer = null;
    var autoRequestActive = false;
    var autoAbort = null;
    var manualSearchTimers = new WeakMap();

    function cancelManualSearch(row) {
        window.clearTimeout(manualSearchTimers.get(row));
        manualSearchTimers.delete(row);
    }

    function searchKinds(value) {
        return {
            amount: /^\d{1,8}(?:\.\d{1,2})?$/.test(value) && Number(value) > 0,
            code: /^[a-z0-9]{4,20}$/i.test(value),
        };
    }

    function autoCandidate() {
        if (!autoScanActive) return null;
        var rows = modal.querySelectorAll('#payment_rows_div .payment_row');
        if (rows.length !== 1) return null;
        var row = rows[0];
        var method = row.querySelector('.payment_types_dropdown');
        var amount = row.querySelector('.payment-amount');
        var location = document.getElementById('location_id');
        var total = document.getElementById('final_total_input');
        if (!method || method.value !== 'mpesa' || !amount || !location || !location.value || !total
            || !row.querySelector('.mpesa-receipt-picker') || row.dataset.c2bManualSearch === '1'
            || row.dataset.mpesaRequestActive === '1' || row.querySelector('.checkout_request_id')?.value
            || row.querySelector('.mpesa_payment_id')?.value || row.querySelector('.mpesa_receipt_number')?.value) return null;
        var totalCents = Math.round(__read_number($(total)) * 100);
        if (totalCents <= 0 || Math.round(__read_number($(amount)) * 100) !== totalCents) return null;
        return { row: row, location: location.value, cents: totalCents };
    }

    function sameAutoCandidate(candidate) {
        var current = autoCandidate();
        return current && current.row === candidate.row && current.location === candidate.location
            && current.cents === candidate.cents;
    }

    async function searchReceipts(row, candidate) {
        var picker = row.querySelector('.mpesa-receipt-picker');
        var results = picker.querySelector('.mpesa-receipt-results');
        var location = candidate ? candidate.location : document.getElementById('location_id').value;
        var amountInput = row.querySelector('.payment-amount');
        var searched = picker.querySelector('.mpesa-receipt-search').value.trim().toUpperCase();
        var kinds = searchKinds(searched);
        var sequence = Number(row.dataset.receiptSearchSequence || 0) + 1;
        var generation = autoScanGeneration;
        var abort = candidate ? new AbortController() : null;
        if (abort) autoAbort = abort;
        var timeout = abort ? window.setTimeout(function () { abort.abort(); }, 10000) : null;
        row.dataset.receiptSearchSequence = String(sequence);
        if (!candidate && searched && !kinds.amount && !kinds.code) {
            results.textContent = messages.searchInvalid;
            return;
        }
        if (!candidate || !results.textContent) results.textContent = messages.loading;
        try {
            var url = new URL(picker.dataset.url, window.location.origin);
            url.searchParams.set('location_id', location);
            if (!candidate && searched) {
                url.searchParams.set('search', searched);
            } else {
                url.searchParams.set('amount', String(candidate ? candidate.cents / 100 : __read_number($(amountInput))));
            }
            var options = { headers: { Accept: 'application/json' } };
            if (abort) options.signal = abort.signal;
            var response = await fetch(url, options);
            var data = await response.json();
            if (row.dataset.receiptSearchSequence !== String(sequence)
                || (candidate && (generation !== autoScanGeneration || !sameAutoCandidate(candidate)))) return;
            if (!response.ok || !Array.isArray(data.receipts)) throw new Error(data.message || messages.failed);
            if (candidate && data.receipts.length === 1) {
                var match = data.receipts[0];
                if (match.id && match.mpesa_receipt_number && typeof match.payer_name === 'string'
                    && match.payer_name.trim() && Math.round(Number(match.amount) * 100) === candidate.cents) {
                    selectReceipt(row, match, true);
                    return;
                }
            }
            var fingerprint = candidate ? JSON.stringify(data.receipts) : '';
            if (candidate && row.dataset.c2bResultsFingerprint === fingerprint) return;
            row.dataset.c2bResultsFingerprint = fingerprint;
            results.replaceChildren();
            if (candidate && data.receipts.length > 1) {
                var notice = document.createElement('p');
                notice.textContent = messages.multipleMatches;
                results.appendChild(notice);
            }
            data.receipts.forEach(function (receipt) {
                var button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-default btn-block';
                var name = typeof receipt.payer_name === 'string' && receipt.payer_name.trim()
                    ? receipt.payer_name.trim() : messages.payerUnknown;
                var matchLabels = [];
                if (!candidate && searched) {
                    if (kinds.amount && Math.round(Number(receipt.amount) * 100) === Math.round(Number(searched) * 100)) {
                        matchLabels.push(messages.amountMatch);
                    }
                    var code = String(receipt.mpesa_receipt_number || '').toUpperCase();
                    if (kinds.code && (code.startsWith(searched) || code.endsWith(searched))) {
                        matchLabels.push(messages.codeMatch);
                    }
                }
                button.textContent = [matchLabels.join(', '), receipt.mpesa_receipt_number, receipt.amount, name,
                    receipt.phone_number, receipt.paid_at].filter(Boolean).join(' | ');
                button.addEventListener('click', function () {
                    row.dataset.c2bManualSearch = '1';
                    autoScanGeneration++;
                    selectReceipt(row, receipt, false);
                });
                results.appendChild(button);
            });
            if (data.receipts.length === 0) results.textContent = messages.empty;
        } catch (error) {
            if (row.dataset.receiptSearchSequence !== String(sequence)
                || (candidate && (generation !== autoScanGeneration || !sameAutoCandidate(candidate)))) return;
            delete row.dataset.c2bResultsFingerprint;
            results.textContent = error.name === 'AbortError' ? messages.failed : (error.message || messages.failed);
            if (!candidate) toastr.error(error.message || messages.failed);
        } finally {
            if (timeout) window.clearTimeout(timeout);
            if (autoAbort === abort) autoAbort = null;
        }
    }

    function scanAutomatically() {
        var candidate = autoCandidate();
        if (!candidate || autoRequestActive) return;
        candidate.row.querySelector('.mpesa-receipt-picker').classList.remove('hide');
        autoRequestActive = true;
        searchReceipts(candidate.row, candidate).finally(function () {
            autoRequestActive = false;
        });
    }

    $(modal).on('shown.bs.modal', function () {
        autoScanActive = true;
        autoScanGeneration++;
        scanAutomatically();
        autoScanTimer = window.setInterval(scanAutomatically, 5000);
    }).on('hidden.bs.modal', function () {
        autoScanActive = false;
        autoScanGeneration++;
        if (autoAbort) autoAbort.abort();
        window.clearInterval(autoScanTimer);
        modal.querySelectorAll('#payment_rows_div .payment_row').forEach(function (row) {
            cancelManualSearch(row);
            row.dataset.receiptSearchSequence = String(Number(row.dataset.receiptSearchSequence || 0) + 1);
            if (row.dataset.c2bAutoSelected === '1') {
                window.resetMpesaRowState(row, { clearPhone: true });
            }
            delete row.dataset.c2bManualSearch;
            delete row.dataset.c2bResultsFingerprint;
        });
    });

    modal.addEventListener('click', function (event) {
        var find = event.target.closest('.find-mpesa-receipt');
        var search = event.target.closest('.search-mpesa-receipts');
        var clear = event.target.closest('.clear-mpesa-receipt');
        if (clear) {
            var selectedRow = clear.closest('.payment_row');
            cancelManualSearch(selectedRow);
            selectedRow.dataset.c2bManualSearch = '1';
            autoScanGeneration++;
            window.resetMpesaRowState(selectedRow, { clearPhone: true });
            return;
        }
        if (!find && !search) return;
        var row = (find || search).closest('.payment_row');
        cancelManualSearch(row);
        row.dataset.c2bManualSearch = '1';
        autoScanGeneration++;
        row.querySelector('.mpesa-receipt-picker').classList.remove('hide');
        searchReceipts(row);
    });
    modal.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' && event.target.matches('.mpesa-receipt-search')) {
            event.preventDefault();
            var row = event.target.closest('.payment_row');
            cancelManualSearch(row);
            row.dataset.c2bManualSearch = '1';
            autoScanGeneration++;
            searchReceipts(row);
        }
    });
    modal.addEventListener('input', function (event) {
        if (event.target.matches('.mpesa-receipt-search')) {
            var picker = event.target.closest('.mpesa-receipt-picker');
            var row = event.target.closest('.payment_row');
            cancelManualSearch(row);
            row.dataset.c2bManualSearch = '1';
            row.dataset.receiptSearchSequence = String(Number(row.dataset.receiptSearchSequence || 0) + 1);
            picker.querySelector('.mpesa-receipt-results').replaceChildren();
            autoScanGeneration++;
            var value = event.target.value.trim();
            if (!value) {
                picker.querySelector('.mpesa-receipt-results').textContent = messages.searchInvalid;
                return;
            }
            manualSearchTimers.set(row, window.setTimeout(function () {
                manualSearchTimers.delete(row);
                if (row.isConnected) searchReceipts(row);
            }, 300));
        } else if (event.target.matches('.payment-amount')) {
            autoScanGeneration++;
        }
    });
    $(document).on('input change', '#location_id, #final_total_input', function () {
        autoScanGeneration++;
        var locationChanged = this.id === 'location_id';
        modal.querySelectorAll('#payment_rows_div .payment_row').forEach(function (row) {
            if (locationChanged) {
                cancelManualSearch(row);
                row.dataset.receiptSearchSequence = String(Number(row.dataset.receiptSearchSequence || 0) + 1);
                row.querySelector('.mpesa-receipt-results')?.replaceChildren();
                delete row.dataset.c2bResultsFingerprint;
            }
            if (row.dataset.c2bAutoSelected === '1'
                || (locationChanged && row.querySelector('.mpesa_payment_id')?.value)) {
                window.resetMpesaRowState(row, { clearPhone: true });
            }
        });
        scanAutomatically();
    });
    $('#mpesa_multipay').on('change', function () {
        if (this.checked && $('#payment_rows_div .payment_row').length === 1) {
            $('#add-payment-row').trigger('click');
        } else if (!this.checked && $('#payment_rows_div .payment_row').length > 1) {
            this.checked = true;
            toastr.info(messages.removeExtra);
        }
    });
    $(document).on('change', '.payment_types_dropdown', function () {
        var row = this.closest('.payment_row');
        if (!row) return;
        autoScanGeneration++;
        if (this.value !== 'mpesa' && row.querySelector('.mpesa_payment_id')?.value) {
            window.resetMpesaRowState(row, { clearPhone: false });
        }
        if (this.value === 'mpesa') {
            delete row.dataset.c2bManualSearch;
            scanAutomatically();
        }
    });
});
