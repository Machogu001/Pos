var global_brand_id = null;
var global_p_category_id = null;

function bcPricingCheckoutConfig(form) {
    return $(form).find('.bc-pricing-checkout-config').first();
}

function bcPricingCheckoutItems(form) {
    var items = {};
    var valid = true;
    $(form).find('#pos_table tbody tr.product_row').each(function() {
        var row = $(this);
        var key = String(row.attr('data-row_index'));
        var variationId = parseInt(row.find('.row_variation_id').first().val(), 10);
        var quantity = __read_number(row.find('.pos_quantity').first());
        var item = { variation_id: variationId, quantity: quantity };
        var unit = row.find('select.sub_unit').first().val();
        if (unit) item.unit_id = parseInt(unit, 10);

        var discount = __read_number(row.find('.row_discount_amount').first());
        if (discount > 0 && row.find('.bc-manual-discount').first().val() === '1') {
            if (row.find('.row_discount_type').first().val() !== 'percentage') {
                valid = false;
                return;
            }
            item.line_discount_percent = discount;
        }
        if (row.find('.bc-manual-price').first().val() === '1') {
            item.unit_price_override = __read_number(row.find('.pos_unit_price').first());
        }

        if (key === 'undefined' || key === 'null' || !Number.isInteger(variationId)
            || !Number.isFinite(quantity) || quantity <= 0) {
            valid = false;
            return;
        }
        items[key] = item;
    });

    return { items: items, valid: valid && Object.keys(items).length > 0 };
}

function bcPricingCheckoutRequest(form) {
    var config = bcPricingCheckoutConfig(form);
    var items = bcPricingCheckoutItems(form);
    var dateValue = $('#transaction_date').val() || '';
    var date = dateValue ? moment(dateValue, moment_date_format + ' ' + moment_time_format).format('YYYY-MM-DD') : moment().format('YYYY-MM-DD');
    var request = {
        location_id: parseInt($(form).find('#location_id').val(), 10),
        contact_id: parseInt($(form).find('#customer_id').val(), 10),
        date: date,
        items: items.items
    };

    return {
        url: config.data('url'),
        request: request,
        valid: items.valid && Number.isInteger(request.location_id) && Number.isInteger(request.contact_id)
            && moment(date, 'YYYY-MM-DD', true).isValid(),
        signature: JSON.stringify(request)
    };
}

function bcMarkPricingQuoteStale(form) {
    if (!bcPricingCheckoutConfig(form).length || $(form).data('bc-applying-pricing-quote')) return;
    $(form).removeData('bc-pricing-quote-signature');
    $(form).find('#pos_table tbody tr.product_row').each(function() {
        var row = $(this);
        row.removeAttr('data-bc-bonus-quantity');
        row.find('.bonus-help').hide().find('.bonus-help-text').text('');
    });
}

function bcSchedulePricingQuote(form) {
    form = $(form);
    if (!bcPricingCheckoutConfig(form).length || form.data('bc-applying-pricing-quote')) return;
    clearTimeout(form.data('bc-pricing-quote-timer'));
    bcMarkPricingQuoteStale(form);
    if (!form.find('#pos_table tbody tr.product_row').length) {
        form.find('.bc-pricing-checkout-status').text('').attr('hidden', true);
        return;
    }
    form.data('bc-pricing-quote-timer', setTimeout(function() {
        form.removeData('bc-pricing-quote-timer');
        if (form.data('bc-pricing-quote-pending')) {
            form.data('bc-pricing-quote-refresh-needed', true);
            return;
        }
        var requestData = bcPricingCheckoutRequest(form);
        if (!requestData.valid) {
            form.find('.bc-pricing-checkout-status')
                .text('Select a customer and enter valid quantities to update BC prices.')
                .removeAttr('hidden');
            return;
        }
        if (form.data('bc-pricing-quote-signature') === requestData.signature) return;
        bcRefreshPricingQuote(form, requestData, true);
    }, 350));
}

function bcApplyPricingQuote(form, quote, requestData) {
    var rows = $(form).find('#pos_table tbody tr.product_row');
    var lines = quote.lines || {};
    var keys = Object.keys(requestData.request.items);
    if (Object.keys(lines).length !== rows.length || keys.length !== rows.length) {
        throw new Error('Business Central returned a different set of sale lines. Refresh the item list and try again.');
    }

    $(form).data('bc-applying-pricing-quote', true);
    try {
        keys.forEach(function(key, index) {
            var row = rows.filter(function() {
                return String($(this).attr('data-row_index')) === String(key);
            }).first();
            var line = lines[index];
            if (!line) {
                throw new Error('Business Central returned a different set of sale lines. Refresh the item list and try again.');
            }
            var quantity = Number(line.quantity);
            if (!row.length || !Number.isFinite(quantity) || quantity <= 0
                || quantity !== Number(requestData.request.items[key].quantity)
                || Number(line.variationId) !== Number(requestData.request.items[key].variation_id)
                || !line.amounts || !Number.isFinite(Number(line.amounts.gross))
                || !Number.isFinite(Number(line.amounts.vat))) {
                throw new Error('Business Central returned an invalid price line. Refresh the quote and try again.');
            }

            var tax = row.find('select.tax_id').first();
            if (tax.length && !tax.find('option').filter(function() {
                return String($(this).val()) === String(line.taxId);
            }).length) {
                throw new Error('The BC VAT rate is not available in POS. Synchronize BC VAT and try again.');
            }
            tax.val(line.taxId);
            row.find('input[name$="[tax_id]"]').not(tax).val(line.taxId);
            __write_number(row.find('.pos_unit_price').first(), Number(line.unitPrice));
            __write_number(row.find('.pos_unit_price_inc_tax').first(), Number(line.amounts.gross) / quantity);
            __write_number(row.find('.item_tax').first(), Number(line.amounts.vat) / quantity);
            __write_number(row.find('.row_discount_amount').first(), Number(line.lineDiscountPercent || 0));
            if (Number(line.lineDiscountPercent || 0) > 0) {
                row.find('.row_discount_type').val('percentage');
            }

            var total = row.find('.bc_line_total').first();
            if (!total.length) {
                total = $('<input>', {
                    type: 'hidden',
                    name: 'products[' + key + '][bc_line_total]',
                    class: 'bc_line_total'
                }).appendTo(row);
            }
            total.val(Number(line.amounts.gross));
            __write_number(row.find('.pos_line_total').first(), Number(line.amounts.gross), false);
            row.find('.pos_line_total_text').text(__currency_trans_from_en(Number(line.amounts.gross), true));
            row.attr('data-bc-bonus-quantity', Number(line.bonusQuantity || 0));
            var bonusHelp = row.find('.bonus-help');
            var bonusHelpText = row.find('.bonus-help-text');
            if (Number(line.bonusQuantity || 0) > 0) {
                bonusHelp.show();
                bonusHelpText.text('BC bonus: ' + __currency_trans_from_en(Number(line.bonusQuantity), false) + ' free');
            } else {
                bonusHelp.hide();
                bonusHelpText.text('');
            }
        });

        pos_total_row();
        var calculatedTotal = __read_number($(form).find('#final_total_input'));
        if (Math.abs(calculatedTotal - Number(quote.total)) > 0.00001) {
            throw new Error('The POS total does not match the BC quote. Remove invoice-level discounts or charges and refresh.');
        }
        __write_number($(form).find('#final_total_input'), Number(quote.total));
        $(form).find('span#total_payable').text(__currency_trans_from_en(Number(quote.total), true));
        if (typeof calculate_balance_due === 'function') calculate_balance_due();
    } finally {
        $(form).removeData('bc-applying-pricing-quote');
    }
}

function bcRefreshPricingQuote(form, requestData, automatic) {
    if ($(form).data('bc-pricing-quote-pending')) return Promise.resolve(false);
    if (!requestData.valid) {
        toastr.error('Add valid sale items and select a BC-mapped customer before requesting a quote.');
        return Promise.resolve(false);
    }
    $(form).data('bc-pricing-quote-pending', true);
    return $.ajax({
        method: 'POST',
        url: requestData.url,
        data: requestData.request,
        headers: { 'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content') },
        dataType: 'json'
    }).then(function(response) {
        if (!response || response.success !== true || !response.data || response.data.checkoutReady !== true) {
            throw new Error(response && response.message
                ? response.message
                : response && response.data && response.data.checkoutBlockReason
                ? response.data.checkoutBlockReason
                : 'Business Central pricing checkout is not ready. Contact an administrator.');
        }
        if (bcPricingCheckoutRequest(form).signature !== requestData.signature) {
            $(form).data('bc-pricing-quote-refresh-needed', true);
            return false;
        }
        bcApplyPricingQuote(form, response.data, requestData);
        var updatedRequest = bcPricingCheckoutRequest(form);
        $(form).data('bc-pricing-quote-signature', updatedRequest.signature);
        var status = response.data.warning || '';
        $(form).find('.bc-pricing-checkout-status')
            .text(status)
            .attr('hidden', status ? null : true);
        if (!automatic) toastr.info('BC prices refreshed. Review the total and payment, then submit the sale again.');
        return true;
    }).catch(function(xhr) {
        if (bcPricingCheckoutRequest(form).signature !== requestData.signature) {
            $(form).data('bc-pricing-quote-refresh-needed', true);
            return false;
        }
        var message = xhr && xhr.responseJSON && xhr.responseJSON.message
            ? xhr.responseJSON.message
            : (xhr && xhr.message ? xhr.message : 'Unable to refresh the Business Central quote.');
        $(form).find('.bc-pricing-checkout-status').text(message).removeAttr('hidden');
        toastr.error(message);
        return false;
    }).then(function(result) {
        $(form).removeData('bc-pricing-quote-pending');
        if ($(form).data('bc-pricing-quote-refresh-needed')) {
            $(form).removeData('bc-pricing-quote-refresh-needed');
            bcSchedulePricingQuote(form);
        }
        return result;
    });
}

$(document).on('input change', '#customer_id, #transaction_date, #select_location_id, #pos_table .pos_quantity, #pos_table select.sub_unit, #pos_table .pos_unit_price, #pos_table .pos_unit_price_inc_tax, #pos_table .row_discount_amount, #pos_table .row_discount_type', function() {
    var form = $(this).closest('form');
    if (!form.length && this.id === 'select_location_id') {
        form = $('form#add_pos_sell_form, form#edit_pos_sell_form, form#add_sell_form, form#edit_sell_form').first();
    }
    if (!bcPricingCheckoutConfig(form).length || form.data('bc-applying-pricing-quote')) return;
    if ($(this).hasClass('pos_unit_price') || $(this).hasClass('pos_unit_price_inc_tax')) {
        $(this).closest('tr').find('.bc-manual-price').val('1');
    }
    if ($(this).hasClass('row_discount_amount') || $(this).hasClass('row_discount_type')) {
        $(this).closest('tr').find('.bc-manual-discount').val('1');
    }
    bcSchedulePricingQuote(form);
});

$(document).on('submit', 'form#add_sell_form, form#edit_sell_form, form#add_pos_sell_form, form#edit_pos_sell_form', function(event) {
    var form = $(this);
    if (!bcPricingCheckoutConfig(form).length) return;
    if (form.data('bc-pricing-quote-pending')) {
        event.preventDefault();
        event.stopImmediatePropagation();
        return;
    }
    var requestData = bcPricingCheckoutRequest(form);
    if (form.data('bc-pricing-quote-signature') === requestData.signature) return;

    event.preventDefault();
    event.stopImmediatePropagation();
    bcRefreshPricingQuote(form, requestData);
});

function bcPrepareSaleSubmission(form) {
    var input = $(form).find('.bc-submission-token').first();
    if (!input.length) return Promise.resolve(true);
    if (!window.crypto || !window.crypto.getRandomValues) {
        toastr.error('Cannot safely submit this sale. Use a current browser over HTTPS.');
        return Promise.resolve(false);
    }
    try {
        var storageKey = input.attr('data-storage-key');
        var storedToken = sessionStorage.getItem(storageKey);
        var existingToken = input.val();
        if (storedToken && existingToken && storedToken !== existingToken) {
            throw new Error('The saved sale identity does not match this form.');
        }
        var token = existingToken || storedToken;
        if (!token) {
            var bytes = new Uint8Array(16);
            window.crypto.getRandomValues(bytes);
            token = Array.from(bytes, function(value) {
                return value.toString(16).padStart(2, '0');
            }).join('');
        }
        sessionStorage.setItem(storageKey, token);
        input.val(token);
        if (window.posSaleRecovery) window.posSaleRecovery.capture();
        return Promise.resolve(true);
    } catch (error) {
        console.error('Unable to reserve the Business Central sale identity.', error);
        toastr.error('Cannot safely submit this sale. Enable browser storage and reload the page.');
        return Promise.resolve(false);
    }
}

function bcClearSaleSubmission(form) {
    var input = $(form).find('.bc-submission-token').first();
    if (!input.length) return true;
    var storageKey = input.attr('data-storage-key');
    var token = input.val();
    try {
        var storedToken = sessionStorage.getItem(storageKey);
        if (storedToken && token && storedToken !== token) {
            throw new Error('The saved sale identity does not match this form.');
        }
        if (!token || storedToken === token) {
            sessionStorage.removeItem(storageKey);
        }
        input.val('');
        return true;
    } catch (error) {
        console.error('Unable to clear the Business Central sale identity.', error);
        toastr.error('Cannot start a new sale safely. Check the saved sale and reload.');
        return false;
    }
}

function bcForgetSaleSubmission(form) {
    return Promise.resolve(bcClearSaleSubmission(form));
}

function bcShowHeldSaleActions(form) {
    if (!$(form).is('#add_pos_sell_form') || !$(form).find('.bc-submission-token').length) return;
    $('#bc-held-sale-warning').remove();
    var warning = $('<div>', { id: 'bc-held-sale-warning', class: 'alert alert-warning', role: 'alert' })
        .append($('<p>').text('This sale remains on hold for administrator review. You can start a different sale without retrying it.'));
    $('<button>', { type: 'button', class: 'btn btn-warning' }).text('Start a new sale')
        .on('click', function() {
            window.confirmAction('Start a different sale? This clears the current items and payment details. Do not re-enter the held sale until an administrator resolves it.').then(function(confirmed) {
                if (!confirmed) return;
                bcForgetSaleSubmission(form).then(function(cleared) {
                    if (!cleared) return;
                    warning.remove();
                    reset_pos_form();
                });
            });
        }).appendTo(warning);
    $(form).before(warning);
    $('#modal_payment').modal('hide');
}

function bcSubmitDirectSale(form) {
    if (bcPricingCheckoutConfig(form).length) {
        var quoteRequest = bcPricingCheckoutRequest(form);
        if (form.data('bc-pricing-quote-signature') !== quoteRequest.signature) {
            bcRefreshPricingQuote(form, quoteRequest).then(function() {
                form.find('#submit-sell, #save-and-print').prop('disabled', false);
            });
            return;
        }
    }
    var buttons = form.find('#submit-sell, #save-and-print').prop('disabled', true);
    form.data('bc-submitting', true);
    $('#direct-sale-error').remove();
    $.ajax({
        method: 'POST',
        url: form.attr('action'),
        data: new FormData(form[0]),
        processData: false,
        contentType: false,
        dataType: 'json',
        success: function(result) {
            if (result.redirect_url) {
                window.onbeforeunload = null;
                window.location.assign(result.redirect_url);
                return;
            }
            var message = result.msg || 'The sale outcome could not be confirmed. Check the sales list before retrying.';
            $('<div>', { id: 'direct-sale-error', class: 'alert alert-danger', role: 'alert' })
                .css('white-space', 'pre-line').text(message).prependTo(form);
            if (result.integration === 'business_central' && typeof window.showBusinessCentralError === 'function') {
                window.showBusinessCentralError(message, result.business_central_notice);
            } else {
                toastr.error(message, '', { escapeHtml: true, closeButton: true, timeOut: 0, extendedTimeOut: 0 });
            }
            if (result.success == 0 && !result.bc_submission_held && !result.bc_submission_completed) {
                form.data('bc-submitting', false);
                buttons.prop('disabled', false);
            }
        },
        error: function(xhr) {
            var errors = xhr.status === 422 && xhr.responseJSON && xhr.responseJSON.errors;
            var message = errors ? Object.values(errors).flat().join('\n')
                : 'The sale outcome could not be confirmed. Do not re-enter it as a new sale. Check the sales list and this sale reference before retrying.';
            console.error('Add Sale submission failed.', xhr.status);
            $('<div>', { id: 'direct-sale-error', class: 'alert alert-danger', role: 'alert' })
                .css('white-space', 'pre-line').text(message).prependTo(form);
            toastr.error(message, '', { escapeHtml: true, closeButton: true, timeOut: 0, extendedTimeOut: 0 });
            if (errors) {
                form.data('bc-submitting', false);
                buttons.prop('disabled', false);
            }
        },
    });
}

function posPreparePaymentRow(row) {
    var method = row.find('select.payment_types_dropdown').first().val();
    var previous = row.data('pos-payment-method');
    var amount = row.find('.payment-amount').first();
    var label = row.find('.payment-amount-label').first();
    var modal = $('#modal_payment');

    if (method === 'cash') {
        label.text(modal.data('cash-label') + ':*');
        amount.attr('data-msg-required', modal.data('cash-required'));
        if ((previous && previous !== 'cash') ||
            (!row.data('pos-cash-initialized') && !row.find('input[name$="[payment_id]"]').length)) {
            amount.val('');
            row.find('.pos-cash-tendered').val('');
        }
        row.data('pos-cash-initialized', true);
    } else {
        label.text(label.data('default-label'));
        amount.removeAttr('data-msg-required');
        if (previous === 'cash' && !amount.val()) {
            var remaining = Math.max(0, __read_number($('#final_total_input')) - __read_number($('#total_paying_input')));
            __write_number(amount, remaining);
        }
    }
    row.data('pos-payment-method', method);
}

function posPaymentPrecision(value) {
    var configured = typeof __currency_precision === 'undefined' ? 2 : Number(__currency_precision);
    var fraction = Math.abs(value).toFixed(4).split('.')[1].replace(/0+$/, '');
    return Math.max(configured || 0, fraction.length);
}

function posSupervisorQuantityState(row) {
    var quantity = row.find('input.pos_quantity').first();
    var unit = row.find('select.sub_unit').first();
    var multiplier = unit.length ? Number(unit.find(':selected').data('multiplier')) :
        Number(row.find('input.base_unit_multiplier').val() || 1);
    return {
        quantity: quantity.val(),
        unit: unit.val(),
        base: __read_number(quantity) * (Number.isFinite(multiplier) && multiplier > 0 ? multiplier : 1),
    };
}

function posSupervisorRememberQuantity(row) {
    if ($('#pos_supervisor_approval').length && row.find('input.pos_quantity').length) {
        row.data('supervisor-quantity', posSupervisorQuantityState(row));
    }
}

function posSupervisorQuantityPending() {
    return $('table#pos_table tbody tr').filter(function() {
        return !!$(this).data('supervisor-quantity-pending');
    }).length > 0;
}

