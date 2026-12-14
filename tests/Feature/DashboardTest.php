<?php

use App\Helpers\CurrencyHelper;
use App\Helpers\MoneyFormatHelper;
use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\ScheduledSaving;
use App\Models\User;
use App\Services\DashboardStatsService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

use function Pest\Laravel\actingAs;

/**
 * Helper names are prefixed because Pest loads every test file into one global scope.
 */
function dashboardPiggyBank(User $owner, string $currency, float $goal, array $overrides = []): PiggyBank
{
    return PiggyBank::factory()->create(array_merge([
        'user_id' => $owner->id,
        'type' => 'scheduled',
        'status' => 'active',
        'currency' => $currency,
        // The goal columns are explicit because the factory randomises them and the goal
        // card derives "left" as goal minus saved.
        'starting_amount' => 0,
        'final_total' => $goal,
        'uptodate_final_total' => null,
    ], $overrides));
}

/**
 * A classic piggy bank with a switched-on weekly reminder (#680). The rule is dated well
 * back, so occurrencesBetween() does not clip the dates a test reasons about.
 */
function dashboardClassicReminder(User $owner, int $weekday, array $overrides = []): PiggyBank
{
    return dashboardPiggyBank($owner, 'EUR', 0, array_merge([
        'type' => 'classic',
        'classic_reminder_enabled' => true,
        'classic_reminder_amount' => 25.00,
        'classic_reminder_frequency' => 'weeks',
        'reminder_weekday' => $weekday,
        'reminder_day_of_month' => null,
        'classic_reminder_changed_at' => '2026-06-01 00:00:00',
    ], $overrides));
}

function dashboardTransaction(PiggyBank $piggyBank, string $type, string $createdAt, float $amount = 100.00): PiggyBankTransaction
{
    // user_id must be set explicitly: the factory defaults it to a fresh User::factory(),
    // which would attach the row to someone who does not own the piggy bank.
    return PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $piggyBank->user_id,
        'type' => $type,
        'amount' => $amount,
        'created_at' => $createdAt,
        'updated_at' => $createdAt,
    ]);
}

function dashboardSaving(PiggyBank $piggyBank, string $date, array $overrides = []): ScheduledSaving
{
    static $number = 0;

    return ScheduledSaving::factory()->create(array_merge([
        'piggy_bank_id' => $piggyBank->id,
        'saving_number' => ++$number,
        'saving_date' => $date,
        'status' => 'pending',
        'amount' => 150.00,
        'archived' => false,
    ], $overrides));
}

