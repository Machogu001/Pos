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

    async function searchReceipts(row) {
        var picker = row.querySelector('.mpesa-receipt-picker');
        var results = picker.querySelector('.mpesa-receipt-results');
        var location = document.getElementById('location_id').value;
        var amountInput = row.querySelector('.payment-amount');
        var searchedAmount = picker.querySelector('.mpesa-receipt-search').value.trim();
        var amount = searchedAmount || amountInput.value;
        results.textContent = messages.loading;
        try {
            var url = new URL(picker.dataset.url, window.location.origin);
            url.searchParams.set('location_id', location);
            url.searchParams.set('amount', String(__read_number($('<input>').val(amount))));
            var response = await fetch(url, { headers: { Accept: 'application/json' } });
            var data = await response.json();
            if (!response.ok) throw new Error(data.message || messages.failed);
            results.replaceChildren();
            data.receipts.forEach(function (receipt) {
                var button = document.createElement('button');
                button.type = 'button';
                button.className = 'btn btn-default btn-block';
                button.textContent = [receipt.mpesa_receipt_number, receipt.amount, receipt.payer_name,
                    receipt.phone_number, receipt.paid_at].filter(Boolean).join(' | ');
                button.addEventListener('click', function () {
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
                    row.querySelector('.mpesa-phone').value = receipt.phone_number;
                    var amount = row.querySelector('.payment-amount');
                    __write_number($(amount), Number(receipt.amount));
                    amount.readOnly = true;
                    $(amount).trigger('change');
                    row.querySelector('.check-mpesa-status').disabled = true;
                    row.querySelector('.mpesa-status-badge').textContent = messages.confirmed + ' - ' + receipt.mpesa_receipt_number;
                    picker.classList.add('hide');
                    calculate_balance_due();
                });
                results.appendChild(button);
            });
            if (data.receipts.length === 0) results.textContent = messages.empty;
        } catch (error) {
            results.textContent = error.message || messages.failed;
            toastr.error(error.message || messages.failed);
        }
    }

    modal.addEventListener('click', function (event) {
        var find = event.target.closest('.find-mpesa-receipt');
        var search = event.target.closest('.search-mpesa-receipts');
        if (!find && !search) return;
        var row = (find || search).closest('.payment_row');
        row.querySelector('.mpesa-receipt-picker').classList.remove('hide');
        searchReceipts(row);
    });
    modal.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' && event.target.matches('.mpesa-receipt-search')) {
            event.preventDefault();
            searchReceipts(event.target.closest('.payment_row'));
        }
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
        if (this.value !== 'mpesa' && row.querySelector('.mpesa_payment_id')?.value) {
            window.resetMpesaRowState(row, { clearPhone: false });
        }
    });
});