function posSupervisorGuardQuantity(row, source) {
    if (!$('#pos_supervisor_approval').length) return true;
    var previous = row.data('supervisor-quantity');
    var next = posSupervisorQuantityState(row);
    if (!previous || row.data('supervisor-quantity-approved') ||
        Math.round(next.base * 10000) >= Math.round(previous.base * 10000)) {
        row.removeData('supervisor-quantity-approved');
        row.data('supervisor-quantity', next);
        return true;
    }
    row.find('input.pos_quantity').first().val(previous.quantity);
    row.find('select.sub_unit').first().val(previous.unit);
    if (row.data('supervisor-quantity-pending')) return false;
    if (typeof window.__pos_supervisor_approval !== 'function') {
        toastr.error($('#pos_supervisor_approval').data('unavailable'));
        return false;
    }
    var lineId = row.find('input[name$="[transaction_sell_lines_id]"]').first().val();
    row.data('supervisor-quantity-pending', true);
    window.__pos_supervisor_approval('reduce_quantity', lineId, null, null, {
        product_name: row.find('.pos-product-name').first().text().trim(),
        previous_base_quantity: Math.round(previous.base * 10000) / 10000,
        new_base_quantity: Math.round(next.base * 10000) / 10000,
    }).then(function(approval) {
        row.removeData('supervisor-quantity-pending');
        if (!approval || !document.contains(row[0]) || row.data('supervisor-quantity') !== previous) return;
        if (lineId) {
            if (!approval.token) {
                toastr.error($('#pos_supervisor_approval').data('unavailable'));
                return;
            }
            var form = row.closest('form');
            form.find('input[name="pos_quantity_approvals[' + lineId + ']"]').remove();
            $('<input>', {
                type: 'hidden', name: 'pos_quantity_approvals[' + lineId + ']', value: approval.token,
            }).appendTo(form);
        }
        row.find('input.pos_quantity').first().val(next.quantity);
        row.find('select.sub_unit').first().val(next.unit);
        row.data('supervisor-quantity-approved', true);
        row.find(source === 'unit' ? 'select.sub_unit' : 'input.pos_quantity').first().trigger('change');
    }).catch(function(error) {
        row.removeData('supervisor-quantity-pending');
        console.error('Unable to request supervisor quantity approval.', error);
        toastr.error($('#pos_supervisor_approval').data('unavailable'));
    });
    return false;
}