beforeEach(function () {
    app()->setLocale('en');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('renders the dashboard for a signed in user', function () {
    $user = User::factory()->create();
    dashboardPiggyBank($user, 'EUR', 1200.00);

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(__('dashboard_goals_title'));
});

it('shows a goal figure for each currency the user holds', function () {
    $user = User::factory()->create();
    dashboardPiggyBank($user, 'EUR', 1200.00);
    dashboardPiggyBank($user, 'GBP', 300.00);

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(MoneyFormatHelper::format(1200.00, 'EUR'), false)
        ->assertSee(MoneyFormatHelper::format(300.00, 'GBP'), false);
});

it('explains in a tooltip which piggy banks the goal figures count', function () {
    $user = User::factory()->create();
    dashboardPiggyBank($user, 'EUR', 1200.00);

    // The three conditions the copy has to describe are all in savingGoalsByCurrency():
    // status active, scheduled or a classic bank with a target (#594), and goal minus saved
    // still positive.
    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(__('dashboard_goals_tooltip'))
        ->assertSee('role="tooltip"', false);
});

it('rounds the saved percentage to a whole number', function () {
    $user = User::factory()->create();
    $piggyBank = dashboardPiggyBank($user, 'XOF', 150000);
    dashboardTransaction($piggyBank, 'scheduled_add', '2026-08-10 09:00:00', 62500);

    // 62500 / 150000 is 41.666..., which used to render as 41.7%.
    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(__('dashboard_goals_saved', [
            'amount' => MoneyFormatHelper::format(62500, 'XOF'),
            'percent' => 42,
        ]), false)
        ->assertDontSee('41.7', false);
});

it('never reports a goal as fully saved while money is still left', function () {
    $user = User::factory()->create();
    $piggyBank = dashboardPiggyBank($user, 'EUR', 10000.00);
    dashboardTransaction($piggyBank, 'scheduled_add', '2026-08-10 09:00:00', 9960.00);

    // 9960 / 10000 is 99.6, which rounds to 100 and would have read "100% saved" beside
    // "40.00 left". Every goal on this card still has something left, so 100 is never a
    // truthful reading here.
    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(__('dashboard_goals_saved', [
            'amount' => MoneyFormatHelper::format(9960.00, 'EUR'),
            'percent' => 99,
        ]), false)
        ->assertSee(__('dashboard_goals_left', [
            'amount' => MoneyFormatHelper::format(40.00, 'EUR'),
        ]), false)
        ->assertDontSee('(100%)', false);
});

it('says piggy bank in the singular when a currency holds only one', function () {
    $user = User::factory()->create();
    dashboardPiggyBank($user, 'EUR', 1200.00);
    dashboardPiggyBank($user, 'GBP', 300.00);
    dashboardPiggyBank($user, 'GBP', 400.00);

    $response = actingAs($user)->get('/en/dashboard')->assertSuccessful();

    $response->assertSee(__('dashboard_goals_count_one', ['count' => 1]))
        ->assertSee(__('dashboard_goals_count_many', ['count' => 2]))
        ->assertDontSee('1 piggy banks', false);
});

it('leads the goal card with the total and labels both sides of the bar', function () {
    $user = User::factory()->create();
    $piggyBank = dashboardPiggyBank($user, 'EUR', 3500.00);
    dashboardTransaction($piggyBank, 'scheduled_add', '2026-08-10 09:00:00', 1050.00);

    $response = actingAs($user)->get('/en/dashboard')->assertSuccessful();

    // The bar's fill is the saved amount, so the headline has to be the whole it is a part
    // of. Leading with the amount left put a big number above a bar representing a smaller
    // one, and the percentage under the bar belonged to neither reading.
    $response->assertSee(__('dashboard_goals_title'))
        ->assertSee(MoneyFormatHelper::format(3500.00, 'EUR'), false)
        ->assertSee(__('dashboard_goals_saved', [
            'amount' => MoneyFormatHelper::format(1050.00, 'EUR'),
            'percent' => 30.0,
        ]), false)
        ->assertSee(__('dashboard_goals_left', [
            'amount' => MoneyFormatHelper::format(2450.00, 'EUR'),
        ]), false);
});

it('drops a piggy bank out of every goal figure at once when it meets its goal', function () {
    $user = User::factory()->create();

    $met = dashboardPiggyBank($user, 'EUR', 1000.00);
    dashboardTransaction($met, 'scheduled_add', '2026-08-10 09:00:00', 1000.00);

    $inProgress = dashboardPiggyBank($user, 'EUR', 2000.00);
    dashboardTransaction($inProgress, 'scheduled_add', '2026-08-10 09:00:00', 500.00);

    $response = actingAs($user)->get('/en/dashboard')->assertSuccessful();

    // The two methods this card used to call disagreed about this piggy bank: one counted
    // it in the percentage, the other left it out of the amount. Now goal, saved and left
    // describe the same set, so they add up: 500 + 1500 = 2000.
    $response->assertSee(MoneyFormatHelper::format(2000.00, 'EUR'), false)
        ->assertDontSee(MoneyFormatHelper::format(3000.00, 'EUR'), false)
        ->assertSee(__('dashboard_goals_saved', [
            'amount' => MoneyFormatHelper::format(500.00, 'EUR'),
            'percent' => 25.0,
        ]), false)
        ->assertSee(__('dashboard_goals_left', [
            'amount' => MoneyFormatHelper::format(1500.00, 'EUR'),
        ]), false);
});

it('shows a user who owns no piggy banks a first run state instead of an empty layout', function () {
    $user = User::factory()->create();

    $response = actingAs($user)->get('/en/dashboard')->assertSuccessful();

    $response->assertSee(__('dashboard.empty_state.title'))
        ->assertSee(__('dashboard.empty_state.message'))
        ->assertSee(__('dashboard.empty_state.button_text'))
        ->assertSee(localizedRoute('localized.create-piggy-bank.choose-type'), false)
        // None of the populated layout should render, not even the card that would sit
        // there saying nothing.
        ->assertDontSee(__('dashboard_goals_title'))
        ->assertDontSee('No active piggy banks with a saving schedule')
        ->assertDontSee(__('dashboard_attention_heading'))
        ->assertDontSee(__('dashboard_money_heading'))
        ->assertDontSee(__('dashboard_upcoming_heading'));
});

it('shows the populated layout once the user owns a piggy bank, even an empty one', function () {
    $user = User::factory()->create();
    dashboardPiggyBank($user, 'EUR', 0, ['type' => 'classic']);

    // Owning a piggy bank is the switch, not having money in it. A user who created one and
    // never funded it has a dashboard, it just has little on it yet.
    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(__('dashboard_goals_title'))
        ->assertSee('No active piggy banks with a saving schedule')
        ->assertDontSee(__('dashboard.empty_state.title'));
});

it('keeps the first run state for a user whose only piggy bank was cancelled', function () {
    $user = User::factory()->create();
    dashboardPiggyBank($user, 'EUR', 0, ['type' => 'classic', 'status' => 'cancelled']);

    // A cancelled piggy bank is still an owned piggy bank, and it may still hold money, so
    // this user is past first run.
    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertDontSee(__('dashboard.empty_state.title'))
        ->assertSee(__('dashboard_goals_title'));
});

it('no longer renders any of the placeholder block', function () {
    $user = User::factory()->create();

    $response = actingAs($user)->get('/en/dashboard')->assertSuccessful();

    // The badge, the overlay that dimmed the fake content, and a sample of the hardcoded
    // figures that sat behind it. Literal strings rather than __() calls: these keys were
    // removed from every locale along with the markup that used them.
    $response->assertDontSee('Coming Soon', false)
        ->assertDontSee('bg-white/40', false)
        ->assertDontSee('$1,250.00', false)
        ->assertDontSee('+15% from last month', false)
        ->assertDontSee('Monthly Target', false)
        ->assertDontSee('Savings Distribution', false)
        ->assertDontSee('Achievement Stats', false);
});

it('writes no user_dashboard_stats row when the dashboard is viewed', function () {
    $user = User::factory()->create();
    dashboardPiggyBank($user, 'EUR', 1200.00);

    actingAs($user)->get('/en/dashboard')->assertSuccessful();

    // The table is left in place for now and dropped in a follow-up. Nothing has ever
    // read it, so the only thing to prove is that the write is gone.
    expect(DB::table('user_dashboard_stats')->count())->toBe(0);
});

it('shows nothing schedule derived to a user who owns only classic piggy banks', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $piggyBank = dashboardPiggyBank($user, 'EUR', 0, [
        'type' => 'classic',
        'created_at' => '2026-08-10 09:00:00',
    ]);
    dashboardTransaction($piggyBank, 'manual_add', '2026-08-12 09:00:00', 300.00);

    // A classic piggy bank has no schedule, so nothing schedule-derived can apply to it.
    // This one is also recent and recently funded, so the attention section is empty too,
    // which leaves the money card as the whole dashboard.
    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(__('dashboard_money_heading'))
        ->assertSee(MoneyFormatHelper::format(300.00, 'EUR'), false)
        ->assertDontSee(__('dashboard_attention_heading'))
        ->assertDontSee(__('dashboard_past_due_title'))
        ->assertDontSee(__('dashboard_waiting_title'))
        ->assertDontSee(__('dashboard_upcoming_heading'));
});

it('groups past due savings into one row per piggy bank with a count and a total', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $piggyBank = dashboardPiggyBank($user, 'EUR', 1200.00);
    $piggyBank->update(['name' => 'Vacation Fund']);
    dashboardSaving($piggyBank, '2026-08-01');
    dashboardSaving($piggyBank, '2026-08-05');

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(__('dashboard_attention_heading'))
        ->assertSee(__('dashboard_past_due_title'))
        ->assertSee('Vacation Fund')
        ->assertSee(__('dashboard_past_due_count', ['count' => 2]))
        // Each date on this page means something different, so it is labelled where it
        // sits. Here the label is folded into the value: "since 01 August 2026".
        ->assertSee(__('dashboard_past_due_since', ['date' => '01 August 2026']))
        ->assertSee(MoneyFormatHelper::format(300.00, 'EUR'), false)
        ->assertSee(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]).'#schedule-container', false);
});

it('gives every affected piggy bank a row however many savings one of them has overdue', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    // A daily schedule left alone for three weeks. Listing savings rather than piggy banks
    // let a bank like this take every slot and hide the one below it behind a count that
    // never named it, which made the dashboard wrong rather than merely crowded.
    $busy = dashboardPiggyBank($user, 'EUR', 1200.00);
    $busy->update(['name' => 'Daily Saver']);
    foreach (range(1, 20) as $day) {
        dashboardSaving($busy, sprintf('2026-07-%02d', $day));
    }

    $quiet = dashboardPiggyBank($user, 'EUR', 1200.00);
    $quiet->update(['name' => 'Once Late']);
    dashboardSaving($quiet, '2026-08-01');

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee('Daily Saver')
        ->assertSee(__('dashboard_past_due_count', ['count' => 20]))
        ->assertSee('Once Late')
        ->assertSee(__('dashboard_past_due_count', ['count' => 1]));
});

