import { Ziggy } from './ziggy';
import { route } from 'ziggy-js';
import { showFlashMessage } from './flash-message';

// Add this function at the top of your file for better debugging
// function debugLog(label, data) {
//     console.log(`DEBUG [${label}]:`, data);
// }

// Status transition configuration
const STATUS_TRANSITIONS = {
    'active': {
        'done': {
            type: 'A',
            endpoint: null,
            message: window.piggyBankTranslations['goal_completed']
        },
        'paused': {
            type: 'PWUC',
            endpoint: 'localized.piggy-banks.pause',
            confirmMessage: window.piggyBankTranslations['confirm_pause'],
            successMessage: window.piggyBankTranslations['piggy_bank_paused_info']
        },
        'cancelled': {
            type: 'PWUC',
            endpoint: 'localized.piggy-banks.update-status-cancelled',
            method: 'PATCH',
            confirmMessage: window.piggyBankTranslations['confirm_cancel'],
            successMessage: window.piggyBankTranslations['piggy_bank_cancelled']
        }
    },
    'paused': {
        'active': {
            type: 'PWUC',
            endpoint: 'localized.piggy-banks.resume',
            confirmMessage: window.piggyBankTranslations['confirm_resume'],
            successMessage: window.piggyBankTranslations['piggy_bank_resumed_schedule_not_updated_info']
        },
        'done': {
            type: 'NPM',
        },
        'cancelled': {
            type: 'PWUC',
            endpoint: 'localized.piggy-banks.update-status-cancelled',
            method: 'PATCH',
            confirmMessage: window.piggyBankTranslations['confirm_cancel_paused'],
            successMessage: window.piggyBankTranslations['piggy_bank_cancelled']
        }
    },
    'done': {
        'active': {
            type: 'NPM',
        },
        'paused': {
            type: 'NPM',
        },
        'cancelled': {
            type: 'NPM',
        }
    },
    'cancelled': {
        'active': {
            type: 'NPM',
        },
        'paused': {
            type: 'NPM',
        },
        'done': {
            type: 'NPM',
        }
    }
};

// console.log('Full STATUS_TRANSITIONS:', STATUS_TRANSITIONS);

function getCurrentLocale() {
    return document.documentElement.lang || 'en';
}

function buildRouteUrl(routeName, params = {}) {
    // Get the route from Ziggy routes
    const routeConfig = Ziggy.routes[routeName];
    if (!routeConfig) {
        console.error('Route not found:', routeName);
        return null;
    }

    let url = routeConfig.uri;

    // Replace parameters in the URL
    Object.keys(params).forEach(param => {
        url = url.replace(`{${param}}`, params[param]);
    });

    // Use current origin instead of Ziggy.url to avoid CORS issues
    const baseUrl = window.location.origin;
    if (!url.startsWith('http')) {
        url = baseUrl + '/' + url;
    }

    return url;
}


async function handleCheckboxChange(checkbox) {
    // In "Mark several as saved" mode a tick selects the saving instead (#846); the schedule
    // partial's Alpine component handles it
    if (checkbox.closest('[data-selecting="true"]')) {
        return;
    }

    const savingId = checkbox.dataset.savingId;
    const piggyBankId = checkbox.dataset.piggyBankId;
    const newStatus = checkbox.checked ? 'saved' : 'pending';

    if (checkbox.checked) {
        // Saving: show confirmation dialog instead of saving directly
        checkbox.checked = false; // Reset until confirmed

        const scheduledAmount = parseFloat(checkbox.dataset.scheduledAmount);
        const currencyHasDecimals = checkbox.dataset.currencyHasDecimals === '1';

        // Dispatch event to open the save dialog
        window.dispatchEvent(new CustomEvent('open-save-dialog', {
            detail: {
                savingId,
                piggyBankId,
                scheduledAmount,
                currencyHasDecimals
            }
        }));
        return;
    }

    // Undoing: proceed with immediate API call
    const amount = parseFloat(checkbox.dataset.amount);
    await performScheduledSave(checkbox, savingId, piggyBankId, 'pending', amount);
}