function notifyDashboardSaleFinalized(payload) {
    try {
        var updatePayload = Object.assign(
            {
                timestamp: Date.now(),
                event: 'sale-finalized'
            },
            payload || {}
        );
        localStorage.setItem('pos-dashboard-sale-update', JSON.stringify(updatePayload));
    } catch (error) {
        console.warn('Unable to notify dashboard about finalized sale.', error);
    }
}
$(document).ready(function() {
    customer_set = false;
    $('form#add_pos_sell_form, form#edit_pos_sell_form, form#add_sell_form, form#edit_sell_form').each(function() {
        if ($(this).find('#pos_table tbody tr.product_row').length) bcSchedulePricingQuote(this);
    });
    var bcRoutingElement = document.getElementById('bc-branch-routing');
    var bcRouting = bcRoutingElement ? JSON.parse(bcRoutingElement.textContent) : null;
    var bcFallbackLocation = bcRouting ? String(bcRouting.fallbackId) : '';
    var bcSwitchingLocation = false;

    function bcCustomerLocation(code) {
        var key = String(code || '').trim().toUpperCase();
        return bcRouting && key ? bcRouting.locations[key] : null;
    }

    function bcSetSaleLocation(id, name) {
        id = String(id || '');
        if ($('select#select_location_id').length) {
            bcSwitchingLocation = true;
            $('select#select_location_id').val(id).trigger('change');
            bcSwitchingLocation = false;
        } else {
            $('input#location_id').val(id);
            var attributes = bcRouting.attributes[id] || {};
            var priceGroup = attributes['data-default_price_group'] || 0;
            $('#default_price_group').val(priceGroup);
            if ($('#price_group option[value="' + priceGroup + '"]').length) {
                $('#price_group').val(priceGroup).trigger('change');
            }
            $('input#suggestion_page').val(1);
            $('div#product_list_body, #featured_products_box').empty();
            get_product_suggestion_list(global_p_category_id, global_brand_id, id);
            get_featured_products();
        }
        var code = Object.keys(bcRouting.locations).find(function(key) {
            return String(bcRouting.locations[key].id) === id;
        }) || '';
        $('#bc_routing_location_code').val(code);
        $('#bc-sale-branch-label').text('Sale branch: ' + (name || id));
        $('input#search_product, input#bc_inline_product_search').val('');
        bcSchedulePricingQuote($('input#location_id').closest('form'));
    }

    function bcSetDefaultCustomerLocation() {
        if (!bcRouting) return;
        var location = $('#default_customer_id').val()
            ? bcCustomerLocation(bcRouting.defaultCustomerLocation) : null;
        if (location && !location.allowed) {
            toastr.error('You do not have access to the default customer’s mapped sale branch.');
            return;
        }
        bcSetSaleLocation(location ? location.id : bcFallbackLocation,
            location ? location.name : bcRouting.fallbackName);
    }
    window.posRestoreSaleLocation = function(id) {
        if (!bcRouting) return false;
        id = String(id || '');
        var entry = Object.values(bcRouting.locations).find(function(location) {
            return String(location.id) === id && location.allowed;
        });
        if (!entry && id !== bcFallbackLocation) return false;
        bcSetSaleLocation(id, entry ? entry.name : bcRouting.fallbackName);
        return true;
    };
    //Prevent enter key function except texarea
    $('form').on('keyup keypress', function(e) {
        var keyCode = e.keyCode || e.which;
        if (keyCode === 13 && e.target.tagName != 'TEXTAREA') {
            e.preventDefault();
            return false;
        }
    });

    //For edit pos form
    if ($('form#edit_pos_sell_form').length > 0) {
        pos_total_row();
        pos_form_obj = $('form#edit_pos_sell_form');
    } else {
        pos_form_obj = $('form#add_pos_sell_form');
    }
    if ($('form#edit_pos_sell_form').length > 0 || $('form#add_pos_sell_form').length > 0) {
        initialize_printer();
    }
    $('table#pos_table tbody tr').each(function() {
        posSupervisorRememberQuantity($(this));
    });
    if ($('#pos_supervisor_approval').length) {
        document.addEventListener('click', function(event) {
            if (posSupervisorQuantityPending() && $(event.target).closest(
                '.pos-form-actions button, #pos-save, #pos-draft, #pos-quotation, #pos-finalize, ' +
                '.pos-express-finalize, #pos-save-card, #pos-suspend'
            ).length) {
                event.preventDefault();
                event.stopImmediatePropagation();
            }
        }, true);
        pos_form_obj.on('submit', function(event) {
            if (posSupervisorQuantityPending()) {
                event.preventDefault();
                event.stopImmediatePropagation();
                return false;
            }
        });
    }

    $('select#select_location_id').change(function() {
        if (bcRouting && bcSwitchingLocation) {
            set_location();
        } else {
            var locationDefaults = posLocationCustomerDefaults($(this).val());
            if (bcRouting) {
                bcFallbackLocation = String($(this).val() || '');
                bcRouting.fallbackName = $(this).find(':selected').text();
                if (locationDefaults) {
                    bcRouting.defaultCustomerLocation = (locationDefaults.customer || {}).bc_location_code || '';
                }
            }
            reset_pos_form(locationDefaults);
        }

        var default_price_group = $(this).find(':selected').data('default_price_group')
        if (default_price_group) {
            if($("#price_group option[value='" + default_price_group + "']").length > 0) {
                $("#price_group").val(default_price_group);
                $("#price_group").change();
            }
        }

        //Set default invoice scheme for location
        if ($('#invoice_scheme_id').length) {
            if($('input[name="is_direct_sale"]').length > 0){
                //default scheme for sale screen
                var invoice_scheme_id = $(this).find(':selected').data('default_sale_invoice_scheme_id');
            } else {
                var invoice_scheme_id =  $(this).find(':selected').data('default_invoice_scheme_id');
            }
            
            $("#invoice_scheme_id").val(invoice_scheme_id).change();
        }

        //Set default invoice layout for location
        if ($('#invoice_layout_id').length) {
            let invoice_layout_id = $(this).find(':selected').data('default_invoice_layout_id');
            $("#invoice_layout_id").val(invoice_layout_id).change();
        }
        
        //Set default price group
        if ($('#default_price_group').length) {
            var dpg = default_price_group ?
            default_price_group : 0;
            $('#default_price_group').val(dpg);
        }

        set_payment_type_dropdown();

        if ($('#types_of_service_id').length && $('#types_of_service_id').val()) {
            $('#types_of_service_id').change();
        }
    });

    //get customer
    $('select#customer_id').select2({
        ajax: {
            url: '/contacts/customers',
            dataType: 'json',
            delay: 250,
            data: function(params) {
                return {
                    q: params.term, // search term
                    page: params.page,
                };
            },
            processResults: function(data) {
                return {
                    results: data,
                };
            },
        },
        templateResult: function (data) { 
            if (data.loading) {
                return data.text;
            }

            var template = '';
            if (data.supplier_business_name) {
                template += data.supplier_business_name + "<br>";
            }
            template += '<strong>' + data.text + '</strong>';
            template += '<br>' + LANG.mobile + ': ' + (data.mobile || '-');

            if (typeof(data.total_rp) != "undefined") {
                var rp = data.total_rp ? data.total_rp : 0;
                template += "<br><i class='fa fa-gift text-success'></i> " + rp;
            }

            return  template;
        },
        minimumInputLength: 0,
        language: {
            inputTooShort: function (args) {
                return LANG.please_enter + args.minimum + LANG.or_more_characters;
            },
            noResults: function() {
                var name = $('#customer_id')
                    .data('select2')
                    .dropdown.$search.val();
                return (
                    '<button type="button" data-name="' +
                    name +
                    '" class="btn btn-link add_new_customer"><i class="fa fa-plus-circle fa-lg" aria-hidden="true"></i>&nbsp; ' +
                    __translate('add_name_as_new_customer', { name: name }) +
                    '</button>'
                );
            },
        },
        escapeMarkup: function(markup) {
            return markup;
        },
    });
    $('#customer_id').on('select2:open', function() {
        var searchInput = document.querySelector(
            '.select2-container--open .select2-search__field'
        );
        if (searchInput) {
            searchInput.placeholder = 'Search by customer name, ID, or mobile';
            searchInput.setAttribute(
                'aria-label',
                'Search by customer name, ID, or mobile'
            );
        }
    });
    var bcConfirmedCustomer = null;
    var bcCustomerConfirmationPending = false;
    $('#customer_id').on('select2:selecting', function(e) {
        var selectedCustomer = e.params.args.data || {};
        var vatRows = $('tr.product_row[data-bc-vat-customer]').filter(function() {
            return String($(this).attr('data-bc-vat-customer')) !== String(selectedCustomer.id);
        });
        if (vatRows.length) {
            e.preventDefault();
            toastr.error('Remove the current items before changing the customer so BC VAT can be recalculated.');
            return;
        }
        if (!bcRouting) return;
        var data = e.params.args.data || {};
        var location = bcCustomerLocation(data.bc_location_code);
        if (location && !location.allowed) {
            e.preventDefault();
            toastr.error('You do not have access to this customer’s mapped sale branch.');
            return;
        }
        var target = location ? String(location.id) : bcFallbackLocation;
        if (target !== String($('input#location_id').val() || '')) {
            if ($('tr.product_row').length && bcConfirmedCustomer !== data) {
                e.preventDefault();
                if (bcCustomerConfirmationPending) return;
                bcCustomerConfirmationPending = true;
                var previousLocation = String($('input#location_id').val() || '');
                var previousCustomer = String($('#customer_id').val() || '');
                window.confirmAction('Changing the sale branch removes the current items. Continue?').then(function(confirmed) {
                    bcCustomerConfirmationPending = false;
                    if (!confirmed) return;
                    if (String($('input#location_id').val() || '') !== previousLocation
                        || String($('#customer_id').val() || '') !== previousCustomer) {
                        toastr.error('The sale changed. Select the customer again.');
                        return;
                    }
                    var selecting = $.Event('select2:selecting');
                    selecting.params = { args: { data: data } };
                    bcConfirmedCustomer = data;
                    $('#customer_id').trigger(selecting);
                    bcConfirmedCustomer = null;
                    if (selecting.isDefaultPrevented()) return;
                    var customer = $('#customer_id');
                    if (!customer.find('option').filter(function() { return this.value === String(data.id); }).length) {
                        customer.append(new Option(data.text, data.id));
                    }
                    customer.val(data.id).trigger('change');
                    customer.trigger({ type: 'select2:select', params: { data: data } });
                });
                return;
            }
            $('tr.product_row').remove();
            $('#modal_payment .remove_payment_row').each(function() {
                $(this).closest('.payment_row').remove();
            });
            pos_total_row();
            bcSetSaleLocation(target, location ? location.name : bcRouting.fallbackName);
        }
    });
    $('#customer_id').on('select2:select', function(e) {
        var data = e.params.data;
        if (data.pay_term_number) {
            $('input#pay_term_number').val(data.pay_term_number);
        } else {
            $('input#pay_term_number').val('');
        }

        if (data.pay_term_type) {
            $('#add_sell_form select[name="pay_term_type"]').val(data.pay_term_type);
            $('#edit_sell_form select[name="pay_term_type"]').val(data.pay_term_type);
        } else {
            $('#add_sell_form select[name="pay_term_type"]').val('');
            $('#edit_sell_form select[name="pay_term_type"]').val('');
        }
        
        update_shipping_address(data);
        $('#advance_balance_text').text(__currency_trans_from_en(data.balance), true);
        $('#advance_balance').val(data.balance);

        if (data.price_calculation_type == 'selling_price_group') {
            $('#price_group').val(data.selling_price_group_id);
            $('#price_group').change();
        }
        //  else {
        //     $('#price_group').val(0);
        //     $('#price_group').change();
        // }
        if ($('.contact_due_text').length) {
            get_contact_due(data.id);
        }
    });

    set_default_customer();

    if ($('#search_product').length) {
        //Add Product
        $('#search_product')
            .autocomplete({
                delay: 1000,
                source: function(request, response) {
                    var price_group = '';
                    var search_fields = [];
                    $('.search_fields:checked').each(function(i){
                      search_fields[i] = $(this).val();
                    });

                    if ($('#price_group').length > 0) {
                        price_group = $('#price_group').val();
                    }
                    var searchLocation = $('input#location_id').val();
                    $.getJSON(
                        '/products/list',
                        {
                            price_group: price_group,
                            location_id: searchLocation,
                            term: request.term,
                            not_for_selling: 0,
                            search_fields: search_fields
                        },
                        function(data) {
                            response(!bcRouting || searchLocation === $('input#location_id').val() ? data : []);
                        }
                    );
                },
                minLength: 2,
                response: function(event, ui) {
                    // Show dropdown list like stocktake; do not auto-add single result
                    if (ui.content.length == 0) {
                        toastr.error(LANG.no_products_found);
                        $('input#search_product').select();
                    }
                },
                focus: function(event, ui) {
                    if (ui.item.qty_available <= 0) {
                        return false;
                    }
                },
                select: function(event, ui) {
                    var searched_term = $(this).val();
                    var is_overselling_allowed = false;
                    if($('input#is_overselling_allowed').length) {
                        is_overselling_allowed = true;
                    }
                    var for_so = false;
                    if ($('#sale_type').length && $('#sale_type').val() == 'sales_order') {
                        for_so = true;
                    }

                    var is_draft=false;
                    if($('input#status') && ($('input#status').val()=='quotation' || 
                    $('input#status').val()=='draft')) {
                        var is_draft=true;
                    }

                    if (ui.item.enable_stock != 1 || ui.item.qty_available > 0 || is_overselling_allowed || for_so || is_draft) {
                        $(this).val(null);

                        //Pre select lot number only if the searched term is same as the lot number
                        var purchase_line_id = ui.item.purchase_line_id && searched_term == ui.item.lot_number ? ui.item.purchase_line_id : null;
                        pos_product_row(ui.item.variation_id, purchase_line_id, ui.item.weighing_scale_barcode || null,
                            ui.item.weighing_scale_quantity === undefined ? 1 : ui.item.weighing_scale_quantity,
                            !!ui.item.bc_barcode_scan);
                    } else {
                        showToast('warning', LANG.out_of_stock);
                        window.playWarning();
                    }
                },
            })
            .autocomplete('instance')._renderItem = function(ul, item) {
                var is_overselling_allowed = false;
                if($('input#is_overselling_allowed').length) {
                    is_overselling_allowed = true;
                }

                var for_so = false;
                if ($('#sale_type').length && $('#sale_type').val() == 'sales_order') {
                    for_so = true;
                }
                var is_draft=false;
                if($('input#status') && ($('input#status').val()=='quotation' || 
                $('input#status').val()=='draft')) {
                    var is_draft=true;
                }

            if (item.enable_stock == 1 && item.qty_available <= 0 && !is_overselling_allowed && !for_so && !is_draft) {
                var string = '<li class="ui-state-disabled">' + item.name;
                if (item.type == 'variable') {
                    string += '-' + item.variation;
                }
                var selling_price = item.selling_price;
                if (item.variation_group_price) {
                    selling_price = item.variation_group_price;
                }
                string +=
                    ' (' +
                    item.sub_sku +
                    ')' +
                    '<br> Price: ' +
                    __currency_trans_from_en(selling_price, false, false, __currency_precision, true) +
                    ' (Out of stock) </li>';
                return $(string).appendTo(ul);
            } else {
                var string = '<div>' + item.name;
                if (item.type == 'variable') {
                    string += '-' + item.variation;
                }

                var selling_price = item.selling_price;
                if (item.variation_group_price) {
                    selling_price = item.variation_group_price;
                }

                string += ' (' + item.sub_sku + ') Price: ' + __currency_trans_from_en(selling_price, false, false, __currency_precision, true);
                if (item.enable_stock == 1) {
                    var stockLabel = (item.stock_label || '').trim();
                    var normalizedUnit = (item.unit || '').trim();
                    if (!stockLabel) {
                        var qty_available = __currency_trans_from_en(item.qty_available, false, false, __currency_precision, true);
                        var unitLabel = normalizedUnit ? ' ' + normalizedUnit : '';
                        stockLabel = qty_available + unitLabel;
                    } else if (normalizedUnit && !stockLabel.endsWith(normalizedUnit)) {
                        stockLabel += ' ' + normalizedUnit;
                    }
                    string += '<br> Stock: ' + stockLabel;
                }
                string += '</div>';

                return $('<li>')
                    .append(string)
                    .appendTo(ul);
            }
        };
    }

    //Business Central style inline item entry on the add sale items table.
    //Flow: pick an item (Enter) -> cursor moves to the qty column -> Enter on qty
    //jumps to the next line's item column. Cursor stays on the item column until
    //an item is added.
    if ($('#bc_inline_product_search').length) {
        var __bc_inline_focus_qty = function(variation_id) {
            //Newest rows are prepended, so the latest match is the first one
            var qty_input = $('#pos_table tbody tr')
                .filter(function() {
                    return (
                        $(this)
                            .find('.row_variation_id')
                            .val() == variation_id
                    );
                })
                .first()
                .find('input.pos_quantity');

            if (qty_input.length) {
                qty_input.focus().select();
            } else {
                $('#bc_inline_product_search').focus();
            }
        };

        $('#bc_inline_product_search').autocomplete({
            delay: 500,
            minLength: 2,
            autoFocus: true,
            source: function(request, response) {
                var price_group = '';
                var search_fields = [];
                $('.search_fields:checked').each(function(i) {
                    search_fields[i] = $(this).val();
                });

                if ($('#price_group').length > 0) {
                    price_group = $('#price_group').val();
                }
                var searchLocation = $('input#location_id').val();
                $.getJSON(
                    '/products/list',
                    {
                        price_group: price_group,
                        location_id: searchLocation,
                        term: request.term,
                        not_for_selling: 0,
                        search_fields: search_fields
                    },
                    function(data) {
                        response(!bcRouting || searchLocation === $('input#location_id').val() ? data : []);
                    }
                );
            },
            response: function(event, ui) {
                if (ui.content.length == 0) {
                    toastr.error(LANG.no_products_found);
                    $('#bc_inline_product_search').select();
                }
            },
            focus: function(event, ui) {
                if (ui.item.qty_available <= 0) {
                    return false;
                }
            },
            select: function(event, ui) {
                var searched_term = $(this).val();
                var is_overselling_allowed = false;
                if ($('input#is_overselling_allowed').length) {
                    is_overselling_allowed = true;
                }
                var for_so = false;
                if ($('#sale_type').length && $('#sale_type').val() == 'sales_order') {
                    for_so = true;
                }

                var is_draft = false;
                if (
                    $('input#status') &&
                    ($('input#status').val() == 'quotation' ||
                        $('input#status').val() == 'draft')
                ) {
                    is_draft = true;
                }

                if (
                    ui.item.enable_stock != 1 ||
                    ui.item.qty_available > 0 ||
                    is_overselling_allowed ||
                    for_so ||
                    is_draft
                ) {
                    $(this).val('');

                    //Pre select lot number only if the searched term is same as the lot number
                    var purchase_line_id =
                        ui.item.purchase_line_id && searched_term == ui.item.lot_number
                            ? ui.item.purchase_line_id
                            : null;
                    //pos_product_row is synchronous, so the row exists after this call
                    pos_product_row(ui.item.variation_id, purchase_line_id, ui.item.weighing_scale_barcode || null,
                        ui.item.weighing_scale_quantity === undefined ? 1 : ui.item.weighing_scale_quantity,
                        !!ui.item.bc_barcode_scan);

                    //Item added: move the cursor to the qty column of its row
                    if (!ui.item.bc_barcode_scan) {
                        __bc_inline_focus_qty(ui.item.variation_id);
                    }
                } else {
                    showToast('warning', LANG.out_of_stock);
                    window.playWarning();
                    $('#bc_inline_product_search').focus();
                }
                return false;
            },
        });

        //Reuse the rich suggestion rendering of the main product search
        if ($('#search_product').length) {
            $('#bc_inline_product_search').autocomplete('instance')._renderItem = $(
                '#search_product'
            ).autocomplete('instance')._renderItem;
        }

        //Enter never leaves the item column until an item is added
        $('#bc_inline_product_search').on('keydown', function(e) {
            if (e.which == 13) {
                e.preventDefault();
            }
        });
    }

    if ($('#bc_barcode_scan_enabled, #weighing_scale_scan_enabled').length) {
        $('#search_product, #bc_inline_product_search').each(function() {
            var input = this;
            var pending = false;
            var scans = [];

            function processScan() {
                if (pending || !scans.length) return;
                var scan = scans.shift();
                pending = true;
                $.getJSON('/products/list', {
                    bc_barcode_lookup: 1,
                    weighing_barcode_lookup: scan.weighing ? 1 : 0,
                    term: scan.term,
                    location_id: scan.location,
                    price_group: scan.priceGroup
                }).done(function(result) {
                    if ($('input#location_id').val() !== scan.location ||
                        $('select#customer_id').val() !== scan.customer ||
                        ($('#price_group').val() || '') !== scan.priceGroup) {
                        toastr.error('Sale details changed before barcode ' + scan.term + ' could be added. Scan it again.');
                        return;
                    }
                    if (!result.found) {
                        if (!input.value && !scans.length && document.activeElement === input) {
                            input.value = scan.term;
                            $(input).trigger($.Event('keydown', { keyCode: 13, which: 13 }));
                        } else {
                            toastr.error('No barcode match for ' + scan.term + '.');
                        }
                        return;
                    }
                    var autocomplete = $(input).autocomplete('instance');
                    var activeElement = document.activeElement;
                    var currentValue = input.value;
                    var cursorStart = input.selectionStart;
                    var cursorEnd = input.selectionEnd;
                    autocomplete.requestIndex++;
                    autocomplete.close();
                    result.item.bc_barcode_scan = true;
                    if (result.quantity !== undefined) {
                        if (typeof result.quantity !== 'number' || !Number.isFinite(result.quantity) || result.quantity <= 0) {
                            toastr.error('The scale barcode returned an invalid quantity. Scan the label again.');
                            return;
                        }
                        result.item.weighing_scale_quantity = result.quantity;
                        result.item.weighing_scale_barcode = scan.term;
                    }
                    autocomplete._trigger('select', null, { item: result.item });
                    input.value = currentValue;
                    if (!$('.modal.in').length && activeElement && document.contains(activeElement)) {
                        activeElement.focus();
                        if (activeElement === input && cursorStart !== null && cursorEnd !== null) {
                            input.setSelectionRange(cursorStart, cursorEnd);
                        }
                    }
                }).fail(function(xhr) {
                    toastr.error((xhr.responseJSON && xhr.responseJSON.message) || 'Barcode lookup failed for ' + scan.term + '. Please scan it again.');
                }).always(function() {
                    pending = false;
                    processScan();
                });
            }

            input.addEventListener('keydown', function(event) {
                if (event.key !== 'Enter' || !input.value.trim()) return;
                var term = input.value.trim();
                var scale = document.getElementById('weighing_scale_scan_enabled');
                var weighing = !!scale && /^[0-9]+$/.test(term)
                    && (term.length === 13 || scale.dataset.customLength === '1')
                    && term.startsWith(scale.dataset.prefix || '');
                if (!weighing && !$('#bc_barcode_scan_enabled').length) return;
                event.preventDefault();
                event.stopImmediatePropagation();
                scans.push({
                    term: term,
                    weighing: weighing,
                    location: $('input#location_id').val(),
                    customer: $('select#customer_id').val(),
                    priceGroup: $('#price_group').val() || ''
                });
                input.value = '';
                processScan();
            }, true);
        });
    }

    //Update line total and check for quantity not greater than max quantity
    $('table#pos_table tbody').on('change', 'input.pos_quantity', function() {
        posSupervisorGuardQuantity($(this).closest('tr'), 'quantity');
        if (sell_form_validator) {
            sell_form.valid();
        }
        if (pos_form_validator) {
            pos_form_validator.element($(this));
        }
        // var max_qty = parseFloat($(this).data('rule-max'));
        var entered_qty = __read_number($(this));

        var tr = $(this).parents('tr');

        var unit_price_inc_tax = __read_number(tr.find('input.pos_unit_price_inc_tax'));
        var line_total = entered_qty * unit_price_inc_tax;

        __write_number(tr.find('input.pos_line_total'), line_total, false);
        tr.find('span.pos_line_total_text').text(__currency_trans_from_en(line_total, true));

        //Change modifier quantity
        tr.find('.modifier_qty_text').each( function(){
            $(this).text(__currency_trans_from_en(entered_qty, false));
        });
        tr.find('.modifiers_quantity').each( function(){
            $(this).val(entered_qty);
        });

        pos_total_row();

        adjustComboQty(tr);
        updateBonusInfo(tr);
    });

    //If change in unit price update price including tax and line total
    $('table#pos_table tbody').on('change', 'input.pos_unit_price', function() {
        var unit_price = __read_number($(this));
        var tr = $(this).parents('tr');

        //calculate discounted unit price
        var discounted_unit_price = calculate_discounted_unit_price(tr);

        var tax_rate = tr
            .find('select.tax_id')
            .find(':selected')
            .data('rate');
        var quantity = __read_number(tr.find('input.pos_quantity'));

        var unit_price_inc_tax = __add_percent(discounted_unit_price, tax_rate);
        var line_total = quantity * unit_price_inc_tax;

        __write_number(tr.find('input.pos_unit_price_inc_tax'), unit_price_inc_tax);
        __write_number(tr.find('input.pos_line_total'), line_total);
        tr.find('span.pos_line_total_text').text(__currency_trans_from_en(line_total, true));
        pos_each_row(tr);
        pos_total_row();
        round_row_to_iraqi_dinnar(tr);
        updateBonusInfo(tr);
    });

    //If change in tax rate then update unit price according to it.
    $('table#pos_table tbody').on('change', 'select.tax_id', function() {
        var tr = $(this).parents('tr');

        var tax_rate = tr
            .find('select.tax_id')
            .find(':selected')
            .data('rate');
        var unit_price_inc_tax = __read_number(tr.find('input.pos_unit_price_inc_tax'));

        var discounted_unit_price = __get_principle(unit_price_inc_tax, tax_rate);
        var unit_price = get_unit_price_from_discounted_unit_price(tr, discounted_unit_price);
        __write_number(tr.find('input.pos_unit_price'), unit_price);
        pos_each_row(tr);
    });

    //If change in unit price including tax, update unit price
    $('table#pos_table tbody').on('change', 'input.pos_unit_price_inc_tax', function() {
        var unit_price_inc_tax = __read_number($(this));

        if (iraqi_selling_price_adjustment) {
            unit_price_inc_tax = round_to_iraqi_dinnar(unit_price_inc_tax);
            __write_number($(this), unit_price_inc_tax);
        }

        var tr = $(this).parents('tr');

        var tax_rate = tr
            .find('select.tax_id')
            .find(':selected')
            .data('rate');
        var quantity = __read_number(tr.find('input.pos_quantity'));

        var line_total = quantity * unit_price_inc_tax;
        var discounted_unit_price = __get_principle(unit_price_inc_tax, tax_rate);
        var unit_price = get_unit_price_from_discounted_unit_price(tr, discounted_unit_price);

        __write_number(tr.find('input.pos_unit_price'), unit_price);
        __write_number(tr.find('input.pos_line_total'), line_total, false);
        tr.find('span.pos_line_total_text').text(__currency_trans_from_en(line_total, true));

        pos_each_row(tr);
        pos_total_row();
        updateBonusInfo(tr);
    });

    //Change max quantity rule if lot number changes
    $('table#pos_table tbody').on('change', 'select.lot_number', function() {
        var qty_element = $(this)
            .closest('tr')
            .find('input.pos_quantity');

        var tr = $(this).closest('tr');
        var multiplier = 1;
        var unit_name = '';
        var sub_unit_length = tr.find('select.sub_unit').length;
        if (sub_unit_length > 0) {
            var select = tr.find('select.sub_unit');
            multiplier = parseFloat(select.find(':selected').data('multiplier'));
            unit_name = select.find(':selected').data('unit_name');
        }
        var allow_overselling = qty_element.data('allow-overselling');
        if ($(this).val() && !allow_overselling) {
            var lot_qty = $('option:selected', $(this)).data('qty_available');
            var max_err_msg = $('option:selected', $(this)).data('msg-max');

            if (sub_unit_length > 0) {
                lot_qty = lot_qty / multiplier;
                var lot_qty_formated = __number_f(lot_qty, false);
                max_err_msg = __translate('lot_max_qty_error', {
                    max_val: lot_qty_formated,
                    unit_name: unit_name,
                });
            }

            qty_element.attr('data-rule-max-value', lot_qty);
            qty_element.attr('data-msg-max-value', max_err_msg);

            qty_element.rules('add', {
                'max-value': lot_qty,
                messages: {
                    'max-value': max_err_msg,
                },
            });
        } else {
            var default_qty = qty_element.data('qty_available');
            var default_err_msg = qty_element.data('msg_max_default');
            if (sub_unit_length > 0) {
                default_qty = default_qty / multiplier;
                var lot_qty_formated = __number_f(default_qty, false);
                default_err_msg = __translate('pos_max_qty_error', {
                    max_val: lot_qty_formated,
                    unit_name: unit_name,
                });
            }

            qty_element.attr('data-rule-max-value', default_qty);
            qty_element.attr('data-msg-max-value', default_err_msg);

            qty_element.rules('add', {
                'max-value': default_qty,
                messages: {
                    'max-value': default_err_msg,
                },
            });
        }
        qty_element.trigger('change');
    });

    //Change in row discount type or discount amount
    $('table#pos_table tbody').on(
        'change',
        'select.row_discount_type, input.row_discount_amount',
        function() {
            var tr = $(this).parents('tr');

            //calculate discounted unit price
            var discounted_unit_price = calculate_discounted_unit_price(tr);

            var tax_rate = tr
                .find('select.tax_id')
                .find(':selected')
                .data('rate');
            var quantity = __read_number(tr.find('input.pos_quantity'));

            var unit_price_inc_tax = __add_percent(discounted_unit_price, tax_rate);
            var line_total = quantity * unit_price_inc_tax;

            __write_number(tr.find('input.pos_unit_price_inc_tax'), unit_price_inc_tax);
            __write_number(tr.find('input.pos_line_total'), line_total, false);
            tr.find('span.pos_line_total_text').text(__currency_trans_from_en(line_total, true));
            pos_each_row(tr);
            pos_total_row();
            round_row_to_iraqi_dinnar(tr);
            updateBonusInfo(tr);
        }
    );

    function updateBonusInfo(tr) {
        if (bcPricingCheckoutConfig(tr.closest('form')).length) {
            var bcBonusQuantity = Number(tr.attr('data-bc-bonus-quantity') || 0);
            var bcHelp = tr.find('.bonus-help');
            var bcHelpText = tr.find('.bonus-help-text');
            if (bcBonusQuantity > 0) {
                bcHelp.show();
                bcHelpText.text('BC bonus: ' + __currency_trans_from_en(bcBonusQuantity, false) + ' free');
            } else {
                bcHelp.hide();
                bcHelpText.text('');
            }
            return;
        }
        var triggerQty = __read_number(tr.find('input.bonus_trigger_quantity'));
        var freeQty = __read_number(tr.find('input.bonus_free_quantity'));
        var enteredQty = __read_number(tr.find('input.pos_quantity'));
        var multiplier = __read_number(tr.find('input.base_unit_multiplier')) || 1;
        var baseQty = enteredQty * multiplier;
        var bonusQty = 0;

        if (triggerQty > 0 && freeQty > 0 && baseQty >= triggerQty) {
            bonusQty = Math.floor(baseQty / triggerQty) * freeQty;
        }

        var help = tr.find('.bonus-help');
        var helpText = tr.find('.bonus-help-text');
        if (!help.length || !helpText.length) {
            return;
        }

        if (bonusQty > 0) {
            help.show();
            helpText.text('Bonus: ' + __currency_trans_from_en(bonusQty, false) + ' free');
        } else {
            help.hide();
            helpText.text('');
        }
    }

    //Remove row on click on remove row
    $('table#pos_table tbody').on('click', 'i.pos_remove_row', function() {
        var row = $(this).closest('tr');
        var lineId = row.find('input[name$="[transaction_sell_lines_id]"]').first().val();
        if (!$('#pos_supervisor_approval').length) {
            var form = row.closest('form');
            row.remove();
            pos_total_row();
            bcSchedulePricingQuote(form);
            return;
        }
        if (typeof window.__pos_supervisor_approval !== 'function') {
            toastr.error($('#pos_supervisor_approval').data('unavailable'));
            return;
        }
        window.__pos_supervisor_approval('remove_line', lineId).then(function(approval) {
            if (!approval) return;
            if (lineId && approval.token) {
                $('<input>', {
                    type: 'hidden',
                    name: 'pos_line_approvals[' + lineId + ']',
                    value: approval.token,
                }).appendTo(pos_form_obj);
            }
            var form = row.closest('form');
            row.remove();
            pos_total_row();
            bcSchedulePricingQuote(form);
        });
    });

    //Cancel the invoice
    $('button#pos-cancel').click(function() {
        if (window.posSaleRecovery && window.posSaleRecovery.isPending()) return false;
        if ($('#pos_supervisor_approval').length) {
            if (typeof window.__pos_supervisor_approval !== 'function') {
                toastr.error($('#pos_supervisor_approval').data('unavailable'));
                return;
            }
            window.__pos_supervisor_approval('cancel').then(function(approval) {
                if (approval) reset_pos_form();
            });
            return;
        }
        swal({
            title: LANG.sure,
            icon: 'warning',
            buttons: true,
            dangerMode: true,
        }).then(confirm => {
            if (confirm) {
                reset_pos_form();
            }
        });
    });

    //Save invoice as draft
    $('button#pos-draft').click(function() {
        if (window.posSaleRecovery && window.posSaleRecovery.isPending()) return false;
        //Check if product is present or not.
        if ($('table#pos_table tbody').find('.product_row').length <= 0) {
            toastr.warning(LANG.no_products_added);
            return false;
        }

        var is_valid = isValidPosForm();
        if (is_valid != true) {
            return;
        }

        var data = pos_form_obj.serialize();
        data = data + '&status=draft';
        var url = pos_form_obj.attr('action');

        if (window.posSaleRecovery && !window.posSaleRecovery.markPending()) return;
        disable_pos_form_actions();
        $.ajax({
            method: 'POST',
            url: url,
            data: data,
            dataType: 'json',
            success: function(result) {
                enable_pos_form_actions();
                if (result.success == 1) {
                    reset_pos_form();
                    toastr.success(result.msg);
                } else {
                    if (window.posSaleRecovery) window.posSaleRecovery.markFailed();
                    toastr.error(result.msg);
                }
            },
            error: function() {
                enable_pos_form_actions();
                if (window.posSaleRecovery) window.posSaleRecovery.interrupted();
                toastr.error(LANG.something_went_wrong);
            },
        });
    });

    //Save invoice as Quotation
    $('button#pos-quotation').click(function() {
        if (window.posSaleRecovery && window.posSaleRecovery.isPending()) return false;
        //Check if product is present or not.
        if ($('table#pos_table tbody').find('.product_row').length <= 0) {
            toastr.warning(LANG.no_products_added);
            return false;
        }

        var is_valid = isValidPosForm();
        if (is_valid != true) {
            return;
        }

        var data = pos_form_obj.serialize();
        data = data + '&status=quotation';
        var url = pos_form_obj.attr('action');

        if (window.posSaleRecovery && !window.posSaleRecovery.markPending()) return;
        disable_pos_form_actions();
        $.ajax({
            method: 'POST',
            url: url,
            data: data,
            dataType: 'json',
            success: function(result) {
                enable_pos_form_actions();
                if (result.success == 1) {
                    reset_pos_form();
                    toastr.success(result.msg);

                    //Check if enabled or not
                    if (result.receipt.is_enabled) {
                        pos_print(result.receipt);
                    }
                } else {
                    if (window.posSaleRecovery) window.posSaleRecovery.markFailed();
                    toastr.error(result.msg);
                }
            },
            error: function() {
                enable_pos_form_actions();
                if (window.posSaleRecovery) window.posSaleRecovery.interrupted();
                toastr.error(LANG.something_went_wrong);
            },
        });
    });

    //Finalize invoice, open payment modal
    $('button#pos-finalize').click(function() {
        if (window.posSaleRecovery && window.posSaleRecovery.isPending()) return false;
        //Check if product is present or not.
        if ($('table#pos_table tbody').find('.product_row').length <= 0) {
            toastr.warning(LANG.no_products_added);
            return false;
        }

        if ($('#reward_point_enabled').length) {
            var validate_rp = isValidatRewardPoint();
            if (!validate_rp['is_valid']) {
                toastr.error(validate_rp['msg']);
                return false;
            }
        }

        $('#modal_payment').modal('show');
    });

    function showMpesaPaymentModal(payment_method_dropdown) {
        var paymentRow = payment_method_dropdown.closest('.payment_row').get(0);
        if (window.resetMpesaRowState && paymentRow) {
            window.resetMpesaRowState(paymentRow, { clearPhone: true });
        }

        payment_method_dropdown.val('mpesa');
        payment_method_dropdown.change();

        $('#modal_payment').modal('show');

        $('#modal_payment').one('shown.bs.modal', function() {
            var mpesaPhoneInput = $(this).find('.payment_row').first().find('.mpesa-phone:visible').first();
            if (mpesaPhoneInput.length) {
                mpesaPhoneInput.focus().select();
            }
        });
    }

    $('#modal_payment').on('show.bs.modal', function() {
        $('#payment_rows_div .payment_row').each(function() {
            posPreparePaymentRow($(this));
        });
        calculate_balance_due();
    });

    $('#modal_payment').on('shown.bs.modal', function() {
        var emptyCash = $('#payment_rows_div .payment_row').filter(function() {
            return $(this).find('select.payment_types_dropdown').first().val() === 'cash' &&
                !$(this).find('.payment-amount').first().val();
        }).first().find('.payment-amount');
        if (emptyCash.length) emptyCash.focus();
    });

    $('#modal_payment').one('shown.bs.modal', function() {
        $('#modal_payment')
            .find('input')
            .filter(':visible:first')
            .focus()
            .select();
        if ($('form#edit_pos_sell_form').length == 0) {
            $(this).find('#method_0').change();
        }
    });

    //Finalize without showing payment options
    $('button.pos-express-finalize').click(function() {
        if (window.posSaleRecovery && window.posSaleRecovery.isPending()) return false;

        //Check if product is present or not.
        if ($('table#pos_table tbody').find('.product_row').length <= 0) {
            toastr.warning(LANG.no_products_added);
            return false;
        }

        if ($('#reward_point_enabled').length) {
            var validate_rp = isValidatRewardPoint();
            if (!validate_rp['is_valid']) {
                toastr.error(validate_rp['msg']);
                return false;
            }
        }

        var pay_method = $(this).data('pay_method');
        if ($('#payment_rows_div .mpesa_payment_id').filter(function () { return this.value !== ''; }).length) {
            $('#modal_payment').modal('show');
            if (__read_number($('#in_balance_due')) > 0) {
                $('#mpesa_multipay').prop('checked', true).trigger('change');
            }
            return true;
        }

        //If pay method is credit sale submit form
        if (pay_method == 'credit_sale') {
            if ($('#is_credit_sale').attr('data-disabled') === '1') {
                toastr.error($('#is_credit_sale').attr('data-disabled-message'));
                return false;
            }
            $('#is_credit_sale').val(1);
            pos_form_obj.submit();
            return true;
        } else {
            if ($('#is_credit_sale').length) {
                $('#is_credit_sale').val(0);
            }
        }

        //Check for remaining balance & add it in 1st payment row
        var total_payable = __read_number($('input#final_total_input'));
        var total_paying = __read_number($('input#total_paying_input'));
        if (pay_method !== 'cash' && total_payable > total_paying) {
            var bal_due = total_payable - total_paying;

            var first_row = $('#payment_rows_div')
                .find('.payment-amount')
                .first();
            var first_row_val = __read_number(first_row);
            first_row_val = first_row_val + bal_due;
            __write_number(first_row, first_row_val);
            first_row.trigger('change');
        }

        //Change payment method.
        var payment_method_dropdown = $('#payment_rows_div')
            .find('.payment_types_dropdown')
            .first();

        if (pay_method == 'mpesa') {
            showMpesaPaymentModal(payment_method_dropdown);
            return true;
        }

        payment_method_dropdown.val(pay_method);
        payment_method_dropdown.change();
        if (pay_method == 'cash') {
            $('#modal_payment').modal('show');
        } else if (pay_method == 'card') {
            $('div#card_details_modal').modal('show');
        } else if (pay_method == 'suspend') {
            $('div#confirmSuspendModal').modal('show');
        } else {
            pos_form_obj.submit();
        }
    });

    $('div#card_details_modal').on('shown.bs.modal', function(e) {
        $('input#card_number').focus();
    });

    $('div#confirmSuspendModal').on('shown.bs.modal', function(e) {
        $(this)
            .find('textarea')
            .focus();
    });

    //on save card details
    $('button#pos-save-card').click(function() {
        if (window.posSaleRecovery && window.posSaleRecovery.isPending()) return false;
        $('input#card_number_0').val($('#card_number').val());
        $('input#card_holder_name_0').val($('#card_holder_name').val());
        $('input#card_transaction_number_0').val($('#card_transaction_number').val());
        $('select#card_type_0').val($('#card_type').val());
        $('input#card_month_0').val($('#card_month').val());
        $('input#card_year_0').val($('#card_year').val());
        $('input#card_security_0').val($('#card_security').val());

        $('div#card_details_modal').modal('hide');
        pos_form_obj.submit();
    });

    $('button#pos-suspend').click(function() {
        if (window.posSaleRecovery && window.posSaleRecovery.isPending()) return false;
        $('input#is_suspend').val(1);
        $('div#confirmSuspendModal').modal('hide');
        pos_form_obj.submit();
        $('input#is_suspend').val(0);
    });

    //fix select2 input issue on modal
    $('#modal_payment')
        .find('.select2')
        .each(function() {
            $(this).select2({
                dropdownParent: $('#modal_payment'),
            });
        });

    $('button#add-payment-row').click(function() {
        var row_index = $('#payment_row_index').val();
        var location_id = $('input#location_id').val();
        $.ajax({
            method: 'POST',
            url: base_path + '/sells/pos/get_payment_row',
            data: { row_index: row_index, location_id: location_id, is_pos_checkout: $('#add_pos_sell_form, #edit_pos_sell_form').length ? 1 : 0 },
            dataType: 'html',
            success: function(result) {
                if (result) {
                    var appended = $('#payment_rows_div').append(result);

                    var total_payable = __read_number($('input#final_total_input'));
                    var total_paying = __read_number($('input#total_paying_input'));
                    var b_due = total_payable - total_paying;
                    $(appended)
                        .find('input.payment-amount')
                        .focus();
                    $(appended)
                        .find('input.payment-amount')
                        .last()
                        .val(__currency_trans_from_en(b_due, false))
                        .change()
                        .select();
                    __select2($(appended).find('.select2'));
                    $(appended).find('#method_' + row_index).change();
                    posPreparePaymentRow($(appended).find('#method_' + row_index).closest('.payment_row'));
                    calculate_balance_due();
                    $('#payment_row_index').val(parseInt(row_index) + 1);
                }
            },
            error: function() {
                toastr.error(LANG.something_went_wrong);
            },
        });
    });

    $(document).on('click', '.remove_payment_row', function() {
        swal({
            title: LANG.sure,
            icon: 'warning',
            buttons: true,
            dangerMode: true,
        }).then(willDelete => {
            if (willDelete) {
                $(this)
                    .closest('.payment_row')
                    .remove();
                calculate_balance_due();
            }
        });
    });

    var checkoutConfirmationPending = false;
    pos_form_validator = pos_form_obj.validate({
        submitHandler: function(form) {
            if (checkoutConfirmationPending) return false;
            if (window.posSaleRecovery && window.posSaleRecovery.isPending()) return false;
            if (typeof window.posEnsureMpesaCheckout === 'function'
                && !window.posEnsureMpesaCheckout(form)) {
                return false;
            }
            if (bcPricingCheckoutConfig(form).length) {
                var quoteRequest = bcPricingCheckoutRequest(form);
                if ($(form).data('bc-pricing-quote-signature') !== quoteRequest.signature) {
                    bcRefreshPricingQuote(form, quoteRequest);
                    return false;
                }
            }
            if ($('#is_credit_sale').val() === '1' && $('#is_credit_sale').attr('data-disabled') === '1') {
                toastr.error($('#is_credit_sale').attr('data-disabled-message'));
                return false;
            }
            if ($('#is_suspend').val() != '1' && $('#is_credit_sale').val() != '1') {
                var cashRows = $('#payment_rows_div .payment_row').filter(function() {
                    return $(this).find('select.payment_types_dropdown').first().val() === 'cash';
                });
                if (cashRows.length) {
                    var invalidCash = cashRows.filter(function() {
                        var amount = $(this).find('.payment-amount').first();
                        return !amount.val() || (__read_number($('#final_total_input')) > 0 && __read_number(amount) <= 0);
                    }).first();
                    if (invalidCash.length) {
                        toastr.error($('#modal_payment').data('cash-required'));
                        $('#modal_payment').modal('show');
                        invalidCash.find('.payment-amount').first().focus();
                        return false;
                    }
                    calculate_balance_due();
                    if (__read_number($('#in_balance_due')) > 0) {
                        toastr.error($('#modal_payment').data('cash-balance-required'));
                        $('#modal_payment').modal('show');
                        return false;
                    }
                }
            }
            // var total_payble = __read_number($('input#final_total_input'));
            // var total_paying = __read_number($('input#total_paying_input'));
            var total_advance_payments = 0;
            $('#payment_rows_div').find('select.payment_types_dropdown').each( function(){
                if ($(this).val() == 'advance') {
                    total_advance_payments++
                };
            });

            if (total_advance_payments > 1) {
                window.showToast('error', LANG.advance_payment_cannot_be_more_than_once);
                return false;
            }

            var is_msp_valid = true;
            //Validate minimum selling price if hidden
            $('.pos_unit_price_inc_tax').each( function(){
                if (!$(this).is(":visible") && $(this).data('rule-min-value')) {
                    var val = __read_number($(this));
                    var error_msg_td = $(this).closest('tr').find('.pos_line_total_text').closest('td');
                    if (val > $(this).data('rule-min-value')) {
                        is_msp_valid = false;
                        error_msg_td.append( '<label class="error">' + $(this).data('msg-min-value') + '</label>');
                    } else {
                        error_msg_td.find('label.error').remove();
                    }
                }
            });

            if (!is_msp_valid) {
                return false;
            }

            checkoutConfirmationPending = true;
            var requiresConfirmation = $('input#in_balance_due').val() >= 0.5;
            var checkoutSnapshot = requiresConfirmation ? $(form).serialize() : null;
            var confirmation = requiresConfirmation
                ? window.confirmAction(LANG.paid_amount_is_less_than_payable) : Promise.resolve(true);
            confirmation.then(function(cnf) {
                checkoutConfirmationPending = false;
                if (!cnf) return;
                if (checkoutSnapshot !== null && checkoutSnapshot !== $(form).serialize()) {
                    window.showToast('error', 'The sale changed while confirming. Review it and submit again.');
                    return;
                }
                if ($('#is_suspend').val() != '1' && $('#is_credit_sale').val() != '1' &&
                    typeof window.posApproveMpesaChange === 'function' && !window.posApproveMpesaChange(form)) {
                    return false;
                }
                disable_pos_form_actions();

                var preparation = $('#is_suspend').val() != '1'
                    ? bcPrepareSaleSubmission(form) : Promise.resolve(true);
                preparation.then(function(ready) {
                if (!ready) {
                    enable_pos_form_actions();
                    return;
                }
                if (window.posSaleRecovery && !window.posSaleRecovery.markPending()) {
                    enable_pos_form_actions();
                    return;
                }
                var data = $(form).serialize();
                data = data + '&status=final';
                // Live Business Central posting status while the save runs.
                var bc_status_token = 'bc' + Date.now().toString(36) + Math.random().toString(36).slice(2, 10);
                data = data + '&bc_status_token=' + bc_status_token;
                startBcPostStatusWatch(bc_status_token);
                var url = $(form).attr('action');
                $.ajax({
                    method: 'POST',
                    url: url,
                    data: data,
                    dataType: 'json',
                    complete: function() {
                        stopBcPostStatusWatch();
                        if (typeof window.posClearMpesaChangeApproval === 'function') window.posClearMpesaChangeApproval(form);
                    },
                    success: function(result) {
                        if (result.success == 1) {
                            bcForgetSaleSubmission(form);
                            if (result.whatsapp_link) {
                                window.open(result.whatsapp_link);
                            }
                            notifyDashboardSaleFinalized({
                                location_id: $('input#location_id').val() || null,
                                redirect_url: result.redirect_url || null
                            });
                            notifyDashboardSaleFinalized({
                                location_id: $('input#location_id').val() || null,
                                redirect_url: result.redirect_url || null
                            });
                            $('#modal_payment').modal('hide');
                            toastr.success(result.msg);
                            if (
                                result.business_central_sync &&
                                result.business_central_sync.enabled &&
                                result.business_central_sync.success === false
                            ) {
                                if (typeof window.showBusinessCentralError === 'function') {
                                    window.showBusinessCentralError(
                                        result.business_central_sync.message,
                                        result.business_central_sync.notice
                                    );
                                } else {
                                    toastr.warning(
                                        result.business_central_sync.message,
                                        'Business Central',
                                        { escapeHtml: true, closeButton: true, timeOut: 0, extendedTimeOut: 0 }
                                    );
                                }
                            }

                            reset_pos_form();

                            //Check if enabled or not
                            if (result.receipt.is_enabled) {
                                pos_print(result.receipt);
                            }
                        } else {
                            if (window.posSaleRecovery) window.posSaleRecovery.markFailed();
                            if (result.bc_submission_held) bcShowHeldSaleActions(form);
                            if (result.bc_submission_completed) {
                                bcForgetSaleSubmission(form);
                                reset_pos_form();
                            }
                            if (
                                result.integration === 'business_central'
                            ) {
                                if (typeof window.showBusinessCentralError === 'function') {
                                    window.showBusinessCentralError(result.msg, result.business_central_notice);
                                } else {
                                    toastr.error(result.msg, 'Business Central', {
                                        escapeHtml: true, closeButton: true, timeOut: 0, extendedTimeOut: 0
                                    });
                                }
                                enable_pos_form_actions();
                                return;
                            }
                            // If server returned the generic message, log full result for debugging
                            if (result.msg && result.msg.indexOf('Something went wrong') !== -1) {
                                console.error('Finalize returned generic error:', result);
                                toastr.error(result.msg + ' (check console for details)');
                            } else {
                                toastr.error(result.msg);
                            }
                        }

                        enable_pos_form_actions();
                    },
                    error: function(xhr, status, error) {
                        if (window.posSaleRecovery) window.posSaleRecovery.interrupted();
                        // Log server response for debugging and show a helpful message
                        console.error('Finalize AJAX error:', status, error, xhr.responseText);
                        try {
                            var json = JSON.parse(xhr.responseText);
                            if (json && json.msg) {
                                if (json.integration === 'business_central') {
                                    if (typeof window.showBusinessCentralError === 'function') {
                                        window.showBusinessCentralError(json.msg, json.business_central_notice);
                                    } else {
                                        toastr.error(json.msg, 'Business Central', {
                                            escapeHtml: true, closeButton: true, timeOut: 0, extendedTimeOut: 0
                                        });
                                    }
                                } else {
                                    toastr.error(json.msg + ' (server error)');
                                }
                            } else {
                                toastr.error('Something went wrong, please check server logs.');
                            }
                        } catch (e) {
                            toastr.error('Something went wrong, please try again later.');
                        }
                        enable_pos_form_actions();
                    },
                });
                });
            });
            return false;
        },
    });

    $(document).on('change', '.payment-amount', function() {
        calculate_balance_due();
    });

    $(document).on('input', '#payment_rows_div .payment-amount', function() {
        var row = $(this).closest('.payment_row');
        if (row.find('select.payment_types_dropdown').first().val() === 'cash') {
            row.find('.pos-cash-tendered').val(this.value);
        }
        calculate_balance_due();
    });

    $(document).on('change', '#payment_rows_div select.payment_types_dropdown', function() {
        var row = $(this).closest('.payment_row');
        if ($('#modal_payment').hasClass('in') || $('#modal_payment').hasClass('show') || row.data('pos-cash-initialized')) {
            posPreparePaymentRow(row);
            calculate_balance_due();
        }
    });

    //Update discount
    $('button#posEditDiscountModalUpdate').click(function() {

        //if discount amount is not valid return false
        if (!$("#discount_amount_modal").valid()) {
            return false;
        }
        //Close modal
        $('div#posEditDiscountModal').modal('hide');

        //Update values
        $('input#discount_type').val($('select#discount_type_modal').val());
        __write_number($('input#discount_amount'), __read_number($('input#discount_amount_modal')));

        if ($('#reward_point_enabled').length) {
            var reward_validation = isValidatRewardPoint();
            if (!reward_validation['is_valid']) {
                toastr.error(reward_validation['msg']);
                $('#rp_redeemed_modal').val(0);
                $('#rp_redeemed_modal').change();
            }
            updateRedeemedAmount();
        }

        pos_total_row();
    });

    //Shipping
    $('button#posShippingModalUpdate').click(function() {
        //Close modal
        $('div#posShippingModal').modal('hide');

        //update shipping details
        $('input#shipping_details').val($('#shipping_details_modal').val());

        $('input#shipping_address').val($('#shipping_address_modal').val());
        $('input#shipping_status').val($('#shipping_status_modal').val());
        $('input#delivered_to').val($('#delivered_to_modal').val());
        $('input#delivery_person').val($('#delivery_person_modal').val());

        //Update shipping charges
        __write_number(
            $('input#shipping_charges'),
            __read_number($('input#shipping_charges_modal'))
        );

        //$('input#shipping_charges').val(__read_number($('input#shipping_charges_modal')));

        pos_total_row();
    });

    $('#posShippingModal').on('shown.bs.modal', function() {
        $('#posShippingModal')
            .find('#shipping_details_modal')
            .filter(':visible:first')
            .focus()
            .select();
            // $('.select2-selection__rendered').css('padding-right', '150px');
    });

    $(document).on('shown.bs.modal', '.row_edit_product_price_model', function() {
        $('.row_edit_product_price_model')
            .find('input')
            .filter(':visible:first')
            .focus()
            .select();
    });

    //Update Order tax
    $('button#posEditOrderTaxModalUpdate').click(function() {
        //Close modal
        $('div#posEditOrderTaxModal').modal('hide');

        var tax_obj = $('select#order_tax_modal');
        var tax_id = tax_obj.val();
        var tax_rate = tax_obj.find(':selected').data('rate');

        $('input#tax_rate_id').val(tax_id);

        __write_number($('input#tax_calculation_amount'), tax_rate);
        pos_total_row();
    });

    $(document).on('click', '.add_new_customer', function() {
        $('#customer_id').select2('close');
        var name = $(this).data('name');
        $('.contact_modal')
            .find('input#name')
            .val(name);
        $('.contact_modal')
            .find('select#contact_type')
            .val('customer')
            .closest('div.contact_type_div')
            .addClass('hide');
        $('.contact_modal').modal('show');
    });
    $('form#quick_add_contact')
        .submit(function(e) {
            e.preventDefault();
        })
        .validate({
            rules: {
                contact_id: {
                    remote: {
                        url: '/contacts/check-contacts-id',
                        type: 'post',
                        data: {
                            contact_id: function() {
                                return $('#contact_id').val();
                            },
                            hidden_id: function() {
                                if ($('#hidden_id').length) {
                                    return $('#hidden_id').val();
                                } else {
                                    return '';
                                }
                            },
                        },
                    },
                },
            },
            messages: {
                contact_id: {
                    remote: LANG.contact_id_already_exists,
                },
            },
            submitHandler: function(form) {
                $.ajax({
                    method: 'POST',
                    url: base_path + '/check-mobile',
                    dataType: 'json',
                    data: {
                        contact_id: function() {
                            return $('#hidden_id').val();
                        },
                        mobile_number: function() {
                            return $('#mobile').val();
                        },
                    },
                    beforeSend: function(xhr) {
                        __disable_submit_button($(form).find('button[type="submit"]'));
                    },
                    success: function(result) {
                        if (result.is_mobile_exists == true) {
                            swal({
                                title: LANG.sure,
                                text: result.msg,
                                icon: 'warning',
                                buttons: true,
                                dangerMode: true,
                            }).then(willContinue => {
                                if (willContinue) {
                                    submitQuickContactForm(form);
                                } else {
                                    $('#mobile').select();
                                }
                            });
                            
                        } else {
                            submitQuickContactForm(form);
                        }
                    },
                });
            },
        });
    $('.contact_modal').on('hidden.bs.modal', function() {
        $('form#quick_add_contact')
            .find('button[type="submit"]')
            .removeAttr('disabled');
        $('form#quick_add_contact')[0].reset();
    });

    //Updates for add sell
    $('select#discount_type, input#discount_amount, input#shipping_charges, \
        input#rp_redeemed_amount').change(function() {
        pos_total_row();
    });
    $('select#tax_rate_id').change(function() {
        var tax_rate = $(this)
            .find(':selected')
            .data('rate');
        __write_number($('input#tax_calculation_amount'), tax_rate);
        pos_total_row();
    });
    //Datetime picker
    $('#transaction_date').datetimepicker({
        format: moment_date_format + ' ' + moment_time_format,
        ignoreReadonly: true,
    });

    //Direct sell submit
    sell_form = $('form#add_sell_form');
    if ($('form#edit_sell_form').length) {
        sell_form = $('form#edit_sell_form');
        pos_total_row();
    }
    sell_form_validator = sell_form.validate();

    $('button#submit-sell, button#save-and-print').click(function(e) {
        if (sell_form.data('bc-submitting')) return false;
        //Check if product is present or not.
        if ($('table#pos_table tbody').find('.product_row').length <= 0) {
            toastr.warning(LANG.no_products_added);
            return false;
        }

        var is_msp_valid = true;
        //Validate minimum selling price if hidden
        $('.pos_unit_price_inc_tax').each( function(){
            if (!$(this).is(":visible") && $(this).data('rule-min-value')) {
                var val = __read_number($(this));
                var error_msg_td = $(this).closest('tr').find('.pos_line_total_text').closest('td');
                if (val > $(this).data('rule-min-value')) {
                    is_msp_valid = false;
                    error_msg_td.append( '<label class="error">' + $(this).data('msg-min-value') + '</label>');
                } else {
                    error_msg_td.find('label.error').remove();
                }
            }
        });

        if (!is_msp_valid) {
            return false;
        }

        if ($(this).attr('id') == 'save-and-print') {
            $('#is_save_and_print').val(1);           
        } else {
            $('#is_save_and_print').val(0);
        }

        if ($('#reward_point_enabled').length) {
            var validate_rp = isValidatRewardPoint();
            if (!validate_rp['is_valid']) {
                toastr.error(validate_rp['msg']);
                return false;
            }
        }

        if ($('.enable_cash_denomination_for_payment_methods').length) {
            var payment_row = $('.enable_cash_denomination_for_payment_methods').closest('.payment_row');
            var is_valid = true;
            var payment_type = payment_row.find('.payment_types_dropdown').val();
            var denomination_for_payment_types = JSON.parse($('.enable_cash_denomination_for_payment_methods').val());
            if (denomination_for_payment_types.includes(payment_type) && payment_row.find('.is_strict').length && payment_row.find('.is_strict').val() === '1' ) {
                var payment_amount = __read_number(payment_row.find('.payment-amount'));
                var total_denomination = payment_row.find('input.denomination_total_amount').val();
                if (payment_amount != total_denomination ) {
                    is_valid = false;
                }
            }

            if (!is_valid) {
                payment_row.find('.cash_denomination_error').removeClass('hide');
                toastr.error(payment_row.find('.cash_denomination_error').text());
                e.preventDefault();
                return false;
            } else {
                payment_row.find('.cash_denomination_error').addClass('hide');
            }
        }

        if (sell_form.valid()) {
            var button = sell_form.find('#submit-sell, #save-and-print').prop('disabled', true);
            var preparation = sell_form.find('[name="status"]').val() === 'final'
                ? bcPrepareSaleSubmission(sell_form) : Promise.resolve(true);
            preparation.then(function(ready) {
                if (!ready) {
                    button.attr('disabled', false);
                    return;
                }
                if (sell_form.find('[name="status"]').val() === 'final') {
                    bcSubmitDirectSale(sell_form);
                    return;
                }
                window.onbeforeunload = null;
                sell_form.submit();
            });
        }
    });

    //REPAIR MODULE:check if repair module field is present send data to filter product
    var is_enabled_stock = null;
    if ($("#is_enabled_stock").length) {
        is_enabled_stock = $("#is_enabled_stock").val();
    }

    var device_model_id = null;
    if ($("#repair_model_id").length) {
        device_model_id = $("#repair_model_id").val();
    }

    //Show product list.
    get_product_suggestion_list(
        global_p_category_id,
        global_brand_id,
        $('input#location_id').val(),
        null,
        is_enabled_stock,
        device_model_id
    );
    
    $('select#select_location_id').on('change', function(e) {
        $('input#suggestion_page').val(1);
        var location_id = $('input#location_id').val();
        if (location_id != '' || location_id != undefined) {
            get_product_suggestion_list(
                global_p_category_id,
                global_brand_id,
                $('input#location_id').val(),
                null
            );
        }
        get_featured_products();
    });

// on click sub category in category drawer
    $('.product_category').on('click', function(e) {
        global_p_category_id = $(this).data('value');
        $('input#suggestion_page').val(1);
        var location_id = $('input#location_id').val();
        if (location_id != '' || location_id != undefined) {
            get_product_suggestion_list(
                global_p_category_id,
                global_brand_id,
                $('input#location_id').val(),
                null
            );
        }
        get_featured_products();
        $('.overlay-category').trigger('click');
    });

    //  function for show sub category 
    $('.main-category').on('click', function(){

        global_p_category_id = $(this).data('value');
        parent = $(this).data('parent');

        if (parent == 0) {
            get_product_suggestion_list(
                global_p_category_id,
                global_brand_id,
                $('input#location_id').val(),
                null
            );
            get_featured_products();
            $('.overlay-category').trigger('click');
        }
        else {
            var main_category = $(this).data('value');

            $('.main-category-div').hide();
            $('.'+ main_category).fadeIn();
            $('.category_heading').text('Sub Category ' + $(this).data('name'));
            $('.category-back').fadeIn();
        }
    })

    // function for back button in category 
    $('.category-back').on('click', function(){
        $('.main-category-div').fadeIn();
        $('.main-category-all').fadeIn();
        $('.all-sub-category').hide();
        $('.category-back').hide();
        $('.category_heading').text('Category');
    });

    // on click brand in brand drawer 
    $('.product_brand').on('click', function(e) {
        global_brand_id = $(this).data('value');
        $('input#suggestion_page').val(1);
        var location_id = $('input#location_id').val();

        if (location_id != '' || location_id != undefined) {
            get_product_suggestion_list(
                global_p_category_id,
                global_brand_id,
                $('input#location_id').val(),
                null
            );
        }
        get_featured_products();
        $('.overlay-brand').trigger('click');
    });

    // close side bar 

    $('.close-side-bar-category').on('click', function() {
        $('.overlay-category').trigger('click');
    });

    $('.close-side-bar-brand').on('click', function() {
        $('.overlay-brand').trigger('click');
    });


    

    $(document).on('click', 'div.product_box', function() {
        //Check if location is not set then show error message.
        if ($('input#location_id').val() == '') {
            toastr.warning(LANG.select_location);
        } else {
            pos_product_row($(this).data('variation_id'));
        }
    });

    $(document).on('shown.bs.modal', '.row_description_modal', function() {
        $(this)
            .find('textarea')
            .first()
            .focus();
    });

    //Press tab on search product to jump to the newest quantity
    $('#search_product').keydown(function(e) {
        var key = e.which;
        if (key == 9) {
            // the tab key code
            e.preventDefault();
            if ($('#pos_table tbody tr').length > 0) {
                var rowSelector = $('input[name="is_direct_sale"]').val() == 1
                    ? '#pos_table tbody tr:last'
                    : '#pos_table tbody tr:first';
                $(rowSelector)
                    .find('input.pos_quantity')
                    .focus()
                    .select();
            }
        }
    });
    $('#pos_table').on('keypress', 'input.pos_quantity', function(e) {
        var key = e.which;
        if (key == 13) {
            // the enter key code
            if ($('#bc_inline_product_search').length) {
                //Qty is the last entry column: update the line and jump to the
                //next line's item column
                $(this).change();
                $('#bc_inline_product_search').focus();
            } else {
                $('#search_product').focus();
            }
        }
    });

    $('#exchange_rate').change(function() {
        var curr_exchange_rate = 1;
        if ($(this).val()) {
            curr_exchange_rate = __read_number($(this));
        }
        var total_payable = __read_number($('input#final_total_input'));
        var shown_total = total_payable * curr_exchange_rate;
        $('span#total_payable').text(__currency_trans_from_en(shown_total, false));
    });

    $('select#price_group').change(function() {
        $('input#hidden_price_group').val($(this).val());
    });

    //Quick add product
    $(document).on('click', 'button.pos_add_quick_product', function() {
        var url = $(this).data('href');
        var container = $(this).data('container');
        $.ajax({
            url: url + '?product_for=pos',
            dataType: 'html',
            success: function(result) {
                $(container)
                    .html(result)
                    .modal('show');
                $('.os_exp_date').datepicker({
                    autoclose: true,
                    format: 'dd-mm-yyyy',
                    clearBtn: true,
                });
            },
        });
    });

    $(document).on('change', 'form#quick_add_product_form input#single_dpp', function() {
        var unit_price = __read_number($(this));
        $('table#quick_product_opening_stock_table tbody tr').each(function() {
            var input = $(this).find('input.unit_price');
            __write_number(input, unit_price);
            input.change();
        });
    });

    $(document).on('quickProductAdded', function(e) {
        //Check if location is not set then show error message.
        if ($('input#location_id').val() == '') {
            toastr.warning(LANG.select_location);
        } else {
            pos_product_row(e.variation.id);
        }
    });

    $('div.view_modal').on('show.bs.modal', function() {
        __currency_convert_recursively($(this));
    });

    $('table#pos_table').on('change', 'select.sub_unit', function() {
        var tr = $(this).closest('tr');
        if (!posSupervisorGuardQuantity(tr, 'unit')) return;
        var base_unit_selling_price = tr.find('input.hidden_base_unit_sell_price').val();

        var selected_option = $(this).find(':selected');

        var multiplier = parseFloat(selected_option.data('multiplier'));

        tr.find('input.base_unit_multiplier').val(multiplier);

        var unit_sp = base_unit_selling_price * multiplier;

        var sp_element = tr.find('input.pos_unit_price');
        __write_number(sp_element, unit_sp);

        sp_element.change();

        var qty_element = tr.find('input.pos_quantity');
        var base_max_avlbl = qty_element.data('qty_available');
        var error_msg_line = 'pos_max_qty_error';

        if (tr.find('select.lot_number').length > 0) {
            var lot_select = tr.find('select.lot_number');
            if (lot_select.val()) {
                base_max_avlbl = lot_select.find(':selected').data('qty_available');
                error_msg_line = 'lot_max_qty_error';
            }
        }

        var allow_decimal = Number(selected_option.data('allow_decimal')) === 1;
        qty_element.attr('data-decimal', allow_decimal ? 1 : 0).data('decimal', allow_decimal ? 1 : 0);
        qty_element.removeAttr('data-rule-abs_digit').removeData('ruleAbs_digit');
        if (allow_decimal) {
            qty_element.rules('remove', 'abs_digit');
        } else {
            qty_element.rules('add', { abs_digit: true });
        }

        if (base_max_avlbl) {
            var max_avlbl = parseFloat(base_max_avlbl) / multiplier;
            var formated_max_avlbl = __number_f(max_avlbl);
            var unit_name = selected_option.data('unit_name');
            var max_err_msg = __translate(error_msg_line, {
                max_val: formated_max_avlbl,
                unit_name: unit_name,
            });
            qty_element.attr('data-rule-max-value', max_avlbl);
            qty_element.attr('data-msg-max-value', max_err_msg);
            qty_element.rules('add', {
                'max-value': max_avlbl,
                messages: {
                    'max-value': max_err_msg,
                },
            });
            qty_element.trigger('change');
        }
        adjustComboQty(tr);
    });

    //Confirmation before page load.
    window.onbeforeunload = function() {
        if (window.posSaleRecovery && typeof window.posSaleRecovery.consumeLeaveApproval === 'function'
            && window.posSaleRecovery.consumeLeaveApproval()) {
            return;
        }
        if($('form#edit_pos_sell_form').length == 0){
            if($('table#pos_table tbody tr').length > 0) {
                return LANG.sure;
            } else {
                return null;
            }
        }
    }
    $(window).resize(function() {
        var win_height = $(window).height();
        div_height = __calculate_amount('percentage', 63, win_height);
        // $('div.pos_product_div').css('min-height', div_height + 'px');
        // $('div.pos_product_div').css('max-height', div_height + 'px');
    });

    //Used for weighing scale barcode
    $('#weighing_scale_modal').on('shown.bs.modal', function (e) {

        //Attach the scan event
        onScan.attachTo(document, {
            suffixKeyCodes: [13], // enter-key expected at the end of a scan
            reactToPaste: true, // Compatibility to built-in scanners in paste-mode (as opposed to keyboard-mode)
            onScan: function(sCode, iQty) {
                console.log('Scanned: ' + iQty + 'x ' + sCode); 
                $('input#weighing_scale_barcode').val(sCode);
                $('button#weighing_scale_submit').trigger('click');
            },
            onScanError: function(oDebug) {
                console.log(oDebug); 
            },
            minLength: 2
            // onKeyDetect: function(iKeyCode){ // output all potentially relevant key events - great for debugging!
            //     console.log('Pressed: ' + iKeyCode);
            // }
        });

        $('input#weighing_scale_barcode').focus();
    });

    $('#weighing_scale_modal').on('hide.bs.modal', function (e) {
        //Detach from the document once modal is closed.
        onScan.detachFrom(document);
    });

    $('button#weighing_scale_submit').click(function(){

        var price_group = '';
        if ($('#price_group').length > 0) {
            price_group = $('#price_group').val();
        }

        if($('#weighing_scale_barcode').val().length > 0){
            pos_product_row(null, null, $('#weighing_scale_barcode').val());
            $('#weighing_scale_modal').modal('hide');
            $('input#weighing_scale_barcode').val('');
        } else{
            $('input#weighing_scale_barcode').focus();
        }
    });

    $('#show_featured_products').click( function(){
        if (!$('#featured_products_box').is(':visible')) {
            $('#featured_products_box').fadeIn();
        } else {
            $('#featured_products_box').fadeOut();
        }
    });
    validate_discount_field();
    set_payment_type_dropdown();
    if ($('#__is_mobile').length) {
        $('.pos_form_totals').css('margin-bottom', $('.pos-form-actions').height() - 30);
    }

    set_search_fields();
    if (bcRouting) {
        bcSetDefaultCustomerLocation();
        $(document).on('sell_form_reset', bcSetDefaultCustomerLocation);
    }
});

