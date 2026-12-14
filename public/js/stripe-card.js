/* Stripe card entry (docs/payments.md): the card is typed into Stripe's own field (an iframe from js.stripe.com) and
   goes from the browser to Stripe. Stripe saves it on the customer (SetupIntent); this page then sends only the
   SetupIntent ID to the BSS, which confirms it with Stripe. No card number ever reaches the BSS. */
(function () {
    var form = document.getElementById('stripe-card-form');
    if (!form) { return; }
    var msg = document.getElementById('stripe-msg');
    var btn = form.querySelector('button[type=submit]');
    if (!window.Stripe) { msg.textContent = 'The card field could not load (Stripe). Check the connection and reload.'; btn.disabled = true; return; }
    var stripe = window.Stripe(form.getAttribute('data-key'));
    var card = stripe.elements().create('card', { hidePostalCode: false });
    card.mount('#stripe-card');
    card.on('change', function (e) { msg.textContent = e.error ? e.error.message : ''; });
    form.addEventListener('submit', function (e) {
        e.preventDefault();
        btn.disabled = true;
        msg.textContent = 'Checking the card with Stripe…';
        stripe.confirmCardSetup(form.getAttribute('data-secret'), {
            payment_method: { card: card, billing_details: { name: form.querySelector('[name=holder]').value } }
        }).then(function (r) {
            if (r.error) { msg.textContent = r.error.message; btn.disabled = false; return; }
            document.getElementById('stripe-intent').value = r.setupIntent.id;
            form.submit();
        });
    });
})();