// Perform the actual save API call
// checkbox can be null when called from modal - will be found by savingId
async function performScheduledSave(checkbox, savingId, piggyBankId, newStatus, amount) {
    // Find checkbox if not provided (when called from modal)
    if (!checkbox) {
        checkbox = document.querySelector(`.scheduled-saving-checkbox[data-saving-id="${savingId}"]`);
    }

    try {
        const locale = getCurrentLocale();
        const response = await fetch(`/${locale}/scheduled-savings/${savingId}`, {
            method: 'PATCH',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
            },
            body: JSON.stringify({
                status: newStatus,
                piggy_bank_id: piggyBankId,
                amount: amount
            })
        });
        // console.log('Fetch response object:', response);

        let data;
        try {
            data = await response.json();
            // console.log('Parsed JSON:', data);
        } catch (e) {
            console.error('Failed to parse JSON:', e);
            const text = await response.text();
            console.error('Raw response text:', text);
            throw new Error('Response not valid JSON');
        }

        if (!data || typeof data !== 'object') {
            throw new Error('Invalid server response');
        }

        // A refusal with an explanation means this page is out of date: the saving was
        // skipped or replaced by a recalculation elsewhere. Say why and show the schedule
        // as it is now, instead of the generic alert and a flipped checkbox.
        if (response.status === 422 && data.error) {
            showFlashMessage(data.error, 'error');
            reloadSchedulePartial(piggyBankId);
            return;
        }

        if (!['saved', 'pending', 'active', 'done'].includes(data.status)) {
            throw new Error(data.message || 'Failed to update saving status.');
        }

        // In handleCheckboxChange, after getting the response:
        // console.log("Checkbox change response:", {
        //     newStatus: data.piggy_bank_status,
        //     selectElement: document.getElementById(`piggy-bank-status-${piggyBankId}`),
        //     currentSelectValue: document.getElementById(`piggy-bank-status-${piggyBankId}`)?.value
        // });

        // console.log("Piggy Bank Status Returned:", data.piggy_bank_status);

        // Show the appropriate message from the response
        if (data.message) {
            // Use your existing showFlashMessage function
            showFlashMessage(data.message, 'info');
        }

        if (data.piggy_bank_status === 'done') {
            showFlashMessage(window.piggyBankTranslations['goal_completed'] || 'Congratulations! You have successfully completed your savings goal.');
            updateSelectAfterStatusChange(piggyBankId, 'done');
        }

        // Format number before updating UI using the correct currency & locale
        // decimals is the app's, from data-decimals: the browser's own ISO digits disagree for
        // currencies such as KWD (3) and IDR (2).
        function formatCurrency(value, currency, locale, decimals) {
            const digits = decimals === undefined ? {} : { minimumFractionDigits: Number(decimals), maximumFractionDigits: Number(decimals) };
            return new Intl.NumberFormat(locale, {
                style: 'currency',
                currency: currency,
                ...digits
            }).format(value);
        }

        // Update balance with formatted value
        const balanceElement = document.getElementById(`current-balance-${piggyBankId}`);
        if (balanceElement) {
            const currency = balanceElement.dataset.currency;
            const locale = balanceElement.dataset.locale;
            balanceElement.textContent = formatCurrency(data.new_balance, currency, locale);
        }

        // Update remaining amount with formatted value
        const remainingAmountElement = document.getElementById(`remaining-amount-${piggyBankId}`);
        if (remainingAmountElement) {
            const currency = remainingAmountElement.dataset.currency;
            const locale = remainingAmountElement.dataset.locale;
            remainingAmountElement.textContent = formatCurrency(data.remaining_amount, currency, locale, remainingAmountElement.dataset.decimals);
        }

        // Update Piggy Bank Status in UI (with translation)
        const piggyBankStatusElement = document.getElementById(`piggy-bank-status-${piggyBankId}`);
        if (piggyBankStatusElement) {
            piggyBankStatusElement.value = data.piggy_bank_status;
            piggyBankStatusElement.dataset.initialStatus = data.piggy_bank_status;
        }

        // DEBUG: Check manual money section disabling
        // console.log('About to check if manual section should be disabled, status:', data.piggy_bank_status);
        if (['done', 'paused', 'cancelled'].includes(data.piggy_bank_status)) {
            // console.log('Status requires disabling manual section');
            const manualSection = document.getElementById('manual-money-section');
            // console.log('Manual section found:', !!manualSection);
            setManualMoneySectionDisabled(true);
            // console.log('setManualMoneySectionDisabled(true) called');
        } else {
            // console.log('Status allows manual section to be enabled');
            setManualMoneySectionDisabled(false);
        }

        // Update status text in UI
        const statusCell = checkbox.closest('tr').querySelector('td:last-child');
        statusCell.textContent = data.translated_status;

        // DEBUG: Check what happens when status becomes done
        // console.log('Piggy bank status from response:', data.piggy_bank_status);
        if (data.piggy_bank_status === 'done') {
            // console.log('Status is done - about to disable checkboxes');
            const checkboxes = document.querySelectorAll('input[data-saving-id]');
            // console.log('Found checkboxes before disabling:', checkboxes.length);
            checkboxes.forEach((cb, index) => {
                // console.log(`Checkbox ${index} - disabled before: ${cb.disabled}`);
                cb.disabled = true;
                // console.log(`Checkbox ${index} - disabled after: ${cb.disabled}`);
            });
        }
        disableScheduledSavingCheckboxesIfDone(piggyBankId);

        // If piggy bank status becomes "done", show a flash message dynamically
        if (data.piggy_bank_status === 'done') {
            showFlashMessage(window.piggyBankTranslations['goal_completed'] || 'Congratulations! You have successfully completed your savings goal.');
        }

        // Add cute scale-down + fade animation to show item is moving
        const row = checkbox.closest('tr');
        if (row) {
            row.style.transition = 'transform 0.4s cubic-bezier(0.4, 0, 0.2, 1), opacity 0.4s ease';
            row.style.transform = 'scale(0.9)';
            row.style.opacity = '0.3';
        }

        // Wait for animation to complete, then reload
        setTimeout(() => {
            try {
                reloadFinancialSummary(piggyBankId);
                reloadSchedulePartial(piggyBankId);

            } catch (err) {
                console.error('Error reloading financial summary:', err);
            }
        }, 400);

    } catch (error) {
        console.error('Error:', error);
        checkbox.checked = !checkbox.checked;
        showFlashMessage(window.piggyBankTranslations['saving_status_update_failed'] || 'Failed to update saving status. Please try again.', 'error');
    }
}

// Expose globally for Alpine component access
window.performScheduledSave = performScheduledSave;

// Skip buttons live inside the schedule partial, which both reload paths replace, so one
// delegated listener serves every render without re-binding (#572).
document.addEventListener('click', function (event) {
    const button = event.target.closest('.scheduled-saving-skip-button');
    if (!button || button.disabled) {
        return;
    }

    window.dispatchEvent(new CustomEvent('open-skip-dialog', {
        detail: {
            savingId: button.dataset.savingId,
            piggyBankId: button.dataset.piggyBankId,
            dialog: JSON.parse(button.dataset.skipDialog)
        }
    }));
});

// "Add money now" in the forecast strip (#655) lives in the schedule partial too, so it is
// delegated the same way. It only fills in the manual form; the saver still presses Add Money.
document.addEventListener('click', function (event) {
    const button = event.target.closest('.schedule-forecast-add-button');
    const section = document.getElementById('manual-money-section');
    const amountInput = document.getElementById('manual-amount');
    if (!button || !section || !amountInput) {
        return;
    }

    // The fill is always an add, so the money card's switch goes back to Add money (#865)
    window.dispatchEvent(new CustomEvent('money-mode-add'));

    amountInput.value = button.dataset.amount;
    window.clearAccountCheck?.();
    // Marks the fill, so Add Money keeps it as extra instead of asking about savings (#847)
    amountInput.dataset.forecastFill = 'true';

    const hint = document.getElementById('manual-amount-hint');
    if (hint) {
        hint.textContent = button.dataset.hint;
        hint.classList.remove('hidden');
    }

    section.classList.add('ring-4', 'ring-blue-200');
    section.scrollIntoView({ behavior: 'smooth', block: 'center' });
    amountInput.focus({ preventScroll: true });
});

// The hint, the ring and the fill mark describe the filled-in amount, so they go once it is changed or sent
document.addEventListener('DOMContentLoaded', function () {
    const manualForm = document.getElementById('manual-money-form');
    const amountInput = document.getElementById('manual-amount');
    if (!manualForm || !amountInput) {
        return;
    }

    const clearForecastFill = function () {
        delete amountInput.dataset.forecastFill;
        document.getElementById('manual-amount-hint')?.classList.add('hidden');
        document.getElementById('manual-money-section')?.classList.remove('ring-4', 'ring-blue-200');
    };

    manualForm.addEventListener('reset', clearForecastFill);
    amountInput.addEventListener('input', clearForecastFill);

    // Match my bank's hand-off (#1024) is single-use: its mark on the amount and the result
    // card above the dialog go once the amount is changed in any way, the switch is flipped,
    // or the save is sent, so a later ordinary move is never taken for the checked one.
    window.clearAccountCheck = function () {
        if (!('accountCheckTotal' in amountInput.dataset)) {
            return;
        }
        delete amountInput.dataset.accountCheckTotal;
        window.dispatchEvent(new CustomEvent('account-check-clear'));
    };

    manualForm.addEventListener('reset', window.clearAccountCheck);
    amountInput.addEventListener('input', window.clearAccountCheck);
});