function set_payment_type_dropdown() {
    var payment_settings = $('#location_id').data('default_payment_accounts');
    payment_settings = payment_settings ? payment_settings : [];
    enabled_payment_types = [];
    for (var key in payment_settings) {
        if (payment_settings[key] && payment_settings[key]['is_enabled']) {
            enabled_payment_types.push(key);
        }
    }
    if (enabled_payment_types.length) {
        $(".payment_types_dropdown:not(#change_return_method) > option").each(function() {
            //skip if advance
            if ($(this).val() && $(this).val() != 'advance') {
                if (enabled_payment_types.indexOf($(this).val()) != -1) {
                    $(this).removeClass('hide');
                } else {
                    $(this).addClass('hide');
                }
            }
        });
    }
}

function get_featured_products() {
    var location_id = $('#location_id').val();
    if (location_id && $('#featured_products_box').length > 0) {
        $.ajax({
            method: 'GET',
            url: '/sells/pos/get-featured-products/' + location_id,
            dataType: 'html',
            success: function(result) {
                if ($('#bc-branch-routing').length && String(location_id) !== String($('#location_id').val())) return;
                if (result) {
                    $('#feature_product_div').removeClass('hide');
                    $('#featured_products_box').html(result);
                } else {
                    $('#feature_product_div').addClass('hide');
                    $('#featured_products_box').html('');
                }
            },
        });
    } else {
        $('#feature_product_div').addClass('hide');
        $('#featured_products_box').html('');
    }
}