it('hides the attention section entirely when all four cards are empty', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $piggyBank = dashboardPiggyBank($user, 'EUR', 1200.00);

    // A scheduled bank already under way: it has saved recently, so it is not quiet, and
    // its next saving is in the future, so it is neither past due nor waiting to begin.
    dashboardTransaction($piggyBank, 'scheduled_add', '2026-08-10 09:00:00');
    dashboardSaving($piggyBank, '2026-09-01');

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertDontSee(__('dashboard_attention_heading'))
        ->assertDontSee(__('dashboard_past_due_title'))
        ->assertDontSee(__('dashboard_gone_quiet_title'))
        ->assertDontSee(__('dashboard_not_started_title'))
        ->assertDontSee(__('dashboard_waiting_title'));
});

it('does not treat a saving due today as past due', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $piggyBank = dashboardPiggyBank($user, 'EUR', 1200.00);
    dashboardSaving($piggyBank, '2026-08-14');

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertDontSee(__('dashboard_past_due_title'));
});

it('decides the past due boundary in the users timezone, not UTC', function () {
    // 20:00 UTC on the 14th is already 08:00 on the 15th in Auckland, so a saving dated
    // the 14th is behind that user even though UTC still calls it today.
    Carbon::setTestNow('2026-08-14 20:00:00');

    $auckland = User::factory()->create(['timezone' => 'Pacific/Auckland']);
    $aucklandPiggyBank = dashboardPiggyBank($auckland, 'EUR', 1200.00);
    dashboardSaving($aucklandPiggyBank, '2026-08-14');

    $london = User::factory()->create(['timezone' => 'UTC']);
    $londonPiggyBank = dashboardPiggyBank($london, 'EUR', 1200.00);
    dashboardSaving($londonPiggyBank, '2026-08-14');

    actingAs($auckland)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(__('dashboard_past_due_title'));

    actingAs($london)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertDontSee(__('dashboard_past_due_title'));
});

it('excludes archived, saved, and other peoples savings', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $piggyBank = dashboardPiggyBank($user, 'EUR', 1200.00);
    $piggyBank->update(['name' => 'Mine']);

    dashboardSaving($piggyBank, '2026-08-01', ['archived' => true]);
    dashboardSaving($piggyBank, '2026-08-02', ['status' => 'saved']);

    $stranger = User::factory()->create(['timezone' => 'Europe/Paris']);
    $strangerPiggyBank = dashboardPiggyBank($stranger, 'EUR', 1200.00);
    $strangerPiggyBank->update(['name' => 'Theirs']);
    dashboardSaving($strangerPiggyBank, '2026-08-03');

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertDontSee(__('dashboard_past_due_title'))
        ->assertDontSee('Theirs');
});

it('counts a saving whose archived flag is null as live', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $piggyBank = dashboardPiggyBank($user, 'EUR', 1200.00);

    // MySQL excludes NULL from `archived = 0`, which is why the query uses the active()
    // scope rather than a bare comparison.
    dashboardSaving($piggyBank, '2026-08-01', ['archived' => null]);

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(__('dashboard_past_due_title'));
});

it('ignores past due savings on a piggy bank that is not active', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    foreach (['paused', 'cancelled', 'done'] as $status) {
        $piggyBank = dashboardPiggyBank($user, 'EUR', 1200.00);
        $piggyBank->update(['status' => $status]);
        dashboardSaving($piggyBank, '2026-08-01');
    }

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertDontSee(__('dashboard_past_due_title'));
});

it('invites a classic piggy bank that has never held money after a month', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    dashboardPiggyBank($user, 'EUR', 0, [
        'type' => 'classic',
        'name' => 'Rainy Day',
        'created_at' => '2026-06-01 09:00:00',
    ]);

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(__('dashboard_not_started_title'))
        ->assertSee('Rainy Day')
        ->assertSee(__('dashboard_not_started_hint'))
        // This card deliberately shows no date. The creation date was the least
        // actionable of the four and the easiest to misread as something else.
        ->assertDontSee('01 June 2026');
});

it('stays quiet about a classic piggy bank for its first month', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    dashboardPiggyBank($user, 'EUR', 0, [
        'type' => 'classic',
        'name' => 'Brand New',
        'created_at' => '2026-08-01 09:00:00',
    ]);

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertDontSee(__('dashboard_not_started_title'))
        ->assertDontSee('Brand New');
});

it('does not invite a classic piggy bank that already holds money', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $piggyBank = dashboardPiggyBank($user, 'EUR', 0, [
        'type' => 'classic',
        'name' => 'Funded',
        'created_at' => '2026-06-01 09:00:00',
    ]);
    dashboardTransaction($piggyBank, 'manual_add', '2026-08-10 09:00:00');

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertDontSee(__('dashboard_not_started_title'));
});

it('invites a never funded classic piggy bank once its reminder came round twice', function () {
    // Friday 14 August 2026. A Wednesday rule saved on 1 August fell on the 5th and the 12th.
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    // Two weeks old, which the 30-day rule would still leave alone.
    dashboardClassicReminder($user, 3, [
        'name' => 'Two Reminders In',
        'created_at' => '2026-08-01 09:00:00',
        'classic_reminder_changed_at' => '2026-08-01 09:00:00',
    ]);

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(__('dashboard_not_started_title'))
        ->assertSee('Two Reminders In');
});

it('does not invite a never funded classic piggy bank whose reminder came round only once', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    // Months old, which the 30-day rule would invite, but the rule was saved on the 10th.
    dashboardClassicReminder($user, 3, [
        'name' => 'One Reminder In',
        'created_at' => '2026-05-01 09:00:00',
        'classic_reminder_changed_at' => '2026-08-10 09:00:00',
    ]);

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertDontSee(__('dashboard_not_started_title'));
});

it('does not invite a classic piggy bank with a reminder once it holds money', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $piggyBank = dashboardClassicReminder($user, 3, ['name' => 'Funded Reminder', 'created_at' => '2026-05-01 09:00:00']);
    dashboardTransaction($piggyBank, 'manual_add', '2026-08-13 09:00:00');

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertDontSee(__('dashboard_not_started_title'));
});