// Spread the forecast's shortfall (#655). The server works out the amount and uses the skip's
// spreading, so the page only reloads what changed. Errors branch as in handleSkipRefusal().
async function performSpreadShortfall(url, piggyBankId) {
    try {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
            }
        });

        const data = await response.json();

        if (response.ok) {
            showFlashMessage(data.message, 'info');
            reloadFinancialSummary(piggyBankId);
            reloadSchedulePartial(piggyBankId).then(() => showSpreadIncreases(data.increases));
            return;
        }

        const sessionExpired = response.status === 401 || response.status === 419;
        showFlashMessage(sessionExpired ? window.piggyBankTranslations['session_expired_reload'] : (data.error || data.message), 'error');

        if (response.status === 422) {
            reloadSchedulePartial(piggyBankId);
        }
    } catch (error) {
        console.error('Error spreading the shortfall:', error);
        showFlashMessage(window.piggyBankTranslations['savings_update_failed'] || 'Failed to update your savings. Please try again.', 'error');
    }
}

window.performSpreadShortfall = performSpreadShortfall;

// Lower the pending savings so the plan ends at the goal (#1105). The server works out the
// surplus and the new amounts, so the page only reloads what changed. The rows show no
// temporary decrease line: the message, the green strip and the new amounts show the result.
async function performLowerSavings(url, piggyBankId) {
    try {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
            }
        });

        const data = await response.json();

        if (response.ok) {
            showFlashMessage(data.message, 'success');
            reloadFinancialSummary(piggyBankId);
            reloadSchedulePartial(piggyBankId);
            return;
        }

        const sessionExpired = response.status === 401 || response.status === 419;
        showFlashMessage(sessionExpired ? window.piggyBankTranslations['session_expired_reload'] : (data.error || data.message), 'error');

        if (response.status === 422) {
            reloadSchedulePartial(piggyBankId);
        }
    } catch (error) {
        console.error('Error lowering the savings:', error);
        showFlashMessage(window.piggyBankTranslations['savings_update_failed'] || 'Failed to update your savings. Please try again.', 'error');
    }
}

window.performLowerSavings = performLowerSavings;

// The answer of a skip endpoint (#1048). Their routes redirect a signed-out request to the
// sign-in page, so an answer that was redirected or is not JSON means the session ended, as a
// 401 or a 419 (the page's CSRF token expired) does.
async function readSkipAnswer(response) {
    const isJson = (response.headers.get('content-type') || '').includes('application/json');

    if (response.redirected || !isJson) {
        return { sessionExpired: true, data: {} };
    }

    return {
        sessionExpired: response.status === 401 || response.status === 419,
        data: await response.json()
    };
}

// A refused skip or skip preview. Laravel's own text for an ended session ("CSRF token
// mismatch.") is technical and English-only, so the page's own sentence replaces it. Otherwise
// the skip endpoints answer with `error`, Laravel with `message`. A 422 means this page was out
// of date, so the schedule reloads. After a session failure a reload would paste the sign-in
// page into the schedule.
function handleSkipRefusal(response, answer, piggyBankId) {
    showFlashMessage(answer.sessionExpired ? window.piggyBankTranslations['session_expired_reload'] : (answer.data.error || answer.data.message), 'error');

    if (!answer.sessionExpired && response.status === 422) {
        reloadFinancialSummary(piggyBankId);
        reloadSchedulePartial(piggyBankId);
    }
}

// The Skip dialog for the picked savings, built on the server (#1048). Returns null when the
// request was refused.
async function fetchSkipPreview(url, body, piggyBankId) {
    try {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
            },
            body: JSON.stringify(body)
        });

        const answer = await readSkipAnswer(response);

        if (response.ok && !answer.sessionExpired) {
            return answer.data;
        }

        handleSkipRefusal(response, answer, piggyBankId);
    } catch (error) {
        console.error('Error loading the skip dialog:', error);
        showFlashMessage(window.piggyBankTranslations['selection_load_failed'] || 'Failed to load your selection. Please try again.', 'error');
    }

    return null;
}

window.fetchSkipPreview = fetchSkipPreview;

// Skip the picked savings with the chosen option, all or nothing (#1034, #1048); the server
// spreads their total or lowers the goal, so the page only reloads what changed
async function performSkipSeveral(url, savingIds, choice, piggyBankId) {
    try {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
            },
            body: JSON.stringify({ saving_ids: savingIds, choice: choice })
        });

        const answer = await readSkipAnswer(response);

        if (!response.ok || answer.sessionExpired) {
            handleSkipRefusal(response, answer, piggyBankId);
            return;
        }

        const data = answer.data;
        showFlashMessage(data.message, 'info');

        // Lower my goal can complete the piggy bank, as a tick can
        if (data.piggy_bank_status === 'done') {
            showFlashMessage(window.piggyBankTranslations['goal_completed'] || 'Congratulations! You have successfully completed your savings goal.');
            updateSelectAfterStatusChange(piggyBankId, 'done');
            setManualMoneySectionDisabled(true);
        }

        reloadFinancialSummary(piggyBankId);
        reloadSchedulePartial(piggyBankId).then(() => showSpreadIncreases(data.increases));
    } catch (error) {
        console.error('Error skipping savings:', error);
        showFlashMessage(window.piggyBankTranslations['skip_failed'] || 'Failed to skip. Please try again.', 'error');
    }
}

window.performSkipSeveral = performSkipSeveral;

// After a spread, show under each saving that grew how much it went up (#1034). Nothing is
// stored: the lines live only in this render, so the next reload of the schedule removes them.
function showSpreadIncreases(increases) {
    Object.entries(increases || {}).forEach(([savingId, amount]) => {
        const cell = document.querySelector(`[data-saving-amount="${savingId}"]`);
        if (!cell) {
            return;
        }

        const line = document.createElement('span');
        line.className = 'spread-increase block text-xs font-medium text-green-700';
        line.textContent = `+${amount}`;
        cell.appendChild(line);
    });
}