function get_product_suggestion_list(category_id, brand_id, location_id, url = null, is_enabled_stock = null, repair_model_id = null) {
    if($('div#product_list_body').length == 0) {
        return false;
    }

    if (url == null) {
        url = '/sells/pos/get-product-suggestion';
    }
    $('#suggestion_page_loader').fadeIn(700);
    var page = $('input#suggestion_page').val();
    if (page == 1) {
        $('div#product_list_body').html('');
    }
    if ($('div#product_list_body').find('input#no_products_found').length > 0) {
        $('#suggestion_page_loader').fadeOut(700);
        return false;
    }
    $.ajax({
        method: 'GET',
        url: url,
        data: {
            category_id: category_id,
            brand_id: brand_id,
            location_id: location_id,
            page: page,
            is_enabled_stock: is_enabled_stock,
            repair_model_id: repair_model_id
        },
        dataType: 'html',
        success: function(result) {
            if ($('#bc-branch-routing').length && String(location_id) !== String($('#location_id').val())) return;
            $('div#product_list_body').append(result);
            $('#suggestion_page_loader').fadeOut(700);
        },
    });
}

//Get recent transactions
function get_recent_transactions(status, element_obj) {
    if (element_obj.length == 0) {
        return false;
    }
    var transaction_sub_type = $("#transaction_sub_type").val();
    $.ajax({
        method: 'GET',
        url: '/sells/pos/get-recent-transactions',
        data: { status: status , transaction_sub_type: transaction_sub_type},
        dataType: 'html',
        success: function(result) {
            element_obj.html(result);
            __currency_convert_recursively(element_obj);
        },
    });
}

function pos_increment_existing_product(variation_id, quantity, scale_row = null) {
    var is_added = false;

    //Search for variation id in each row of pos table
    $('#pos_table tbody')
        .find('tr')
        .each(function() {
            var row_v_id = $(this)
                .find('.row_variation_id')
                .val();
            var enable_sr_no = $(this)
                .find('.enable_sr_no')
                .val();
            var modifiers_exist = false;
            if ($(this).find('input.modifiers_exist').length > 0) {
                modifiers_exist = true;
            }
            if (scale_row !== null) {
                var row = $(this);
                var multiplier = row.find('select.sub_unit').length
                    ? __getUnitMultiplier(row)
                    : Number(row.find('.base_unit_multiplier').val() || 1);
                if (multiplier !== 1 ||
                    (row.find('select.lot_number').val() || '') !== (scale_row.find('select.lot_number').val() || '')) {
                    return;
                }
            }

            if (
                row_v_id == variation_id &&
                enable_sr_no !== '1' &&
                !modifiers_exist &&
                !is_added
            ) {
                is_added = true;

                //Increment product quantity
                var qty_element = $(this).find('.pos_quantity');
                var qty = __read_number(qty_element);
                __write_number(qty_element, qty + quantity);
                qty_element.change();

                round_row_to_iraqi_dinnar($(this));

                $('input#search_product')
                    .focus()
                    .select();
            }
    });
    return is_added;
}