it('judges a never funded classic piggy bank whose reminder is switched off by the 30-day rule', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    dashboardClassicReminder($user, 3, [
        'name' => 'Old Off',
        'classic_reminder_enabled' => false,
        'created_at' => '2026-06-01 09:00:00',
    ]);
    dashboardClassicReminder($user, 3, [
        'name' => 'New Off',
        'classic_reminder_enabled' => false,
        'created_at' => '2026-08-01 09:00:00',
    ]);

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee('Old Off')
        ->assertDontSee('New Off');
});

it('reports a classic piggy bank that has gone quiet for a month', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $piggyBank = dashboardPiggyBank($user, 'EUR', 0, [
        'type' => 'classic',
        'name' => 'Stalled',
        'created_at' => '2026-01-01 09:00:00',
    ]);
    dashboardTransaction($piggyBank, 'manual_add', '2026-06-20 09:00:00');

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(__('dashboard_gone_quiet_title'))
        ->assertSee('Stalled')
        ->assertSee(__('dashboard_gone_quiet_hint'))
        ->assertSee('20 June 2026');
});

it('leaves a recently funded classic piggy bank alone', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $piggyBank = dashboardPiggyBank($user, 'EUR', 0, [
        'type' => 'classic',
        'name' => 'Healthy',
        'created_at' => '2026-01-01 09:00:00',
    ]);
    dashboardTransaction($piggyBank, 'manual_add', '2026-08-10 09:00:00');

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertDontSee(__('dashboard_gone_quiet_title'));
});

it('reports a classic piggy bank with a reminder once two reminders passed without money', function () {
    // Friday 14 August 2026. A Wednesday rule last fell on the 12th and before that the 5th.
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    // Ten days of quiet, which the 30-day rule would never report.
    $missed = dashboardClassicReminder($user, 3, ['name' => 'Missed Twice']);
    dashboardTransaction($missed, 'manual_add', '2026-08-04 09:00:00');

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(__('dashboard_gone_quiet_title'))
        ->assertSee('Missed Twice')
        ->assertSee('04 August 2026');
});

it('leaves a classic piggy bank with a reminder alone while money came in since its second last reminder', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    // Money on the 5th itself: only the reminder of the 12th has gone by without any.
    $piggyBank = dashboardClassicReminder($user, 3, ['name' => 'Missed Once']);
    dashboardTransaction($piggyBank, 'manual_add', '2026-08-05 09:00:00');

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertDontSee(__('dashboard_gone_quiet_title'));
});

it('does not report a classic piggy bank whose reminder has not come round twice yet', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    // Quiet for six weeks, which the 30-day rule would report, but the rule was saved on
    // the 10th, so only the 12th has passed.
    $piggyBank = dashboardClassicReminder($user, 3, [
        'name' => 'Fresh Rule',
        'classic_reminder_changed_at' => '2026-08-10 09:00:00',
    ]);
    dashboardTransaction($piggyBank, 'manual_add', '2026-07-01 09:00:00');

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertDontSee(__('dashboard_gone_quiet_title'));
});

it('judges a classic piggy bank whose reminder is switched off by the 30-day rule', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $quiet = dashboardClassicReminder($user, 3, ['name' => 'Reminder Off', 'classic_reminder_enabled' => false]);
    dashboardTransaction($quiet, 'manual_add', '2026-07-01 09:00:00');
    // Ten days of quiet with the reminder off is not enough.
    $recent = dashboardClassicReminder($user, 3, ['name' => 'Recent Off', 'classic_reminder_enabled' => false]);
    dashboardTransaction($recent, 'manual_add', '2026-08-04 09:00:00');

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee('Reminder Off')
        ->assertSee('01 July 2026')
        ->assertDontSee('Recent Off');
});

it('counts classic piggy banks with and without a reminder under one gone quiet cap', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    foreach (range(1, 4) as $day) {
        dashboardTransaction(
            dashboardClassicReminder($user, 3, ['classic_reminder_enabled' => false]),
            'manual_add',
            sprintf('2026-06-%02d 09:00:00', $day),
        );
    }

    foreach (range(1, 3) as $day) {
        dashboardTransaction(dashboardClassicReminder($user, 3), 'manual_add', sprintf('2026-08-%02d 09:00:00', $day));
    }

    // Seven quiet piggy banks, sorted by their last money: the latest one is withheld.
    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee('01 June 2026')
        ->assertSee('02 August 2026')
        ->assertDontSee('03 August 2026')
        ->assertSee(__('dashboard_list_overflow_one', ['count' => 1]));
});

it('counts a classic piggy bank with a target on the saving goals card', function () {
    $user = User::factory()->create();
    $piggyBank = dashboardPiggyBank($user, 'EUR', 0, ['type' => 'classic', 'classic_target' => 800.00]);
    dashboardTransaction($piggyBank, 'manual_add', now()->toDateTimeString(), 200.00);

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(MoneyFormatHelper::format(800.00, 'EUR'), false)
        ->assertSee(MoneyFormatHelper::format(600.00, 'EUR'), false);
});

it('leaves a classic piggy bank without a target off the saving goals card', function () {
    $user = User::factory()->create();
    dashboardPiggyBank($user, 'EUR', 0, ['type' => 'classic']);
    dashboardPiggyBank($user, 'GBP', 500.00);

    $goals = app(DashboardStatsService::class)->savingGoalsByCurrency($user);

    expect($goals->pluck('currency')->all())->toBe(['GBP']);
});

it('keeps a classic piggy bank that reached its target off both the goals card and gone quiet', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $piggyBank = dashboardPiggyBank($user, 'EUR', 0, [
        'type' => 'classic',
        'name' => 'Voyager',
        'classic_target' => 500.00,
        'created_at' => '2026-01-01 09:00:00',
    ]);
    dashboardTransaction($piggyBank, 'manual_add', '2026-06-20 09:00:00', 500.00);

    $service = app(DashboardStatsService::class);

    expect($service->savingGoalsByCurrency($user))->toBeEmpty()
        ->and($service->goneQuietPiggyBanks($user)['rows'])->toBeEmpty()
        ->and($piggyBank->fresh()->status)->toBe('active');
});

it('still reports a quiet classic piggy bank without a target or below its target', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $noTarget = dashboardPiggyBank($user, 'EUR', 0, [
        'type' => 'classic',
        'name' => 'No target',
        'created_at' => '2026-01-01 09:00:00',
    ]);
    $belowTarget = dashboardPiggyBank($user, 'EUR', 0, [
        'type' => 'classic',
        'name' => 'Below target',
        'classic_target' => 500.00,
        'created_at' => '2026-01-01 09:00:00',
    ]);
    $reached = dashboardPiggyBank($user, 'EUR', 0, [
        'type' => 'classic',
        'name' => 'Reached',
        'classic_target' => 100.00,
        'created_at' => '2026-01-01 09:00:00',
    ]);

    foreach ([$noTarget, $belowTarget, $reached] as $piggyBank) {
        dashboardTransaction($piggyBank, 'manual_add', '2026-06-20 09:00:00', 200.00);
    }

    $quiet = app(DashboardStatsService::class)->goneQuietPiggyBanks($user);

    expect($quiet['rows']->pluck('piggy_bank_name')->sort()->values()->all())->toBe(['Below target', 'No target'])
        ->and($quiet['more'])->toBe(0);
});