// A refused "Mark several as saved" request (#846). Branches as in handleSkipRefusal(): a 422
// means the page was out of date, so the schedule reloads, which also ends selection mode.
function handleMarkSeveralRefusal(response, data, piggyBankId) {
    const sessionExpired = response.status === 401 || response.status === 419;
    showFlashMessage(sessionExpired ? window.piggyBankTranslations['session_expired_reload'] : (data.error || data.message), 'error');

    if (response.status === 422) {
        reloadFinancialSummary(piggyBankId);
        reloadSchedulePartial(piggyBankId);
    }
}

// The count, total and dialog rows for a selection, built on the server (#846). Returns null
// when the request was refused.
async function fetchMarkSeveralPreview(url, body, piggyBankId) {
    try {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
            },
            body: JSON.stringify(body)
        });

        const data = await response.json();

        if (response.ok) {
            return data;
        }

        handleMarkSeveralRefusal(response, data, piggyBankId);
    } catch (error) {
        console.error('Error loading the selection:', error);
        showFlashMessage(window.piggyBankTranslations['selection_load_failed'] || 'Failed to load your selection. Please try again.', 'error');
    }

    return null;
}

window.fetchMarkSeveralPreview = fetchMarkSeveralPreview;

// Mark the picked savings as saved, all or nothing (#846)
async function performMarkSeveral(url, savingIds, piggyBankId) {
    try {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
            },
            body: JSON.stringify({ saving_ids: savingIds })
        });

        const data = await response.json();

        if (!response.ok) {
            handleMarkSeveralRefusal(response, data, piggyBankId);
            return;
        }

        showFlashMessage(data.message, 'success');

        if (data.piggy_bank_status === 'done') {
            showFlashMessage(window.piggyBankTranslations['goal_completed'] || 'Congratulations! You have successfully completed your savings goal.');
            updateSelectAfterStatusChange(piggyBankId, 'done');
            setManualMoneySectionDisabled(true);
        }

        reloadFinancialSummary(piggyBankId);
        reloadSchedulePartial(piggyBankId);
    } catch (error) {
        console.error('Error marking savings as saved:', error);
        showFlashMessage(window.piggyBankTranslations['savings_mark_saved_failed'] || 'Failed to mark your savings as saved. Please try again.', 'error');
    }
}

window.performMarkSeveral = performMarkSeveral;

document.addEventListener('DOMContentLoaded', function () {
    // Force cache refresh indicator
    // debugLog('Script loaded at', new Date().toISOString());

    // Debug Ziggy routes
    // debugLog('Ziggy available?', typeof Ziggy !== 'undefined');
    // debugLog('buildRouteUrl function available?', typeof buildRouteUrl !== 'undefined');

    // if (typeof Ziggy !== 'undefined') {
    //     debugLog('Available routes', {
    //         routeCount: Object.keys(Ziggy.routes).length,
    //         sampleRoutes: Object.keys(Ziggy.routes).slice(0, 5),
    //         hasLocalizedRoutes: Object.keys(Ziggy.routes).some(r => r.startsWith('localized.'))
    //     });
    // }

    // Check if our specific routes exist (with locale suffix)
    const currentLocale = getCurrentLocale();
    const routesToCheck = [
        `localized.piggy-banks.pause.${currentLocale}`,
        `localized.piggy-banks.resume.${currentLocale}`,
        `localized.piggy-banks.update-status-cancelled.${currentLocale}`
    ];

    // routesToCheck.forEach(routeName => {
    //     if (typeof Ziggy !== 'undefined') {
    //         debugLog(`Route check: ${routeName}`, {
    //             exists: Ziggy.routes[routeName] !== undefined,
    //             details: Ziggy.routes[routeName]
    //         });
    //     }
    // });

    const statusSelects = document.querySelectorAll('select[id^="piggy-bank-status-"]');

    statusSelects.forEach(select => {
        const piggyBankId = select.id.replace('piggy-bank-status-', '');
        const initialStatus = select.dataset.initialStatus;

        // Disable invalid options based on current status
        function updateSelectOptions() {
            const currentStatus = select.dataset.initialStatus;
            Array.from(select.options).forEach(option => {
                const targetStatus = option.value;
                const transition = STATUS_TRANSITIONS[currentStatus]?.[targetStatus];

                // Disable if transition doesn't exist or is not possible manually
                option.disabled = !transition || transition.type === 'NPM' || transition.type === 'A';
            });
        }

        // Initial setup of options
        updateSelectOptions();


        select.addEventListener('change', async function() {
            const newStatus = this.value;
            const currentStatus = this.dataset.initialStatus;
            const piggyBankId = this.id.replace('piggy-bank-status-', '');

            // debugLog('Status Change Attempted', {
            //     element: this,
            //     piggyBankId: piggyBankId,
            //     from: currentStatus,
            //     to: newStatus
            // });

            // Skip if no change
            if (newStatus === currentStatus) {
                // debugLog('No status change', { currentStatus, newStatus });
                return;
            }

            // Get transition configuration
            const transition = STATUS_TRANSITIONS[currentStatus]?.[newStatus];
            // debugLog('Transition Config', transition);

            if (!transition) {
                // debugLog('No transition found', { currentStatus, newStatus });
                this.value = currentStatus;
                return;
            }

            if (transition.type === 'PWUC') {
                // debugLog('PWUC transition', {
                //     from: currentStatus,
                //     to: newStatus,
                //     endpoint: transition.endpoint,
                //     piggyBankId: piggyBankId
                // });

                // Reset select to current status while waiting for confirmation
                this.value = currentStatus;

                // Find the Alpine container and trigger dialog
                const dialogContainer = this.closest('[x-data]');
                // debugLog('Dialog container', dialogContainer);

                if (dialogContainer) {
                    // Store current select element and status info
                    const selectElement = this;
                    const targetStatus = newStatus;

                    // Update Alpine.js state directly on the element
                    dialogContainer._x_dataStack[0].showConfirmCancel = true;
                    dialogContainer._x_dataStack[0].statusChangeMessage = transition.confirmMessage;
                    dialogContainer._x_dataStack[0].statusChangeAction = async function() {
                        try {
                            const locale = getCurrentLocale();
                            // debugLog('Current locale', locale);

                            // Log the route name and parameters
                            // debugLog('Route info', {
                            //     name: transition.endpoint,
                            //     params: {
                            //         locale: locale,
                            //         piggy_id: piggyBankId
                            //     }
                            // });

                            // Build the localized route name
                            const localizedRouteName = `${transition.endpoint}.${locale}`;
                            // debugLog('Looking for route', localizedRouteName);

                            // Check if route exists in Ziggy
                            if (!Ziggy.routes[localizedRouteName]) {
                                // debugLog('Route not found in Ziggy', {
                                //     routeName: localizedRouteName,
                                //     availableRoutes: Object.keys(Ziggy.routes).filter(r => r.includes('piggy-banks'))
                                // });
                                throw new Error(`Route "${localizedRouteName}" not found in Ziggy routes`);
                            }

                            // Use buildRouteUrl to generate the endpoint
                            const endpoint = buildRouteUrl(localizedRouteName, {
                                locale: locale,
                                piggy_id: piggyBankId
                            });

                            if (!endpoint) {
                                throw new Error(`Could not generate endpoint for route "${localizedRouteName}"`);
                            }

                            // debugLog('Generated endpoint', endpoint);

                            const result = await updatePiggyBankStatus(
                                piggyBankId,
                                endpoint,
                                targetStatus,
                                transition.method || 'PATCH'
                            );
                            // debugLog('Update result', result);

                            // If successful, update the data-initial-status
                            selectElement.dataset.initialStatus = targetStatus;
                            selectElement.value = targetStatus;
                            updateSelectOptions();

                            if (['done', 'paused', 'cancelled'].includes(targetStatus)) {
                                setManualMoneySectionDisabled(true);
                            } else {
                                setManualMoneySectionDisabled(false);
                            }

                            reloadFinancialSummary(piggyBankId);
                            reloadSchedulePartial(piggyBankId);

                            if (transition.successMessage) {
                                showFlashMessage(transition.successMessage, 'success');
                            }

                            return true;
                        } catch (error) {
                            console.error('Transition error:', error);
                            // debugLog('Error details', {
                            //     message: error.message,
                            //     stack: error.stack
                            // });
                            selectElement.value = currentStatus;
                            showFlashMessage(window.piggyBankTranslations['piggy_bank_status_update_failed'] || 'Failed to update piggy bank status. Please try again.', 'error');
                            return false;
                        }
                    };
                }

            } else if (transition.type === 'NPM') {
                // Show error message and reset
                showFlashMessage(transition.message);
                this.value = currentStatus;
            }
        });

    });

    const checkboxes = document.querySelectorAll('input[data-saving-id]');

    // Handle initial checkbox state based on piggy bank status
    const container = document.querySelector('[data-piggy-bank-status]');
    if (container) {
        const status = container.dataset.piggyBankStatus;
        checkboxes.forEach(checkbox => {
            checkbox.disabled = ['paused', 'cancelled', 'done'].includes(status);
        });

        // NEW: Disable manual add/remove money section if status is done, paused, cancelled
        setManualMoneySectionDisabled(['done', 'paused', 'cancelled'].includes(status));
    }

    // checkboxes.forEach(checkbox => {
    //     checkbox.addEventListener('change', async function () {
    //         await handleCheckboxChange(this);
    //     });
    // });
    attachCheckboxListeners();


    // Update checkbox state when piggy bank status changes
    document.addEventListener('piggyBankStatusChanged', function(e) {
        if (container) {
            container.dataset.piggyBankStatus = e.detail.status;
            checkboxes.forEach(checkbox => {
                checkbox.disabled = ['paused', 'cancelled', 'done'].includes(e.detail.status);
            });
        }
    });

});


