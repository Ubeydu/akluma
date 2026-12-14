/**
 * The saving day picker inside the weekly, every-two-weeks and monthly step 3 cards (#233,
 * #1092), shared by the pick-date and enter-saving-amount strategies.
 *
 * The picker opens only on the checked card, so a saver answers one question about the plan
 * they picked. Both choices live in one state object rather than in the selects, because only
 * one select is on the page at a time and the other card's choice has to survive a switch.
 * The page seeds the state from the step 3 data in the session through
 * window.Laravel.savingDay, so Previous and a resumed draft bring the choice back.
 */

// The weekly and the every-two-weeks card share one weekday (#1092)
const PERIOD_FIELDS = {weeks: 'weekday', two_weeks: 'weekday', months: 'day_of_month'};

/**
 * @returns {{weekday: string, day_of_month: string}}
 */
export function createSavingDayState() {
    const initial = window.Laravel.savingDay || {};

    return {
        weekday: initial.weekday ? String(initial.weekday) : '',
        day_of_month: initial.day_of_month ? String(initial.day_of_month) : '',
    };
}

/**
 * The state plus the browser timezone that decides a guest's today, for a calculation request.
 */
export function savingDayPayload(state) {
    return {
        weekday: state.weekday,
        day_of_month: state.day_of_month,
        timezone: Intl.DateTimeFormat().resolvedOptions().timeZone || '',
    };
}

/**
 * Whether the saver's chosen day moved this card's dates.
 */
export function savingDayMoved(type, state) {
    return Boolean(PERIOD_FIELDS[type] && state[PERIOD_FIELDS[type]]);
}

/**
 * Remove each chosen day whose card the calculation left without a plan: no saving fits
 * before the target date, or only one does, which is never shown as a card. A weekday goes
 * only when neither card that uses it has a plan. Pick-date only, since enter-amount always
 * has a plan. Returns a line per removed day saying so.
 *
 * @returns {string[]}
 */
export function dropSavingDaysWithoutPlan(data, state) {
    const t = window.Laravel.translations;
    const notices = [];

    [...new Set(Object.values(PERIOD_FIELDS))].forEach(field => {
        const hasPlan = Object.keys(PERIOD_FIELDS)
            .filter(type => PERIOD_FIELDS[type] === field)
            .some(type => data[type]?.amount && data[type].frequency > 1);

        if (!state[field] || hasPlan) {
            return;
        }

        const isWeekday = field === 'weekday';
        const day = isWeekday ? window.Laravel.weekdayNames[state[field]] : state[field];
        notices.push(t[isWeekday ? 'saving_day_dropped_weekly' : 'saving_day_dropped_monthly'].replace(':day', day));
        state[field] = '';
    });

    return notices;
}

/**
 * The picker box for a weekly, every-two-weeks or monthly card, hidden until the card is
 * checked. Empty for daily and yearly cards, which have no saving day.
 */
export function savingDayPickerHtml(type, state) {
    const field = PERIOD_FIELDS[type];
    if (!field) {
        return '';
    }

    const t = window.Laravel.translations;
    const isWeekday = field === 'weekday';
    const id = {weeks: 'saving_weekday', two_weeks: 'saving_weekday_two_weeks', months: 'saving_day_of_month'}[type];
    const label = {
        weeks: t['saving_day_weekly_picker_label'],
        two_weeks: t['saving_day_two_weeks_picker_label'],
        months: t['saving_day_monthly_picker_label'],
    }[type];
    const choices = isWeekday
        ? Object.entries(window.Laravel.weekdayNames).map(([value, name]) => [value, name])
        : Array.from({length: 31}, (_, index) => [String(index + 1), index === 30 ? t['day_31_option'] : String(index + 1)]);
    const options = [['', t['saving_day_no_preference']], ...choices]
        .map(([value, name]) => `<option value="${value}"${state[field] === value ? ' selected' : ''}>${name}</option>`)
        .join('');

    return `
        <div class="saving-day-picker hidden mt-3" data-period="${type}" onclick="event.stopPropagation()">
            <div class="flex flex-col gap-2 rounded-lg border border-blue-200 bg-blue-50 p-3">
                <div class="flex items-center gap-2">
                    <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-blue-100 text-blue-600" aria-hidden="true">
                        <svg xmlns="http://www.w3.org/2000/svg" class="h-4 w-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <rect x="3" y="4" width="18" height="18" rx="2"></rect>
                            <path stroke-linecap="round" d="M16 2v4M8 2v4M3 10h18" />
                        </svg>
                    </span>
                    <label for="${id}" class="text-sm font-semibold text-blue-900">${label}</label>
                </div>
                <select id="${id}"
                        data-saving-day="${field}"
                        class="block w-full min-h-[44px] text-base rounded-md shadow-xs cursor-pointer focus:ring-blue-500 focus:border-blue-500 ${state[field] ? 'border-blue-500 ring-2 ring-blue-100' : 'border-gray-300'}">
                    ${options}
                </select>
                <p class="text-sm text-blue-800">${window.Laravel.savingDayHint || t['saving_day_picker_hint']}</p>
            </div>
        </div>
    `;
}

/**
 * Open the picker on the checked card and close every other one.
 */
export function showPickerForCheckedCard() {
    const checked = document.querySelector('#frequencyOptions input[name="frequency"]:checked')?.value;

    document.querySelectorAll('#frequencyOptions .saving-day-picker').forEach(picker => {
        picker.classList.toggle('hidden', picker.dataset.period !== checked);
    });
}

/**
 * Keep the state in step with the picker selects and recalculate after each change.
 */
export function onSavingDayChange(state, recalculate) {
    document.addEventListener('change', event => {
        const field = event.target?.dataset?.savingDay;
        if (!field) {
            return;
        }

        state[field] = event.target.value;
        recalculate();
    });
}