it('shows a scheduled piggy bank whose first saving has not come due yet', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $piggyBank = dashboardPiggyBank($user, 'EUR', 1200.00, ['name' => 'New Laptop']);
    dashboardSaving($piggyBank, '2026-08-31');

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(__('dashboard_waiting_title'))
        ->assertSee('New Laptop')
        ->assertSee(__('dashboard_waiting_first_saving'))
        ->assertSee('31 August 2026');
});

it('still shows waiting to begin when the bank was created with a starting amount', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $piggyBank = dashboardPiggyBank($user, 'EUR', 1200.00, [
        'name' => 'Funded At Birth',
        'created_at' => '2026-01-01 09:00:00',
    ]);

    // The starting amount is the bank's only transaction and it is months old. Keying the
    // card on "no transactions" instead of "no scheduled_add" would hide this bank, and
    // keying gone quiet on any transaction would report it as drifting while it waits.
    dashboardTransaction($piggyBank, 'starting_amount', '2026-01-01 09:00:00');
    dashboardSaving($piggyBank, '2026-08-31');

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(__('dashboard_waiting_title'))
        ->assertSee('Funded At Birth')
        ->assertDontSee(__('dashboard_gone_quiet_title'));
});

it('stops calling a scheduled bank waiting once it has taken a scheduled saving', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $piggyBank = dashboardPiggyBank($user, 'EUR', 1200.00, ['name' => 'Under Way']);
    dashboardTransaction($piggyBank, 'scheduled_add', '2026-08-10 09:00:00');
    dashboardSaving($piggyBank, '2026-08-31');

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertDontSee(__('dashboard_waiting_title'));
});

it('sums the ledger per currency and never across currencies', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    $euros = dashboardPiggyBank($user, 'EUR', 0, ['type' => 'classic']);
    dashboardTransaction($euros, 'manual_add', '2026-08-10 09:00:00', 300.00);

    $pounds = dashboardPiggyBank($user, 'GBP', 0, ['type' => 'classic']);
    dashboardTransaction($pounds, 'manual_add', '2026-08-10 09:00:00', 40.00);

    $response = actingAs($user)->get('/en/dashboard')->assertSuccessful();

    $response->assertSee(__('dashboard_money_heading'))
        ->assertSee(MoneyFormatHelper::format(300.00, 'EUR'), false)
        ->assertSee(MoneyFormatHelper::format(40.00, 'GBP'), false)
        // 340 is what a cross-currency sum would produce. The app holds no exchange
        // rates, so that number must never appear in either currency's formatting.
        ->assertDontSee(MoneyFormatHelper::format(340.00, 'EUR'), false)
        ->assertDontSee(MoneyFormatHelper::format(340.00, 'GBP'), false);
});

it('counts every transaction type with the sign as stored', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    $piggyBank = dashboardPiggyBank($user, 'EUR', 0, ['type' => 'classic']);
    dashboardTransaction($piggyBank, 'starting_amount', '2026-08-01 09:00:00', 200.00);
    dashboardTransaction($piggyBank, 'manual_add', '2026-08-05 09:00:00', 150.00);
    dashboardTransaction($piggyBank, 'manual_withdraw', '2026-08-06 09:00:00', -50.00);
    dashboardTransaction($piggyBank, 'scheduled_add', '2026-08-07 09:00:00', 100.00);

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(MoneyFormatHelper::format(400.00, 'EUR'), false);
});

it('groups active and paused into the headline and splits out done and cancelled', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    foreach (['active' => 100.00, 'paused' => 25.00, 'done' => 500.00, 'cancelled' => 7.00] as $status => $amount) {
        $piggyBank = dashboardPiggyBank($user, 'EUR', 0, ['type' => 'classic', 'status' => $status]);
        dashboardTransaction($piggyBank, 'manual_add', '2026-08-10 09:00:00', $amount);
    }

    $response = actingAs($user)->get('/en/dashboard')->assertSuccessful();

    // Completed and cancelled piggy banks keep their money forever, so they are reported
    // on their own lines rather than folded into the headline or dropped.
    $response->assertSee(MoneyFormatHelper::format(125.00, 'EUR'), false)
        ->assertSee(__('dashboard_money_active'))
        ->assertSee(__('dashboard_money_done'))
        ->assertSee(MoneyFormatHelper::format(500.00, 'EUR'), false)
        ->assertSee(__('dashboard_money_cancelled'))
        ->assertSee(MoneyFormatHelper::format(7.00, 'EUR'), false);
});

it('states every bucket on every money card, zero included', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    $piggyBank = dashboardPiggyBank($user, 'EUR', 0, ['type' => 'classic']);
    dashboardTransaction($piggyBank, 'manual_add', '2026-08-10 09:00:00', 300.00);

    // Rendering only the non-empty buckets gave each card a different shape and made the
    // reader infer what a missing line meant. Every card states all three now.
    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(MoneyFormatHelper::format(300.00, 'EUR'), false)
        ->assertSee(__('dashboard_money_active'))
        ->assertSee(__('dashboard_money_done'))
        ->assertSee(__('dashboard_money_cancelled'))
        ->assertSee(MoneyFormatHelper::format(0, 'EUR'), false);
});

it('keeps the same card shape for a zero decimal currency', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    $piggyBank = dashboardPiggyBank($user, 'XOF', 0, ['type' => 'classic']);
    dashboardTransaction($piggyBank, 'manual_add', '2026-08-10 09:00:00', 17500);

    $response = actingAs($user)->get('/en/dashboard')->assertSuccessful();

    // The currency name sits below the label, so the amount and the line describing it are
    // adjacent here exactly as they are on every other card.
    $response->assertSee(__('dashboard_money_active'))
        ->assertSee(__('dashboard_money_done'))
        ->assertSee(__('dashboard_money_cancelled'))
        ->assertSee(MoneyFormatHelper::format(0, 'XOF'), false)
        ->assertSeeInOrder([
            MoneyFormatHelper::format(17500, 'XOF'),
            __('dashboard_money_active'),
            CurrencyHelper::name('XOF'),
        ], false);
});

it('shows no money section at all when the user has never moved money', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    dashboardPiggyBank($user, 'EUR', 1200.00);

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertDontSee(__('dashboard_money_heading'));
});