async function updatePiggyBankStatus(piggyBankId, endpoint, newStatus, method = 'PATCH') {
    // debugLog('updatePiggyBankStatus called', {
    //     piggyBankId,
    //     endpoint,
    //     newStatus,
    //     method
    // });

    try {
        const response = await fetch(endpoint, {
            method: method,
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'Accept': 'application/json'
            },
            body: JSON.stringify({
                status: newStatus
            })
        });

        // debugLog('Response status', {
        //     status: response.status,
        //     statusText: response.statusText
        // });

        const data = await response.json();
        // debugLog('Response data', data);

        if (!response.ok) {
            throw new Error(data.message || 'Failed to update status');
        }

        // Update UI elements
        await updateUIElements(piggyBankId, data);

        // Update schedule if needed
        await updateSchedule(piggyBankId, data);

        return data;
    } catch (error) {
        throw error;
    }
}

// Helper function to update UI elements
async function updateUIElements(piggyBankId, data) {
    // Update status text if it exists
    const statusTextElement = document.getElementById(`status-text-${piggyBankId}`);
    if (statusTextElement && data.status) {
        const translatedStatus = window.piggyBankTranslations[data.status.toLowerCase()] || data.status;
        statusTextElement.textContent = translatedStatus.charAt(0).toUpperCase() + translatedStatus.slice(1);
    }

    // Show flash message if there's a message
    if (data.message) {
        showFlashMessage(data.message);
    }

    // Update select element's disabled state
    updateSelectAfterStatusChange(piggyBankId, data.status);
}

// Helper function to update schedule
async function updateSchedule(piggyBankId, statusData) {
    try {
        // Extract locale and localized slug from current URL
        const segments = window.location.pathname.split('/').filter(s => s.length > 0);
        // console.log('URL segments:', segments);

        const locale = segments[0];
        const localizedSlug = segments[1];
        // console.log('Extracted locale:', locale);
        // console.log('Extracted localizedSlug:', localizedSlug);
        // console.log('PiggyBank ID passed:', piggyBankId);

        // Construct the schedule URL using locale and localized slug
        const scheduleUrl = `/${locale}/${localizedSlug}/${piggyBankId}/schedule`;
        // console.log('Constructed Schedule URL:', scheduleUrl);

        const response = await fetch(scheduleUrl, {
            method: 'GET',
            headers: {
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'Accept': 'text/html',
                'X-Requested-With': 'XMLHttpRequest'
            },
            credentials: 'same-origin'
        });

        // console.log('Fetch response status:', response.status);

        if (!response.ok) {
            console.error('Failed to fetch schedule partial:', response.statusText);
            return;
        }

        const html = await response.text();
        const scheduleContainer = document.getElementById('schedule-container');
        if (scheduleContainer) {
            scheduleContainer.innerHTML = html;
            // console.log('Schedule container updated');

            if (statusData && statusData.scheduleUpdated) {
                // console.log('HIGHLIGHT DEBUG:', { statusData, scheduleUpdated: statusData.scheduleUpdated });
                scheduleContainer.classList.add('highlight-new');
                scheduleContainer.addEventListener('animationend', () => {
                    scheduleContainer.classList.remove('highlight-new');
                    // console.log('Highlight animation ended');
                }, { once: true });
                // console.log('Highlight animation started');
            }

            reinitializeCheckboxes();
            syncMoneyCard();
            // console.log('Checkboxes reinitialized');
        } else {
            console.warn('Schedule container element not found');
        }
    } catch (error) {
        console.error('Error updating schedule:', error);
    }
}


