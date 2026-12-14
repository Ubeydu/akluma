/**
 * Buy on the Pricing page (#985). Loaded only when the page sells to this viewer, or when
 * Paddle sends a buyer back with ?_ptxn= (the default payment link, used to update a card).
 *
 * The server decides whether a checkout may start and creates its transaction; this script
 * only asks, then opens Paddle's own overlay for that transaction. No card field is ever
 * drawn by Akluma. Nothing happens unless activity-heartbeat.js has decided the page is in
 * an ordinary browser (window.aklumaInBrowser), so the Play app never opens a checkout.
 */
const config = document.getElementById('paddle-checkout-config');

if (config && window.Paddle) {
    const { clientToken, sandbox, locale, startUrl, completedUrl, successUrl } = config.dataset;
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    const buttons = [...document.querySelectorAll('[data-paddle-buy]')];
    const message = document.getElementById('paddle-checkout-message');

    const setBusy = (busy) => {
        buttons.forEach((button) => {
            button.disabled = busy;
            button.classList.toggle('opacity-60', busy);
        });
    };

    const showMessage = (text) => {
        if (!message) {
            return;
        }
        message.textContent = text;
        message.hidden = !text;
    };

    const post = (url, body) =>
        fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken,
            },
            body: JSON.stringify(body),
        });

    if (sandbox === '1') {
        window.Paddle.Environment.set('sandbox');
    }

    window.Paddle.Initialize({
        token: clientToken,
        eventCallback: (event) => {
            if (event.name === 'checkout.completed' && event.data?.transaction_id) {
                post(completedUrl, { transaction_id: event.data.transaction_id }).catch(() => {});
            }
            if (event.name === 'checkout.closed') {
                setBusy(false);
            }
        },
    });

    const openCheckout = (transactionId) => {
        window.Paddle.Checkout.open({
            transactionId,
            settings: { displayMode: 'overlay', locale, successUrl, showAddDiscounts: false },
        });
    };

    buttons.forEach((button) => {
        button.addEventListener('click', async () => {
            if (window.aklumaInBrowser !== true) {
                return;
            }

            setBusy(true);
            showMessage('');

            try {
                const response = await post(startUrl, { plan: button.dataset.paddleBuy });
                const body = await response.json().catch(() => ({}));

                if (!response.ok || !body.transaction_id) {
                    showMessage(body.message ?? '');
                    setBusy(false);
                    return;
                }

                openCheckout(body.transaction_id);
            } catch {
                showMessage(config.dataset.unreachable);
                setBusy(false);
            }
        });
    });

    const paymentLinkTransaction = new URLSearchParams(window.location.search).get('_ptxn');

    if (paymentLinkTransaction && window.aklumaInBrowser === true) {
        openCheckout(paymentLinkTransaction);
    }
}