it('formats a zero decimal currency without decimals', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    $piggyBank = dashboardPiggyBank($user, 'XOF', 0, ['type' => 'classic']);
    dashboardTransaction($piggyBank, 'manual_add', '2026-08-10 09:00:00', 17500);

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(MoneyFormatHelper::format(17500, 'XOF'), false)
        ->assertDontSee('17,500.00');
});

it('keeps another users money out of the totals', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $mine = dashboardPiggyBank($user, 'EUR', 0, ['type' => 'classic']);
    dashboardTransaction($mine, 'manual_add', '2026-08-10 09:00:00', 300.00);

    $stranger = User::factory()->create(['timezone' => 'Europe/Paris']);
    $theirs = dashboardPiggyBank($stranger, 'EUR', 0, ['type' => 'classic']);
    dashboardTransaction($theirs, 'manual_add', '2026-08-10 09:00:00', 999.00);

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(MoneyFormatHelper::format(300.00, 'EUR'), false)
        ->assertDontSee(MoneyFormatHelper::format(1299.00, 'EUR'), false);
});

it('lists the next savings due with a relative label', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    foreach (['2026-08-14', '2026-08-15', '2026-08-20'] as $index => $date) {
        $piggyBank = dashboardPiggyBank($user, 'EUR', 1200.00, ['name' => "Bank {$index}"]);
        dashboardSaving($piggyBank, $date);
    }

    $response = actingAs($user)->get('/en/dashboard')->assertSuccessful();

    $response->assertSee(__('dashboard_upcoming_heading'))
        ->assertSee(__('dashboard_upcoming_today'))
        ->assertSee(__('dashboard_upcoming_tomorrow'))
        ->assertSee(__('dashboard_upcoming_in_days', ['count' => 6]))
        ->assertSee('20 August 2026');
});

it('shows only the next saving for a piggy bank, not its whole schedule', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $daily = dashboardPiggyBank($user, 'EUR', 1200.00, ['name' => 'Daily Saver']);
    foreach (range(18, 24) as $day) {
        dashboardSaving($daily, sprintf('2026-08-%02d', $day));
    }

    $other = dashboardPiggyBank($user, 'EUR', 1200.00, ['name' => 'Monthly Saver']);
    dashboardSaving($other, '2026-08-31');

    $response = actingAs($user)->get('/en/dashboard')->assertSuccessful();

    // A daily schedule contributes exactly one row, so it cannot fill the list and push
    // the monthly piggy bank off the end.
    $response->assertSee('Daily Saver')
        ->assertSee('18 August 2026')
        ->assertDontSee('19 August 2026')
        ->assertSee('Monthly Saver')
        ->assertSee('31 August 2026');
});

it('keeps overdue savings out of the coming up list', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $piggyBank = dashboardPiggyBank($user, 'EUR', 1200.00);
    dashboardSaving($piggyBank, '2026-07-01');
    dashboardSaving($piggyBank, '2026-08-20');

    $response = actingAs($user)->get('/en/dashboard')->assertSuccessful();

    // The query this replaced had no lower date bound, so an overdue row would have taken
    // a slot here and pushed the genuinely upcoming one out.
    $response->assertSee(__('dashboard_upcoming_heading'))
        ->assertSee('20 August 2026')
        ->assertSee(__('dashboard_past_due_title'))
        ->assertSee('01 July 2026');

    expect(substr_count($response->getContent(), '01 July 2026'))->toBe(1);
});

it('leaves archived savings out of the coming up list', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $piggyBank = dashboardPiggyBank($user, 'EUR', 1200.00);
    dashboardSaving($piggyBank, '2026-08-20', ['archived' => true]);

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertDontSee(__('dashboard_upcoming_heading'))
        ->assertDontSee('20 August 2026');
});

it('caps the coming up list at six piggy banks and says what it withheld', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    foreach (range(20, 26) as $day) {
        $piggyBank = dashboardPiggyBank($user, 'EUR', 1200.00);
        dashboardSaving($piggyBank, sprintf('2026-08-%02d', $day));
    }

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee('25 August 2026')
        ->assertDontSee('26 August 2026')
        ->assertSee(__('dashboard_list_overflow_one', ['count' => 1]))
        // Withholding exactly one row is the case that read "and 1 more piggy banks".
        ->assertDontSee('1 more piggy banks', false)
        ->assertSee(localizedRoute('localized.piggy-banks.index'), false);
});

it('agrees the overflow noun with the count in french too', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    // language is pinned because SetLocaleFromUrl writes it on a locale mismatch, and
    // UserFactory otherwise rolls it at random across en/tr/fr.
    $user = User::factory()->create(['timezone' => 'Europe/Paris', 'language' => 'fr']);

    foreach (range(20, 26) as $day) {
        $piggyBank = dashboardPiggyBank($user, 'EUR', 1200.00);
        dashboardSaving($piggyBank, sprintf('2026-08-%02d', $day));
    }

    // French was the other locale that pluralised unconditionally, so it read
    // "et 1 autres tirelires" for a single withheld row.
    actingAs($user)
        ->get('/fr/tableau-de-bord')
        ->assertSuccessful()
        ->assertSee('et 1 autre tirelire', false)
        ->assertDontSee('1 autres tirelires', false);
});

it('lists a classic piggy bank by its next reminder, sorted among scheduled savings', function () {
    // Friday 14 August 2026.
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    dashboardSaving(dashboardPiggyBank($user, 'EUR', 1200.00, ['name' => 'Earlier Plan']), '2026-08-17');
    $classic = dashboardClassicReminder($user, 3, ['name' => 'Extra Euros']);
    dashboardSaving(dashboardPiggyBank($user, 'EUR', 1200.00, ['name' => 'Later Plan']), '2026-08-25');

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSeeInOrder(['Earlier Plan', 'Extra Euros', MoneyFormatHelper::format(25.00, 'EUR'), __('dashboard_upcoming_in_days', ['count' => 5]), '19 August 2026', 'Later Plan'], false)
        ->assertSee('href="'.localizedRoute('localized.piggy-banks.show', ['piggy_id' => $classic->id]).'"', false);
});

it('leaves a classic piggy bank with its reminder switched off out of coming up', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    dashboardClassicReminder($user, 3, ['name' => 'Switched Off', 'classic_reminder_enabled' => false]);

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertDontSee(__('dashboard_upcoming_heading'))
        ->assertDontSee('19 August 2026');
});

