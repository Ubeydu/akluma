import {
    createSavingDayState,
    onSavingDayChange,
    savingDayMoved,
    savingDayPayload,
    savingDayPickerHtml,
    showPickerForCheckedCard,
} from './saving-day-picker.js';

document.addEventListener('DOMContentLoaded', function () {
    // Store the current target dates data globally
    let currentTargetDatesData = null;

    // The weekly and monthly saving days chosen inside the cards (#233)
    const savingDayState = createSavingDayState();

    // The saving day the current cards were calculated with, so the form submits the
    // same choice as the target dates it carries (#233)
    let currentSavingDay = {weekday: '', day_of_month: ''};

    // Each card's first saving from the same calculation, display-only like the income shares
    let currentFirstSavings = {};

    /**
     * Counts calculation requests, so a reply that arrives after a newer request was sent
     * is dropped rather than rendered over the newer one.
     */
    let latestCalculation = 0;

    /**
     * The missing-income hint below the page buttons (#76). The server sends the sentence
     * only when a period has no matching income row, so every response fills or hides it.
     */
    function showMissingIncomeHint(html) {
        const hint = document.getElementById('incomeShareMissing');
        if (!hint) {
            return;
        }
        hint.querySelector('p').innerHTML = html || '';
        hint.classList.toggle('hidden', !html);
    }


    // Formatting function for enter saving amount strategy
    window.updateFormattedPrice = function(value, elementId) {
        const formattedValue = value.replace(/\B(?=(\d{3})+(?!\d))/g, ',');
        const targetElement = document.getElementById(elementId);

        if (targetElement) {
            targetElement.textContent = formattedValue
                ? translations.formattedSavingAmount.replace(':value', formattedValue)
                : '';
        }
    };

    // Function to calculate and display target date options
    function calculateAndDisplayOptions() {
        const savingAmountWhole = document.getElementById('saving_amount_whole');
        const savingAmountCents = document.getElementById('saving_amount_cents');
        const frequencyOptions = document.getElementById('frequencyOptions');

        if (!savingAmountWhole || !savingAmountWhole.value || savingAmountWhole.value < 10) {
            frequencyOptions.classList.add('hidden');
            return;
        }

        // Check maximum amount
        const currentAmount = parseFloat(savingAmountWhole.value + '.' + (savingAmountCents?.value || '00'));
        if (currentAmount >= window.Laravel.maxSavingAmount) {
            // Show temporary error message and hide options
            frequencyOptions.classList.add('hidden');
            const maxErrorDiv = document.getElementById('saving_amount_max_error');
            maxErrorDiv.classList.remove('hidden');
            setTimeout(() => {
                maxErrorDiv.classList.add('hidden');
            }, 5000);
            return;
        }

        const calculation = ++latestCalculation;
        const savingDay = savingDayPayload(savingDayState);

        const data = {
            saving_amount_whole: savingAmountWhole.value,
            saving_amount_cents: savingAmountCents ? savingAmountCents.value : '00',
            ...savingDay
        };

        fetch(window.Laravel.routes.calculateTargetDates, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content
            },
            body: JSON.stringify(data)
        })
            .then(response => response.json())
            .then(data => {
                if (calculation !== latestCalculation) {
                    return;
                }
                if (data.success) {
                    currentSavingDay = savingDay;
                    currentFirstSavings = data.first_savings || {};
                    displayFrequencyOptions(data.options, data.income_shares);
                    showMissingIncomeHint(data.income_share_missing);
                    frequencyOptions.classList.remove('hidden');
                }
            })
            .catch(error => {
                console.error('Error:', error);
            });
    }

    function displayFrequencyOptions(options, incomeShares = {}) {
        // Store the current options data for form submission. Only options is stored:
        // incomeShares and currentFirstSavings are display-only and must never reach the
        // hidden target_dates field.
        currentTargetDatesData = options;

        // Clear existing content first
        const shortTermContainer = document.querySelector('#shortTermOptions');
        const longTermContainer = document.querySelector('#longTermOptions');

        // Re-rendering drops the checked card while the hidden fields still hold the old
        // calculation, so Next waits until the card is checked again below.
        const previouslySelected = document.querySelector('#frequencyOptions input[name="frequency"]:checked')?.value;
        document.getElementById('nextButton').disabled = true;

        if (shortTermContainer) shortTermContainer.innerHTML = '';
        if (longTermContainer) longTermContainer.innerHTML = '';


        const periodToTranslationKey = (type) => {
            const translationMap = {
                'day': 'days',
                'week': 'weeks',
                'month': 'months',
                'year': 'years'
            };
            return translationMap[type] || type;
        };

        const formatPeriodLabel = (type) => {
            const translationKey = periodToTranslationKey(type);
            return window.Laravel.translations[translationKey];
        };


        // Define which periods are short-term vs long-term (same as pick-date)
        const shortTermPeriods = ['days', 'weeks', 'two_weeks'];

        // Get the saving amount for display
        const savingAmountWhole = document.getElementById('saving_amount_whole').value;
        const savingAmountCents = document.getElementById('saving_amount_cents')?.value || '00';

        // Process each option using the exact same structure as pick-date
        ['days', 'weeks', 'two_weeks', 'months', 'years'].forEach(frequency => {
            if (options[frequency]) {
                const option = options[frequency];
                const isShortTerm = shortTermPeriods.includes(frequency);
                const container = document.querySelector(
                    isShortTerm ? '#shortTermOptions' : '#longTermOptions'
                );

                if (container) {
                    // Format period label using translations
                    const periodKey = frequency === 'daily' ? 'day' :
                        frequency === 'weekly' ? 'week' :
                            frequency === 'monthly' ? 'month' : 'year';

                    // Every card opens with its frequency as a title. An every-two-weeks card
                    // counts savings, since it has no unit word to count (#1092).
                    const baseType = frequency.slice(0, -1); // Remove 's' to get 'day', 'week', etc.
                    const periodLabel = frequency === 'two_weeks'
                        ? window.Laravel.translations['plan_savings_many']
                        : formatPeriodLabel(baseType);
                    const frequencyTitle = window.Laravel.translations[`frequency_title_${frequency}`];
                    const incomeShare = incomeShares ? incomeShares[frequency] : null;
                    const firstSaving = currentFirstSavings[frequency] || null;
                    const moved = savingDayMoved(frequency, currentSavingDay);


                    container.innerHTML += `
                    <div class="relative flex items-start p-4 border rounded-lg hover:bg-gray-50 mb-2 cursor-pointer sm:p-6"
                        onclick="this.querySelector('input[type=\\'radio\\']').click()">
                        <div class="flex items-center h-5">
                            <input type="radio"
                                   name="frequency"
                                   value="${frequency}"
                                   class="h-4 w-4 text-blue-600 border-gray-300 focus:ring-blue-500"
                                   onclick="event.stopPropagation(); handleFrequencySelection('${frequency}')">
                        </div>
                        <div class="ml-3 flex-1 min-w-0">
                            <div class="text-lg font-semibold text-gray-900">${frequencyTitle}</div>
                            ${option.last_saving_amount ? `
                            <div class="mt-1 text-xs text-gray-500">${translations.savingsPlanCount.replace(':count', option.periods)}</div>
                            <div class="mt-0.5 text-base font-semibold text-gray-900 break-words">${option.saving_amount.formatted_value} × ${option.periods - 1} ${option.periods - 1 === 1 ? translations.periodOne[frequency] : periodLabel}</div>
                            <div class="mt-0.5 text-base font-semibold text-gray-900 break-words">${option.last_saving_amount.formatted_value} × 1 ${translations.periodOne[frequency]}</div>
                            ` : `
                            <div class="mt-1 text-xs text-gray-500">${translations.savingsPlan}</div>
                            <div class="mt-0.5 text-base font-semibold text-gray-900 break-words">${option.saving_amount.formatted_value} × ${option.periods} ${periodLabel}</div>
                            `}
                            ${savingDayPickerHtml(frequency, savingDayState)}

                            <div class="mt-3 space-y-2">
                                ${firstSaving ? `
                                <div class="flex items-center justify-between gap-3">
                                    <span class="min-w-0 text-xs text-gray-500">${window.Laravel.translations['first_saving_label']}</span>
                                    <span class="shrink-0 min-w-[110px] text-right bg-gray-50 px-3 py-1.5 rounded text-base ${moved ? 'font-semibold text-blue-800' : 'text-gray-900'}">${firstSaving.formatted}</span>
                                </div>
                                ` : ''}
                                ${incomeShare ? `
                                <div class="flex items-center justify-between gap-3">
                                    <span class="min-w-0 text-xs text-gray-500">${incomeShare.label}</span>
                                    <span class="shrink-0 min-w-[110px] text-right bg-gray-50 px-3 py-1.5 rounded text-base text-gray-900">${incomeShare.value}</span>
                                </div>
                                ` : ''}
                                <div class="flex items-center justify-between gap-3">
                                    <span class="min-w-0 text-xs text-gray-500" data-translate="target-amount">${window.Laravel.translations['Target']}</span>
                                    <span class="shrink-0 min-w-[110px] text-right bg-gray-50 px-3 py-1.5 rounded text-base text-gray-900">${option.target_amount.formatted_value}</span>
                                </div>
                                <div class="flex items-center justify-between gap-3">
                                    <span class="min-w-0 text-xs font-semibold text-gray-700">${translations.total}</span>
                                    <span class="shrink-0 min-w-[110px] text-right bg-gray-50 px-3 py-1.5 rounded text-base font-semibold text-gray-900">${option.total_amount.formatted_value}</span>
                                </div>
                                <div class="flex items-center justify-between gap-3 text-green-600">
                                    <span class="min-w-0 text-xs">${translations.targetDate}</span>
                                    <span class="shrink-0 min-w-[110px] text-right bg-gray-50 px-3 py-1.5 rounded text-base ${moved ? 'font-semibold text-blue-800' : ''}">${option.target_date}</span>
                                </div>
                            </div>
                        </div>
                    </div>
                `;
                }
            }
        });

        // Check the card the saver had picked again and refill the hidden fields from this
        // calculation, which also enables Next.
        const reselect = previouslySelected
            && document.querySelector(`#frequencyOptions input[name="frequency"][value="${previouslySelected}"]`);
        if (reselect) {
            reselect.checked = true;
            window.handleFrequencySelection(previouslySelected);
        }
    }

    const savingAmountInput = document.getElementById('saving_amount_whole');
    if (savingAmountInput) {
        savingAmountInput.addEventListener('input', calculateAndDisplayOptions);
        // Re-generate options when page loads if amount is already filled
        window.addEventListener('load', function() {
            const savingAmountInput = document.getElementById('saving_amount_whole');
            if (savingAmountInput && savingAmountInput.value && savingAmountInput.value >= 10) {
                calculateAndDisplayOptions();
            }
        });
    }

    const savingAmountCentsInput = document.getElementById('saving_amount_cents');
    if (savingAmountCentsInput) {
        savingAmountCentsInput.addEventListener('input', calculateAndDisplayOptions);
    }

    // A saving day chosen inside a card re-runs the calculation for the typed amount (#233)
    onSavingDayChange(savingDayState, calculateAndDisplayOptions);

    // Function to handle frequency selection
    window.handleFrequencySelection = function(selectedFrequency) {
        const nextButton = document.getElementById('nextButton');
        const selectedFrequencyInput = document.getElementById('selectedFrequencyInput');
        const savingAmountInput = document.getElementById('savingAmountInput');
        const targetDatesInput = document.getElementById('targetDatesInput');

        if (!nextButton || !selectedFrequencyInput || !savingAmountInput || !targetDatesInput) {
            console.error('Required form elements not found');
            return;
        }

        const savingAmountWhole = document.getElementById('saving_amount_whole').value;
        const savingAmountCents = document.getElementById('saving_amount_cents')?.value || '00';
        const fullSavingAmount = savingAmountWhole + '.' + savingAmountCents;

        selectedFrequencyInput.value = selectedFrequency;
        savingAmountInput.value = fullSavingAmount;
        targetDatesInput.value = JSON.stringify(currentTargetDatesData);
        document.getElementById('savingWeekdayInput').value = currentSavingDay.weekday;
        document.getElementById('savingDayOfMonthInput').value = currentSavingDay.day_of_month;

        showPickerForCheckedCard();

        nextButton.disabled = false;
        nextButton.classList.remove('disabled:bg-gray-400', 'disabled:cursor-not-allowed', 'disabled:hover:bg-gray-300');
    }

    // Disable Next button initially
    const nextButton = document.getElementById('nextButton');
    if (nextButton) {
        nextButton.disabled = true;
    }

});
