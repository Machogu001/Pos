document.addEventListener('DOMContentLoaded', function () {
    var modal = document.getElementById('modal_payment');
    if (!modal) return;
    var messages = JSON.parse(modal.dataset.receiptMessages);

    async function searchReceipts(row) {
        var picker = row.querySelector('.mpesa-receipt-picker');
        var results = picker.querySelector('.mpesa-receipt-results');
        var location = document.getElementById('location_id').value;
        results.textContent = messages.loading;
        try {
            var url = new URL(picker.dataset.url, window.location.origin);
            url.searchParams.set('location_id', location);
            url.searchParams.set('search', picker.querySelector('.mpesa-receipt-search').value.trim());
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
                    if (__read_number($('#in_balance_due')) > 0.001) {
                        $('#mpesa_multipay').prop('checked', true).trigger('change');
                        toastr.info(messages.partial);
                    }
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