// Helper function to reinitialize checkboxes
function reinitializeCheckboxes() {
    const newCheckboxes = document.querySelectorAll('.scheduled-saving-checkbox');
    const container = document.querySelector('[data-piggy-bank-status]');

    if (container) {
        const status = container.dataset.piggyBankStatus;
        newCheckboxes.forEach(checkbox => {
            checkbox.disabled = ['paused', 'cancelled', 'done'].includes(status);
            checkbox.addEventListener('change', async function () {
                await handleCheckboxChange(this);
            });
        });
    }
}

// Helper function to handle errors
function handleError(piggyBankId, initialStatus, error) {
    showFlashMessage(window.piggyBankTranslations['piggy_bank_status_update_failed'] || 'Failed to update piggy bank status. Please try again.', 'error');

    // Reset select to initial status
    const select = document.getElementById(`piggy-bank-status-${piggyBankId}`);
    if (select) {
        select.value = initialStatus;
    }
}

function updateSelectAfterStatusChange(piggyBankId, newStatus) {
    // console.log('updateSelectAfterStatusChange called with:', {
    //     piggyBankId,
    //     newStatus,
    // });

    const selectElement = document.getElementById(`piggy-bank-status-${piggyBankId}`);
    // console.log('Select element found:', {
    //     element: selectElement,
    //     currentDisabledState: selectElement?.disabled,
    //     currentClasses: selectElement?.classList.toString()
    // });

    if (selectElement) {
        // Update the select value and dataset
        selectElement.value = newStatus;
        selectElement.dataset.initialStatus = newStatus;

        // console.log('Should disable?', {
        //     newStatus,
        //     shouldDisable: ['done', 'cancelled'].includes(newStatus)
        // });

        // Disable select and add visual feedback if status is done or cancelled
        if (['done', 'cancelled'].includes(newStatus)) {
            selectElement.disabled = true;
            selectElement.classList.add('opacity-50', 'cursor-not-allowed');
            // console.log('After applying disabled state:', {
            //     isDisabled: selectElement.disabled,
            //     classes: selectElement.classList.toString()
            // });
        } else {
            selectElement.disabled = false;
            selectElement.classList.remove('opacity-50', 'cursor-not-allowed');
            // console.log('After removing disabled state:', {
            //     isDisabled: selectElement.disabled,
            //     classes: selectElement.classList.toString()
            // });
        }

        // Update options' disabled state based on STATUS_TRANSITIONS
        Array.from(selectElement.options).forEach(option => {
            const targetStatus = option.value;
            const transition = STATUS_TRANSITIONS[newStatus]?.[targetStatus];
            option.disabled = !transition || transition.type === 'NPM' || transition.type === 'A';
        });
    }

    // Update status text and color
    const statusTextElement = document.getElementById(`status-text-${piggyBankId}`);
    if (statusTextElement) {
        const translatedStatus = window.piggyBankTranslations[newStatus.toLowerCase()] || newStatus;
        statusTextElement.textContent = translatedStatus.charAt(0).toUpperCase() + translatedStatus.slice(1);

        // Get the parent span element that has the background color
        const statusContainer = statusTextElement.closest('span.inline-flex');
        if (statusContainer) {
            // Remove all existing status-related background classes
            statusContainer.classList.remove(
                'bg-green-100', 'text-green-800',
                'bg-yellow-100', 'text-yellow-800',
                'bg-red-100', 'text-red-800',
                'bg-blue-100', 'text-blue-800'
            );

            // Add new class based on status
            switch(newStatus) {
                case 'active':
                    statusContainer.classList.add('bg-green-100', 'text-green-800');
                    break;
                case 'paused':
                    statusContainer.classList.add('bg-yellow-100', 'text-yellow-800');
                    break;
                case 'cancelled':
                    statusContainer.classList.add('bg-red-100', 'text-red-800');
                    break;
                case 'done':
                    statusContainer.classList.add('bg-blue-100', 'text-blue-800');
                    break;
            }
        }
    }

    // Update schedule table and checkboxes
    const scheduleContainer = document.getElementById('schedule-container');
    if (scheduleContainer) {
        const scheduleTable = scheduleContainer.querySelector('table');
        if (scheduleTable) {
            if (['done', 'paused', 'cancelled'].includes(newStatus)) {
                console.log('SHOULD DISABLE CHECKBOXES:', { newStatus, checkboxes: scheduleContainer.querySelectorAll('input[data-saving-id]').length });
                scheduleTable.classList.add('opacity-50');
                // Disable all checkboxes
                const checkboxes = scheduleContainer.querySelectorAll('input[data-saving-id]');
                checkboxes.forEach(checkbox => {
                    checkbox.disabled = true;
                });
            }
        }
    }
}

// Fetch and replace the financial summary for the current piggy bank
function reloadFinancialSummary(piggyBankId) {
    const container = document.getElementById('financial-summary-container');
    if (!container) return;

    // Get the correct localized URL from the data attribute
    const url = container.dataset.financialSummaryUrl;
    if (!url) {
        console.error('No financial summary URL found on container!');
        return;
    }

    fetch(url, {
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
        .then(response => response.text())
        .then(html => {
            // Create a dummy div to parse the HTML
            const temp = document.createElement('div');
            temp.innerHTML = html;
            const newContent = temp.firstElementChild;
            if (newContent) {
                container.replaceWith(newContent);
            }
        })
        .catch(err => {
            console.error('Error reloading financial summary:', err);
        });
}


// What to ask before the money moves (#847): the server answers with the "What is this money
// for?" dialog or a short confirmation, formatted, so the page does no money arithmetic.
// Returns null when the request was refused.
async function fetchMoneyPreview(url, body) {
    try {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
            },
            body: JSON.stringify(body)
        });

        const data = await response.json();

        if (response.ok) {
            return data;
        }

        const sessionExpired = response.status === 401 || response.status === 419;
        showFlashMessage(sessionExpired ? window.piggyBankTranslations['session_expired_reload'] : (data.errors?.amount?.[0] || data.message), 'error');
    } catch (error) {
        console.error('Error loading the money preview:', error);
        showFlashMessage("Something went wrong. Please try again.", 'error');
    }

    return null;
}