//variation_id is null when weighing_scale_barcode is used.
function pos_product_row(variation_id = null, purchase_line_id = null, weighing_scale_barcode = null, quantity = 1, increment_existing = false) {

    //Get item addition method
    var item_addtn_method = 0;
    var add_via_ajax = true;

    if (weighing_scale_barcode !== null) {
        // Decode and validate the label on the server before merging its base-unit quantity.
        item_addtn_method = 0;
    } else if (increment_existing) {
        item_addtn_method = 1;
    } else if (variation_id != null && $('#item_addition_method').length) {
        item_addtn_method = $('#item_addition_method').val();
    }

    if (item_addtn_method != 0) {
        add_via_ajax = !pos_increment_existing_product(variation_id, 1);
    }

    if (add_via_ajax) {
        var product_row = $('input#product_row_count').val();
        var location_id = $('input#location_id').val();
        var customer_id = $('select#customer_id').val();
        var is_direct_sell = false;
        if (
            $('input[name="is_direct_sale"]').length > 0 &&
            $('input[name="is_direct_sale"]').val() == 1
        ) {
            is_direct_sell = true;
        }

        var disable_qty_alert = false;

        if ($('#disable_qty_alert').length) {
            disable_qty_alert = true;
        }

        var is_sales_order = $('#sale_type').length && $('#sale_type').val() == 'sales_order' ? true : false;

        var price_group = '';
        if ($('#price_group').length > 0) {
            price_group = parseInt($('#price_group').val());
        }

        //If default price group present
        if ($('#default_price_group').length > 0 && 
            price_group === '') {
            price_group = $('#default_price_group').val();
        }

        //If types of service selected give more priority
        if ($('#types_of_service_price_group').length > 0 && 
            $('#types_of_service_price_group').val()) {
            price_group = $('#types_of_service_price_group').val();
        }

        var is_draft=false;
        if($('input#status') && ($('input#status').val()=='quotation' || 
        $('input#status').val()=='draft')) {
            is_draft=true;
        }
        
        $.ajax({
            method: 'GET',
            url: '/sells/pos/get_product_row/' + variation_id + '/' + location_id,
            async: false,
            data: {
                product_row: product_row,
                customer_id: customer_id,
                is_direct_sell: is_direct_sell,
                price_group: price_group,
                purchase_line_id: purchase_line_id,
                weighing_scale_barcode: weighing_scale_barcode,
                quantity: quantity,
                is_sales_order: is_sales_order,
                disable_qty_alert: disable_qty_alert,
                is_draft: is_draft,
                default_sale_unit_page: $('#default_sale_unit_page').val(),
                bc_line_layout: $('#bc_inline_product_search').length > 0 ? 1 : 0
            },
            dataType: 'json',
            success: function(result) {
                if (result.success) {
                    if (weighing_scale_barcode !== null && !result.html_modifier && result.enable_sr_no != '1') {
                        var scale_row = $(result.html_content).filter('tr').first();
                        if (!scale_row.find('input.modifiers_exist').length &&
                            scale_row.find('.enable_sr_no').val() !== '1' &&
                            pos_increment_existing_product(
                                scale_row.find('.row_variation_id').val(),
                                __read_number(scale_row.find('.pos_quantity')),
                                scale_row
                            )) {
                            return;
                        }
                    }
                    var bc_inline_mode = $('#bc_inline_product_search').length > 0;
                    var add_at_top = bc_inline_mode || !is_direct_sell;
                    if (add_at_top) {
                        $('table#pos_table tbody').prepend(result.html_content);
                    } else {
                        $('table#pos_table tbody').append(result.html_content);
                    }
                    var saleForm = $('table#pos_table').closest('form');
                    if (saleForm.find('.bc-submission-token').length) {
                        bcPrepareSaleSubmission(saleForm);
                    }
                    //increment row count
                    $('input#product_row_count').val(parseInt(product_row) + 1);
                    var this_row = add_at_top
                        ? $('table#pos_table tbody')
                              .find('tr')
                              .first()
                        : $('table#pos_table tbody')
                              .find('tr')
                              .last();
                    pos_each_row(this_row);

                    //For initial discount if present
                    var line_total = __read_number(this_row.find('input.pos_line_total'));
                    this_row.find('span.pos_line_total_text').text(line_total);

                    pos_total_row();

                    //Check if multipler is present then multiply it when a new row is added.
                    if(__getUnitMultiplier(this_row) != 1){
                        this_row.find('select.sub_unit').trigger('change');
                    }
                    posSupervisorRememberQuantity(this_row);

                    if (result.enable_sr_no == '1') {
                        this_row.find('.row_edit_product_price_model').modal('show');
                    }

                    round_row_to_iraqi_dinnar(this_row);
                    __currency_convert_recursively(this_row);
                    bcSchedulePricingQuote(saleForm);

                    $('input#search_product')
                        .focus()
                        .select();

                    //Used in restaurant module
                    if (result.html_modifier) {
                        this_row.find('td:first').append(result.html_modifier);
                    }

                    if (add_at_top) {
                        $('.pos_product_div').animate({ scrollTop: 0 }, 1000);
                    } else {
                        //scroll bottom of items list
                        $(".pos_product_div").animate({ scrollTop: $('.pos_product_div').prop("scrollHeight")}, 1000);
                    }
                } else {
                    toastr.error(result.msg);
                    $('input#search_product')
                        .focus()
                        .select();
                }
            },
        });
    }
}

//Update values for each row
function bcRoundAmount(value, precision, direction) {
    var units = Number((Math.abs(value) / precision).toFixed(8));
    var rounded = direction === 'Up' ? Math.ceil(units) : (direction === 'Down' ? Math.floor(units) : Math.round(units));
    return Number(((value < 0 ? -1 : 1) * rounded * precision).toFixed(8));
}

function bcVatActiveRounding() {
    var configuration = $('#pos_table tbody tr[data-bc-vat-configuration]').first().data('bc-vat-configuration');
    return configuration ? configuration.rounding : $('#pos_table').data('bc-vat-rounding');
}

function bcRecalculateVatRows() {
    var rows = $('#pos_table tbody tr[data-bc-vat-configuration]');
    if (!rows.length) return false;
    var groups = {};
    rows.each(function() {
        var row = $(this);
        var config = row.data('bc-vat-configuration');
        var rounding = config.rounding;
        var quantity = __read_number(row.find('input.pos_quantity'));
        if (quantity <= 0) return;
        var price = __read_number(row.find('input.pos_unit_price'));
        var amount = bcRoundAmount(quantity * price, rounding.amountPrecision, 'Nearest');
        var discount = __read_number(row.find('input.row_discount_amount'));
        discount = row.find('select.row_discount_type').val() === 'percentage' ? amount * discount / 100 : discount * quantity;
        discount = bcRoundAmount(discount, rounding.amountPrecision, 'Nearest');
        var net = bcRoundAmount(amount - discount, rounding.amountPrecision, 'Nearest');
        var previous = groups[config.group] || { net: 0, vat: 0 };
        var groupNet = previous.net + net;
        var groupVat = bcRoundAmount(groupNet * config.rate / 100, rounding.amountPrecision, rounding.vatDirection);
        var vat = Number((groupVat - previous.vat).toFixed(8));
        groups[config.group] = { net: groupNet, vat: groupVat };
        var gross = Number((net + vat).toFixed(8));
        __write_number(row.find('input.pos_unit_price_inc_tax'), gross / quantity);
        __write_number(row.find('input.item_tax'), vat / quantity);
        __write_number(row.find('input.pos_line_total'), gross);
        row.find('input.bc_line_total').val(gross);
        row.find('span.pos_line_total_text').text(__currency_trans_from_en(gross, true));
    });
    return true;
}

function pos_each_row(row_obj) {
    if (bcRecalculateVatRows()) return;
    var unit_price = __read_number(row_obj.find('input.pos_unit_price'));

    var discounted_unit_price = calculate_discounted_unit_price(row_obj);
    var tax_rate = row_obj
        .find('select.tax_id')
        .find(':selected')
        .data('rate');

    var unit_price_inc_tax =
        discounted_unit_price + __calculate_amount('percentage', tax_rate, discounted_unit_price);
    __write_number(row_obj.find('input.pos_unit_price_inc_tax'), unit_price_inc_tax);

    var discount = __read_number(row_obj.find('input.row_discount_amount'));

    if (discount > 0) {
        var qty = __read_number(row_obj.find('input.pos_quantity'));
        var line_total = qty * unit_price_inc_tax;
        __write_number(row_obj.find('input.pos_line_total'), line_total);
    }

    //var unit_price_inc_tax = __read_number(row_obj.find('input.pos_unit_price_inc_tax'));

    __write_number(row_obj.find('input.item_tax'), unit_price_inc_tax - discounted_unit_price);
}

function posUpdatePurchaseCostWarnings() {
    $('#pos_table tbody tr[data-purchase-cost]').each(function() {
        var row = $(this);
        var cost = Number(row.attr('data-purchase-cost')) * __getUnitMultiplier(row);
        var price = calculate_discounted_unit_price(row);
        var warning = row.find('.pos-purchase-cost-warning');
        var belowCost = Number.isFinite(cost) && Number.isFinite(price) && price < cost - 0.00000001;
        row.toggleClass('pos-below-purchase-cost', belowCost);
        warning.prop('hidden', !belowCost);
        warning.text(belowCost ? warning.attr('data-message').replace(':cost',
            __currency_trans_from_en(cost, true, false, 4)) : '');
    });
}

function pos_total_row() {
    bcRecalculateVatRows();
    posUpdatePurchaseCostWarnings();
    var total_quantity = 0;
    var price_total = get_subtotal();
    $('table#pos_table tbody tr').each(function() {
        total_quantity = total_quantity + __read_number($(this).find('input.pos_quantity'));
    });

    //updating shipping charges
    $('span#shipping_charges_amount').text(
        __currency_trans_from_en(__read_number($('input#shipping_charges_modal')), false)
    );

    $('span.total_quantity').each(function() {
        $(this).html(__number_f(total_quantity));
    });

    //$('span.unit_price_total').html(unit_price_total);
    $('span.price_total').html(__currency_trans_from_en(price_total, false));
    calculate_billing_details(price_total);
}

function get_subtotal() {
    var price_total = 0;

    $('table#pos_table tbody tr').each(function() {
        price_total = price_total + __read_number($(this).find('input.pos_line_total'));
    });

    //Go through the modifier prices.
    $('input.modifiers_price').each(function() {
        var modifier_price = __read_number($(this));
        var modifier_quantity = $(this).closest('.product_modifier').find('.modifiers_quantity').val();
        var modifier_subtotal = modifier_price * modifier_quantity;
        price_total = price_total + modifier_subtotal;
    });

    return price_total;
}

function calculate_billing_details(price_total) {
    var discount = pos_discount(price_total);
    if ($('#reward_point_enabled').length) {
        total_customer_reward = $('#rp_redeemed_amount').val();
        discount = parseFloat(discount) + parseFloat(total_customer_reward);

        if ($('input[name="is_direct_sale"]').length <= 0) {
            $('span#total_discount').text(__currency_trans_from_en(discount, false));
        }
    }

    var order_tax = pos_order_tax(price_total, discount);

    //Add shipping charges.
    var shipping_charges = __read_number($('input#shipping_charges'));

    var additional_expense = 0;
    //calculate additional expenses
    if ($('input#additional_expense_value_1').length > 0) {
        additional_expense += __read_number($('input#additional_expense_value_1'));
    }
    if ($('input#additional_expense_value_2').length > 0) {
        additional_expense += __read_number($('input#additional_expense_value_2'))
    }
    if ($('input#additional_expense_value_3').length > 0) {
        additional_expense += __read_number($('input#additional_expense_value_3'))
    }
    if ($('input#additional_expense_value_4').length > 0) {
        additional_expense += __read_number($('input#additional_expense_value_4'))
    }

    //Add packaging charge
    var packing_charge = 0;
    if ($('#types_of_service_id').length > 0 && 
            $('#types_of_service_id').val()) {
        packing_charge = __calculate_amount($('#packing_charge_type').val(), 
            __read_number($('input#packing_charge')), price_total);

        $('#packing_charge_text').text(__currency_trans_from_en(packing_charge, false));
    }

    var total_payable = price_total + order_tax - discount + shipping_charges + packing_charge + additional_expense;

    var rounding_multiple = $('#amount_rounding_method').val() ? parseFloat($('#amount_rounding_method').val()) : 0;
    var round_off_data = __round(total_payable, rounding_multiple);
    var bc_rounding = bcVatActiveRounding();
    if (bc_rounding) {
        var bc_total = bc_rounding.invoiceEnabled
            ? bcRoundAmount(total_payable, bc_rounding.invoicePrecision, bc_rounding.invoiceDirection)
            : total_payable;
        round_off_data = { number: bc_total, diff: Number((bc_total - total_payable).toFixed(8)) };
    }
    var total_payable_rounded = round_off_data.number;

    var round_off_amount = round_off_data.diff;
    if (round_off_amount != 0) {
        $('span#round_off_text').text(__currency_trans_from_en(round_off_amount, false));
    } else {
        $('span#round_off_text').text(0);
    }
    $('input#round_off_amount').val(round_off_amount);

    __write_number($('input#final_total_input'), total_payable_rounded);
    var curr_exchange_rate = 1;
    if ($('#exchange_rate').length > 0 && $('#exchange_rate').val()) {
        curr_exchange_rate = __read_number($('#exchange_rate'));
    }
    var shown_total = total_payable_rounded * curr_exchange_rate;
    $('span#total_payable').text(__currency_trans_from_en(shown_total, false));

    $('span.total_payable_span').text(__currency_trans_from_en(total_payable_rounded, true));

    //Check if edit form then don't update price.
    if ($('form#edit_pos_sell_form').length == 0 && $('form#edit_sell_form').length == 0) {
        var firstPayment = $('#payment_rows_div .payment_row').first();
        if (!firstPayment.data('pos-cash-initialized') ||
            firstPayment.find('select.payment_types_dropdown').first().val() !== 'cash') {
            __write_number($('.payment-amount').first(), total_payable_rounded);
        }
    }

    $(document).trigger('invoice_total_calculated');

    calculate_balance_due();
}

function pos_discount(total_amount) {
    var calculation_type = $('#discount_type').val();
    var calculation_amount = __read_number($('#discount_amount'));

    var discount = __calculate_amount(calculation_type, calculation_amount, total_amount);

    $('span#total_discount').text(__currency_trans_from_en(discount, false));

    return discount;
}

function pos_order_tax(price_total, discount) {
    var tax_rate_id = $('#tax_rate_id').val();
    var calculation_type = 'percentage';
    var calculation_amount = __read_number($('#tax_calculation_amount'));
    var total_amount = price_total - discount;

    if (tax_rate_id) {
        var order_tax = __calculate_amount(calculation_type, calculation_amount, total_amount);
    } else {
        var order_tax = 0;
    }

    $('span#order_tax').text(__currency_trans_from_en(order_tax, false));

    return order_tax;
}

function calculate_balance_due() {
    var total_payable = __read_number($('#final_total_input'));
    var total_paying = 0;
    $('#payment_rows_div')
        .find('.payment-amount')
        .each(function() {
            total_paying += __read_number($(this));
        });
    var bal_due = Number((total_payable - total_paying).toFixed(8));
    var change_return = 0;
    var retained_excess = 0;

    //change_return
    if (bal_due < 0) {
        change_return = bal_due * -1;
        if ($('#modal_payment').attr('data-bc-retain-mpesa-excess') === '1') {
            var cash_paying = 0;
            var manual_paying = 0;
            $('#payment_rows_div .payment_row').each(function() {
                var row = $(this);
                if (row.find('.payment_types_dropdown').first().val() === 'cash') {
                    cash_paying += __read_number(row.find('.payment-amount').first());
                }
                if (row.find('.payment_types_dropdown').first().val() === 'mpesa'
                    && (row.find('.mpesa_payment_id').val()
                        || (row.find('.mpesa_receipt_number').val() && !row.find('.checkout_request_id').val()))) {
                    manual_paying += __read_number(row.find('.payment-amount').first());
                }
            });
            retained_excess = Math.min(manual_paying, Math.max(0, Number((change_return - cash_paying).toFixed(8))));
            change_return -= retained_excess;
        }
        var changePrecision = posPaymentPrecision(change_return);
        __write_number($('input#change_return'), change_return, false, changePrecision);
        $('span.change_return_span').text(__currency_trans_from_en(change_return, true, false, changePrecision));
        bal_due = 0;
    } else {
        __write_number($('input#change_return'), 0);
        $('span.change_return_span').text(__currency_trans_from_en(0, true));
        change_return = 0;
        
    }

    $('#mpesa_retained_excess_data').toggleClass('hide', retained_excess === 0);
    $('span.mpesa_retained_excess_span').text(__currency_trans_from_en(retained_excess, true, false, posPaymentPrecision(retained_excess)));

    if (change_return !== 0) {
        $('#change_return_payment_data').removeClass('hide');
        var hasCash = $('#payment_rows_div select.payment_types_dropdown').filter(function() {
            return $(this).val() === 'cash';
        }).length > 0;
        if (hasCash && $('#change_return_method').val() !== 'cash') {
            $('#change_return_method').val('cash').trigger('change');
        }
    } else {
        $('#change_return_payment_data').addClass('hide');
    }

    var paidPrecision = posPaymentPrecision(total_paying);
    __write_number($('input#total_paying_input'), total_paying, false, paidPrecision);
    $('span.total_paying').text(__currency_trans_from_en(total_paying, true, false, paidPrecision));

    var balancePrecision = posPaymentPrecision(bal_due);
    __write_number($('input#in_balance_due'), bal_due, false, balancePrecision);
    $('span.balance_due').text(__currency_trans_from_en(bal_due, true, false, balancePrecision));

    __highlight(bal_due * -1, $('span.balance_due'));
    __highlight(change_return * -1, $('span.change_return_span'));
}

function isValidPosForm() {
    flag = true;
    $('span.error').remove();

    if ($('select#customer_id').val() == null) {
        flag = false;
        error = '<span class="error">' + LANG.required + '</span>';
        $(error).insertAfter($('select#customer_id').parent('div'));
    }

    if ($('tr.product_row').length == 0) {
        flag = false;
        error = '<span class="error">' + LANG.no_products + '</span>';
        $(error).insertAfter($('input#search_product').parent('div'));
    }

    return flag;
}

function posLocationCustomerDefaults(locationId) {
    var element = document.getElementById('pos_location_customer_defaults');
    if (!element || !$('form#add_pos_sell_form').length) return null;
    return JSON.parse(element.textContent)[String(locationId)] || null;
}

function posApplyLocationCustomerDefault(entry) {
    var customer = entry.customer || {};
    var fields = {
        default_customer_id: customer.id || '',
        default_customer_name: customer.name || '',
        default_customer_balance: customer.balance || '',
        default_customer_address: customer.shipping_address || '',
        default_customer_pay_term_number: customer.pay_term_number || '',
        default_customer_pay_term_type: customer.pay_term_type || '',
        default_selling_price_group: customer.price_calculation_type === 'selling_price_group'
            ? (customer.selling_price_group_id || '') : '',
    };
    Object.keys(fields).forEach(function(id) {
        $('#' + id).val(fields[id]).prop('defaultValue', fields[id]);
    });
    $('#pos_default_customer_warning').toggleClass('hide', !entry.unavailable);
}

