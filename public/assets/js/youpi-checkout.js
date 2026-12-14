// Opens NETCELL-PG checkout (youpi.js). This file must never contain merchant keys or webhook secrets.
// Browser events are UI only. The server marks an order paid from the signed webhook.
window.YoupiCheckout = {
    open: function (data) {
        try {
            if (window.Youpi && typeof window.Youpi.pay === 'function' && data && data.paymentId) {
                window.Youpi.pay({
                    paymentId: data.paymentId,
                    handler: function () {
                        if (typeof window.youpiOnCheckoutEvent === 'function') {
                            window.youpiOnCheckoutEvent(data);
                        }
                    },
                    onClose: function () {
                        if (typeof window.youpiOnCheckoutClose === 'function') {
                            window.youpiOnCheckoutClose(data);
                        }
                    }
                });
                return;
            }
        } catch (e) {}
        if (data && data.checkoutUrl) {
            window.location.href = data.checkoutUrl;
        }
    }
};