// Add or take out money with the fields the saver confirmed. A refusal of the savings path
// means the pending savings changed, so the summary and the schedule reload, as in #846.
async function performAddRemoveMoney(url, fields, piggyBankId) {
    const manualForm = document.getElementById('manual-money-form');

    // The checked move is on its way, so the page stops treating the amount as Match my bank's
    window.clearAccountCheck?.();

    try {
        const response = await fetch(url, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
            },
            body: JSON.stringify(fields)
        });

        const data = await response.json();

        if (!response.ok || data.status !== 'success') {
            const sessionExpired = response.status === 401 || response.status === 419;
            showFlashMessage(sessionExpired ? window.piggyBankTranslations['session_expired_reload'] : (data.errors?.amount?.[0] || data.message), 'error');

            if (response.status === 422 && fields.purpose === 'savings') {
                reloadFinancialSummary(piggyBankId);
                reloadSchedulePartial(piggyBankId);
            }

            // Match my bank's figure is out of date (#1024): empty it, so it cannot be saved unguarded
            if (data.account_check_changed) {
                manualForm.reset();
            }
            return;
        }

        reloadFinancialSummary(piggyBankId);
        reloadSchedulePartial(piggyBankId);

        // Update status badge text and select value
        const statusBadge = document.querySelector(`#status-text-${piggyBankId}`);
        if (statusBadge && data.translated_status) {
            statusBadge.textContent = data.translated_status.charAt(0).toUpperCase() + data.translated_status.slice(1);
        }
        const statusSelect = document.getElementById(`piggy-bank-status-${piggyBankId}`);
        if (statusSelect && data.piggy_bank_status) {
            statusSelect.value = data.piggy_bank_status;
            statusSelect.dataset.initialStatus = data.piggy_bank_status;
            disableStatusSelectIfDone(piggyBankId);

            // NEW: Disable/enable manual add/remove section based on status
            if (['done', 'paused', 'cancelled'].includes(data.piggy_bank_status)) {
                setManualMoneySectionDisabled(true);
            } else {
                setManualMoneySectionDisabled(false);
            }
        }

        // NEW: Disable checkboxes if piggy bank is done
        disableScheduledSavingCheckboxesIfDone(piggyBankId);

        // Show message
        showFlashMessage(data.message, 'success');
        manualForm.reset();
    } catch (err) {
        console.error('AJAX error in add/remove money:', err);
        if (fields.type === 'manual_add') {
            showFlashMessage("Something went wrong and you weren't able to add money to your piggy bank", 'error');
        } else if (fields.type === 'manual_withdraw') {
            showFlashMessage("Something went wrong and you weren't able to take out any money from your piggy bank", 'error');
        } else {
            showFlashMessage("Something went wrong. Please try again.", 'error');
        }
    }
}

window.performAddRemoveMoney = performAddRemoveMoney;

document.addEventListener('DOMContentLoaded', function () {
    const manualForm = document.getElementById('manual-money-form');
    if (!manualForm) return;

    manualForm.addEventListener('submit', async function (e) {
        e.preventDefault();

        const match = manualForm.action.match(/\/(\d+)\/add-remove-money/);
        if (!match) {
            console.error('Could not extract piggyBankId from form action:', manualForm.action);
            showFlashMessage('Internal error: Could not determine piggy bank. Please reload.', 'error');
            return;
        }
        const piggyBankId = match[1];

        const formData = new FormData(manualForm);
        const fields = {
            type: formData.get('type'),
            amount: formData.get('amount'),
            note: formData.get('note') || '',
        };

        // Match my bank's checked total goes with the save, which refuses it when money moved meanwhile (#1024)
        const checkedTotal = document.getElementById('manual-amount')?.dataset.accountCheckTotal;
        if (checkedTotal) {
            fields.account_check_total = checkedTotal;
        }

        // An unchanged "Add money now" fill stays extra and is never asked about savings (#655)
        const fromForecast = document.getElementById('manual-amount')?.dataset.forecastFill === 'true';

        const preview = await fetchMoneyPreview(manualForm.dataset.previewUrl, {
            type: fields.type,
            amount: fields.amount,
            from_forecast: fromForecast,
        });
        if (!preview) {
            return;
        }

        // No money moves without one question first: the dialog, or the short confirmation
        const eventName = preview.mode === 'question' ? 'money-question' : 'money-confirm';
        window.dispatchEvent(new CustomEvent(eventName, {
            detail: { question: preview, fields, url: manualForm.action, piggyBankId }
        }));
    });

    // Match my bank handed an amount to this page (#1024): fill it in and ask the usual
    // question at once. Here, after the listener above exists, so the submit is not missed.
    const amountInput = document.getElementById('manual-amount');
    if (amountInput?.dataset.accountCheckAmount) {
        amountInput.value = amountInput.dataset.accountCheckAmount;
        delete amountInput.dataset.accountCheckAmount;
        manualForm.requestSubmit();
    }
});

function disableScheduledSavingCheckboxesIfDone(piggyBankId) {
    // Look for a container or data attribute that tells you the status
    // (Adjust selector if you use something else to store the status)
    const statusBadge = document.querySelector(`#status-text-${piggyBankId}`);
    const statusValue = statusBadge ? statusBadge.textContent.trim().toLowerCase() : null;

    if (statusValue === 'done') {
        document.querySelectorAll('.scheduled-saving-checkbox').forEach(cb => {
            cb.disabled = true;
            cb.classList.remove('cursor-pointer');
            cb.classList.add('cursor-not-allowed');
        });
    }
}

function disableStatusSelectIfDone(piggyBankId) {
    const statusSelect = document.getElementById(`piggy-bank-status-${piggyBankId}`);
    if (!statusSelect) return;
    statusSelect.disabled = statusSelect.value === 'done';
}

// Helper to disable/enable the manual money form section
function setManualMoneySectionDisabled(disabled) {
    // Every in-page status change comes through here, and the same statuses lock both
    setScheduleSettingsSectionsDisabled(disabled);

    // console.log('setManualMoneySectionDisabled called with:', disabled);

    // Only the form's wrapper is faded and locked; the figures and the bar stay at full strength (#584)
    const lock = document.getElementById('manual-money-lock');
    const form = document.getElementById('manual-money-form');

    // console.log('Lock found:', !!lock);
    // console.log('Form found:', !!form);

    if (!lock || !form) return;

    // All inputs and buttons inside the form
    const elements = form.querySelectorAll('input, button, textarea, select');
    // console.log('Found form elements to disable:', elements.length);

    elements.forEach((el, index) => {
        // console.log(`Element ${index} (${el.tagName}) - disabled before: ${el.disabled}`);
        el.disabled = disabled;
        // console.log(`Element ${index} (${el.tagName}) - disabled after: ${el.disabled}`);

        if (disabled) {
            el.classList.add('opacity-50', 'cursor-not-allowed');
        } else {
            el.classList.remove('opacity-50', 'cursor-not-allowed');
        }
    });

    // Toggle classes rather than inline styles. The page changes status in place with
    // no reload, so an inline opacity of 1 would lose to the server-rendered opacity-50
    // class from show.blade.php and leave a resumed piggy bank looking enabled but dead.
    lock.classList.toggle('opacity-50', disabled);
    lock.classList.toggle('pointer-events-none', disabled);
}

