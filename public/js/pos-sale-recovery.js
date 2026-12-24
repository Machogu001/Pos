(function() {
    'use strict';

    $(function() {
        var config = $('#pos_sale_recovery');
        var form = $('#add_pos_sell_form, #edit_pos_sell_form').first();
        if (!config.length || !form.length) return;

        var key = config.data('key');
        var restoring = false;
        var pending = false;
        var unavailable = false;
        var leaveApproved = false;
        var leaveConfirmationOpen = false;
        var verifiedCustomer = null;
        var restoredNotice = null;
        var fields = [
            'location_id', 'bc_routing_location_code', 'price_group', 'hidden_price_group',
            'pay_term_number', 'pay_term_type', 'commission_agent', 'invoice_layout_id',
            'invoice_scheme_id', 'transaction_date', 'exchange_rate', 'discount_type',
            'discount_amount', 'tax_rate_id', 'tax_calculation_amount', 'shipping_details',
            'shipping_address', 'shipping_status', 'delivered_to', 'delivery_person',
            'shipping_charges', 'packing_charge', 'additional_expense_value_1',
            'additional_expense_value_2', 'additional_expense_value_3', 'additional_expense_value_4',
            'customer_kra_pin',
            'discount_type_modal', 'discount_amount_modal', 'order_tax_modal',
            'shipping_details_modal', 'shipping_address_modal', 'shipping_status_modal',
            'delivered_to_modal', 'delivery_person_modal', 'shipping_charges_modal',
        ];

        function warn(error) {
            console.error('POS sale recovery failed.', error);
            if (!unavailable) toastr.error(config.data('error'), '', { timeOut: 0, extendedTimeOut: 0 });
            unavailable = true;
        }

        function savedBaseline() {
            if (!form.is('#edit_pos_sell_form')) return null;
            var rows = form.find('#pos_table tr.product_row').map(function() {
                var row = $(this);
                var id = row.find('input[name$="[transaction_sell_lines_id]"]').val();
                if (!id) return null;
                var line = { id: String(id) };
                [
                    'product_id', 'variation_id', 'quantity', 'sub_unit_id', 'base_unit_multiplier',
                    'unit_price', 'unit_price_inc_tax', 'line_discount_type', 'line_discount_amount',
                    'tax_id', 'lot_no_line_id', 'sell_line_note',
                ].forEach(function(field) {
                    line[field] = row.find('[name$="[' + field + ']"]').first().val() || '';
                });
                return line;
            }).get().sort(function(a, b) { return a.id.localeCompare(b.id); });
            return { rows: rows, customer: form.find('#customer_id').val(), location: form.find('#location_id').val() };
        }
        var baseline = savedBaseline();

        function rowHtml(row) {
            var clone = row.cloneNode(true);
            var originalFields = row.querySelectorAll('input, select, textarea');
            var clonedFields = clone.querySelectorAll('input, select, textarea');
            originalFields.forEach(function(original, index) {
                var copy = clonedFields[index];
                if ($(original).data('pos-recovery-locked')) copy.removeAttribute('disabled');
                if (original.tagName === 'SELECT') {
                    Array.from(copy.options).forEach(function(option, i) {
                        option.selected = original.options[i].selected;
                        if (option.selected) option.setAttribute('selected', 'selected');
                        else option.removeAttribute('selected');
                    });
                } else if (original.tagName === 'TEXTAREA') {
                    copy.textContent = original.value;
                } else {
                    copy.setAttribute('value', original.value);
                    if (original.checked) copy.setAttribute('checked', 'checked');
                    else copy.removeAttribute('checked');
                }
            });
            var previous = $(row).data('supervisor-quantity');
            if (previous && typeof posSupervisorQuantityState === 'function') {
                var current = posSupervisorQuantityState($(row));
                if (Math.round(current.base * 10000) < Math.round(previous.base * 10000)) {
                    var quantity = clone.querySelector('input.pos_quantity');
                    if (quantity) quantity.setAttribute('value', previous.quantity);
                    var unit = clone.querySelector('select.sub_unit');
                    if (unit) Array.from(unit.options).forEach(function(option) {
                        if (option.value === String(previous.unit)) option.setAttribute('selected', 'selected');
                        else option.removeAttribute('selected');
                    });
                }
            }
            clone.querySelectorAll('script, .select2-container').forEach(function(element) { element.remove(); });
            clone.querySelectorAll('.modal').forEach(function(element) {
                element.classList.remove('in', 'show');
                element.style.display = 'none';
                element.removeAttribute('aria-modal');
                element.setAttribute('aria-hidden', 'true');
            });
            clone.querySelectorAll('input[type="password"], input[name*="card_"], input[name*="mpesa_"], input[name*="payment["]')
                .forEach(function(element) { element.remove(); });
            clone.querySelectorAll('.select2-hidden-accessible').forEach(function(element) {
                element.classList.remove('select2-hidden-accessible');
                element.removeAttribute('data-select2-id');
                element.removeAttribute('aria-hidden');
                element.removeAttribute('tabindex');
            });
            return clone.outerHTML;
        }

        function capture(force) {
            if (restoring || (pending && force !== true)) return true;
            try {
                var rows = form.find('#pos_table tr.product_row').map(function() { return rowHtml(this); }).get();
                if (!rows.length) {
                    sessionStorage.removeItem(key);
                    return true;
                }
                var values = {};
                fields.forEach(function(id) {
                    var element = form.find('#' + id).first();
                    if (element.length) values[id] = element.val();
                });
                var customer = form.find('#customer_id');
                var customerData = customer.data('select2') ? customer.select2('data')[0] : null;
                var approvals = form.find('input[name^="pos_line_approvals["], input[name^="pos_quantity_approvals["]')
                    .map(function() { return { name: this.name, value: this.value }; }).get();
                sessionStorage.setItem(key, JSON.stringify({
                    version: 1, baseline: baseline, rows: rows, fields: values,
                    customer: {
                        id: customer.val(),
                        text: customer.find(':selected').text(),
                        lookup: customerData && customerData.contact_name
                            ? customerData.contact_name
                            : (verifiedCustomer && String(verifiedCustomer.id) === String(customer.val())
                                ? verifiedCustomer.contact_name : customer.find(':selected').text()),
                    },
                    rowCount: form.find('#product_row_count').val(),
                    token: form.find('.bc-submission-token').val() || '',
                    approvals: approvals, pending: pending,
                }));
                return true;
            } catch (error) {
                warn(error);
                return false;
            }
        }

        function clear() {
            if (restoring) return;
            pending = false;
            unlockForm();
            if (restoredNotice && window.toastr && typeof toastr.clear === 'function') {
                toastr.clear(restoredNotice);
            }
            restoredNotice = null;
            try {
                sessionStorage.removeItem(key);
            } catch (error) {
                warn(error);
            }
            $('#pos-recovery-warning').remove();
        }

        function unlockForm() {
            form.find(':input').each(function() {
                if ($(this).data('pos-recovery-locked')) {
                    $(this).prop('disabled', false).removeData('pos-recovery-locked');
                }
            });
        }

        function showPending(conflict) {
            if ($('#pos-recovery-warning').length) return;
            form.find(':input').each(function() {
                if (!this.disabled) $(this).data('pos-recovery-locked', true).prop('disabled', true);
            });
            var warning = $('<div>', { id: 'pos-recovery-warning', class: 'alert alert-warning', role: 'alert' })
                .append($('<p>').text(conflict ? config.data('conflict') : config.data('pending')));
            $('<a>', { href: config.data('review-url'), target: '_blank', rel: 'noopener', class: 'btn btn-default' })
                .text(config.data('review')).appendTo(warning);
            if (!conflict) {
                $('<button>', { type: 'button', class: 'btn btn-warning' }).text(config.data('resume'))
                    .on('click', function() {
                        window.confirmAction(config.data('resume-confirm')).then(function(confirmed) {
                            if (!confirmed) return;
                            pending = false;
                            unlockForm();
                            warning.remove();
                            capture();
                        });
                    }).appendTo(warning);
            }
            $('<button>', { type: 'button', class: 'btn btn-danger' }).text(config.data(conflict ? 'discard' : 'clear'))
                .on('click', function() {
                    window.confirmAction(config.data(conflict ? 'discard-confirm' : 'clear-confirm')).then(function(confirmed) {
                        if (!confirmed) return;
                        if (form.find('.bc-submission-token').length && typeof bcForgetSaleSubmission !== 'function') {
                            toastr.error('Cannot start a new sale safely. Reload the page and try again.');
                            return;
                        }
                        var forget = typeof bcForgetSaleSubmission === 'function'
                            ? bcForgetSaleSubmission(form) : Promise.resolve(true);
                        forget.then(function(cleared) {
                            if (!cleared) return;
                            clear();
                            reset_pos_form();
                        });
                    });
                }).appendTo(warning);
            form.before(warning);
        }

        function safeRow(html) {
            var template = document.createElement('template');
            template.innerHTML = html;
            var row = template.content.firstElementChild;
            if (!row || row.tagName !== 'TR' || !row.classList.contains('product_row')
                || template.content.childElementCount !== 1) throw new Error('Invalid saved POS row.');
            row.querySelectorAll('script, iframe, object, embed, link, meta, base').forEach(function(element) { element.remove(); });
            [row].concat(Array.from(row.querySelectorAll('*'))).forEach(function(element) {
                Array.from(element.attributes).forEach(function(attribute) {
                    if (/^on/i.test(attribute.name) || /^\s*javascript:/i.test(attribute.value)) {
                        element.removeAttribute(attribute.name);
                    }
                });
            });
            return row;
        }

        function currentCustomer(savedCustomer) {
            if (!savedCustomer.id) return null;
            var lookup = String(savedCustomer.lookup || savedCustomer.text || '').trim();
            if (!lookup) throw new Error('The saved customer cannot be identified.');
            var result = null;
            var failure = null;
            $.ajax({
                url: '/contacts/customers',
                data: { q: lookup },
                dataType: 'json',
                async: false,
                success: function(customers) {
                    if (!Array.isArray(customers)) {
                        failure = 'Invalid customer response.';
                        return;
                    }
                    var matches = customers.filter(function(customer) {
                        return String(customer.id) === String(savedCustomer.id);
                    });
                    if (matches.length !== 1) failure = 'The saved customer is unavailable.';
                    else result = matches[0];
                },
                error: function() { failure = 'The saved customer could not be verified.'; },
            });
            if (failure) throw new Error(failure);
            return result;
        }

        function restore(snapshot) {
            if (!snapshot || snapshot.version !== 1 || !Array.isArray(snapshot.rows) || !snapshot.rows.length
                || !snapshot.fields || !snapshot.customer
                || !Array.isArray(snapshot.approvals)) throw new Error('Invalid saved POS sale.');
            if (JSON.stringify(snapshot.baseline) !== JSON.stringify(baseline)) {
                pending = true;
                showPending(true);
                return;
            }
            var rows = snapshot.rows.map(safeRow);
            var customerData = currentCustomer(snapshot.customer);
            var location = String(snapshot.fields.location_id || '');
            var selector = $('select#select_location_id');
            if ($('#bc-branch-routing').length && typeof window.posRestoreSaleLocation === 'function') {
                var routing = JSON.parse(document.getElementById('bc-branch-routing').textContent);
                var customerCode = String((customerData && customerData.bc_location_code) || '').trim().toUpperCase();
                var customerLocation = customerCode && routing.locations ? routing.locations[customerCode] : null;
                if (customerLocation && (!customerLocation.allowed || String(customerLocation.id) !== location)) {
                    throw new Error('The saved customer branch mapping has changed.');
                }
                if (!window.posRestoreSaleLocation(location)
                    || String(form.find('#bc_routing_location_code').val() || '') !== String(snapshot.fields.bc_routing_location_code || '')) {
                    throw new Error('The saved Business Central branch mapping is unavailable or has changed.');
                }
            } else if (selector.length && String(selector.val()) !== location) {
                if (!selector.find('option').filter(function() { return this.value === location; }).length) {
                    throw new Error('The saved POS location is unavailable.');
                }
                selector.val(location).trigger('change');
            }
            if (String(form.find('#location_id').val() || '') !== location) {
                throw new Error('The saved POS location is unavailable. Select its customer and branch before retrying.');
            }
            var customer = form.find('#customer_id');
            if (customerData) {
                verifiedCustomer = customerData;
                if (!customer.find('option').filter(function() { return this.value === String(customerData.id); }).length) {
                    customer.append($('<option>', { value: customerData.id, text: customerData.text }));
                }
                customer.val(customerData.id).trigger('change');
                customer.find(':selected').text(customerData.text);
                customer.trigger('change.select2');
                customer.trigger({ type: 'select2:select', params: { data: customerData } });
            }
            fields.forEach(function(id) {
                if (id !== 'location_id' && Object.prototype.hasOwnProperty.call(snapshot.fields, id)) {
                    var element = form.find('#' + id).first();
                    var value = snapshot.fields[id];
                    if (element.is('select') && value !== null && value !== ''
                        && !element.find('option').filter(function() { return this.value === String(value); }).length) {
                        throw new Error('A saved sale option is no longer available: ' + id);
                    }
                    element.val(value);
                    if (element.is('select')) element.trigger('change.select2');
                }
            });
            form.find('#pos_table tr.product_row').remove();
            var body = form.find('#pos_table tbody');
            rows.forEach(function(row) { body.append(row); });
            form.find('#product_row_count').val(snapshot.rowCount);
            form.find('.bc-submission-token').val(snapshot.token);
            snapshot.approvals.forEach(function(approval) {
                if (/^pos_(line|quantity)_approvals\[\d+\]$/.test(approval.name)) {
                    $('<input>', { type: 'hidden', name: approval.name, value: approval.value }).appendTo(form);
                }
            });
            body.find('tr.product_row').each(function() {
                var row = $(this);
                if (typeof __select2 === 'function') __select2(row.find('select.select2'));
                if (typeof posSupervisorRememberQuantity === 'function') posSupervisorRememberQuantity(row);
                if (typeof pos_each_row === 'function') pos_each_row(row);
                row.find('input.pos_quantity').first().trigger('change');
            });
            if (typeof pos_total_row === 'function') pos_total_row();
            pending = snapshot.pending === true;
            if (pending) showPending(false);
            else restoredNotice = toastr.info(config.data('restored'));
        }

        window.posSaleRecovery = {
            capture: capture,
            clear: clear,
            markPending: function() {
                pending = true;
                if (capture(true)) return true;
                pending = false;
                return false;
            },
            markFailed: function() { pending = false; capture(); },
            interrupted: function() { pending = true; showPending(false); },
            isPending: function() { return pending; },
            isRestoring: function() { return restoring; },
            consumeLeaveApproval: function() {
                var approved = leaveApproved;
                leaveApproved = false;
                return approved;
            },
        };
        try {
            var saved = sessionStorage.getItem(key);
            if (saved) {
                restoring = true;
                restore(JSON.parse(saved));
                restoring = false;
            }
        } catch (error) {
            restoring = false;
            pending = true;
            warn(error);
            showPending(true);
        }
        form.on('input change', 'input, select, textarea', capture);
        form.on('click', 'button', function() { Promise.resolve().then(capture); });
        window.addEventListener('pagehide', capture);
        var tbody = form.find('#pos_table tbody')[0];
        if (tbody) new MutationObserver(capture).observe(tbody, { childList: true, subtree: true });
        document.addEventListener('click', function(event) {
            if (pending && $(event.target).closest(
                '.pos-form-actions button, #pos-save, #pos-draft, #pos-quotation, #pos-finalize, ' +
                '.pos-express-finalize, #pos-save-card, #pos-suspend'
            ).length) {
                event.preventDefault();
                event.stopImmediatePropagation();
            }
        }, true);
        document.addEventListener('click', function(event) {
            var link = event.target.closest('a[href]');
            if (!link || event.defaultPrevented || event.button !== 0 || event.ctrlKey || event.metaKey
                || event.shiftKey || event.altKey || link.hasAttribute('download')
                || (link.target && link.target.toLowerCase() !== '_self')
                || link.hasAttribute('data-toggle') || link.classList.contains('btn-modal')
                || !config.attr('data-leave-confirm') || !config.attr('data-leave-unsaved-confirm')
                || !form.is('#add_pos_sell_form') || !form.find('#pos_table tr.product_row').length) return;

            var destination = new URL(link.href, window.location.href);
            if (destination.origin !== window.location.origin
                || (destination.pathname === window.location.pathname && destination.search === window.location.search
                    && destination.hash)) return;

            event.preventDefault();
            if (leaveConfirmationOpen) return;
            leaveConfirmationOpen = true;
            var saved = capture() && !unavailable;
            window.confirmAction(config.data(saved ? 'leave-confirm' : 'leave-unsaved-confirm')).then(function(confirmed) {
                leaveConfirmationOpen = false;
                if (!confirmed || (saved && !capture())) return;
                leaveApproved = true;
                window.location.assign(destination.href);
            });
        });
        form.on('submit', function(event) {
            if (pending) {
                event.preventDefault();
                event.stopImmediatePropagation();
                return false;
            }
        });
    });
})();