function reset_pos_form(locationCustomerDefault){
    if (!(window.posSaleRecovery && typeof window.posSaleRecovery.isRestoring === 'function'
        && window.posSaleRecovery.isRestoring()) && !bcClearSaleSubmission(pos_form_obj)) return false;
    if (window.posSaleRecovery) window.posSaleRecovery.clear();

	//If on edit page then redirect to Add POS page
	if($('form#edit_pos_sell_form').length > 0){
		setTimeout(function() {
			window.location = $("input#pos_redirect_url").val();
		}, 4000);
		return true;
	}
	
    //reset all repair defects tags
    if ($("#repair_defects").length > 0) {
        tagify_repair_defects.removeAllTags();
    }

	if(pos_form_obj[0]){
		pos_form_obj[0].reset();
	}
	if(sell_form[0]){
		sell_form[0].reset();
	}
    if (locationCustomerDefault) {
        posApplyLocationCustomerDefault(locationCustomerDefault);
    }
    $('#payment_rows_div .payment_row').each(function () {
        if (window.resetMpesaRowState) {
            window.resetMpesaRowState(this, { clearPhone: true });
        }
    });
    $('#mpesa_multipay').prop('checked', false);
	set_default_customer();
	set_location();

	$('tr.product_row').remove();
	$('span.total_quantity, span.price_total, span#total_discount, span#order_tax, span#total_payable, span#shipping_charges_amount').text(0);
	$('span.total_payable_span', 'span.total_paying', 'span.balance_due').text(0);

	$('#modal_payment').find('.remove_payment_row').each( function(){
		$(this).closest('.payment_row').remove();
	});
    $('#payment_rows_div .payment_row').removeData('pos-cash-initialized').removeData('pos-payment-method');

    if ($('#is_credit_sale').length) {
        $('#is_credit_sale').val(0);
    }

	//Reset discount
	__write_number($('input#discount_amount'), $('input#discount_amount').data('default'));
	$('input#discount_type').val($('input#discount_type').data('default'));

	//Reset tax rate
	$('input#tax_rate_id').val($('input#tax_rate_id').data('default'));
	__write_number($('input#tax_calculation_amount'), $('input#tax_calculation_amount').data('default'));

	$('select.payment_types_dropdown').not('#change_return_method').val('cash').trigger('change');
	$('#change_return_method').trigger('change');
	$('#price_group').trigger('change');

	//Reset shipping
	__write_number($('input#shipping_charges'), $('input#shipping_charges').data('default'));
	$('input#shipping_details').val($('input#shipping_details').data('default'));
    $('input#shipping_status, input#delivered_to').val('');
    if (!$('#pos_location_customer_defaults').length) {
        $('input#shipping_address').val('');
    }
	if($('input#is_recurring').length > 0){
		$('input#is_recurring').iCheck('update');
	};
    if($('input#is_kitchen_order').length > 0){
		$('input#is_kitchen_order').iCheck('update');
	};
    if($('#invoice_layout_id').length > 0){
        $('#invoice_layout_id').trigger('change');
    };
    $('span#round_off_text').text(0);

    //repair module extra  fields reset
    if ($('#repair_device_id').length > 0) {
        $('#repair_device_id').val('').trigger('change');
    }

    //Status is hidden in sales order
    if ($('#status').length > 0 && $('#status').is(":visible")) {
        $('#status').val('').trigger('change');
    }
    if ($('#transaction_date').length > 0 && $('#transaction_date').data("DateTimePicker")) {
        $('#transaction_date').data("DateTimePicker").date(moment());
    }
    if ($('.paid_on').length > 0) {
        $('.paid_on').data("DateTimePicker").date(moment());
    }
    if ($('#commission_agent').length > 0) {
        $('#commission_agent').val('').trigger('change');
    } 

    //reset contact due
    $('.contact_due_text').find('span').text('');
    $('.contact_due_text').addClass('hide');

    $(document).trigger('sell_form_reset');
}

function set_default_customer() {
    var default_customer_id = $('#default_customer_id').val();
    var default_customer_name = $('#default_customer_name').val();
    var default_customer_balance = $('#default_customer_balance').val();
    var default_customer_address = $('#default_customer_address').val();
    var exists = default_customer_id ? $('select#customer_id option[value=' + default_customer_id + ']').length : 0;
    if (exists == 0 && default_customer_id) {
        $('select#customer_id').append(
            $('<option>', { value: default_customer_id, text: default_customer_name })
        );
    }
    $('#advance_balance_text').text(__currency_trans_from_en(default_customer_balance), true);
    $('#advance_balance').val(default_customer_balance);
    $('#shipping_address_modal').val(default_customer_address);
    if ($('#pos_location_customer_defaults').length || default_customer_address) {
        $('#shipping_address').val(default_customer_address);
    }
    if ($('#default_customer_pay_term_number').length) {
        $('#pay_term_number').val($('#default_customer_pay_term_number').val());
        $('#pay_term_type').val($('#default_customer_pay_term_type').val());
    }
    $('select#customer_id')
        .val(default_customer_id)
        .trigger('change');

    if ($('#default_selling_price_group').val()) {
        $('#price_group').val($('#default_selling_price_group').val());
        $('#price_group').change();
    }

    //initialize tags input (tagify)
    if ($("textarea#repair_defects").length > 0 && !customer_set) {
        let suggestions = [];
        if ($("input#pos_repair_defects_suggestion").length > 0 && $("input#pos_repair_defects_suggestion").val().length > 2) {
            suggestions = JSON.parse($("input#pos_repair_defects_suggestion").val());    
        }
        let repair_defects = document.querySelector('textarea#repair_defects');
        tagify_repair_defects = new Tagify(repair_defects, {
                  whitelist: suggestions,
                  maxTags: 100,
                  dropdown: {
                    maxItems: 100,           // <- mixumum allowed rendered suggestions
                    classname: "tags-look", // <- custom classname for this dropdown, so it could be targeted
                    enabled: 0,             // <- show suggestions on focus
                    closeOnSelect: false    // <- do not hide the suggestions dropdown once an item has been selected
                  }
                });
    }

    customer_set = true;
}

//Set the location and initialize printer
function set_location() {
    if ($('select#select_location_id').length == 1) {
        $('input#location_id').val($('select#select_location_id').val());
        $('input#location_id').data(
            'receipt_printer_type',
            $('select#select_location_id')
                .find(':selected')
                .data('receipt_printer_type')
        );
        $('input#location_id').data(
            'default_payment_accounts',
            $('select#select_location_id')
                .find(':selected')
                .data('default_payment_accounts')
        );

        $('input#location_id').attr(
            'data-default_price_group',
            $('select#select_location_id')
                .find(':selected')
                .data('default_price_group')
        );
    }

    if ($('input#location_id').val()) {
        $('input#search_product')
            .prop('disabled', false)
            .focus();
    } else {
        $('input#search_product').prop('disabled', true);
    }

    set_change_return_account();
    initialize_printer();
}

function initialize_printer() {
    if ($('input#location_id').data('receipt_printer_type') == 'printer') {
        initializeSocket();
    }
}

$('body').on('click', 'label', function(e) {
    var field_id = $(this).attr('for');
    if (field_id) {
        if ($('#' + field_id).hasClass('select2')) {
            $('#' + field_id).select2('open');
            return false;
        }
    }
});

$('body').on('focus', 'select', function(e) {
    var field_id = $(this).attr('id');
    if (field_id) {
        if ($('#' + field_id).hasClass('select2')) {
            $('#' + field_id).select2('open');
            return false;
        }
    }
});

function round_row_to_iraqi_dinnar(row) {
    if (iraqi_selling_price_adjustment) {
        var element = row.find('input.pos_unit_price_inc_tax');
        var unit_price = round_to_iraqi_dinnar(__read_number(element));
        __write_number(element, unit_price);
        element.change();
    }
}

//Live Business Central posting status shown while a sale is finalizing, so
//cashiers see what BC is doing (lot allocation, posting, line count, elapsed
//time) instead of a silent spinner. Shows nothing when BC is not involved.
var bc_post_status_timer = null;
var bc_post_status_started = null;
function startBcPostStatusWatch(token) {
    stopBcPostStatusWatch();
    bc_post_status_started = Date.now();
    var el = $('#bc_post_status_overlay');
    if (el.length === 0) {
        el = $(
            '<div id="bc_post_status_overlay" style="position:fixed;top:64px;right:16px;' +
            'z-index:20000;background:#0f3b67;color:#fff;padding:12px 18px;border-radius:12px;' +
            'box-shadow:0 6px 24px rgba(0,0,0,.3);font-size:14px;font-weight:600;display:none;max-width:420px;' +
            'white-space:normal;line-height:1.35;">' +
            '<i class="fa fa-spinner fa-spin" style="margin-right:8px;"></i>' +
            '<span class="bc-post-status-text"></span></div>'
        );
        $('body').append(el);
    }
    bc_post_status_timer = setInterval(function() {
        $.get('/sells/pos/bc-post-status', { token: token }, function(status) {
            if (!bc_post_status_timer || !status || status.state === 'idle') {
                return;
            }
            var elapsed = Math.round((Date.now() - bc_post_status_started) / 1000);
            var text = status.step || 'Synchronizing with Business Central';
            if (status.state === 'posting' && status.line_count) {
                text += ' \u2014 ' + status.line_count + (status.line_count == 1 ? ' line' : ' lines');
            }
            text += ' \u2026 ' + elapsed + 's';
            el.find('.bc-post-status-text').text(text);
            el.show();
        }, 'json');
    }, 1000);
}
function stopBcPostStatusWatch() {
    if (bc_post_status_timer) {
        clearInterval(bc_post_status_timer);
        bc_post_status_timer = null;
    }
    $('#bc_post_status_overlay').hide();
}

function pos_print(receipt) {
    //If printer type then connect with websocket
    if (receipt.print_type == 'printer') {
        var content = receipt;
        content.type = 'print-receipt';

        //Check if ready or not, then print.
        if (socket != null && socket.readyState == 1) {
            socket.send(JSON.stringify(content));
        } else {
            initializeSocket();
            setTimeout(function() {
                socket.send(JSON.stringify(content));
            }, 700);
        }

    } else if (receipt.bc_invoice_url) {
        //Print the posted Business Central invoice (pure BC report layout).
        //On BC refusal the BC error is shown; nothing else is printed.
        __print_bc_invoice(receipt.bc_invoice_url);
    } else if (receipt.html_content != '') {
        var title = document.title;
        if (typeof receipt.print_title != 'undefined') {
            document.title = receipt.print_title;
        }

        //If printer type browser then print content
        $('#receipt_section').html(receipt.html_content);
        __currency_convert_recursively($('#receipt_section'));
        __print_receipt('receipt_section');

        setTimeout(function() {
            document.title = title;
        }, 1200);
    }
}

function calculate_discounted_unit_price(row) {
    var this_unit_price = __read_number(row.find('input.pos_unit_price'));
    var row_discounted_unit_price = this_unit_price;
    var row_discount_type = row.find('select.row_discount_type').val();
    var row_discount_amount = __read_number(row.find('input.row_discount_amount'));
    if (row_discount_amount) {
        if (row_discount_type == 'fixed') {
            row_discounted_unit_price = this_unit_price - row_discount_amount;
        } else {
            row_discounted_unit_price = __substract_percent(this_unit_price, row_discount_amount);
        }
    }

    return row_discounted_unit_price;
}

function get_unit_price_from_discounted_unit_price(row, discounted_unit_price) {
    var this_unit_price = discounted_unit_price;
    var row_discount_type = row.find('select.row_discount_type').val();
    var row_discount_amount = __read_number(row.find('input.row_discount_amount'));
    if (row_discount_amount) {
        if (row_discount_type == 'fixed') {
            this_unit_price = discounted_unit_price + row_discount_amount;
        } else {
            this_unit_price = __get_principle(discounted_unit_price, row_discount_amount, true);
        }
    }

    return this_unit_price;
}

//Update quantity if line subtotal changes
$('table#pos_table tbody').on('change', 'input.pos_line_total', function() {

    var subtotal = __read_number($(this));
    var tr = $(this).parents('tr');
    var quantity_element = tr.find('input.pos_quantity');
    var unit_price_inc_tax = __read_number(tr.find('input.pos_unit_price_inc_tax'));
    var quantity = subtotal / unit_price_inc_tax;
    __write_number(quantity_element, quantity);
    if ($('#pos_supervisor_approval').length) {
        quantity_element.trigger('change');
        return;
    }

    __write_number($(this), subtotal, false);


    if (sell_form_validator) {
        sell_form_validator.element(quantity_element);
    }
    if (pos_form_validator) {
        pos_form_validator.element(quantity_element);
    }
    tr.find('span.pos_line_total_text').text(__currency_trans_from_en(subtotal, true));

    pos_total_row();
});

$('div#product_list_body').on('scroll', function() {


    if ($(this).scrollTop() + $(this).innerHeight() >= $(this)[0].scrollHeight) {
        var page = parseInt($('#suggestion_page').val());
        page += 1;
        $('#suggestion_page').val(page);
        var location_id = $('input#location_id').val();
        var category_id = global_p_category_id;
        var brand_id = global_brand_id;

        var is_enabled_stock = null;
        if ($("#is_enabled_stock").length) {
            is_enabled_stock = $("#is_enabled_stock").val();
        }

        var device_model_id = null;
        if ($("#repair_model_id").length) {
            device_model_id = $("#repair_model_id").val();
        }

        get_product_suggestion_list(category_id, brand_id, location_id, null, is_enabled_stock, device_model_id);
    }
});

$(document).on('ifChecked', '#is_recurring', function() {
    $('#recurringInvoiceModal').modal('show');
});

$(document).on('shown.bs.modal', '#recurringInvoiceModal', function() {
    $('input#recur_interval').focus();
});

$(document).on('click', '#select_all_service_staff', function() {
    var val = $('#res_waiter_id').val();
    $('#pos_table tbody')
        .find('select.order_line_service_staff')
        .each(function() {
            $(this)
                .val(val)
                .change();
        });
});

$(document).on('click', '.print-invoice-link', function(e) {
    e.preventDefault();
    $.ajax({
        url: $(this).attr('href') + "?check_location=true",
        dataType: 'json',
        success: function(result) {
            if (result.success == 1) {
                //Check if enabled or not
                if (result.receipt.is_enabled) {
                    pos_print(result.receipt);
                }
            } else {
                toastr.error(result.msg);
            }

        },
    });
});

function getCustomerRewardPoints() {
    if ($('#reward_point_enabled').length <= 0) {
        return false;
    }
    var is_edit = $('form#edit_sell_form').length || 
    $('form#edit_pos_sell_form').length ? true : false;
    if (is_edit && !customer_set) {
        return false;
    }

    var customer_id = $('#customer_id').val();

    $.ajax({
        method: 'POST',
        url: '/sells/pos/get-reward-details',
        data: { 
            customer_id: customer_id
        },
        dataType: 'json',
        success: function(result) {
            $('#available_rp').text(result.points);
            $('#rp_redeemed_modal').data('max_points', result.points);
            updateRedeemedAmount();
            $('#rp_redeemed_amount').change()
        },
    });
}

function updateRedeemedAmount(argument) {
    var points = $('#rp_redeemed_modal').val().trim();
    points = points == '' ? 0 : parseInt(points);
    var amount_per_unit_point = parseFloat($('#rp_redeemed_modal').data('amount_per_unit_point'));
    var redeemed_amount = points * amount_per_unit_point;
    $('#rp_redeemed_amount_text').text(__currency_trans_from_en(redeemed_amount, true));
    $('#rp_redeemed').val(points);
    $('#rp_redeemed_amount').val(redeemed_amount);
}

$(document).on('change', 'select#customer_id', function(){
    var default_customer_id = $('#default_customer_id').val();
    if ($(this).val() == default_customer_id) {
        //Disable reward points for walkin customers
        if ($('#rp_redeemed_modal').length) {
            $('#rp_redeemed_modal').val('');
            $('#rp_redeemed_modal').change();
            $('#rp_redeemed_modal').attr('disabled', true);
            $('#available_rp').text('');
            updateRedeemedAmount();
            pos_total_row();
        }
    } else {
        if ($('#rp_redeemed_modal').length) {
            $('#rp_redeemed_modal').removeAttr('disabled');
        }
        getCustomerRewardPoints();
    }

    get_sales_orders();
});

$(document).on('change', '#rp_redeemed_modal', function(){
    var points = $(this).val().trim();
    points = points == '' ? 0 : parseInt(points);
    var amount_per_unit_point = parseFloat($(this).data('amount_per_unit_point'));
    var redeemed_amount = points * amount_per_unit_point;
    $('#rp_redeemed_amount_text').text(__currency_trans_from_en(redeemed_amount, true));
    var reward_validation = isValidatRewardPoint();
    if (!reward_validation['is_valid']) {
        toastr.error(reward_validation['msg']);
        $('#rp_redeemed_modal').select();
    }
});

$(document).on('change', '.direct_sell_rp_input', function(){
    updateRedeemedAmount();
    pos_total_row();
});

function isValidatRewardPoint() {
    var element = $('#rp_redeemed_modal');
    var points = element.val().trim();
    points = points == '' ? 0 : parseInt(points);

    var max_points = parseInt(element.data('max_points'));
    var is_valid = true;
    var msg = '';

    if (points == 0) {
        return {
            is_valid: is_valid,
            msg: msg
        }
    }

    var rp_name = $('input#rp_name').val();
    if (points > max_points) {
        is_valid = false;
        msg = __translate('max_rp_reached_error', {max_points: max_points, rp_name: rp_name});
    }

    var min_order_total_required = parseFloat(element.data('min_order_total'));

    var order_total = __read_number($('#final_total_input'));

    if (order_total < min_order_total_required) {
        is_valid = false;
        msg = __translate('min_order_total_error', {min_order: __currency_trans_from_en(min_order_total_required, true), rp_name: rp_name});
    }

    var output = {
        is_valid: is_valid,
        msg: msg,
    }

    return output;
}

function adjustComboQty(tr){
    if(tr.find('input.product_type').val() == 'combo'){
        var qty = __read_number(tr.find('input.pos_quantity'));
        var multiplier = __getUnitMultiplier(tr);

        tr.find('input.combo_product_qty').each(function(){
            $(this).val($(this).data('unit_quantity') * qty * multiplier);
        });
    }
}

$(document).on('change', '#types_of_service_id', function(){
    var types_of_service_id = $(this).val();
    var location_id = $('#location_id').val();

    if(types_of_service_id) {
        $.ajax({
            method: 'POST',
            url: '/sells/pos/get-types-of-service-details',
            data: { 
                types_of_service_id: types_of_service_id,
                location_id: location_id
            },
            dataType: 'json',
            success: function(result) {
                //reset form if price group is changed
                var prev_price_group = $('#types_of_service_price_group').val();
                if(result.price_group_id) {
                    $('#types_of_service_price_group').val(result.price_group_id);
                    $('#price_group_text').removeClass('hide');
                    $('#price_group_text span').text(result.price_group_name);
                } else {
                    $('#types_of_service_price_group').val('');
                    $('#price_group_text').addClass('hide');
                    $('#price_group_text span').text('');
                }
                $('#types_of_service_id').val(types_of_service_id);
                $('.types_of_service_modal').html(result.modal_html);
                
                if (prev_price_group != result.price_group_id) {
                    if ($('form#edit_pos_sell_form').length > 0) {
                        $('table#pos_table tbody').html('');
                        pos_total_row();
                    } else {
                        reset_pos_form();
                    }
                } else {
                    pos_total_row();
                }

                $('.types_of_service_modal').modal('show');
            },
        });
    } else {
        $('.types_of_service_modal').html('');
        $('#types_of_service_price_group').val('');
        $('#price_group_text').addClass('hide');
        $('#price_group_text span').text('');
        $('#packing_charge_text').text('');
        if ($('form#edit_pos_sell_form').length > 0) {
            $('table#pos_table tbody').html('');
            pos_total_row();
        } else {
            reset_pos_form();
        }
    }
});

$(document).on('change', 'input#packing_charge, #additional_expense_value_1, #additional_expense_value_2, \
        #additional_expense_value_3, #additional_expense_value_4', function() {
    pos_total_row();
});

$(document).on('click', '.service_modal_btn', function(e) {
    if ($('#types_of_service_id').val()) {
        $('.types_of_service_modal').modal('show');
    }
});