// Change Your Plan (the recalculate ids, #573) and Reminder day sit outside
// #schedule-container and Blade locks them only at render time, so an in-page status change
// locks or unlocks them here, matching what a reload would show: locked with the form
// closed (#903). Every button of a form is disabled, and only the `coloured` ones get the
// button colours: Change Your Plan also has its mode switch and "Not now" inside the form.
function setScheduleSettingsSectionsDisabled(disabled) {
    [
        { id: 'recalculate', coloured: 'button[type=submit]', enabled: ['bg-orange-700', 'hover:bg-orange-800', 'cursor-pointer'], locked: ['bg-orange-300', 'cursor-not-allowed'] },
        { id: 'reminder-day', coloured: 'button', enabled: ['bg-indigo-500', 'hover:bg-indigo-600', 'cursor-pointer'], locked: ['bg-indigo-300', 'cursor-not-allowed'] },
    ].forEach(({ id, coloured, enabled, locked }) => {
        const section = document.getElementById(`${id}-section`);
        const toggle = document.getElementById(`toggle-${id}`);
        const collapsible = document.getElementById(`${id}-collapsible`);

        if (!section || !toggle || !collapsible) return;

        // Closed through its own button while it still works, so the label reads Show Form
        if (disabled && !collapsible.classList.contains('hidden')) {
            toggle.click();
        }

        section.classList.toggle('opacity-50', disabled);

        toggle.disabled = disabled;
        toggle.classList.toggle('cursor-not-allowed', disabled);
        ['cursor-pointer', 'hover:bg-gray-100', 'hover:text-gray-800'].forEach(cls => toggle.classList.toggle(cls, !disabled));

        collapsible.querySelectorAll('input:not([type=hidden]), select').forEach(field => {
            field.disabled = disabled;
            field.classList.toggle('cursor-not-allowed', disabled);
        });

        // A button marked data-own-disabled is disabled by its own component: Change Your
        // Plan's submit button also depends on what is typed, and this function runs with
        // `false` on every page load, which would enable it on an empty field.
        collapsible.querySelectorAll('form button:not([data-own-disabled])').forEach(button => {
            button.disabled = disabled;
        });

        collapsible.querySelectorAll(`form ${coloured}`).forEach(button => {
            enabled.forEach(cls => button.classList.toggle(cls, !disabled));
            locked.forEach(cls => button.classList.toggle(cls, disabled));
        });
    });

    // Change Your Plan disables its submit button from its own state (replan-form.js)
    window.dispatchEvent(new CustomEvent('replan-lock', { detail: { locked: disabled } }));
}

// The money card sits outside #schedule-container, so after every swap it copies its total,
// goal and next-saving chip from #money-card-data in the fresh partial (#865). Every change on
// this page ends in one of the two swaps, so this is the card's only refresh path. The last
// match is read because the innerHTML swap nests the new partial inside the old container.
// The progress bar (#584) takes its width, its text and its whole class from there too: the
// class carries the status colour, which a pause or a resume changes without a reload.
function syncMoneyCard() {
    const sources = document.querySelectorAll('#money-card-data');
    const source = sources[sources.length - 1];
    const total = document.getElementById('money-card-total');
    const goal = document.getElementById('money-card-goal');
    const remaining = document.getElementById('money-card-remaining');
    const extraSavings = document.getElementById('money-card-extra-savings');
    const chips = document.getElementById('money-card-chips');
    const chip = document.getElementById('money-card-next-chip');
    const progressFill = document.getElementById('money-card-progress-fill');
    const progressText = document.getElementById('money-card-progress-text');
    if (!source || !total || !goal || !remaining || !extraSavings || !chips || !chip || !progressFill || !progressText) {
        return;
    }

    total.textContent = source.dataset.total;
    goal.textContent = source.dataset.goal;
    remaining.textContent = source.dataset.remaining;
    extraSavings.classList.toggle('hidden', !source.dataset.extraSavings);
    extraSavings.classList.toggle('inline-block', !!source.dataset.extraSavings);
    progressFill.className = source.dataset.barClass;
    progressFill.style.width = `${source.dataset.percent}%`;
    progressText.textContent = source.dataset.percentText;
    chip.dataset.nextSavingAmount = source.dataset.chipValue;
    chip.textContent = source.dataset.chipLabel;
    chips.classList.toggle('hidden', !source.dataset.chipValue);
}

// The next-saving chip fills the amount field and does not submit (#865). The input event
// clears an earlier forecast fill, so the amount is asked about savings like a typed one.
document.addEventListener('click', function (event) {
    const chip = event.target.closest('[data-next-saving-amount]');
    const amountInput = document.getElementById('manual-amount');
    if (!chip || !amountInput || !chip.dataset.nextSavingAmount) {
        return;
    }

    amountInput.value = chip.dataset.nextSavingAmount;
    amountInput.dispatchEvent(new Event('input'));
    amountInput.focus();
});

// Fetch and replace the schedule partial for the current piggy bank
function reloadSchedulePartial(piggyBankId) {
    const locale = document.documentElement.lang || 'en';
    const generatedUrl = route('localized.piggy-banks.schedule.' + locale, { locale: locale, piggy_id: piggyBankId });

    return fetch(generatedUrl, {
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
        .then(response => response.text())
        .then(html => {
            console.log('ABOUT TO REPLACE ENTIRE CONTAINER WITH outerHTML');
            // console.log('Fresh HTML from server contains disabled checkboxes?', html.includes('disabled'));
            const container = document.getElementById('schedule-container');
            if (container) {
                container.outerHTML = html;
                // Re-attach checkbox listeners after DOM replacement
                attachCheckboxListeners();
                syncMoneyCard();
            }
        })
        .catch(console.error);
}

function attachCheckboxListeners() {
    const checkboxes = document.querySelectorAll('.scheduled-saving-checkbox');

    // Check if piggy bank is done and disable checkboxes accordingly
    const statusSelect = document.querySelector('select[id^="piggy-bank-status-"]');
    const isDone = statusSelect && statusSelect.value === 'done';

    checkboxes.forEach(checkbox => {
        // Disable if piggy bank is done
        if (isDone) {
            checkbox.disabled = true;
        }

        // Attach event listener
        checkbox.addEventListener('change', async function () {
            await handleCheckboxChange(this);
        });
    });

}


// Expose globally for Alpine component access
window.showFlashMessage = showFlashMessage;
