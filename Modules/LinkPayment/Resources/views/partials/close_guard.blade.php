{{-- A form window (Payment In / Out, Journal Entry, Party to Party) closes only after a confirmation:
     clicking outside it does nothing, and Close / × / Esc ask first. Saving closes it without asking. --}}
<script>
window.lpGuardModal = window.lpGuardModal || function ($modal) {
    var allowed = false;
    function lock() {
        var bs = $modal.data('bs.modal');
        if (bs && bs.options) { bs.options.backdrop = 'static'; bs.options.keyboard = false; }
    }
    lock();
    $modal.one('shown.bs.modal', lock);
    $modal.off('hide.bs.modal.lpguard').on('hide.bs.modal.lpguard', function (e) {
        if (e.target !== this || allowed) { return; }
        e.preventDefault();
        var msg = @json(__('linkpayment::lang.confirm_close'));
        var go = function () { allowed = true; $modal.modal('hide'); };
        if (typeof swal === 'function') {
            swal({ title: (window.LANG && LANG.sure) ? LANG.sure : 'Are you sure?', text: msg, icon: 'warning', buttons: true, dangerMode: true })
                .then(function (ok) { if (ok) { go(); } });
        } else if (window.confirm(msg)) { go(); }
    });
    $modal.one('hidden.bs.modal', function () {
        // the window is shared with other popups: give them back the normal behaviour
        $modal.off('hide.bs.modal.lpguard');
        var bs = $modal.data('bs.modal');
        if (bs && bs.options) { bs.options.backdrop = true; bs.options.keyboard = true; }
    });
    return function () { allowed = true; };
};
</script>
