<?php

namespace App\Http\Controllers;

use App\Enums\Feature;
use App\Enums\FirstSavingChoice;
use App\Helpers\CurrencyHelper;
use App\Helpers\ScheduleDateHelper;
use App\Models\PiggyBank;
use App\Models\ScheduledSaving;
use App\Services\ClassicReminderService;
use App\Services\IncomePercentageService;
use App\Services\InstalmentSplit;
use App\Services\LinkPreviewService;
use App\Services\PickDateCalculationService;
use App\Services\PiggyBankEventService;
use App\Services\SavingDayService;
use App\Services\SavingLoadService;
use App\Services\SavingScheduleService;
use Brick\Math\Exception\MathException;
use Brick\Money\Exception\UnknownCurrencyException;
use Brick\Money\Money;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class PiggyBankCreateController extends Controller
{
    private LinkPreviewService $linkPreviewService;

    private PickDateCalculationService $pickDateCalculationService;

    private IncomePercentageService $incomePercentageService;

    private SavingDayService $savingDayService;

    /**
     * How the step 3 cards write a date: the weekday and the month in letters, in the page's
     * language ("Mon, Oct 12, 2026", "lun., 12 oct. 2026", "Pzt, 12 Eki 2026"). A numeric
     * date such as 10/11/2026 reads as a different day depending on where the saver grew up.
     */
    private const CARD_DATE_FORMAT = 'ddd, ll';

    /**
     * What the saver last typed and chose on enter-amount step 3, saved by every calculation
     * (#233). It only refills that page, so leaving and coming back shows the latest input
     * rather than the last Next. The submitted enter_saving_amount_step3 stays the summary's
     * one source: an amount written there without its matching dates would break it.
     */
    public const ENTER_AMOUNT_INPUT_SESSION_KEY = 'enter_saving_amount_step3_input';

    /**
     * The line pick-date step 3 or the summary shows above its content after sending the
     * saver there instead of saving a plan they were not shown (#766).
     */
    public const PLAN_NOTICE_SESSION_KEY = 'pick_date_plan_notice';

    /**
     * Set when step 1 changed a number the chosen plan was built on and the plan was dropped
     * (#887), so the step 3 the saver is sent back to says why rather than #766's line.
     */
    public const PLAN_REFRESHED_SESSION_KEY = 'plan_refreshed_after_step1';

    /**
     * Whether the summary that built payment_schedule found its first saving on the saver's
     * today and showed the no-reminder line (#962). Create flags only a first saving the
     * saver was told about, so it is forgotten wherever payment_schedule is.
     */
    public const FIRST_SAVING_IS_TODAY_SESSION_KEY = 'payment_schedule_first_saving_is_today';

    /**
     * The strategy whose summary a guest left through "Log in to create" or "Sign up to
     * create" (#565). The plan itself stays in its own session keys, which survive sign-in;
     * this key only says to take the user back to that summary afterwards.
     */
    public const PENDING_SCHEDULED_SUMMARY_SESSION_KEY = 'pending_scheduled_summary';

    /**
     * The optional saving day both step 3 calculations accept (#233): an ISO weekday for
     * the weekly option, a day of the month for the monthly one, and the browser timezone
     * that decides a guest's today.
     */
    private const SAVING_DAY_RULES = [
        'weekday' => 'nullable|integer|between:1,7',
        'day_of_month' => 'nullable|integer|between:1,31',
        'timezone' => 'nullable|string|max:64',
    ];

    public function __construct(
        PickDateCalculationService $pickDateCalculationService,
        LinkPreviewService $linkPreviewService,
        IncomePercentageService $incomePercentageService,
        SavingDayService $savingDayService
    ) {
        // Store the services in their respective properties
        $this->pickDateCalculationService = $pickDateCalculationService;
        $this->linkPreviewService = $linkPreviewService;
        $this->incomePercentageService = $incomePercentageService;
        $this->savingDayService = $savingDayService;
    }

    /**
     * Gateway screen: choose between Classic and Scheduled piggy bank types.
     */
    public function chooseType(Request $request)
    {
        if (auth()->check() && auth()->user()->preferred_piggy_bank_type) {
            $type = auth()->user()->preferred_piggy_bank_type;
            $route = $type === 'classic'
                ? 'localized.create-piggy-bank.classic'
                : 'localized.create-piggy-bank.step-1';

            return redirect(localizedRoute($route));
        }

        return view('create-piggy-bank.common.choose-type');
    }

    /**
     * Store the type selection from the gateway screen.
     */
    public function storeTypeSelection(Request $request)
    {
        $validated = $request->validate([
            'type' => 'required|in:scheduled,classic',
            'remember_choice' => 'sometimes|boolean',
        ]);

        $request->session()->put('piggy_bank_type', $validated['type']);

        if (auth()->check() && $request->boolean('remember_choice')) {
            auth()->user()->update(['preferred_piggy_bank_type' => $validated['type']]);
        }

        if ($validated['type'] === 'classic') {
            return redirect(localizedRoute('localized.create-piggy-bank.classic'));
        }

        return redirect(localizedRoute('localized.create-piggy-bank.step-1'));
    }

    /**
     * Clear the saved type preference and show the choice screen again.
     */
    public function clearTypePreference(Request $request)
    {
        if (auth()->check()) {
            auth()->user()->update(['preferred_piggy_bank_type' => null]);
        }

        return redirect(localizedRoute('localized.create-piggy-bank.choose-type'));
    }

    /**
     * Display the classic piggy bank creation form.
     */
    public function classicForm(Request $request)
    {
        $activePiggyBanksCount = 0;
        $maxActivePiggyBanks = PiggyBank::MAX_ACTIVE_PIGGY_BANKS;

        if (auth()->check()) {
            $activePiggyBanksCount = PiggyBank::where('user_id', auth()->id())
                ->where('status', 'active')
                ->count();
        }

        // The date picker's earliest day (#1104): the saver's tomorrow. A guest has no saved
        // timezone, so the picker gets none and the server check decides.
        $minTargetDate = auth()->check() ? $this->savingDayService->tomorrow()->toDateString() : null;

        return view('create-piggy-bank.classic.form', compact(
            'activePiggyBanksCount',
            'maxActivePiggyBanks',
            'minTargetDate',
        ));
    }

    /**
     * Store a new classic piggy bank.
     */
    public function storeClassicPiggyBank(Request $request)
    {
        // The browser timezone is kept before validating, because it decides a guest's today,
        // and the date to aim for has to be after the saver's today (#1104).
        $this->savingDayService->rememberBrowserTimezone($request->input('timezone'));

        [$targetRules, $targetMessages] = PiggyBank::classicTargetValidation($request->input('currency'));
        [$dateRules, $dateMessages] = PiggyBank::classicTargetDateValidation($this->savingDayService->today());
        [$reminderRules, $reminderMessages] = PiggyBank::classicReminderValidation($request->input('currency'), $request->all());

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'currency' => ['required', 'string', 'size:3', Rule::in(CurrencyHelper::codes())],
            'link' => 'nullable|url|max:255',
            'details' => 'nullable|string|max:5000',
            'classic_target' => $targetRules,
            'classic_target_date' => $dateRules,
            ...$reminderRules,
        ], [...$targetMessages, ...$dateMessages, ...$reminderMessages]);

        if ($validator->fails()) {
            return $this->backWithValidationErrors($validator);
        }

        $validated = $validator->validated();

        $activePiggyBanksCount = PiggyBank::where('user_id', auth()->id())
            ->whereIn('status', ['active', 'paused'])
            ->count();

        if ($activePiggyBanksCount >= PiggyBank::MAX_ACTIVE_PIGGY_BANKS) {
            return back()->with('error', __('max_piggy_banks_reached'));
        }

        $preview = $this->linkPreviewService->getPreviewDataOrFallback($validated['link'] ?? null);
        $piggyBank = PiggyBank::createClassic(auth()->id(), $validated, $preview);

        $request->session()->forget('piggy_bank_type');

        return redirect(localizedRoute('localized.piggy-banks.index', ['from_creation' => true]))
            ->with('newPiggyBankId', $piggyBank->id)
            ->with('newPiggyBankCreatedTime', time())
            ->with('success', app(ClassicReminderService::class)->createdMessage($piggyBank))
            ->with('success_duration', 10000);
    }

    public function stashClassicData(Request $request)
    {
        // The browser timezone is kept before validating, because it decides a guest's today,
        // and the date to aim for has to be after the saver's today (#1104).
        $this->savingDayService->rememberBrowserTimezone($request->input('timezone'));

        [$targetRules, $targetMessages] = PiggyBank::classicTargetValidation($request->input('currency'));
        [$dateRules, $dateMessages] = PiggyBank::classicTargetDateValidation($this->savingDayService->today());
        [$reminderRules, $reminderMessages] = PiggyBank::classicReminderValidation($request->input('currency'), $request->all());

        $validator = Validator::make($request->all(), [
            'name' => 'required|string|max:255',
            'currency' => ['required', 'string', 'size:3', Rule::in(CurrencyHelper::codes())],
            'link' => 'nullable|url|max:255',
            'details' => 'nullable|string|max:5000',
            'classic_target' => $targetRules,
            'classic_target_date' => $dateRules,
            ...$reminderRules,
            'redirect_to' => 'required|in:login,register',
        ], [...$targetMessages, ...$dateMessages, ...$reminderMessages]);

        if ($validator->fails()) {
            return $this->backWithValidationErrors($validator);
        }

        $validated = $validator->validated();

        $request->session()->put('pending_classic_piggy_bank', [
            'name' => $validated['name'],
            'currency' => $validated['currency'],
            'link' => $validated['link'] ?? null,
            'details' => $validated['details'] ?? null,
            'classic_target' => $validated['classic_target'] ?? null,
            'classic_target_date' => $validated['classic_target_date'] ?? null,
            ...Arr::only($validated, PiggyBank::CLASSIC_REMINDER_FIELDS),
        ]);

        $request->session()->forget(self::PENDING_SCHEDULED_SUMMARY_SESSION_KEY);

        $route = $validated['redirect_to'] === 'login'
            ? 'localized.login'
            : 'localized.register';

        return redirect(localizedRoute($route));
    }

    /**
     * Send a guest from a scheduled summary to log in or sign up, remembering which summary
     * to bring them back to (#565).
     */
    public function stashScheduledSummary(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'redirect_to' => 'required|in:login,register',
        ]);

        $strategy = $request->session()->get('chosen_strategy');

        if (! in_array($strategy, ['pick-date', 'enter-saving-amount'], true)) {
            return redirect(localizedRoute('localized.create-piggy-bank.step-1'))
                ->with('error', __('No piggy bank creation in progress.'));
        }

        $request->session()->put(self::PENDING_SCHEDULED_SUMMARY_SESSION_KEY, $strategy);
        $request->session()->forget('pending_classic_piggy_bank');

        $route = $validated['redirect_to'] === 'login'
            ? 'localized.login'
            : 'localized.register';

        return redirect(localizedRoute($route));
    }

    /**
     * Step 1: Display the initial form (Screen 1).
     */
    public function step1(Request $request)
    {
        //        \Log::info('Session data in step1:', $request->session()->get('pick_date_step1', []));
        return view('create-piggy-bank.common.step-1');
    }

    /**
     * Step 2: Process Screen 1 data and show strategy selection screen (Screen 2).
     *
     * @throws MathException
     * @throws UnknownCurrencyException
     */
    public function step2(Request $request)
    {
        //        \Log::info('Request data:', [
        //            'starting_amount_whole' => $request->input('starting_amount_whole'),
        //            'starting_amount_cents' => $request->input('starting_amount_cents'),
        //            'all_data' => $request->all()
        //        ]);

        //        \Log::info('Current Application Locale:', [
        //            'app_locale' => app()->getLocale(),
        //            'fallback_locale' => config('app.fallback_locale'),
        //            'session_locale' => session('locale')
        //        ]);

        $request->merge([
            'price_cents' => (int) $request->input('price_cents'),
            'starting_amount_cents' => (int) $request->input('starting_amount_cents'),
        ]);

        $this->savingDayService->rememberBrowserTimezone($request->input('timezone'));

        $validated = $request->validate([
            'name' => 'required|string',
            'price_whole' => 'required|integer|min:1|max:9999999999',
            'price_cents' => [
                Rule::requiredIf(fn () => CurrencyHelper::hasDecimalPlaces($request->input('currency'))),
                'integer',
                'min:0',
                'max:99',
            ],
            'currency' => ['required', 'string', 'size:3', Rule::in(CurrencyHelper::codes())],
            'link' => 'nullable|url|max:255',
            'details' => 'nullable|string|max:5000',
            'starting_amount_whole' => 'nullable|integer|min:0|max:9999999999',
            'starting_amount_cents' => [
                Rule::requiredIf(fn () => CurrencyHelper::hasDecimalPlaces($request->input('currency')) &&
                    ! empty($request->input('starting_amount_whole'))
                ),
                'nullable',
                'integer',
                'min:0',
                'max:99',
            ],
            'start_choice' => ['nullable', Rule::enum(FirstSavingChoice::class)],
            'start_date' => [
                'exclude_if:start_choice,'.FirstSavingChoice::Tomorrow->value.','.FirstSavingChoice::Today->value,
                'nullable',
                'required_if:start_choice,'.FirstSavingChoice::Other->value,
                'date_format:Y-m-d',
                'after_or_equal:'.$this->savingDayService->today()->toDateString(),
            ],
        ], [
            'start_date.required_if' => __('first_saving_date_required'),
            'start_date.after_or_equal' => __('first_saving_date_too_early'),
        ]);

        $startDate = $this->resolveStartDate($validated);

        //        \Log::info('Validated Request Data', [
        //            'validated_data' => $validated,
        //        ]);

        //        \Log::info('Link Preview Input', [
        //            'link' => $validated['link'] ?? 'No link provided',
        //        ]);

        $preview = $this->linkPreviewService->getPreviewDataOrFallback($validated['link'] ?? null);

        if ($preview && $preview['image'] !== null && ! filter_var($preview['image'], FILTER_VALIDATE_URL)) {
            $preview['image'] = url($preview['image']); // Only convert to full URL if it's not null and not already a URL

            //            \Log::info('Preview Image URL', [
            //                'original_image' => $preview['image'] ?? 'No image',
            //                'full_url' => $preview['image'] ?? 'No URL generated'
            //            ]);
        }

        //        Log::info('Money Input Values:', [
        //            'price_whole' => $validated['price_whole'],
        //            'currency' => $validated['currency'],
        //            'price_whole_type' => gettype($validated['price_whole'])
        //        ]);

        //        $price = Money::of($validated['price_whole'], $validated['currency']);

        if (CurrencyHelper::hasDecimalPlaces($validated['currency'])) {
            $priceString = $validated['price_whole'].'.'.
                str_pad($validated['price_cents'], 2, '0', STR_PAD_LEFT);
            $price = CurrencyHelper::money($priceString, $validated['currency']);
        } else {
            $price = CurrencyHelper::money($validated['price_whole'], $validated['currency']);
        }

        //        Log::info('Money Result:', [
        //            'price' => $price->getAmount(),
        //            'currency' => $price->getCurrency()
        //        ]);

        //        \Log::info('Money Object Details', [
        //            'price_whole' => $validated['price_whole'],
        //            'price_cents' => $validated['price_cents'],
        //            'currency' => $validated['currency'],
        //            'money_object' => [
        //                'amount' => $price->getAmount()->__toString(),
        //                'minor_amount' => $price->getMinorAmount()->toInt(),
        //                'formatted' => $price->formatToLocale(App::getLocale())
        //            ]
        //        ]);

        $startingAmount = null;

        if (! empty($validated['starting_amount_whole']) || ! empty($validated['starting_amount_cents'])) {
            $startingAmountString = ($validated['starting_amount_whole'] ?? '0').'.'.
                (CurrencyHelper::hasDecimalPlaces($validated['currency'])
                    ? str_pad($validated['starting_amount_cents'] ?? '00', 2, '0', STR_PAD_LEFT)
                    : '00');

            try {
                $startingAmount = CurrencyHelper::money($startingAmountString, $validated['currency']);
            } catch (Exception $e) {
                return redirect()->back()->withErrors(['starting_amount_whole' => 'Invalid starting amount']);
            }
        }

        //        \Log::info('Values to be stored in database:', [
        //            'name' => $validated['name'],
        //            'price_in_cents' => (int)$price->getMinorAmount()->toInt(), // Get amount in minor units (cents)
        //            'currency' => $validated['currency'],
        //            'link' => $validated['link'],
        //            'details' => $validated['details'],
        //            'starting_amount_in_cents' => (int) $startingAmount?->getMinorAmount()->toInt(),
        //        ]);
        //
        //        \Log::info('Preview Data Before Session Storage', [
        //            'preview_full_details' => $preview,
        //            'preview_image_url' => $preview['image'] ?? 'No image URL',
        //            'preview_original_link' => $preview['url'] ?? 'No original link'
        //        ]);

        // A plan built on other numbers is chosen again at step 3, or Create and the summary
        // would join the new step 1 to the old schedule from another tab (#887). What the
        // saver typed at step 3 stays, so step 3 refills it and recalculates.
        $previousStep1 = $request->session()->get('pick_date_step1');
        if ($previousStep1 && $this->planInputsChanged($previousStep1, $price, $startingAmount, $startDate)) {
            $request->session()->forget([
                'pick_date_step3.selected_frequency',
                'pick_date_step3.calculations',
                'enter_saving_amount_step3',
                'payment_schedule',
                self::FIRST_SAVING_IS_TODAY_SESSION_KEY,
                'final_payment_date',
            ]);
            $request->session()->put(self::PLAN_REFRESHED_SESSION_KEY, true);
        }

        // Store step 1 data in session
        $request->session()->put('pick_date_step1', [
            'name' => $validated['name'],
            'price' => $price,
            'currency' => $validated['currency'],
            'link' => $validated['link'] ?? null,
            'details' => $validated['details'] ?? null,
            'starting_amount' => $startingAmount,
            'preview' => $preview ?? null,
            'start_date' => $startDate,
        ]);

        //        \Log::info('Session data stored:', $request->session()->get('pick_date_step1', []));

        return view('create-piggy-bank.common.step-2');
    }

    /**
     * The plain Y-m-d first saving date step 1's choice stands for (#962), or null for the
     * saver's tomorrow. Today is resolved now, in the saver's timezone, and stored as a date
     * so a draft resumed on a later day cannot move it. A step 1 page that predates the
     * choice sends only start_date, which counts as Another date when filled.
     *
     * @param  array<string, mixed>  $validated
     */
    private function resolveStartDate(array $validated): ?string
    {
        $choice = isset($validated['start_choice'])
            ? FirstSavingChoice::from($validated['start_choice'])
            : (empty($validated['start_date']) ? FirstSavingChoice::Tomorrow : FirstSavingChoice::Other);

        return match ($choice) {
            FirstSavingChoice::Tomorrow => null,
            FirstSavingChoice::Today => $this->savingDayService->todayDate()->toDateString(),
            FirstSavingChoice::Other => $validated['start_date'] ?? null,
        };
    }

    /**
     * Fetch preview data for a URL via AJAX request.
     * This method handles the dynamic link preview functionality for step 1 of piggy bank creation.
     * When users enter a URL, it attempts to fetch preview data including an image.
     * If anything fails, it gracefully falls back to default values.
     */
    public function fetchLinkPreview(Request $request): JsonResponse
    {
        // First, validate the incoming URL
        $validated = $request->validate([
            'url' => 'required|url|max:1000',
        ]);

        try {
            // Attempt to fetch the preview data using our LinkPreviewService
            $preview = $this->linkPreviewService->getPreviewData($validated['url']);

            // If the preview fetch failed completely, set up a default response
            if (! $preview) {
                $preview = [
                    'title' => null,
                    'description' => null,
                    'image' => '/images/default_piggy_bank.png',
                    'url' => $validated['url'],
                ];
            }

            // Ensure we have a valid image URL, fallback to default if not
            if (empty($preview['image'])) {
                $preview['image'] = '/images/default_piggy_bank.png';
            }

            // Ensure the image URL is an absolute URL, not a relative path
            if ($preview['image'] && ! filter_var($preview['image'], FILTER_VALIDATE_URL)) {
                $preview['image'] = url($preview['image']);
            }

            // Return successful response with preview data
            return response()->json([
                'success' => true,
                'preview' => $preview,
            ]);

        } catch (Exception $e) {
            // Log the error for debugging purposes
            // \Log::error('Error fetching link preview:', [
            //     'url' => $validated['url'],
            //     'error' => $e->getMessage(),
            //     'trace' => $e->getTraceAsString(),
            // ]);

            // Return a fallback response with default values
            return response()->json([
                'success' => false,
                'preview' => [
                    'title' => null,
                    'description' => null,
                    'image' => url('/images/default_piggy_bank.png'),
                    'url' => $validated['url'],
                ],
            ]);
        }
    }

    public function showStep2()
    {
        // Load any necessary data from session or database if needed
        return view('create-piggy-bank.common.step-2');
    }

    /**
     * Handle POST request for Step 2: Validate and store the chosen strategy.
     */
    public function storeStrategySelection(Request $request)
    {
        // Validate strategy selection
        $validated = $request->validate([
            'strategy' => 'required|in:pick-date,enter-saving-amount',
        ]);

        // Store the chosen strategy in the session
        $request->session()->put('chosen_strategy', $validated['strategy']);

        // Redirect to the appropriate Step 3
        if ($validated['strategy'] === 'pick-date') {
            return redirect(localizedRoute('localized.create-piggy-bank.pick-date.step-3'));
        } elseif ($validated['strategy'] === 'enter-saving-amount') {
            return redirect(localizedRoute('localized.create-piggy-bank.enter-saving-amount.step-3'));
        }

        return redirect()->back()->withErrors(['strategy' => 'Invalid strategy selected.']);
    }

    /**
     * Render the view for the chosen strategy's next step (Step 3).
     */
    public function renderStrategyView(Request $request, SavingLoadService $savingLoad)
    {
        //        // TEMPORARY DEBUG - Remove after fixing
        //        dd([
        //            'chosen_strategy_session' => $request->session()->get('chosen_strategy'),
        //            'current_url' => $request->url(),
        //            'route_name' => $request->route()->getName(),
        //            'all_session_keys' => array_keys($request->session()->all())
        //        ]);

        // Get the chosen strategy from the session
        $strategy = $request->session()->get('chosen_strategy');

        if ($strategy === 'pick-date') {
            return view('create-piggy-bank.pick-date.step-3', ['savingLoadLine' => $this->savingLoadLine($request, $savingLoad)]);
        } elseif ($strategy === 'enter-saving-amount') {
            return view('create-piggy-bank.enter-saving-amount.step-3', ['savingLoadLine' => $this->savingLoadLine($request, $savingLoad)]);
        }

        return redirect(localizedRoute('localized.create-piggy-bank.step-1'))->with('error', 'Invalid strategy chosen.');
    }

    /**
     * What the user's active plans in the new plan's currency already ask this month (#722),
     * for the line above the step 3 options. Null for a guest, for a currency with no active
     * plans and when this month asks nothing, since "already ask 0" reads like an error. A
     * user who cannot use the feature (#951) gets the line locked, without the amount.
     *
     * @return array{currency: string, amount: float|null, locked: bool}|null
     */
    private function savingLoadLine(Request $request, SavingLoadService $savingLoad): ?array
    {
        $currency = $request->session()->get('pick_date_step1.currency');

        if (! $request->user() || ! $currency) {
            return null;
        }

        $thisMonth = $savingLoad->forUser($request->user())->firstWhere('currency', $currency)['this_month'] ?? 0;

        if ($thisMonth <= 0) {
            return null;
        }

        $locked = ! $request->user()->canUse(Feature::SavingLoad);

        return ['currency' => $currency, 'amount' => $locked ? null : $thisMonth, 'locked' => $locked];
    }

    /**
     * Calculate frequency options for the pick-date strategy.
     */
    public function calculateFrequencyOptions(Request $request)
    {
        // Log::debug('🔄 calculateFrequencyOptions request details', [
        //     'full_url' => $request->fullUrl(),
        //     'method' => $request->method(),
        //     'is_ajax' => $request->ajax(),
        //     'headers' => [
        //         'accept' => $request->header('Accept'),
        //         'accept_language' => $request->header('Accept-Language'),
        //         'x_requested_with' => $request->header('X-Requested-With'),
        //     ],
        //     'app_locale' => app()->getLocale(),
        //     'session_locale' => session('locale'),
        //     'route_locale_param' => $request->route('locale'),
        //     'first_segment' => $request->segment(1),
        // ]);

        // Log::debug('Starting calculateFrequencyOptions with input', [
        //     'purchase_date' => $request->purchase_date,
        // ]);

        // The browser timezone is kept before validating, because it decides a guest's today,
        // and a target date has to be after the saver's today, not the server's (#750).
        $this->savingDayService->rememberBrowserTimezone($request->input('timezone'));

        // A first saving date from step 1 (#887) moves the earliest target date to it, with a
        // message naming that date rather than the service's "cannot be in the past".
        $startDate = $request->session()->get('pick_date_step1.start_date');
        $firstSavingFloor = $this->savingDayService->firstSavingFloor($startDate);
        $purchaseDateRules = ['required', 'date', 'after:'.$this->savingDayService->today()->toDateString()];

        if ($startDate) {
            $purchaseDateRules[] = 'after_or_equal:'.$firstSavingFloor->toDateString();
        }

        $request->validate([
            'purchase_date' => $purchaseDateRules,
            ...self::SAVING_DAY_RULES,
        ], [
            'purchase_date.after_or_equal' => __('target_date_before_first_saving_date', [
                'date' => $this->firstSavingPayload($firstSavingFloor)['formatted'],
            ]),
        ]);

        // Log::debug('Validation passed for purchase_date');

        $step1Data = $request->session()->get('pick_date_step1');
        if (! $step1Data) {
            // Log::debug('Missing step 1 data in session');

            return response()->json(['error' => 'Missing step 1 data'], 400);
        }

        $purchaseDate = Carbon::createFromFormat('Y-m-d', $request->purchase_date);

        // Log::debug('Created Carbon date object', [
        //     'input_date' => $request->purchase_date,
        //     'parsed_date' => $purchaseDate->toDateString(),
        // ]);

        $weekday = $request->filled('weekday') ? (int) $request->input('weekday') : null;
        $dayOfMonth = $request->filled('day_of_month') ? (int) $request->input('day_of_month') : null;
        $weeklyFirstSaving = $weekday ? $this->savingDayService->firstSavingDate('weeks', $weekday, $firstSavingFloor) : null;
        $monthlyFirstSaving = $dayOfMonth ? $this->savingDayService->firstSavingDate('months', $dayOfMonth, $firstSavingFloor) : null;
        $defaultFirstSaving = $firstSavingFloor;

        $calculations = $this->pickDateCalculationService->calculateAllFrequencyOptions(
            $step1Data['price'],
            $step1Data['starting_amount'],
            $purchaseDate->toDateString(),  // This will output YYYY-MM-DD
            $weeklyFirstSaving,
            $monthlyFirstSaving,
            $dayOfMonth,
            $defaultFirstSaving
        );

        // The chosen day is stored, never a date derived from it, so a draft resumed on a
        // later day still starts on the chosen day after the resume (#233).
        $request->session()->put('pick_date_step3', [
            'date' => $purchaseDate->toDateString(),
            'calculations' => $calculations,
            'weekday' => $weekday,
            'day_of_month' => $dayOfMonth,
        ]);

        // The schedule an earlier summary built no longer matches these options (#766)
        $request->session()->forget(['payment_schedule', self::FIRST_SAVING_IS_TODAY_SESSION_KEY]);

        // Debug locale information before creating flash message
        // Log::debug('Locale information before flash message', [
        //     'app_locale' => app()->getLocale(),
        //     'request_locale' => $request->getLocale(),
        //     'session_locale' => session('locale'),
        //     'carbon_date_locale' => $purchaseDate->locale(),
        //     'available_locales' => config('app.available_locales'),
        //     'default_locale' => config('app.locale'),
        // ]);

        // Debug the translation key and parameters
        $translationKey = 'Saving options have been calculated for :date';
        // Log::debug('Translation key and parameters', [
        //     'key' => $translationKey,
        //     'raw_date' => $purchaseDate->toDateString(),
        //     'formatted_date' => $purchaseDate->isoFormat('LL'),
        //     'localized_date' => $purchaseDate->locale(app()->getLocale())->isoFormat('LL'),
        // ]);

        /**
         * The frontend renders a card only for an option with an amount and more than one
         * payment; a single payment is skipped and, when every option is one, it shows the
         * "no saving plan" panel instead. Flashing success then would contradict that panel.
         */
        $hasSavingPlan = collect($calculations)->contains(
            fn ($option) => is_array($option) && ! empty($option['amount']) && ($option['frequency'] ?? 0) > 1
        );

        $flashMessage = __('Saving options have been calculated for :date', [
            'date' => $purchaseDate->locale(app()->getLocale())->isoFormat('LL'),
        ]);

        // Debug the resulting flash message
        // Log::debug('Flash message being set', [
        //     'message' => $flashMessage,
        //     'app_locale' => app()->getLocale(),
        //     'date_locale' => $purchaseDate->locale(),
        //     'session_id' => session()->getId(),
        //     'translation_exists' => trans()->has('Saving options have been calculated for :date'),
        // ]);

        if ($hasSavingPlan) {
            session()->flash('success', $flashMessage);
        }

        // Log::debug('Session after flash', [
        //     'has_success_flash' => session()->has('success'),
        //     'success_flash_content' => session('success'),
        // ]);

        /**
         * The income share is added to the returned copy only, after the session put above:
         * the session copy is what the summary reads and what a saved draft persists, and no
         * derived value may be stored (#76, Decision 10). The finished label and value go
         * inside each successful weeks, months and years entry, because the JS iterates the
         * top-level keys as periods and a new sibling would render as a fifth period. Both
         * strings are display-ready so the card never looks a key up in the browser. The
         * days entry and any message-shaped entry are left untouched.
         *
         * A top-level income_share_missing sentence, present only when it has something to
         * say, names the periods whose card will render (an amount and more than one
         * payment) but has no matching income row. The JS skips that key when it iterates.
         */
        $response = $calculations;

        /**
         * Every card shows its first and final saving (#233). Like the income share they go
         * into the returned copy only: a stored date would be stale in a draft resumed
         * later, while the summary works them out again from the stored choice. The final
         * saving is walked with the summary's own arithmetic and the plan's real count, so
         * it is the summary's last row.
         */
        $firstSavings = [
            'days' => $defaultFirstSaving,
            'weeks' => $weeklyFirstSaving ?? $defaultFirstSaving,
            'two_weeks' => $weeklyFirstSaving ?? $defaultFirstSaving,
            'months' => $monthlyFirstSaving ?? $defaultFirstSaving,
            'years' => $defaultFirstSaving,
        ];

        foreach ($firstSavings as $period => $firstSaving) {
            if (! empty($response[$period]['amount'])) {
                $response[$period]['first_saving'] = $this->firstSavingPayload($firstSaving);
                $response[$period]['final_saving'] = $this->firstSavingPayload(ScheduleDateHelper::occurrence(
                    $firstSaving,
                    (int) $response[$period]['frequency'] - 1,
                    $period,
                    $period === 'months' ? $dayOfMonth : null
                ));
            }
        }

        if (auth()->check()) {
            $currency = $step1Data['price']->getCurrency()->getCurrencyCode();
            $missingPeriods = [];

            foreach (IncomePercentageService::PERIODS as $period) {
                if (! isset($calculations[$period]['amount']['amount'])) {
                    continue;
                }

                $percent = $this->incomePercentageService->shareFor(
                    auth()->user(),
                    $currency,
                    $period,
                    $calculations[$period]['amount']['amount']->getAmount()->toFloat()
                );

                $response[$period]['income_share'] = $percent === null
                    ? null
                    : [
                        'label' => $this->incomePercentageService->shareLabel($period),
                        'value' => $this->incomePercentageService->percentText($percent),
                    ];

                if ($percent === null && ($calculations[$period]['frequency'] ?? 0) > 1) {
                    $missingPeriods[] = $period;
                }
            }

            $missingWarning = $this->incomePercentageService->missingIncomePeriodsWarning($currency, $missingPeriods);

            if ($missingWarning !== null) {
                $response['income_share_missing'] = $missingWarning;
            }
        }

        return response()->json($response);
    }

    /**
     * A step 3 card's first or final saving date (#233): the raw date, and a short localized
     * form that names the weekday, since the weekday is what a weekly choice changes.
     *
     * @return array{date: string, formatted: string}
     */
    private function firstSavingPayload(Carbon $date): array
    {
        return [
            'date' => $date->toDateString(),
            'formatted' => $date->copy()->locale(app()->getLocale())->isoFormat(self::CARD_DATE_FORMAT),
        ];
    }

    /**
     * Store the selected frequency option.
     */
    public function storeSelectedFrequency(Request $request)
    {
        $request->validate([
            'frequency_type' => ['required', Rule::in(ScheduleDateHelper::PERIOD_TYPES)],
        ]);

        $step3Data = $request->session()->get('pick_date_step3');
        if (! $step3Data) {
            return response()->json(['error' => 'Missing calculation data'], 400);
        }

        // A period with no amount has no card to pick, so only a crafted request reaches this (#908)
        if (empty($step3Data['calculations'][$request->frequency_type]['amount'])) {
            return response()->json(['error' => 'No saving plan for this frequency'], 400);
        }

        // Update the step3 data with selected frequency
        $step3Data['selected_frequency'] = $request->frequency_type;
        $request->session()->put('pick_date_step3', $step3Data);

        // The schedule an earlier summary built may be for another card (#766)
        $request->session()->forget(['payment_schedule', self::FIRST_SAVING_IS_TODAY_SESSION_KEY, self::PLAN_REFRESHED_SESSION_KEY]);

        return response()->json(['success' => true]);
    }

    /**
     * Where a pick-date saver goes when the session no longer holds a plan they were shown
     * (#766). Step 3 recalculates whenever it is shown, which forgets the picked card and the
     * schedule the summary built, while a summary served from the browser's cache still
     * offers Create and Save as Draft. With no card picked the saver picks one on step 3;
     * with a card but no schedule the summary builds the plan again and shows it before
     * anything is saved. Null when the session holds a plan that can be saved.
     */
    public static function pickDatePlanRedirect(Request $request, bool $needsSchedule = true): ?RedirectResponse
    {
        if (empty($request->session()->get('pick_date_step3.selected_frequency'))) {
            return redirect(localizedRoute('localized.create-piggy-bank.pick-date.step-3'))
                ->with(self::PLAN_NOTICE_SESSION_KEY, self::choosePlanNotice($request));
        }

        if ($needsSchedule && ! $request->session()->has('payment_schedule')) {
            return redirect(localizedRoute('localized.create-piggy-bank.pick-date.show-summary'))
                ->with(self::PLAN_NOTICE_SESSION_KEY, __('Your plan changed. Check it and create again.'));
        }

        return null;
    }

    /**
     * The enter-amount twin of pickDatePlanRedirect() (#887): with no card picked the saver
     * picks one on step 3, and with a card but no schedule the summary builds the plan again
     * before anything is saved. Null when the session holds a plan that can be saved.
     */
    public static function enterAmountPlanRedirect(Request $request, bool $needsSchedule = true): ?RedirectResponse
    {
        if (empty($request->session()->get('enter_saving_amount_step3.selected_frequency'))) {
            return redirect(localizedRoute('localized.create-piggy-bank.enter-saving-amount.step-3'))
                ->with(self::PLAN_NOTICE_SESSION_KEY, self::choosePlanNotice($request));
        }

        if ($needsSchedule && ! $request->session()->has('payment_schedule')) {
            return redirect(localizedRoute('localized.create-piggy-bank.enter-saving-amount.show-summary'))
                ->with(self::PLAN_NOTICE_SESSION_KEY, __('Your plan changed. Check it and create again.'));
        }

        return null;
    }

    /**
     * Why step 3 asks for a card again: step 1 changed the numbers the plan was built on
     * (#887), or no card was picked since step 3 last recalculated (#766).
     */
    private static function choosePlanNotice(Request $request): string
    {
        return $request->session()->pull(self::PLAN_REFRESHED_SESSION_KEY)
            ? __('plan_refreshed_after_step1_notice')
            : __('Choose a saving plan to continue.');
    }

    /**
     * Whether step 1's amount, starting amount, currency or first saving date differs from
     * the step 1 the current plan was built on (#887). Name, link and details do not count,
     * because Create reads them from step 1 itself. A Money casts to its currency and
     * amount, so a currency change counts too.
     *
     * @param  array<string, mixed>  $previous
     */
    private function planInputsChanged(array $previous, Money $price, ?Money $startingAmount, ?string $startDate): bool
    {
        return (string) ($previous['price'] ?? '') !== (string) $price
            || (string) ($previous['starting_amount'] ?? '') !== (string) ($startingAmount ?? '')
            || ($previous['start_date'] ?? null) !== $startDate;
    }

    /**
     * Where a guest who left a scheduled summary to log in or sign up goes once they are
     * signed in (#565): back to that summary, to check the plan and create it. The marker is
     * consumed either way. Null when there is no marker or the session no longer holds the
     * plan, so the sign-in falls through to its usual landing page. Pick-date's summary
     * guards its own plan; enter-amount's indexes its step 3 without a check, hence the
     * selected_frequency test here.
     */
    public static function pendingScheduledSummaryRedirect(?string $language = null): ?RedirectResponse
    {
        $strategy = session()->pull(self::PENDING_SCHEDULED_SUMMARY_SESSION_KEY);

        if (! $strategy || $strategy !== session('chosen_strategy') || ! session()->has('pick_date_step1')) {
            return null;
        }

        if ($strategy === 'pick-date' && session()->has('pick_date_step3')) {
            return redirect(localizedRoute('localized.create-piggy-bank.pick-date.show-summary', [], $language));
        }

        if ($strategy === 'enter-saving-amount' && session('enter_saving_amount_step3.selected_frequency')) {
            return redirect(localizedRoute('localized.create-piggy-bank.enter-saving-amount.show-summary', [], $language));
        }

        return null;
    }

    public function calculateTargetDates(Request $request)
    {
        // Get step 1 data from session
        $step1Data = $request->session()->get('pick_date_step1');

        // A zero-decimal currency has no cents box, so the page sends "00"; anything else
        // would make Money::of() round and throw a 500.
        $currencyHasDecimals = CurrencyHelper::hasDecimalPlaces($step1Data['currency'] ?? null);

        // Validate the saving amount input
        $validated = $request->validate([
            'saving_amount_whole' => 'required|integer|min:10',
            'saving_amount_cents' => ['nullable', 'string', 'max:2', ...($currencyHasDecimals ? [] : ['regex:/^0{0,2}$/'])],
            ...self::SAVING_DAY_RULES,
        ]);

        if (! $step1Data || ! isset($step1Data['price'])) {
            return response()->json([
                'success' => false,
                'message' => 'Step 1 data not found in session',
            ], 400);
        }

        // Calculate maximum allowed amount
        $maxAmount = $step1Data['price'];
        if (isset($step1Data['starting_amount']) && ! $step1Data['starting_amount']->isZero()) {
            $maxAmount = $step1Data['price']->minus($step1Data['starting_amount']);
        }

        // Calculate target amount
        $targetAmount = $step1Data['price'];
        if (isset($step1Data['starting_amount']) && ! $step1Data['starting_amount']->isZero()) {
            $targetAmount = $step1Data['price']->minus($step1Data['starting_amount']);
        }

        // Convert saving amount to Money object
        $savingAmountCents = $validated['saving_amount_cents'] ?? '00';
        $savingAmountString = $validated['saving_amount_whole'].'.'.str_pad($savingAmountCents, 2, '0', STR_PAD_LEFT);
        $savingAmount = Money::of($savingAmountString, $targetAmount->getCurrency());

        // Validate that saving amount is less than maximum
        if ($savingAmount->isGreaterThanOrEqualTo($maxAmount)) {
            return response()->json([
                'success' => false,
                'message' => 'Saving amount must be less than the target amount.',
                'max_amount' => $maxAmount->formatToLocale(app()->getLocale()),
            ], 400);
        }

        // The plan ends on a smaller (or folded) last saving instead of overshooting the
        // target, so the total equals the target and nothing is extra (#1079)
        $split = InstalmentSplit::of($targetAmount, $savingAmount);
        $periodsNeeded = $split->count;

        // Every option shares one split, so the total and the last saving are the same on all four cards
        $totalAmount = $split->total();
        $extraSavings = $totalAmount->minus($targetAmount);

        /**
         * Present only when the last saving differs from the others. A draft saved before
         * #1079 has no such key, and its summary keeps the equal savings it showed.
         *
         * @var array{last_saving_amount?: array{amount: Money, formatted_value: string}} $lastSaving
         */
        $lastSaving = $split->isEven() ? [] : [
            'last_saving_amount' => [
                'amount' => $split->lastAmount,
                'formatted_value' => $split->lastAmount->formatToLocale(app()->getLocale()),
            ],
        ];

        // The browser timezone is kept before the start is worked out, because it decides a
        // guest's tomorrow (#750).
        $this->savingDayService->rememberBrowserTimezone($request->input('timezone'));

        // Calculate target dates using Carbon with locale. A first saving date from step 1
        // is the floor for every start (#887).
        $startDate = $this->savingDayService->firstSavingFloor($step1Data['start_date'] ?? null);

        // A chosen saving day moves only the weekly or monthly start, and the target date
        // with it; the amount and the count stay the same (#233). A two-week plan starts on
        // the weekly start (#1092).

        $dayOfMonth = $request->filled('day_of_month') ? (int) $request->input('day_of_month') : null;
        $weeklyStart = $request->filled('weekday')
            ? $this->savingDayService->firstSavingDate('weeks', (int) $request->input('weekday'), $startDate)
            : $startDate;
        $monthlyStart = $dayOfMonth
            ? $this->savingDayService->firstSavingDate('months', $dayOfMonth, $startDate)
            : $startDate;

        $options = [
            'days' => [
                'periods' => $periodsNeeded,
                'target_date_raw' => $startDate->copy()->addDays($periodsNeeded - 1)->toDateString(),
                'target_date' => $startDate->copy()->addDays($periodsNeeded - 1)->locale(app()->getLocale())->isoFormat(self::CARD_DATE_FORMAT),
                'saving_amount' => [
                    'amount' => $savingAmount,
                    'formatted_value' => $savingAmount->formatToLocale(app()->getLocale()),
                ],
                'total_amount' => [
                    'amount' => $totalAmount,
                    'formatted_value' => $totalAmount->formatToLocale(app()->getLocale()),
                ],
                'target_amount' => [
                    'amount' => $targetAmount,
                    'formatted_value' => $targetAmount->formatToLocale(app()->getLocale()),
                ],
                'extra_savings' => [
                    'amount' => $extraSavings,
                    'formatted_value' => $extraSavings->formatToLocale(app()->getLocale()),
                ],
                ...$lastSaving,
            ],
            'weeks' => [
                'periods' => $periodsNeeded,
                'target_date_raw' => $weeklyStart->copy()->addWeeks($periodsNeeded - 1)->toDateString(),
                'target_date' => $weeklyStart->copy()->addWeeks($periodsNeeded - 1)->locale(app()->getLocale())->isoFormat(self::CARD_DATE_FORMAT),
                'saving_amount' => [
                    'amount' => $savingAmount,
                    'formatted_value' => $savingAmount->formatToLocale(app()->getLocale()),
                ],
                'total_amount' => [
                    'amount' => $totalAmount,
                    'formatted_value' => $totalAmount->formatToLocale(app()->getLocale()),
                ],
                'target_amount' => [
                    'amount' => $targetAmount,
                    'formatted_value' => $targetAmount->formatToLocale(app()->getLocale()),
                ],
                'extra_savings' => [
                    'amount' => $extraSavings,
                    'formatted_value' => $extraSavings->formatToLocale(app()->getLocale()),
                ],
                ...$lastSaving,
            ],
            'two_weeks' => [
                'periods' => $periodsNeeded,
                'target_date_raw' => $weeklyStart->copy()->addWeeks(($periodsNeeded - 1) * 2)->toDateString(),
                'target_date' => $weeklyStart->copy()->addWeeks(($periodsNeeded - 1) * 2)->locale(app()->getLocale())->isoFormat(self::CARD_DATE_FORMAT),
                'saving_amount' => [
                    'amount' => $savingAmount,
                    'formatted_value' => $savingAmount->formatToLocale(app()->getLocale()),
                ],
                'total_amount' => [
                    'amount' => $totalAmount,
                    'formatted_value' => $totalAmount->formatToLocale(app()->getLocale()),
                ],
                'target_amount' => [
                    'amount' => $targetAmount,
                    'formatted_value' => $targetAmount->formatToLocale(app()->getLocale()),
                ],
                'extra_savings' => [
                    'amount' => $extraSavings,
                    'formatted_value' => $extraSavings->formatToLocale(app()->getLocale()),
                ],
                ...$lastSaving,
            ],
            'months' => [
                'periods' => $periodsNeeded,
                // Walked through ScheduleDateHelper so this quote matches the schedule
                // SavingScheduleService actually generates. A bare addMonths() overflows.
                'target_date_raw' => ScheduleDateHelper::occurrence($monthlyStart, (int) $periodsNeeded - 1, 'months', $dayOfMonth)->toDateString(),
                'target_date' => ScheduleDateHelper::occurrence($monthlyStart, (int) $periodsNeeded - 1, 'months', $dayOfMonth)->locale(app()->getLocale())->isoFormat(self::CARD_DATE_FORMAT),
                'saving_amount' => [
                    'amount' => $savingAmount,
                    'formatted_value' => $savingAmount->formatToLocale(app()->getLocale()),
                ],
                'total_amount' => [
                    'amount' => $totalAmount,
                    'formatted_value' => $totalAmount->formatToLocale(app()->getLocale()),
                ],
                'target_amount' => [
                    'amount' => $targetAmount,
                    'formatted_value' => $targetAmount->formatToLocale(app()->getLocale()),
                ],
                'extra_savings' => [
                    'amount' => $extraSavings,
                    'formatted_value' => $extraSavings->formatToLocale(app()->getLocale()),
                ],
                ...$lastSaving,
            ],
            'years' => [
                'periods' => $periodsNeeded,
                // Same clamping as months: a bare addYears() turns 29 February into 1 March.
                'target_date_raw' => ScheduleDateHelper::occurrence($startDate, (int) $periodsNeeded - 1, 'years')->toDateString(),
                'target_date' => ScheduleDateHelper::occurrence($startDate, (int) $periodsNeeded - 1, 'years')->locale(app()->getLocale())->isoFormat(self::CARD_DATE_FORMAT),
                'saving_amount' => [
                    'amount' => $savingAmount,
                    'formatted_value' => $savingAmount->formatToLocale(app()->getLocale()),
                ],
                'total_amount' => [
                    'amount' => $totalAmount,
                    'formatted_value' => $totalAmount->formatToLocale(app()->getLocale()),
                ],
                'target_amount' => [
                    'amount' => $targetAmount,
                    'formatted_value' => $targetAmount->formatToLocale(app()->getLocale()),
                ],
                'extra_savings' => [
                    'amount' => $extraSavings,
                    'formatted_value' => $extraSavings->formatToLocale(app()->getLocale()),
                ],
                ...$lastSaving,
            ],
        ];

        $request->session()->put(self::ENTER_AMOUNT_INPUT_SESSION_KEY, [
            'saving_amount_whole' => (string) $validated['saving_amount_whole'],
            'saving_amount_cents' => str_pad($savingAmountCents, 2, '0', STR_PAD_LEFT),
            'weekday' => $request->filled('weekday') ? (int) $request->input('weekday') : null,
            'day_of_month' => $dayOfMonth,
        ]);

        /**
         * The first saving per card travels beside options, like the income shares below:
         * options round-trips into the session and drafts, where a date would go stale.
         */
        $response = [
            'success' => true,
            'options' => $options,
            'first_savings' => [
                'days' => $this->firstSavingPayload($startDate),
                'weeks' => $this->firstSavingPayload($weeklyStart),
                'two_weeks' => $this->firstSavingPayload($weeklyStart),
                'months' => $this->firstSavingPayload($monthlyStart),
                'years' => $this->firstSavingPayload($startDate),
            ],
        ];

        /**
         * The income share travels beside options, never inside it: everything under
         * options round-trips through the hidden target_dates field, the session and
         * piggy_bank_drafts.step3_data, and no derived value may be stored (#76, Decision
         * 10). The four options share one amount, so there is one share per period. The
         * missing-income hint names every period with no matching row, since every card
         * renders on this screen.
         */
        if (auth()->check()) {
            $currency = $targetAmount->getCurrency()->getCurrencyCode();
            $amount = $savingAmount->getAmount()->toFloat();
            $incomeShares = [];
            $missingPeriods = [];

            foreach (IncomePercentageService::PERIODS as $period) {
                $percent = $this->incomePercentageService->shareFor(auth()->user(), $currency, $period, $amount);

                $incomeShares[$period] = $percent === null
                    ? null
                    : [
                        'label' => $this->incomePercentageService->shareLabel($period),
                        'value' => $this->incomePercentageService->percentText($percent),
                    ];

                if ($percent === null) {
                    $missingPeriods[] = $period;
                }
            }

            $response['income_shares'] = $incomeShares;

            $missingWarning = $this->incomePercentageService->missingIncomePeriodsWarning($currency, $missingPeriods);

            if ($missingWarning !== null) {
                $response['income_share_missing'] = $missingWarning;
            }
        }

        return response()->json($response);
    }

    public function showSummary(Request $request)
    {
        // Add detailed logging at the start
        //        Log::info('ShowSummary Method - Session Debug', [
        //            'full_session_data' => $request->session()->all(),
        //            'pick_date_step3' => $request->session()->get('pick_date_step3')
        //        ]);

        // Get all relevant session data - keeping this part unchanged
        $summary = [
            'pick_date_step1' => $request->session()->get('pick_date_step1'),
            'pick_date_step2' => $request->session()->get('pick_date_step2'),
            'pick_date_step3' => $request->session()->get('pick_date_step3'),
        ];

        //        // Log the summary details with more context
        //        Log::info('ShowSummary Method - Date Details', [
        //            'step3_date_raw' => $summary['pick_date_step3']['date'] ?? 'Not Set',
        //            'step3_date_type' => gettype($summary['pick_date_step3']['date'] ?? null),
        //            'step3_date_class' => get_class($summary['pick_date_step3']['date'] ?? null)
        //        ]);

        //        $request->session()->put('debug_summary', $summary);
        //
        //        // Add this after the debug_summary line for testing
        //        $imageDebug = [
        //            'raw_preview_data' => $summary['pick_date_step1']['preview'] ?? 'no preview data exists',
        //            'session_dump' => [
        //                'pick_date_step1' => $request->session()->get('pick_date_step1'),
        //            ]
        //        ];
        //        $request->session()->put('image_debug', $imageDebug);

        //        dd(session()->get('image_debug'));

        // Handle POST request - keeping this part unchanged
        if ($request->isMethod('post')) {
            return redirect(localizedRoute('localized.create-piggy-bank.pick-date.show-summary'));
        }

        // The summary builds the schedule itself, so it needs only the picked card
        $planRedirect = self::pickDatePlanRedirect($request, needsSchedule: false);
        if ($planRedirect) {
            return $planRedirect;
        }

        // Get the necessary data for generating payment schedule
        $selectedFrequency = $summary['pick_date_step3']['selected_frequency'];
        $calculations = $summary['pick_date_step3']['calculations'][$selectedFrequency];

        // Generate payment schedule
        $scheduleService = new SavingScheduleService;

        [$chosenStart, $anchorDay] = $this->chosenScheduleStart($summary['pick_date_step3'], $selectedFrequency, $summary['pick_date_step1']['start_date'] ?? null);

        $paymentSchedule = $scheduleService->generateSchedule(
            $summary['pick_date_step3']['date'],
            $calculations['frequency'],
            $selectedFrequency,
            $calculations['amount'],
            $chosenStart,
            $anchorDay
        );

        $request->session()->put('payment_schedule', $paymentSchedule);
        $firstSavingIsToday = $this->rememberFirstSavingIsToday($request, $paymentSchedule);

        $targetDate = ($summary['pick_date_step3']['date'] instanceof Carbon)
            ? $summary['pick_date_step3']['date']->toDateString()
            : $summary['pick_date_step3']['date'];
        $targetDate = Carbon::createFromFormat('Y-m-d', $targetDate);

        $finalPaymentDate = Carbon::createFromFormat('Y-m-d', $paymentSchedule[count($paymentSchedule) - 1]['date']);
        //        $firstPaymentDate = Carbon::createFromFormat('Y-m-d', $paymentSchedule[0]['date']);

        //        // Store dates in session
        //        $request->session()->put('final_payment_date', $finalPaymentDate->toDateString());
        //        $request->session()->put('first_payment_date', $firstPaymentDate->toDateString());

        // Initialize variables for user messaging
        $dateMessage = null;

        // Compared as dates with the saver's today, so a final saving dated today is not past (#962)
        $today = $this->savingDayService->todayDate()->toDateString();
        if ($targetDate->toDateString() < $today || $finalPaymentDate->toDateString() < $today) {
            $savingCompletionDate = Carbon::tomorrow()->utc();
            $dateMessage = __('Due to a calculation error, we\'ve adjusted your saving plan to start from tomorrow.');
        } else {
            if ($finalPaymentDate->equalTo($targetDate)) {
                $savingCompletionDate = $finalPaymentDate;
            } elseif ($finalPaymentDate->lt($targetDate)) {
                $savingCompletionDate = $finalPaymentDate;
                // Convert to local timezone for display
                $localizedDate = $finalPaymentDate
                    ->copy()
                    ->setTimezone(config('app.timezone'))
                    ->locale(App::getLocale());

                $dateMessage = __('Good news! You will reach your saving goal earlier than planned, on :date', [
                    'date' => $localizedDate->isoFormat('LL'),
                ]);
            } else {
                $savingCompletionDate = $finalPaymentDate;
                // Convert to local timezone for display
                $localizedDate = $finalPaymentDate
                    ->copy()
                    ->setTimezone(config('app.timezone'))
                    ->locale(App::getLocale());

                $dateMessage = __('Note: Your saving plan will complete on :date', [
                    'date' => $localizedDate->isoFormat('LL'),
                ]);
            }
        }

        // Check if user has reached the maximum number of active/paused piggy banks
        $activePiggyBanksCount = 0;
        $incomeShare = $this->emptyIncomeShare();
        if (auth()->check()) {
            $activePiggyBanksCount = PiggyBank::where('user_id', auth()->id())
                ->whereIn('status', ['active', 'paused'])
                ->count();

            $incomeShare = $this->incomeShareFor(
                $summary['pick_date_step1']['price']->getCurrency()->getCurrencyCode(),
                $selectedFrequency,
                $calculations['amount']['amount'] ?? null
            );
        }

        // Return view with all necessary data
        return view('create-piggy-bank.pick-date.summary', [
            'summary' => $summary,
            'paymentSchedule' => $paymentSchedule,
            'dateMessage' => $dateMessage,
            'firstSavingIsToday' => $firstSavingIsToday,
            'savingCompletionDate' => $savingCompletionDate->format('Y-m-d'),
            'activePiggyBanksCount' => $activePiggyBanksCount,
            'maxActivePiggyBanks' => PiggyBank::MAX_ACTIVE_PIGGY_BANKS,
            ...$incomeShare,
        ]);
    }

    /**
     * Store piggy bank data from session to database.
     *
     * @throws Exception
     */
    public function storePiggyBank(Request $request)
    {
        if (! $request->session()->has('pick_date_step3')) {
            return redirect(localizedRoute('localized.piggy-banks.index'))
                ->with('warning', __('You already created a piggy bank with this information. So, we sent you to your piggy banks list to prevent creating a duplicate one.'));
        }

        $this->forgetStaleSchedule($request);

        $planRedirect = self::pickDatePlanRedirect($request);
        if ($planRedirect) {
            return $planRedirect;
        }

        // Check if user has reached the maximum number of active/paused piggy banks
        $activePiggyBanksCount = PiggyBank::where('user_id', auth()->id())
            ->whereIn('status', ['active', 'paused'])
            ->count();

        if ($activePiggyBanksCount >= PiggyBank::MAX_ACTIVE_PIGGY_BANKS) {
            return back();
        }

        DB::beginTransaction();

        try {
            $step1Data = $request->session()->get('pick_date_step1');
            $step3Data = $request->session()->get('pick_date_step3');
            $selectedFrequency = $step3Data['selected_frequency'];
            $calculations = $step3Data['calculations'][$selectedFrequency];
            $paymentSchedule = $request->session()->get('payment_schedule');

            $piggyBank = new PiggyBank;
            $piggyBank->user_id = auth()->id();
            $piggyBank->name = $step1Data['name'];

            $piggyBank->price = $step1Data['price']->getAmount()->toFloat();
            $piggyBank->starting_amount = $step1Data['starting_amount']?->getAmount()->toFloat();

            // The original goal: starting amount plus the planned instalments. The planned total
            // itself is no longer stored; the live plan is the scheduled_savings rows (#470).
            $plannedInstalmentTotal = $calculations['total_savings']['amount']->getAmount()->toFloat();
            $piggyBank->final_total = ($piggyBank->starting_amount ?? 0) + $plannedInstalmentTotal;

            // Basic fields remain the same
            $piggyBank->link = $step1Data['link'];
            $piggyBank->details = $step1Data['details'];
            $piggyBank->chosen_strategy = $request->session()->get('chosen_strategy');
            $piggyBank->selected_frequency = $selectedFrequency;
            $piggyBank->currency = $step1Data['currency'];
            $this->applyChosenSavingDay($piggyBank, $step3Data, $selectedFrequency);

            // Preview data remains the same
            $preview = $step1Data['preview'] ?? [];
            $piggyBank->preview_title = $preview['title'] ?? null;
            $piggyBank->preview_description = $preview['description'] ?? null;
            $piggyBank->preview_image = $preview['image'] ?? 'images/default_piggy_bank.png';
            $piggyBank->preview_url = $preview['url'] ?? null;

            $piggyBank->save();

            // Insert starting amount as a transaction if present and > 0
            if ($piggyBank->starting_amount && $piggyBank->starting_amount > 0) {
                $piggyBank->transactions()->create([
                    'user_id' => $piggyBank->user_id,
                    'type' => 'starting_amount',
                    'amount' => $piggyBank->starting_amount,
                    'note' => 'Initial deposit at creation',
                ]);
            }

            // A saving dated the saver's today gets no reminder (#962). forgetStaleSchedule()
            // made sure the summary told the saver so.
            $today = $this->savingDayService->todayDate()->toDateString();

            // Update scheduled savings to use the same approach
            foreach ($paymentSchedule as $payment) {
                $scheduledSaving = new ScheduledSaving;
                $scheduledSaving->piggy_bank_id = $piggyBank->id;
                $scheduledSaving->saving_number = $payment['payment_number'];
                $scheduledSaving->amount = $payment['amount']->getAmount()->toFloat();
                $scheduledSaving->saving_date = $payment['date'];
                $scheduledSaving->skip_reminder = $payment['date'] === $today;
                $scheduledSaving->save();
            }

            app(PiggyBankEventService::class)->recordCreation($piggyBank);

            DB::commit();

            $request->session()->forget([
                'pick_date_step1',
                'pick_date_step3',
                'chosen_strategy',
                'payment_schedule',
                self::FIRST_SAVING_IS_TODAY_SESSION_KEY,
                'final_payment_date',
            ]);

            // First store it in regular session
            $request->session()->put('newPiggyBankId', $piggyBank->id);

            // Log for debugging
            //            Log::info('Redirecting after piggy bank creation:', [
            //                'piggy_bank_id' => $piggyBank->id,
            //                'session_data' => session()->all()
            //            ]);

            return redirect(localizedRoute('localized.piggy-banks.index', ['from_creation' => true]))
                ->with('newPiggyBankId', $piggyBank->id)
                ->with('newPiggyBankCreatedTime', time())
                ->with('success', __('piggy_bank_created_success'))
                ->with('success_duration', 10000); // 10 seconds instead of default 5

        } catch (Exception $e) {
            DB::rollBack();
            // Log::error('Error saving piggy bank:', [
            //     'error' => $e->getMessage(),
            //     'trace' => $e->getTraceAsString(),
            // ]);
            throw $e;
        }
    }

    public function showEnterSavingAmountSummary(Request $request)
    {
        // Get all relevant session data for enter saving amount strategy
        $summary = [
            'pick_date_step1' => $request->session()->get('pick_date_step1'),
            'enter_saving_amount_step3' => $request->session()->get('enter_saving_amount_step3'),
        ];

        // Handle POST request
        if ($request->isMethod('post')) {
            return redirect(localizedRoute('localized.create-piggy-bank.enter-saving-amount.show-summary'));
        }

        // The summary builds the schedule itself, so it needs only the picked card
        $planRedirect = self::enterAmountPlanRedirect($request, needsSchedule: false);
        if ($planRedirect) {
            return $planRedirect;
        }

        // Get the necessary data for generating payment schedule
        $selectedFrequency = $summary['enter_saving_amount_step3']['selected_frequency'];
        $targetDateData = $summary['enter_saving_amount_step3']['target_dates'][$selectedFrequency];

        // Generate payment schedule
        $scheduleService = new SavingScheduleService;

        [$chosenStart, $anchorDay] = $this->chosenScheduleStart($summary['enter_saving_amount_step3'], $selectedFrequency, $summary['pick_date_step1']['start_date'] ?? null);

        // A plan ending on a smaller last saving carries its amount (#1079): a Money after a
        // draft round trip, an {amount, currency} array straight from step 3. A draft saved
        // before #1079 has none and keeps its equal savings.
        $lastSavingData = $targetDateData['last_saving_amount']['amount'] ?? null;
        $lastSavingAmount = is_array($lastSavingData)
            ? CurrencyHelper::money((string) $lastSavingData['amount'], $lastSavingData['currency'])
            : $lastSavingData;

        $paymentSchedule = $scheduleService->generateSchedule(
            $targetDateData['target_date'],
            $targetDateData['periods'],
            $selectedFrequency,
            ['amount' => $summary['enter_saving_amount_step3']['saving_amount']],
            $chosenStart,
            $anchorDay,
            $lastSavingAmount
        );

        $request->session()->put('payment_schedule', $paymentSchedule);
        $firstSavingIsToday = $this->rememberFirstSavingIsToday($request, $paymentSchedule);

        $targetDate = $targetDateData['target_date_raw'];
        $targetDate = Carbon::createFromFormat('Y-m-d', $targetDate);

        $finalPaymentDate = Carbon::createFromFormat('Y-m-d', $paymentSchedule[count($paymentSchedule) - 1]['date']);

        // Initialize variables for user messaging
        $dateMessage = null;

        // Compared as dates with the saver's today, so a final saving dated today is not past (#962)
        $today = $this->savingDayService->todayDate()->toDateString();
        if ($targetDate->toDateString() < $today || $finalPaymentDate->toDateString() < $today) {
            $savingCompletionDate = Carbon::tomorrow()->utc();
            $dateMessage = __('Due to a calculation error, we\'ve adjusted your saving plan to start from tomorrow.');
        } else {
            if ($finalPaymentDate->equalTo($targetDate)) {
                $savingCompletionDate = $finalPaymentDate;
            } elseif ($finalPaymentDate->lt($targetDate)) {
                $savingCompletionDate = $finalPaymentDate;
                // Convert to local timezone for display
                $localizedDate = $finalPaymentDate
                    ->copy()
                    ->setTimezone(config('app.timezone'))
                    ->locale(App::getLocale());

                $dateMessage = __('Good news! You will reach your saving goal earlier than planned, on :date', [
                    'date' => $localizedDate->isoFormat('LL'),
                ]);
            } else {
                $savingCompletionDate = $finalPaymentDate;
                // Convert to local timezone for display
                $localizedDate = $finalPaymentDate
                    ->copy()
                    ->setTimezone(config('app.timezone'))
                    ->locale(App::getLocale());

                $dateMessage = __('Note: Your saving plan will complete on :date', [
                    'date' => $localizedDate->isoFormat('LL'),
                ]);
            }
        }

        // Check if user has reached the maximum number of active/paused piggy banks
        $activePiggyBanksCount = 0;
        $incomeShare = $this->emptyIncomeShare();
        if (auth()->check()) {
            $activePiggyBanksCount = PiggyBank::where('user_id', auth()->id())
                ->whereIn('status', ['active', 'paused'])
                ->count();

            $incomeShare = $this->incomeShareFor(
                $summary['pick_date_step1']['price']->getCurrency()->getCurrencyCode(),
                $selectedFrequency,
                $summary['enter_saving_amount_step3']['saving_amount'] ?? null
            );
        }

        // Calculate planned final total
        $startingAmount = $summary['pick_date_step1']['starting_amount'] ?? null;
        $totalSavingsData = $summary['enter_saving_amount_step3']['target_dates'][$selectedFrequency]['total_amount']['amount'] ?? null;
        $totalSavingsAmount = null;

        // Handle both Money object and array formats
        if ($totalSavingsData instanceof Money) {
            $totalSavingsAmount = $totalSavingsData;
        } elseif ($totalSavingsData && is_array($totalSavingsData)) {
            $totalSavingsAmount = CurrencyHelper::money((string) $totalSavingsData['amount'], $totalSavingsData['currency']);
        }

        $plannedFinalTotal = null;
        if ($startingAmount && $totalSavingsAmount) {
            $plannedFinalTotal = $startingAmount->plus($totalSavingsAmount);
        } elseif ($startingAmount) {
            $plannedFinalTotal = $startingAmount;
        } elseif ($totalSavingsAmount) {
            $plannedFinalTotal = $totalSavingsAmount;
        }

        // Calculate extra savings (difference between total periodic savings and target amount)
        $extraSavings = null;
        if ($totalSavingsAmount) {
            $targetAmountForCalculation = $summary['pick_date_step1']['starting_amount']
                ? $summary['pick_date_step1']['price']->minus($summary['pick_date_step1']['starting_amount'])
                : $summary['pick_date_step1']['price'];

            $extraSavings = $totalSavingsAmount->minus($targetAmountForCalculation);
        }

        // Return view with all necessary data
        return view('create-piggy-bank.enter-saving-amount.summary', [
            'summary' => $summary,
            'paymentSchedule' => $paymentSchedule,
            'dateMessage' => $dateMessage,
            'firstSavingIsToday' => $firstSavingIsToday,
            'savingCompletionDate' => $savingCompletionDate->format('Y-m-d'),
            'activePiggyBanksCount' => $activePiggyBanksCount,
            'maxActivePiggyBanks' => PiggyBank::MAX_ACTIVE_PIGGY_BANKS,
            'plannedFinalTotal' => $plannedFinalTotal,
            'extraSavings' => $extraSavings,
            ...$incomeShare,
        ]);
    }

    /**
     * Where a new schedule starts, and the day of the month it returns to, for the saving
     * day stored with the step 3 data (#233).
     *
     * Worked out from the saver's today each time a summary is shown, so the created
     * schedule matches what step 3 showed and a draft resumed later still starts on the
     * chosen day. When no day was chosen for the selected frequency the start is the saver's
     * tomorrow and the anchor day is null (#750). A first saving date from step 1 is the
     * floor under both (#887).
     *
     * @param  array<string, mixed>  $step3Data
     * @return array{0: Carbon, 1: ?int}
     */
    private function chosenScheduleStart(array $step3Data, string $selectedFrequency, ?string $startDate = null): array
    {
        $floor = $this->savingDayService->firstSavingFloor($startDate);

        // A first saving date that has passed, in a draft resumed later, becomes the saver's
        // today; the summary says so in its plan notice (#887, #962).
        if ($startDate && $floor->toDateString() !== $startDate) {
            session()->now(self::PLAN_NOTICE_SESSION_KEY, __('first_saving_date_passed_notice'));
        }

        if (in_array($selectedFrequency, ['weeks', 'two_weeks'], true) && ! empty($step3Data['weekday'])) {
            return [$this->savingDayService->firstSavingDate('weeks', (int) $step3Data['weekday'], $floor), null];
        }

        if ($selectedFrequency === 'months' && ! empty($step3Data['day_of_month'])) {
            $dayOfMonth = (int) $step3Data['day_of_month'];

            return [$this->savingDayService->firstSavingDate('months', $dayOfMonth, $floor), $dayOfMonth];
        }

        return [$floor, null];
    }

    /**
     * Forget a built schedule that the saver's today has moved past since the summary built
     * it (#962): its first saving is now in the past, or is today although the summary did
     * not say it gets no reminder (a Tomorrow plan built before midnight and created after).
     * The plan redirect then sends the saver back to the summary, which builds it again.
     */
    private function forgetStaleSchedule(Request $request): void
    {
        $firstDate = $request->session()->get('payment_schedule.0.date');

        if ($firstDate === null) {
            return;
        }

        $today = $this->savingDayService->todayDate()->toDateString();
        $announcedToday = $request->session()->get(self::FIRST_SAVING_IS_TODAY_SESSION_KEY) === true;

        if ($firstDate < $today || ($firstDate === $today && ! $announcedToday)) {
            $request->session()->forget(['payment_schedule', self::FIRST_SAVING_IS_TODAY_SESSION_KEY]);
        }
    }

    /**
     * Whether the built schedule's first saving falls on the saver's today, kept beside
     * payment_schedule for Create (#962).
     *
     * @param  array<int, array{date: string}>  $paymentSchedule
     */
    private function rememberFirstSavingIsToday(Request $request, array $paymentSchedule): bool
    {
        $firstSavingIsToday = ($paymentSchedule[0]['date'] ?? null) === $this->savingDayService->todayDate()->toDateString();
        $request->session()->put(self::FIRST_SAVING_IS_TODAY_SESSION_KEY, $firstSavingIsToday);

        return $firstSavingIsToday;
    }

    /**
     * The chosen saving day a new piggy bank keeps (#233), in the column that matches its
     * frequency, so #431's reminder-day panel opens on it. A piggy bank uses at most one
     * of the two columns.
     *
     * @param  array<string, mixed>  $step3Data
     */
    private function applyChosenSavingDay(PiggyBank $piggyBank, array $step3Data, string $selectedFrequency): void
    {
        $piggyBank->reminder_weekday = in_array($selectedFrequency, ['weeks', 'two_weeks'], true) ? ($step3Data['weekday'] ?? null) : null;
        $piggyBank->reminder_day_of_month = $selectedFrequency === 'months' ? ($step3Data['day_of_month'] ?? null) : null;
    }

    /**
     * The three income-share view variables for a summary page, all null (#76).
     *
     * @return array{incomeShareLabel: null, incomeShareText: null, incomeShareWarning: null}
     */
    private function emptyIncomeShare(): array
    {
        return ['incomeShareLabel' => null, 'incomeShareText' => null, 'incomeShareWarning' => null];
    }

    /**
     * The income-share view variables for the signed-in user on a summary page: the label
     * and the percent text when an income row matches the piggy bank currency and the
     * chosen frequency, the warning naming the missing period and currency when none does,
     * and nothing at all for a daily frequency or when there is no periodic amount to
     * compare. Computed on every render from the live income row (Decision 10).
     *
     * @return array{incomeShareLabel: ?string, incomeShareText: ?string, incomeShareWarning: ?string}
     */
    private function incomeShareFor(string $currency, string $period, mixed $periodicAmount): array
    {
        $share = $this->emptyIncomeShare();

        if (! $periodicAmount instanceof Money || ! in_array($period, IncomePercentageService::PERIODS, true)) {
            return $share;
        }

        $percent = $this->incomePercentageService->shareFor(
            auth()->user(),
            $currency,
            $period,
            $periodicAmount->getAmount()->toFloat()
        );

        if ($percent === null) {
            $share['incomeShareWarning'] = $this->incomePercentageService->missingIncomeWarning($currency, $period);

            return $share;
        }

        $share['incomeShareLabel'] = $this->incomePercentageService->shareLabel($period);
        $share['incomeShareText'] = $this->incomePercentageService->percentText($percent);

        return $share;
    }

    public function storeEnterSavingAmountPiggyBank(Request $request)
    {
        // Creating forgets step 1 too, so only a missing step 1 means this plan was created
        if (! $request->session()->has('pick_date_step1')) {
            return redirect(localizedRoute('localized.piggy-banks.index'))
                ->with('warning', __('You already created a piggy bank with this information. So, we sent you to your piggy banks list to prevent creating a duplicate one.'));
        }

        $this->forgetStaleSchedule($request);

        $planRedirect = self::enterAmountPlanRedirect($request);
        if ($planRedirect) {
            return $planRedirect;
        }

        // Check if user has reached the maximum number of active/paused piggy banks
        $activePiggyBanksCount = PiggyBank::where('user_id', auth()->id())
            ->whereIn('status', ['active', 'paused'])
            ->count();

        if ($activePiggyBanksCount >= PiggyBank::MAX_ACTIVE_PIGGY_BANKS) {
            return back();
        }

        DB::beginTransaction();

        try {
            $step1Data = $request->session()->get('pick_date_step1');
            $step3Data = $request->session()->get('enter_saving_amount_step3');
            $selectedFrequency = $step3Data['selected_frequency'];
            $targetDateData = $step3Data['target_dates'][$selectedFrequency];

            $paymentSchedule = $request->session()->get('payment_schedule');

            $piggyBank = new PiggyBank;
            $piggyBank->user_id = auth()->id();
            $piggyBank->name = $step1Data['name'];

            $piggyBank->price = $step1Data['price']->getAmount()->toFloat();
            $piggyBank->starting_amount = $step1Data['starting_amount']?->getAmount()->toFloat();

            // Reconstruct Money objects from serialized arrays (or use existing Money objects from resumed drafts)
            $totalAmountData = $targetDateData['total_amount']['amount'];
            if ($totalAmountData instanceof Money) {
                $totalAmountMoney = $totalAmountData;
            } else {
                $totalAmountMoney = CurrencyHelper::money((string) $totalAmountData['amount'], $totalAmountData['currency']);
            }

            // The original goal: starting amount plus the planned instalments. The planned total
            // itself is no longer stored; the live plan is the scheduled_savings rows (#470).
            $plannedInstalmentTotal = $totalAmountMoney->getAmount()->toFloat();
            $piggyBank->final_total = ($piggyBank->starting_amount ?? 0) + $plannedInstalmentTotal;

            // Basic fields remain the same
            $piggyBank->link = $step1Data['link'];
            $piggyBank->details = $step1Data['details'];
            $piggyBank->chosen_strategy = $request->session()->get('chosen_strategy');
            $piggyBank->selected_frequency = $selectedFrequency;
            $piggyBank->currency = $step1Data['currency'];
            $this->applyChosenSavingDay($piggyBank, $step3Data, $selectedFrequency);

            // Preview data remains the same
            $preview = $step1Data['preview'] ?? [];
            $piggyBank->preview_title = $preview['title'] ?? null;
            $piggyBank->preview_description = $preview['description'] ?? null;
            $piggyBank->preview_image = $preview['image'] ?? 'images/default_piggy_bank.png';
            $piggyBank->preview_url = $preview['url'] ?? null;

            $piggyBank->save();

            // Insert starting amount as a transaction if present and > 0
            if ($piggyBank->starting_amount && $piggyBank->starting_amount > 0) {
                $piggyBank->transactions()->create([
                    'user_id' => $piggyBank->user_id,
                    'type' => 'starting_amount',
                    'amount' => $piggyBank->starting_amount,
                    'note' => 'Initial deposit at creation',
                ]);
            }

            // A saving dated the saver's today gets no reminder (#962). forgetStaleSchedule()
            // made sure the summary told the saver so.
            $today = $this->savingDayService->todayDate()->toDateString();

            // Update scheduled savings to use the same approach
            foreach ($paymentSchedule as $payment) {
                $scheduledSaving = new ScheduledSaving;
                $scheduledSaving->piggy_bank_id = $piggyBank->id;
                $scheduledSaving->saving_number = $payment['payment_number'];
                $scheduledSaving->amount = $payment['amount']->getAmount()->toFloat();
                $scheduledSaving->saving_date = $payment['date'];
                $scheduledSaving->skip_reminder = $payment['date'] === $today;
                $scheduledSaving->save();
            }

            app(PiggyBankEventService::class)->recordCreation($piggyBank);

            DB::commit();

            $request->session()->forget([
                'pick_date_step1',
                'enter_saving_amount_step3',
                self::ENTER_AMOUNT_INPUT_SESSION_KEY,
                'chosen_strategy',
                'payment_schedule',
                self::FIRST_SAVING_IS_TODAY_SESSION_KEY,
            ]);

            // First store it in regular session
            $request->session()->put('newPiggyBankId', $piggyBank->id);

            return redirect(localizedRoute('localized.piggy-banks.index', ['from_creation' => true]))
                ->with('newPiggyBankId', $piggyBank->id)
                ->with('newPiggyBankCreatedTime', time())
                ->with('success', __('piggy_bank_created_success'))
                ->with('success_duration', 10000); // 10 seconds instead of default 5

        } catch (Exception $e) {
            DB::rollBack();
            throw $e;
        }
    }

    public function processEnterSavingAmountStep3(Request $request)
    {
        // Get step1 data to access currency
        $step1Data = $request->session()->get('pick_date_step1');
        if (! $step1Data) {
            return redirect(localizedRoute('localized.create-piggy-bank.step-1'));
        }

        // The form sends whole + '.' + cents, so a zero-decimal currency arrives as "100.00".
        // Anything Money::of() would have to round must be refused here, or it throws a 500.
        $currencyHasDecimals = CurrencyHelper::hasDecimalPlaces($step1Data['currency']);

        $request->validate([
            'selected_frequency' => ['required', Rule::in(ScheduleDateHelper::PERIOD_TYPES)],
            'saving_amount' => [
                'required',
                'numeric',
                'min:'.($currencyHasDecimals ? '0.01' : '1'),
                'regex:'.($currencyHasDecimals ? '/^\d{1,10}(\.\d{1,2})?$/' : '/^\d{1,10}(\.0{1,2})?$/'),
            ],
            'target_dates' => 'required|json',
            'weekday' => self::SAVING_DAY_RULES['weekday'],
            'day_of_month' => self::SAVING_DAY_RULES['day_of_month'],
        ]);

        // Get the saving amount from the request (should be sent via JavaScript)
        $savingAmount = $request->input('saving_amount');
        if (! $savingAmount) {
            return back()->withErrors(['saving_amount' => __('Please enter a saving amount.')]);
        }

        // Convert saving amount to Money object
        $savingAmountMoney = CurrencyHelper::money($savingAmount, $step1Data['currency']);

        // Get target dates that were calculated (should be available from the previous calculation)
        $targetDates = $request->input('target_dates');
        if (! $targetDates) {
            return back()->withErrors(['target_dates' => __('Target dates calculation is missing.')]);
        }

        // Store step 3 data in session. The chosen day is stored, never a date derived from
        // it, so a draft resumed on a later day still starts on the chosen day (#233).
        $request->session()->put('enter_saving_amount_step3', [
            'saving_amount' => $savingAmountMoney,
            'selected_frequency' => $request->input('selected_frequency'),
            'target_dates' => json_decode($targetDates, true),
            'weekday' => $request->filled('weekday') ? (int) $request->input('weekday') : null,
            'day_of_month' => $request->filled('day_of_month') ? (int) $request->input('day_of_month') : null,
        ]);
        $request->session()->forget(self::PLAN_REFRESHED_SESSION_KEY);

        // Redirect to summary page
        return redirect(localizedRoute('localized.create-piggy-bank.enter-saving-amount.show-summary'));
    }

    /**
     * Handle cancellation from any step of the piggy bank creation process.
     * This method needs to clear both common step data and strategy-specific data.
     */
    public function cancelCreation(Request $request)
    {
        try {
            // Clear common step data
            $request->session()->forget('pick_date_step1');

            // Clear strategy and type selection
            $request->session()->forget('chosen_strategy');
            $request->session()->forget('piggy_bank_type');

            // Clear strategy-specific data
            $request->session()->forget(['pick_date_step3', 'enter_saving_amount_step3', self::ENTER_AMOUNT_INPUT_SESSION_KEY, self::PLAN_REFRESHED_SESSION_KEY]);

            // Check if user is authenticated
            if (auth()->check()) {
                // If authenticated, redirect to index page
                return redirect(localizedRoute('localized.piggy-banks.index'))
                    ->with('warning', __('You cancelled creating your piggy bank.'));
            } else {
                // If not authenticated, redirect to welcome page
                return redirect(route('localized.welcome', ['locale' => app()->getLocale()]))
                    ->with('warning', __('You cancelled creating your piggy bank.'));
            }

        } catch (Exception $e) {
            // Log::error('Error during piggy bank creation cancellation:', [
            //     'error' => $e->getMessage(),
            // ]);

            return redirect()
                ->back()
                ->with('error', __('There was an error cancelling the process. Please try again.'));
        }
    }
}