it('moves a classic reminder on to its next date once money came in that day', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $piggyBank = dashboardClassicReminder($user, 5, ['name' => 'Friday Saver']);

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSee(__('dashboard_upcoming_today'))
        ->assertSee('14 August 2026');

    // A withdrawal is not money coming in, so the reminder day stays open.
    dashboardTransaction($piggyBank, 'manual_withdraw', '2026-08-14 07:00:00', -10.00);

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSee(__('dashboard_upcoming_today'));

    dashboardTransaction($piggyBank, 'manual_add', '2026-08-14 08:00:00', 25.00);

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertDontSee(__('dashboard_upcoming_today'))
        ->assertSee(__('dashboard_upcoming_in_days', ['count' => 7]))
        ->assertSee('21 August 2026');
});

it('shares the coming up cap and overflow count between classic and scheduled rows', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    foreach (range(1, 3) as $index) {
        dashboardClassicReminder($user, 3, ['name' => "Classic {$index}"]);
    }

    foreach (range(20, 23) as $day) {
        $piggyBank = dashboardPiggyBank($user, 'EUR', 1200.00);
        dashboardSaving($piggyBank, sprintf('2026-08-%02d', $day));
        // Already started, so waiting to begin does not print the same dates.
        dashboardTransaction($piggyBank, 'scheduled_add', '2026-08-01 09:00:00');
    }

    // Three classic rows on the 19th and four scheduled rows from the 20th: seven rows, six shown.
    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee('Classic 3')
        ->assertSee('22 August 2026')
        ->assertDontSee('23 August 2026')
        ->assertSee(__('dashboard_list_overflow_one', ['count' => 1]));
});

it('decides a classic reminder day and its deposit in the owners timezone', function () {
    // The instants are written in UTC and stored in the application timezone, which is not
    // UTC in the test environment, so a bare string would shift every instant below.
    $utc = fn (string $instant) => Carbon::parse($instant, 'UTC')->setTimezone(config('app.timezone'))->toDateTimeString();

    // 02:00 on Saturday 15 August in Kiritimati (UTC+14), 01:00 on Friday 14 August in Pago Pago (UTC-11).
    Carbon::setTestNow(Carbon::parse('2026-08-14 12:00:00', 'UTC'));

    $east = User::factory()->create(['timezone' => 'Pacific/Kiritimati']);
    $eastBank = dashboardClassicReminder($east, 6);
    // 01:00 on the 15th locally, though still the 14th in UTC: today's reminder is done.
    dashboardTransaction($eastBank, 'manual_add', $utc('2026-08-14 11:00:00'), 25.00);

    actingAs($east)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertDontSee(__('dashboard_upcoming_today'))
        ->assertSee('22 August 2026');

    $west = User::factory()->create(['timezone' => 'Pacific/Pago_Pago']);
    $westBank = dashboardClassicReminder($west, 5);
    // 23:00 on the 13th locally, though already the 14th in UTC: today's reminder is still open.
    dashboardTransaction($westBank, 'manual_add', $utc('2026-08-14 10:00:00'), 25.00);

    actingAs($west)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSee(__('dashboard_upcoming_today'))
        ->assertSee('14 August 2026');
});

it('caps the past due list at six piggy banks and links the remainder onward', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    foreach (range(1, 8) as $day) {
        $piggyBank = dashboardPiggyBank($user, 'EUR', 1200.00);
        dashboardSaving($piggyBank, sprintf('2026-08-%02d', $day));
    }

    $response = actingAs($user)->get('/en/dashboard')->assertSuccessful();

    // Oldest first, so the 1st through the 6th render and the last two collapse into a
    // link rather than vanishing.
    $response->assertSee(__('dashboard_past_due_since', ['date' => '01 August 2026']))
        ->assertSee(__('dashboard_past_due_since', ['date' => '06 August 2026']))
        ->assertDontSee(__('dashboard_past_due_since', ['date' => '07 August 2026']))
        ->assertSee(__('dashboard_list_overflow_many', ['count' => 2]))
        ->assertSee(localizedRoute('localized.piggy-banks.index'), false);
});

/**
 * Affordance and hierarchy (#510).
 *
 * The chevron path is asserted as a raw string with escaping off, because it is markup
 * rather than translated copy. Counting occurrences rather than testing for presence is
 * what makes these tests discriminating: every one of these strings already appears
 * somewhere on the page for an unrelated reason.
 */
const DASHBOARD_CHEVRON = 'M8.25 4.5l7.5 7.5-7.5 7.5';

it('renders the saving goals heading above the card rather than inside it', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    // No transactions, so no money section renders. That matters: the money card carries
    // the same class string as the goals card, and assertSeeInOrder would happily match
    // that later occurrence and pass against the pre-change markup.
    dashboardPiggyBank($user, 'EUR', 1200.00);

    $response = actingAs($user)->get('/en/dashboard')->assertSuccessful();

    $response->assertDontSee(__('dashboard_money_heading'))
        ->assertSeeInOrder([
            __('dashboard_goals_title'),
            'p-5 border rounded-lg shadow-md bg-white',
        ], false);

    // Class fragments rather than whole tags: a dev-mode tool injects data-source
    // attributes into rendered elements, so no opening tag survives verbatim.
    //
    // The heading now carries the section styling its three peers use, and the card-level
    // styling it used to carry is gone from the page. This fixture renders no attention
    // card, so text-md font-bold is the goals h3 or nothing.
    expect($response->getContent())
        ->toContain('class="text-lg font-semibold text-gray-900 mb-4"')
        ->not->toContain('text-md font-bold text-gray-900 mb-3');
});

it('makes the saving goals card a link to the piggy banks index', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    dashboardPiggyBank($user, 'EUR', 1200.00);

    $response = actingAs($user)->get('/en/dashboard')->assertSuccessful();

    // Asserting the URL is present proves nothing: layouts/navigation.blade.php renders it
    // three times on every authenticated page (:10, :29 and :150), so assertSee passes
    // against the pre-change markup. Counting is what discriminates. This fixture withholds
    // no rows, so dashboard-list-overflow contributes none, leaving the nav's three plus
    // the goals card. Opening tags cannot be matched whole: a dev-mode tool injects
    // data-source attributes into rendered elements, and not always the same ones.
    $html = $response->getContent();

    expect(substr_count($html, localizedRoute('localized.piggy-banks.index').'"'))->toBe(4)
        ->and($html)->toContain('class="block text-current hover:no-underline"')
        ->and($html)->not->toContain(__('dashboard_list_overflow_one', ['count' => 1]));
});

it('keeps the saving goals card clickable when the user has no active goal', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    // Owns a piggy bank, but a classic one, so the card falls to its empty branch.
    dashboardPiggyBank($user, 'EUR', 0, ['type' => 'classic']);

    $response = actingAs($user)->get('/en/dashboard')->assertSuccessful();

    $html = $response->getContent();

    $response->assertSee('No active piggy banks with a saving schedule');

    // Three from the nav, one from the goals card. The chevron is the empty branch's only
    // one, since no list renders for this user.
    expect(substr_count($html, localizedRoute('localized.piggy-banks.index').'"'))->toBe(4)
        ->and($html)->toContain('class="block text-current hover:no-underline"')
        ->and(substr_count($html, DASHBOARD_CHEVRON))->toBe(1);
});

