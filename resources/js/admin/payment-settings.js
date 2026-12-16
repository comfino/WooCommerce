jQuery(($) => {
    const paymentTextEnabledCheckbox = $('#woocommerce_comfino_payment_text_enabled');
    const paymentTextInput = $('#woocommerce_comfino_payment_text');

    if (paymentTextEnabledCheckbox.length && paymentTextInput.length) {
        const togglePaymentTextInput = () => {
            paymentTextInput.prop('disabled', !paymentTextEnabledCheckbox.is(':checked'));
        };

        togglePaymentTextInput();

        paymentTextEnabledCheckbox.on('change', togglePaymentTextInput);
    }
});
