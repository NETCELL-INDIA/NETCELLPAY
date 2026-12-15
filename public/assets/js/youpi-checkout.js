// Opens NETCELL-PG checkout as its own page. The checkout page refuses to load inside a frame.
// This file must never contain merchant keys or webhook secrets.
// Browser events are UI only. The server marks an order paid from the signed webhook.
window.YoupiCheckout = {
    open: function (data) {
        var id = data && data.paymentId ? String(data.paymentId) : '';
        if (!/^[A-Za-z0-9_-]{8,80}$/.test(id)) {
            return;
        }
        window.location.href = 'https://netcellupi.in/checkout/' + encodeURIComponent(id);
    }
};
