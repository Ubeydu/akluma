import { showFlashMessage } from './flash-message';

document.addEventListener('DOMContentLoaded', function () {

    const currentLocale = window.location.pathname.split('/')[1];
    const csrfToken = document.querySelector('meta[name="csrf-token"]').content;

    // Status change handling (only present when piggy bank is active)
    const statusSelect = document.querySelector('[data-piggy-bank-id]');

    if (statusSelect) {
        const piggyBankId = statusSelect.dataset.piggyBankId;
        const initialStatus = statusSelect.dataset.initialStatus;

        statusSelect.addEventListener('change', function () {
            const newStatus = this.value;

            if (newStatus === initialStatus) {
                return;
            }

            let confirmMessage = '';
            if (newStatus === 'done') {
                confirmMessage = window.piggyBankTranslations.confirm_done;
            } else if (newStatus === 'cancelled') {
                confirmMessage = window.piggyBankTranslations.confirm_cancel;
            }

            this.value = initialStatus;

            const dialogContainer = this.closest('[x-data]');
            if (dialogContainer && dialogContainer._x_dataStack) {
                const data = dialogContainer._x_dataStack[0];
                data.showConfirmStatus = true;
                data.statusChangeMessage = confirmMessage;
                data.statusChangeAction = async function () {
                    await executeStatusChange(newStatus);
                };
            }
        });

        async function executeStatusChange(newStatus) {
            let endpoint;
            if (newStatus === 'done') {
                endpoint = getRoute('localized.piggy-banks.update-status-done');
            } else if (newStatus === 'cancelled') {
                endpoint = getRoute('localized.piggy-banks.update-status-cancelled');
            }

            if (!endpoint) {
                return;
            }

            try {
                const response = await fetch(endpoint, {
                    method: 'PATCH',
                    headers: {
                        'Content-Type': 'application/json',
                        'X-CSRF-TOKEN': csrfToken,
                        'Accept': 'application/json'
                    },
                    body: JSON.stringify({ status: newStatus })
                });

                const data = await response.json();

                if (!response.ok) {
                    throw new Error(data.message || 'Failed to update status');
                }

                // Reload the page so the server re-renders the correct state
                const showUrl = window.location.pathname;
                window.location.href = showUrl + '?status_updated=' + encodeURIComponent(data.status);

            } catch (error) {
                showFlashMessage(window.piggyBankTranslations.piggy_bank_status_update_failed || 'Failed to update piggy bank status. Please try again.', 'error');
                statusSelect.value = initialStatus;
            }
        }

        function getRoute(routeName) {
            const localizedRouteName = `${routeName}.${currentLocale}`;
            if (typeof Ziggy !== 'undefined' && Ziggy.routes[localizedRouteName]) {
                const routeUri = Ziggy.routes[localizedRouteName].uri;
                return '/' + routeUri
                    .replace('{locale}', currentLocale)
                    .replace('{piggy_id}', piggyBankId);
            }

            const routeMap = {
                'localized.piggy-banks.update-status-done': `/${currentLocale}/piggy-banks/${piggyBankId}/update-status-done`,
                'localized.piggy-banks.update-status-cancelled': `/${currentLocale}/piggy-banks/${piggyBankId}/update-status-cancelled`,
            };
            return routeMap[routeName] || null;
        }
    }

    // Financial summary refresh (used by money form)
    function refreshFinancialSummary() {
        const container = document.getElementById('financial-summary-container');
        if (!container) {
            return;
        }

        const url = container.dataset.financialSummaryUrl;
        if (!url) {
            return;
        }

        fetch(url, {
            headers: {
                'X-CSRF-TOKEN': csrfToken,
                'Accept': 'text/html'
            }
        })
        .then(response => response.text())
        .then(html => {
            container.outerHTML = html;
        })
        .catch(() => {});
    }

    // Money form AJAX submission
    const moneyForm = document.getElementById('money-form');
    const moneySuccess = document.getElementById('money-success');
    const moneyError = document.getElementById('money-error');

    function hideMessages() {
        if (moneySuccess) moneySuccess.classList.add('hidden');
        if (moneyError) moneyError.classList.add('hidden');
    }

    function showSuccess(message) {
        hideMessages();
        if (moneySuccess) {
            moneySuccess.textContent = message;
            moneySuccess.classList.remove('hidden');
            setTimeout(() => moneySuccess.classList.add('hidden'), 5000);
        }
    }

    function showError(message) {
        hideMessages();
        if (moneyError) {
            moneyError.textContent = message;
            moneyError.classList.remove('hidden');
            setTimeout(() => moneyError.classList.add('hidden'), 8000);
        }
    }

    // Classic target reached (#594): a short confetti burst over the money section and a
    // short vibration where the device supports it. Reduced motion skips the confetti.
    function celebrateGoalReached() {
        if (navigator.vibrate) {
            navigator.vibrate([80, 60, 80]);
        }

        if (window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            return;
        }

        const section = document.getElementById('money-section');
        if (!section) {
            return;
        }

        const colors = ['#f472b6', '#facc15', '#4ade80', '#60a5fa'];
        const drop = section.offsetHeight;

        for (let i = 0; i < 24; i++) {
            const piece = document.createElement('span');
            piece.className = 'confetti-piece';
            piece.style.left = (Math.random() * 100) + '%';
            piece.style.backgroundColor = colors[i % colors.length];
            piece.style.animationDelay = (Math.random() * 0.3) + 's';
            piece.style.setProperty('--confetti-drop', drop + 'px');
            piece.style.setProperty('--confetti-drift', (Math.random() * 60 - 30) + 'px');
            piece.style.setProperty('--confetti-spin', (Math.random() * 720 - 360) + 'deg');
            section.appendChild(piece);
            setTimeout(() => piece.remove(), 2000);
        }
    }

    // Quick-add chips (#594): a tap fills the amount field and leaves the submit to the user
    const quickAddChips = document.getElementById('quick-add-chips');

    function renderQuickAddChips(chips) {
        if (!quickAddChips || !Array.isArray(chips)) {
            return;
        }

        quickAddChips.replaceChildren(...chips.map(chip => {
            const button = document.createElement('button');
            button.type = 'button';
            button.dataset.quickAmount = chip.value;
            button.className = 'px-3 py-1 rounded-full border border-green-300 bg-white text-sm font-medium text-green-800 hover:bg-green-100 active:bg-green-100 cursor-pointer';
            button.textContent = '+ ' + chip.label;

            return button;
        }));
        quickAddChips.classList.toggle('hidden', chips.length === 0);
    }

    if (quickAddChips) {
        quickAddChips.addEventListener('click', function (e) {
            const chip = e.target.closest('[data-quick-amount]');
            const amountInput = document.getElementById('money-amount');

            if (!chip || !amountInput) {
                return;
            }

            amountInput.value = chip.dataset.quickAmount;
            window.clearAccountCheck?.();
            amountInput.focus();
        });
    }

    // Empty (#594): called from the confirmation dialog. Returns the summary for the dialog
    // that follows, or null after showing the refusal in the money section.
    window.emptyClassicPiggyBank = async function () {
        const button = document.getElementById('empty-piggy-bank-btn');
        if (!button) {
            return null;
        }

        try {
            const response = await fetch(button.dataset.url, {
                method: 'POST',
                headers: {
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                }
            });

            const data = await response.json();

            if (!response.ok) {
                showError(data.message || 'Something went wrong.');
                return null;
            }

            return data.summary;
        } catch (error) {
            showError('Something went wrong. Please try again.');
            return null;
        }
    };

    async function submitMoney(type) {
        const amountInput = document.getElementById('money-amount');
        const noteInput = document.getElementById('money-note');
        const amount = amountInput ? amountInput.value.trim() : '';

        if (!amount || parseFloat(amount) <= 0) {
            return;
        }

        // Match my bank's checked total goes with the save, which refuses it when money moved
        // meanwhile (#1024). Then the page stops treating the amount as the checked one.
        const accountCheckTotal = amountInput?.dataset.accountCheckTotal;
        window.clearAccountCheck?.();

        const url = moneyForm.dataset.url;

        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'X-Requested-With': 'XMLHttpRequest',
                    'Accept': 'application/json'
                },
                body: JSON.stringify({
                    type: type,
                    amount: amount,
                    note: noteInput ? noteInput.value.trim() : '',
                    ...(accountCheckTotal ? { account_check_total: accountCheckTotal } : {})
                })
            });

            const contentType = response.headers.get('content-type') || '';
            if (!contentType.includes('application/json')) {
                showError('Unexpected server response. Please refresh and try again.');
                return;
            }

            const data = await response.json();

            if (!response.ok) {
                showError(data.message || data.errors?.amount?.[0] || 'Something went wrong.');

                // Match my bank's figure is out of date (#1024): empty it, so it cannot be saved unguarded
                if (data.account_check_changed && amountInput) {
                    amountInput.value = '';
                }
                return;
            }

            showSuccess(data.message);

            const totalEl = document.getElementById('money-total');
            if (totalEl && data.new_total) {
                totalEl.textContent = data.new_total;
            }

            // The target slot next to the total (#683): the remaining amount while below the
            // target, the reached message once it is reached, swapped both ways without a reload
            const remainingBlock = document.getElementById('money-remaining-block');
            const remainingEl = document.getElementById('money-remaining');
            const reachedEl = document.getElementById('money-target-reached');
            if (remainingBlock && remainingEl && reachedEl) {
                const reached = Boolean(data.target_message);
                if (data.new_remaining) {
                    remainingEl.textContent = data.new_remaining;
                }
                reachedEl.textContent = data.target_message || '';
                reachedEl.classList.toggle('hidden', !reached);
                remainingBlock.classList.toggle('hidden', reached);
            }

            // The bar under the figures and its "60% saved" text (#584), only with a target
            const progressFill = document.getElementById('money-progress-fill');
            const progressText = document.getElementById('money-progress-text');
            if (progressFill && progressText && data.progress_text) {
                progressFill.style.width = `${data.progress_percent}%`;
                progressText.textContent = data.progress_text;
            }

            if (amountInput) amountInput.value = '';
            if (noteInput) noteInput.value = '';
            refreshFinancialSummary();
            renderQuickAddChips(data.recent_deposits);

            // A deposit that reached the target switched the savings reminder off (#680):
            // update the settings row and the edit form without a reload
            if (data.reminder_stopped) {
                const reminderSummary = document.getElementById('classic-reminder-summary');
                if (reminderSummary && data.reminder_summary) {
                    reminderSummary.textContent = data.reminder_summary;
                    reminderSummary.classList.remove('text-gray-900');
                    reminderSummary.classList.add('text-gray-500', 'italic');
                }
                window.dispatchEvent(new CustomEvent('classic-reminder-switched-off'));
            }

            if (data.goal_reached) {
                celebrateGoalReached();
            }

        } catch (error) {
            showError('Something went wrong. Please try again.');
        }
    }

    // The confirmation's button (#847): the only way the money form moves money
    window.confirmClassicMoney = submitMoney;

    // No money moves without one question first (#847): ask the server for the confirmation's
    // formatted title and button, then let the dialog in the money section ask
    async function askBeforeMoney(type) {
        const amountInput = document.getElementById('money-amount');
        const amount = amountInput ? amountInput.value.trim() : '';

        if (!amount || parseFloat(amount) <= 0) {
            return;
        }

        try {
            const response = await fetch(moneyForm.dataset.previewUrl, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken,
                    'Accept': 'application/json'
                },
                body: JSON.stringify({ type: type, amount: amount })
            });

            const data = await response.json();

            if (!response.ok) {
                showError(data.errors?.amount?.[0] || data.message || 'Something went wrong.');
                return;
            }

            window.dispatchEvent(new CustomEvent('classic-money-confirm', {
                detail: { title: data.title, button: data.button, type: type }
            }));
        } catch (error) {
            showError('Something went wrong. Please try again.');
        }
    }

    // Match my bank's hand-off (#1024) is single-use: its mark on the amount and the rows at the
    // top of the confirmation go once the amount is changed in any way, the switch is flipped,
    // or the save is sent, so a later ordinary move is never taken for the checked one.
    window.clearAccountCheck = function () {
        const amountInput = document.getElementById('money-amount');
        if (!amountInput || !('accountCheckTotal' in amountInput.dataset)) {
            return;
        }
        delete amountInput.dataset.accountCheckTotal;
        window.dispatchEvent(new CustomEvent('account-check-clear'));
    };

    if (moneyForm) {
        moneyForm.addEventListener('submit', function (e) {
            e.preventDefault();
            const typeInput = document.getElementById('money-type');
            const type = typeInput ? typeInput.value : 'manual_add';
            askBeforeMoney(type);
        });

        const amountInput = document.getElementById('money-amount');
        amountInput?.addEventListener('input', window.clearAccountCheck);

        // Match my bank handed an amount to this page: fill it in and ask the usual question
        // at once. Here, after the listener above exists, so the submit is not missed.
        if (amountInput?.dataset.accountCheckAmount) {
            amountInput.value = amountInput.dataset.accountCheckAmount;
            delete amountInput.dataset.accountCheckAmount;
            moneyForm.requestSubmit();
        }
    }
});
