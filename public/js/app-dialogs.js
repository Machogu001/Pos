(function() {
    'use strict';

    window.confirmAction = function(message) {
        if (!window.Swal || typeof window.Swal.fire !== 'function') {
            console.error('Unable to show the confirmation dialog.');
            if (window.toastr) toastr.error('Unable to show the confirmation. Please reload the page.');
            return Promise.resolve(false);
        }
        return window.Swal.fire({
            text: message,
            icon: 'warning',
            showCancelButton: true,
            confirmButtonText: 'Confirm',
            cancelButtonText: 'Cancel',
            topLayer: typeof HTMLElement.prototype.showPopover === 'function',
        }).then(function(result) {
            return result.isConfirmed === true;
        }, function(error) {
            console.error('Unable to show the confirmation dialog.', error);
            if (window.toastr) toastr.error('Unable to show the confirmation. Please reload the page.');
            return false;
        });
    };
})();
