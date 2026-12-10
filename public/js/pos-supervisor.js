window.__pos_supervisor_approval = function(action, lineId, saleId, locationId, details) {
    var config = $(action === 'mpesa_overpayment' ? '#pos_mpesa_supervisor_approval' : '#pos_supervisor_approval');
    if (!config.length) {
        if (action === 'mpesa_overpayment') {
            toastr.error(LANG.something_went_wrong);
            return Promise.resolve(null);
        }
        return Promise.resolve({ token: null });
    }
    if (typeof Swal === 'undefined' || typeof Swal.fire !== 'function') {
        toastr.error(config.data('unavailable'));
        return Promise.resolve(null);
    }
    var activeModal = $('.modal.in:visible').last();
    return Swal.fire({
        target: activeModal.length ? activeModal[0] : document.body,
        titleText: action === 'reduce_quantity'
            ? config.data('quantity-title') + (details.product_name ? ': ' + details.product_name : '') +
                ' (' + Number(details.previous_base_quantity) + ' -> ' + Number(details.new_base_quantity) + ')'
            : config.data('title'),
        html: '<input id="pos-supervisor-password" class="swal2-input" type="password" autocomplete="off">',
        showCancelButton: true,
        showLoaderOnConfirm: true,
        allowOutsideClick: function() { return !Swal.isLoading(); },
        didOpen: function() {
            $('#pos-supervisor-password')
                .attr('placeholder', config.data('password'))
                .on('keydown', function(event) {
                    if (event.key !== 'Enter' || (event.originalEvent && event.originalEvent.isComposing)) return;
                    event.preventDefault();
                    event.stopPropagation();
                    if (!(event.originalEvent && event.originalEvent.repeat) && !Swal.isLoading()) Swal.clickConfirm();
                })
                .trigger('focus');
        },
        preConfirm: function() {
            var password = $('#pos-supervisor-password').val();
            if (!password) {
                Swal.showValidationMessage(config.data('invalid'));
                return false;
            }
            return $.ajax({
                url: config.data('url'),
                method: 'POST',
                dataType: 'json',
                data: $.extend({}, details || {}, {
                    _token: $('meta[name="csrf-token"]').attr('content'),
                    password: password,
                    action: action,
                    transaction_id: saleId || config.data('transaction-id') || '',
                    line_id: lineId || '',
                    location_id: locationId || $('#location_id').val(),
                }),
            }).then(function(result) {
                return result;
            }, function(xhr) {
                Swal.showValidationMessage((xhr.responseJSON && xhr.responseJSON.message) || config.data('unavailable'));
                return false;
            });
        },
    }).then(function(result) {
        return result.isConfirmed ? result.value : null;
    });
};