function set_change_return_account() {
    var account = $('#change_return_account');
    if (!account.length) return;
    var defaults = $('select#select_location_id').length
        ? $('select#select_location_id').find(':selected').data('default_payment_accounts')
        : $('#location_id').data('default_payment_accounts');
    var method = $('#change_return_method').val();
    var locationAccount = defaults && defaults[method];
    var accountId = account.attr('data-change-account') ||
        (locationAccount && Number(locationAccount.is_enabled) === 1 && locationAccount.account
            ? locationAccount.account : account.attr('data-payment-account')) || '';
    if (accountId && !account.find('option').filter(function() { return this.value === String(accountId); }).length) {
        toastr.error(account.attr('data-default-account-error'));
        account.val('').trigger('change');
        return;
    }
    account.val(accountId).trigger('change');
}

$(document).on('change', '.payment_types_dropdown', function(e) {
    if (this.id === 'change_return_method') {
        set_change_return_account();
        return;
    }
    var default_accounts = $('select#select_location_id').length ? 
                $('select#select_location_id')
                .find(':selected')
                .data('default_payment_accounts') : $('#location_id').data('default_payment_accounts');
    var payment_type = $(this).val();
    var payment_row = $(this).closest('.payment_row');
    if (payment_type && payment_type != 'advance') {
        var default_account = default_accounts && default_accounts[payment_type]['account'] ? 
            default_accounts[payment_type]['account'] : '';
        var row_index = payment_row.find('.payment_row_index').val();

        var account_dropdown = payment_row.find('select#account_' + row_index);
        if (account_dropdown.length && default_accounts) {
            account_dropdown.val(default_account);
            account_dropdown.change();
        }
    }

    //Validate max amount and disable account if advance 
    amount_element = payment_row.find('.payment-amount');
    account_dropdown = payment_row.find('.account-dropdown');
    if (payment_type == 'advance') {
        max_value = $('#advance_balance').val();
        msg = $('#advance_balance').data('error-msg');
        amount_element.rules('add', {
            'max-value': max_value,
            messages: {
                'max-value': msg,
            },
        });
        if (account_dropdown) {
            account_dropdown.prop('disabled', true);
            account_dropdown.closest('.form-group').addClass('hide');
        }
    } else {
        amount_element.rules("remove", "max-value");
        if (account_dropdown) {
            account_dropdown.prop('disabled', false); 
            account_dropdown.closest('.form-group').removeClass('hide');
        }    
    }
});

$(document).on('show.bs.modal', '#recent_transactions_modal', function () {
    get_recent_transactions('final', $('div#tab_final'));
});
$(document).on('shown.bs.tab', 'a[href="#tab_quotation"]', function () {
    get_recent_transactions('quotation', $('div#tab_quotation'));
});
$(document).on('shown.bs.tab', 'a[href="#tab_draft"]', function () {
    get_recent_transactions('draft', $('div#tab_draft'));
});

function disable_pos_form_actions(){
    if (!window.navigator.onLine) {
        return false;
    }

    $('div.pos-processing').show();
    $('#pos-save').attr('disabled', 'true');
    $('div.pos-form-actions').find('button').attr('disabled', 'true');
}

function enable_pos_form_actions(){
    $('div.pos-processing').hide();
    $('#pos-save').removeAttr('disabled');
    $('div.pos-form-actions').find('button').removeAttr('disabled');
}

$(document).on('change', '#recur_interval_type', function() {
    if ($(this).val() == 'months') {
        $('.subscription_repeat_on_div').removeClass('hide');
    } else {
        $('.subscription_repeat_on_div').addClass('hide');
    }
});

function validate_discount_field() {
    discount_element = $('#discount_amount_modal');
    discount_type_element = $('#discount_type_modal');

    if ($('#add_sell_form').length || $('#edit_sell_form').length) {
        discount_element = $('#discount_amount');
        discount_type_element = $('#discount_type');
    }
    var max_value = parseFloat(discount_element.data('max-discount'));
    if (discount_element.val() != '' && !isNaN(max_value)) {
        if (discount_type_element.val() == 'fixed') {
            var subtotal = get_subtotal();
            //get max discount amount
            max_value = __calculate_amount('percentage', max_value, subtotal)
        }

        discount_element.rules('add', {
            'max-value': max_value,
            messages: {
                'max-value': discount_element.data('max-discount-error_msg'),
            },
        });
    } else {
        discount_element.rules("remove", "max-value");      
    }
    discount_element.trigger('change');
}

$(document).on('change', '#discount_type_modal, #discount_type', function() {
    validate_discount_field();
});

function update_shipping_address(data) {
    if ($('#shipping_address_div').length) {
        var shipping_address = '';
        if (data.supplier_business_name) {
            shipping_address += data.supplier_business_name;
        }
        if (data.name) {
            shipping_address += ',<br>' + data.name;
        }
        if (data.text) {
            shipping_address += ',<br>' + data.text;
        }
        shipping_address += ',<br>' + data.shipping_address ;
        $('#shipping_address_div').html(shipping_address);
    }
    if ($('#billing_address_div').length) {
        var address = [];
        if (data.supplier_business_name) {
            address.push(data.supplier_business_name);
        }
        if (data.name) {
            address.push('<br>' + data.name);
        }
        if (data.text) {
            address.push('<br>' + data.text);
        }
        if (data.address_line_1) {
            address.push('<br>' + data.address_line_1);
        }
        if (data.address_line_2) {
            address.push('<br>' + data.address_line_2);
        }
        if (data.city) {
            address.push('<br>' + data.city);
        }
        if (data.state) {
            address.push(data.state);
        }
        if (data.country) {
            address.push(data.country);
        }
        if (data.zip_code) {
            address.push('<br>' + data.zip_code);
        }
        var billing_address = address.join(', ');
        $('#billing_address_div').html(billing_address);
    }

    if ($('#shipping_custom_field_1').length) {
        let shipping_custom_field_1 = data.shipping_custom_field_details != null ? data.shipping_custom_field_details.shipping_custom_field_1 : '';
        $('#shipping_custom_field_1').val(shipping_custom_field_1);
    }

    if ($('#shipping_custom_field_2').length) {
        let shipping_custom_field_2 = data.shipping_custom_field_details != null ? data.shipping_custom_field_details.shipping_custom_field_2 : '';
        $('#shipping_custom_field_2').val(shipping_custom_field_2);
    }

    if ($('#shipping_custom_field_3').length) {
        let shipping_custom_field_3 = data.shipping_custom_field_details != null ? data.shipping_custom_field_details.shipping_custom_field_3 : '';
        $('#shipping_custom_field_3').val(shipping_custom_field_3);
    }

    if ($('#shipping_custom_field_4').length) {
        let shipping_custom_field_4 = data.shipping_custom_field_details != null ? data.shipping_custom_field_details.shipping_custom_field_4 : '';
        $('#shipping_custom_field_4').val(shipping_custom_field_4);
    }

    if ($('#shipping_custom_field_5').length) {
        let shipping_custom_field_5 = data.shipping_custom_field_details != null ? data.shipping_custom_field_details.shipping_custom_field_5 : '';
        $('#shipping_custom_field_5').val(shipping_custom_field_5);
    }
    
    //update export fields
    if (data.is_export) {
        $('#is_export').prop('checked', true);
        $('div.export_div').show();
        if ($('#export_custom_field_1').length) {
            $('#export_custom_field_1').val(data.export_custom_field_1);
        }
        if ($('#export_custom_field_2').length) {
            $('#export_custom_field_2').val(data.export_custom_field_2);
        }
        if ($('#export_custom_field_3').length) {
            $('#export_custom_field_3').val(data.export_custom_field_3);
        }
        if ($('#export_custom_field_4').length) {
            $('#export_custom_field_4').val(data.export_custom_field_4);
        }
        if ($('#export_custom_field_5').length) {
            $('#export_custom_field_5').val(data.export_custom_field_5);
        }
        if ($('#export_custom_field_6').length) {
            $('#export_custom_field_6').val(data.export_custom_field_6);
        }
    } else {
        $('#export_custom_field_1, #export_custom_field_2, #export_custom_field_3, #export_custom_field_4, #export_custom_field_5, #export_custom_field_6').val('');
        $('#is_export').prop('checked', false);
        $('div.export_div').hide();
    }
    
    $('#shipping_address_modal').val(data.shipping_address);
    $('#shipping_address').val(data.shipping_address);
}

function get_sales_orders() {
    if ($('#sales_order_ids').length) {
        if ($('#sales_order_ids').hasClass('not_loaded')) {
            $('#sales_order_ids').removeClass('not_loaded');
            return false;
        }
        var customer_id = $('select#customer_id').val();
        var location_id = $('input#location_id').val();
        $.ajax({
            url: '/get-sales-orders/' + customer_id + '?location_id=' + location_id,
            dataType: 'json',
            success: function(data) {
                $('#sales_order_ids').select2('destroy').empty().select2({data: data});
                $('table#pos_table tbody').find('tr').each( function(){
                    if (typeof($(this).data('so_id')) !== 'undefined') {
                        $(this).remove();
                    }
                });
                pos_total_row();
            },
        });
    }
}

$("#sales_order_ids").on("select2:select", function (e) {
    var sales_order_id = e.params.data.id;
    var product_row = $('input#product_row_count').val();
    var location_id = $('input#location_id').val();
    $.ajax({
        method: 'GET',
        url: '/get-sales-order-lines',
        async: false,
        data: {
            product_row: product_row,
            sales_order_id: sales_order_id,
            bc_line_layout: $('#bc_inline_product_search').length > 0 ? 1 : 0
        },
        dataType: 'json',
        success: function(result) {
            if (result.html) {
                var html = result.html;
                $(html).find('tr').each(function(){
                    $('table#pos_table tbody')
                    .append($(this))
                    .find('input.pos_quantity');
                    
                    var this_row = $('table#pos_table tbody')
                        .find('tr')
                        .last();
                    pos_each_row(this_row);

                    product_row = parseInt(product_row) + 1;

                    //For initial discount if present
                    var line_total = __read_number(this_row.find('input.pos_line_total'));
                    this_row.find('span.pos_line_total_text').text(line_total);

                    //Check if multipler is present then multiply it when a new row is added.
                    if(__getUnitMultiplier(this_row) > 1){
                        this_row.find('select.sub_unit').trigger('change');
                    }
                    posSupervisorRememberQuantity(this_row);

                    round_row_to_iraqi_dinnar(this_row);
                    __currency_convert_recursively(this_row);
                });

                set_so_values(result.sales_order);

                //increment row count
                $('input#product_row_count').val(product_row);
                
                pos_total_row();
            
            } else {
                toastr.error(result.msg);
                $('input#search_product')
                    .focus()
                    .select();
            }
        },
    });
});

function set_so_values(so) {
    $('textarea[name="sale_note"]').val(so.additional_notes);
    if ($('#shipping_details').is(':visible')) {
        $('#shipping_details').val(so.shipping_details);
    }
    $('#shipping_address').val(so.shipping_address);
    $('#delivered_to').val(so.delivered_to);
    $('#shipping_charges').val( __number_f(so.shipping_charges));
    $('#shipping_status').val(so.shipping_status);
    if ($('#shipping_custom_field_1').length) {
        $('#shipping_custom_field_1').val(so.shipping_custom_field_1);
    }
    if ($('#shipping_custom_field_2').length) {
        $('#shipping_custom_field_2').val(so.shipping_custom_field_2);
    }
    if ($('#shipping_custom_field_3').length) {
        $('#shipping_custom_field_3').val(so.shipping_custom_field_3);
    }
    if ($('#shipping_custom_field_4').length) {
        $('#shipping_custom_field_4').val(so.shipping_custom_field_4);
    }
    if ($('#shipping_custom_field_5').length) {
        $('#shipping_custom_field_5').val(so.shipping_custom_field_5);
    }
}

$("#sales_order_ids").on("select2:unselect", function (e) {
    var sales_order_id = e.params.data.id;
    $('table#pos_table tbody').find('tr').each( function(){
        if (typeof($(this).data('so_id')) !== 'undefined' 
            && $(this).data('so_id') == sales_order_id) {
            $(this).remove();
        pos_total_row();
        }
    });
});

$(document).on('click', '#add_expense', function(){
    $.ajax({
        url: '/expenses/create',
        data: { 
            location_id: $('#select_location_id').val()
        },
        dataType: 'html',
        success: function(result) {
            $('#expense_modal').html(result);
            $('#expense_modal').modal('show');
        },
    });
});

$(document).on('shown.bs.modal', '#expense_modal', function(){
    $('#expense_transaction_date').datetimepicker({
        format: moment_date_format + ' ' + moment_time_format,
        ignoreReadonly: true,
    });
    $('#expense_modal .paid_on').datetimepicker({
        format: moment_date_format + ' ' + moment_time_format,
        ignoreReadonly: true,
    });
    $(this).find('.select2').select2();
    $('#add_expense_modal_form').validate();
});

$(document).on('hidden.bs.modal', '#expense_modal', function(){
    $(this).html('');
});

$(document).on('submit', 'form#add_expense_modal_form', function(e) {
    e.preventDefault();
    var data = $(this).serialize();

    $.ajax({
        method: 'POST',
        url: $(this).attr('action'),
        dataType: 'json',
        data: data,
        success: function(result) {
            if (result.success == true) {
                $('#expense_modal').modal('hide');
                toastr.success(result.msg);
            } else {
                toastr.error(result.msg);
            }
        },
    });
});

function get_contact_due(id) {
    $.ajax({
        method: 'get',
        url: /get-contact-due/ + id,
        dataType: 'text',
        success: function(result) {
            if (result != '') {
                $('.contact_due_text').find('span').text(result);
                $('.contact_due_text').removeClass('hide');
            } else {
                $('.contact_due_text').find('span').text('');
                $('.contact_due_text').addClass('hide');
            }
        },
    });
}

function submitQuickContactForm(form) {
    var data = $(form).serialize();
    $.ajax({
        method: 'POST',
        url: $(form).attr('action'),
        dataType: 'json',
        data: data,
        beforeSend: function(xhr) {
            __disable_submit_button($(form).find('button[type="submit"]'));
        },
        success: function(result) {
            if (result.success == true) {
                var name = result.data.name;

                if (result.data.supplier_business_name) {
                    name += result.data.supplier_business_name;
                }
                
                $('select#customer_id').append(
                    $('<option>', { value: result.data.id, text: name })
                );
                $('select#customer_id')
                    .val(result.data.id)
                    .trigger('change');
                $('div.contact_modal').modal('hide');
                update_shipping_address(result.data)
                toastr.success(result.msg);
            } else {
                toastr.error(result.msg);
            }
        },
    });
}

$(document).on('click', '#send_for_sell_return', function(e) {
    var invoice_no = $('#send_for_sell_return_invoice_no').val();

    if (invoice_no) {
        $.ajax({
            method: 'get',
            url: /validate-invoice-to-return/ + encodeURI(invoice_no),
            dataType: 'json',
            success: function(result) {
                if (result.success == true) {
                    window.location = result.redirect_url ;
                } else {
                    toastr.error(result.msg);
                }
            },
        });
    }
})

    $(document).on('click', '#send_for_sercice_staff_replacement', function (e) {
        var invoice_no = $('#send_for_sell_service_staff_invoice_no').val();

        if (invoice_no) {
            $.ajax({
                method: 'get',
                url: /validate-invoice-to-service-staff-replacement/ + encodeURI(invoice_no),
                dataType: 'json',
                success: function (result) {
                    if (result.success == true) {
                        $('#service_staff_replacement').popover('hide');
                        $('#service_staff_modal').html(result.msg);
                        $('#service_staff_modal').modal('show');
                       
                    } else {
                        toastr.error(result.msg);
                    }
                },
            });
        }
    });

    $(document).on('shown.bs.modal', '#service_staff_modal', function () {
        $('#change_service_staff').validate();
    });


    $(document).on('submit', 'form#change_service_staff', function (e) {
        e.preventDefault();
        var data = $(this).serialize();

        $.ajax({
            method: 'POST',
            url: $(this).attr('action'),
            dataType: 'json',
            data: data,
            success: function (result) {
                if (result.success == true) {
                    $('#service_staff_modal').modal('hide');
                    toastr.success(result.msg);
                } else {
                    toastr.error(result.msg);
                }
            },
        });
    });

$(document).on('ifChanged', 'input[name="search_fields[]"]', function(event) {
    var search_fields = [];
    $('input[name="search_fields[]"]:checked').each(function() {
       search_fields.push($(this).val());
    });

    localStorage.setItem('pos_search_fields', search_fields);
});

function set_search_fields() {
    if ($('input[name="search_fields[]"]').length == 0) {
        return false;
    }

    var pos_search_fields = localStorage.getItem('pos_search_fields');

    if (pos_search_fields === null) {
        pos_search_fields = ['name', 'sku', 'lot'];
    }

    $('input[name="search_fields[]"]').each(function() {
        if (pos_search_fields.indexOf($(this).val()) >= 0) {
            $(this).iCheck('check');
        } else {
            $(this).iCheck('uncheck');
        }
    });
}

$(document).on('click', '#show_service_staff_availability', function(){
    loadServiceStaffAvailability();
})
$(document).on('click', '#refresh_service_staff_availability_status', function(){
    loadServiceStaffAvailability(false);
})
$(document).on('click', 'button.pause_resume_timer', function(e){
    $('.view_modal').find('.overlay').removeClass('hide');
    $.ajax({
        method: 'get',
        url: $(this).attr('data-href'),
        dataType: 'json',
        success: function(result) {
            loadServiceStaffAvailability(false);
        },
    });
})

$(document).on('click', '.mark_as_available', function(e){
    e.preventDefault()
    $('.view_modal').find('.overlay').removeClass('hide');
    $.ajax({
        method: 'get',
        url: $(this).attr('href'),
        dataType: 'json',
        success: function(result) {
            loadServiceStaffAvailability(false);
        },
    });
})
var service_staff_availability_interval = null;

function loadServiceStaffAvailability(show = true) {
    var location_id = $('[name="location_id"]').val();
    $.ajax({
        method: 'get',
        url: $('#show_service_staff_availability').attr('data-href'),
        dataType: 'html',
        data: {location_id: location_id},
        success: function(result) {
            $('.view_modal').html(result);
            if (show) {
                $('.view_modal').modal('show')

                //auto refresh service staff availabilty if modal is open
                service_staff_availability_interval = setInterval(function () {
                    loadServiceStaffAvailability(false);
                }, 60000);
            }
        },
    });
}

$(document).on('hidden.bs.modal', '.view_modal', function(){
    if (service_staff_availability_interval !== null) {
        clearInterval(service_staff_availability_interval);
    }
    service_staff_availability_interval = null;
});


$(document).on('change', '#res_waiter_id', function(e){
    var is_enable = $(this).find('option:selected').data('is_enable');

    if(is_enable){
        swal({
            text: LANG.enter_pin_here,
            buttons: true,
            dangerMode: true,
            content: {
                element: "input",
                attributes: {
                    placeholder: LANG.enter_pin_here,
                    type: "password",
                },
            },
        })
        .then((inputValue) => {
            if (inputValue !== null) {
                    $.ajax({
                        method: 'get',
                        url: '/modules/data/check-staff-pin',
                        dataType: 'json',
                        data: {
                        service_staff_pin: inputValue,
                        user_id : $("#res_waiter_id").val(),
                        },
                        success: (result) => {

                            if (result == false) {
                                toastr.error(LANG.authentication_failed);
                                $("#res_waiter_id").val('');
                            } else {
                                // AJAX request succeeded, resolve
                                toastr.success(LANG.authentication_successfull);
                            }
                        },
                    });
            } else {
                // Handle the "Cancel" action
                $("#res_waiter_id").val('');
            }
        });
        
    }
})