it('translates the empty saving goals branch', function () {
    $user = User::factory()->create(['timezone' => 'Europe/Paris', 'language' => 'fr']);
    dashboardPiggyBank($user, 'EUR', 0, ['type' => 'classic']);

    actingAs($user)
        ->get('/fr/tableau-de-bord')
        ->assertSuccessful()
        ->assertSee("Aucune tirelire active avec un plan d'épargne")
        ->assertDontSee('No active piggy banks with a saving schedule');
});

it('gives every clickable row a chevron and the money card none', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    // One row in each of the five lists, plus a money card, all on one page.
    $pastDue = dashboardPiggyBank($user, 'EUR', 1200.00, ['name' => 'Past Due Bank']);
    dashboardSaving($pastDue, '2026-08-01');

    $upcoming = dashboardPiggyBank($user, 'EUR', 1200.00, ['name' => 'Upcoming Bank']);
    dashboardSaving($upcoming, '2026-08-20');

    $waiting = dashboardPiggyBank($user, 'EUR', 1200.00, ['name' => 'Waiting Bank']);
    dashboardSaving($waiting, '2026-08-25');

    $quiet = dashboardPiggyBank($user, 'EUR', 0, ['type' => 'classic', 'name' => 'Quiet Bank']);
    dashboardTransaction($quiet, 'manual_add', '2026-06-01 09:00:00', 40.00);

    dashboardPiggyBank($user, 'EUR', 0, [
        'type' => 'classic',
        'name' => 'Not Started Bank',
        'created_at' => '2026-06-01 09:00:00',
    ]);

    $response = actingAs($user)->get('/en/dashboard')->assertSuccessful();

    // Every list rendered, so every chevron below is accounted for.
    $response->assertSee(__('dashboard_past_due_title'))
        ->assertSee(__('dashboard_upcoming_heading'))
        ->assertSee(__('dashboard_waiting_title'))
        ->assertSee(__('dashboard_gone_quiet_title'))
        ->assertSee(__('dashboard_not_started_title'))
        ->assertSee(__('dashboard_money_heading'));

    $html = $response->getContent();

    // Counted against the rows actually rendered rather than a fixed number, because the
    // lists overlap by design: a scheduled bank with a future saving and no scheduled_add
    // transaction is both waiting to begin and coming up, so it contributes two rows.
    $rows = substr_count($html, 'class="flex items-center justify-between pb-3');
    expect($rows)->toBeGreaterThan(4);

    // One chevron per row, plus one for the goals card, and none anywhere else.
    expect(substr_count($html, DASHBOARD_CHEVRON))->toBe($rows + 1);

    // Money is the last section on the page, so everything past its heading is money cards
    // and the footer. The money card's chevron-lessness is what marks it as not tappable.
    $money = substr($html, strpos($html, __('dashboard_money_heading')));
    expect($money)->not->toContain(DASHBOARD_CHEVRON);
});

it('lets every row shrink its name and pin its hint', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $quiet = dashboardPiggyBank($user, 'EUR', 0, ['type' => 'classic', 'name' => 'Quiet Bank']);
    dashboardTransaction($quiet, 'manual_add', '2026-06-01 09:00:00', 40.00);

    $response = actingAs($user)->get('/en/dashboard')->assertSuccessful();

    // Without these three the browser sizes both columns by content and both wrap, which
    // is what broke a two-word hint across six lines on a 360px screen.
    expect($response->getContent())
        ->toContain('class="min-w-0 flex-1"')
        ->toContain('class="text-sm text-right shrink-0 ml-3 max-w-[50%]"')
        ->toContain('font-medium text-gray-900 line-clamp-2');
});

it('darkens every clickable row on tap, not on hover alone', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    $quiet = dashboardPiggyBank($user, 'EUR', 0, ['type' => 'classic', 'name' => 'Quiet Bank']);
    dashboardTransaction($quiet, 'manual_add', '2026-06-01 09:00:00', 40.00);

    $response = actingAs($user)->get('/en/dashboard')->assertSuccessful();

    // A phone has no hover state, so hover:bg-gray-50 on its own gave mobile users no
    // signal at all. active: is the only one of the three that exists on touch.
    expect($response->getContent())
        ->toContain('active:bg-gray-100')
        ->not->toContain('hover:bg-gray-50 text-current');
});

it('puts coming up directly under the saving goals card', function () {
    Carbon::setTestNow('2026-08-14 12:00:00');

    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    $upcoming = dashboardPiggyBank($user, 'EUR', 1200.00, ['name' => 'Upcoming Bank']);
    dashboardSaving($upcoming, '2026-08-20');

    $quiet = dashboardPiggyBank($user, 'EUR', 0, ['type' => 'classic', 'name' => 'Quiet Bank']);
    dashboardTransaction($quiet, 'manual_add', '2026-06-01 09:00:00', 40.00);

    actingAs($user)
        ->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSeeInOrder([
            __('dashboard_goals_title'),
            __('dashboard_upcoming_heading'),
            __('dashboard_attention_heading'),
            __('dashboard_money_heading'),
        ]);
});

it('names the currency under every money card, not only the CFA francs', function () {
    app()->setLocale('en');
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);

    foreach (['JPY' => 300000, 'EUR' => 300] as $currency => $amount) {
        $piggyBank = dashboardPiggyBank($user, $currency, 0, ['type' => 'classic']);
        dashboardTransaction($piggyBank, 'manual_add', '2026-08-10 09:00:00', $amount);
    }

    actingAs($user)->get('/en/dashboard')
        ->assertSuccessful()
        ->assertSeeInOrder([MoneyFormatHelper::format(300000, 'JPY'), __('dashboard_money_active'), 'Japanese Yen'], false)
        ->assertSeeInOrder([MoneyFormatHelper::format(300, 'EUR'), __('dashboard_money_active'), 'Euro'], false);
});

it('names the currency of a saving goal in the page language', function (string $path, string $name) {
    $user = User::factory()->create(['timezone' => 'Europe/Paris']);
    dashboardPiggyBank($user, 'KWD', 1500.50);

    actingAs($user)->get($path)
        ->assertSuccessful()
        ->assertSee($name)
        ->assertDontSee('1,500.500');
})->with([
    'English' => ['/en/dashboard', 'Kuwaiti Dinar'],
    'French' => ['/fr/tableau-de-bord', 'dinar koweïtien'],
]);
