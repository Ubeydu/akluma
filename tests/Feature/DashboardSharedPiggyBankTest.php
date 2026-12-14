<?php

use App\Models\PiggyBank;
use App\Models\PiggyBankTransaction;
use App\Models\User;
use App\Services\DashboardStatsService;
use Carbon\Carbon;

use function Pest\Laravel\actingAs;

/*
 * The dashboard with shared piggy banks (#576, Decision 4). "Money you have saved" and "Your
 * saving goals" leave a shared piggy bank out. Gone quiet and Not started list it for the
 * owner and every member, judged on money anyone put in. Coming up shows its reminder to
 * the owner only. Someone whose only piggy banks are shared gets the populated dashboard.
 */

beforeEach(function () {
    app()->setLocale('en');
    Carbon::setTestNow(Carbon::parse('2026-10-15 12:00:00', 'UTC'));
});

afterEach(fn () => Carbon::setTestNow());

function sharedDashboardRow(PiggyBank $piggyBank, User $maker, float $amount, string $utc): void
{
    $at = Carbon::parse($utc, 'UTC')->setTimezone(config('app.timezone'))->toDateTimeString();

    PiggyBankTransaction::factory()->create([
        'piggy_bank_id' => $piggyBank->id,
        'user_id' => $maker->id,
        'type' => $amount > 0 ? 'manual_add' : 'manual_withdraw',
        'amount' => $amount,
        'created_at' => $at,
        'updated_at' => $at,
    ]);
}

function sharedDashboard(): DashboardStatsService
{
    return app(DashboardStatsService::class);
}

it('leaves a shared piggy bank out of Money you have saved, for owner and member', function () {
    $owner = User::factory()->create(['timezone' => 'UTC']);
    $member = User::factory()->create(['timezone' => 'UTC']);
    $alone = PiggyBank::factory()->for($owner)->classic()->create(['currency' => 'EUR']);
    $shared = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create(['currency' => 'EUR']);
    sharedDashboardRow($alone, $owner, 100, '2026-10-10 10:00');
    sharedDashboardRow($shared, $owner, 300, '2026-10-10 10:00');
    sharedDashboardRow($shared, $member, 200, '2026-10-11 10:00');

    expect(sharedDashboard()->moneyByCurrency($owner)->firstWhere('currency', 'EUR')['active'])->toEqual(100)
        ->and(sharedDashboard()->moneyByCurrency($member))->toBeEmpty();
});

it('keeps a shared piggy bank out of Money you have saved after everyone left', function () {
    $owner = User::factory()->create();
    $member = User::factory()->create();
    $shared = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create(['currency' => 'EUR']);
    sharedDashboardRow($shared, $owner, 300, '2026-10-10 10:00');
    $shared->members()->detach();

    expect(sharedDashboard()->moneyByCurrency($owner))->toBeEmpty();
});

it('leaves a shared piggy bank out of Your saving goals', function () {
    $owner = User::factory()->create();
    $alone = PiggyBank::factory()->for($owner)->classic()->withTarget(500)->create(['currency' => 'EUR']);
    PiggyBank::factory()->for($owner)->classic()->withTarget(2000)->sharedWith(User::factory()->create())->create(['currency' => 'EUR']);

    $goals = sharedDashboard()->savingGoalsByCurrency($owner);

    expect($goals)->toHaveCount(1)
        ->and($goals->first()['goal'])->toEqual(500)
        ->and($goals->first()['count'])->toBe(1);
});

it('lists a quiet shared piggy bank for the owner and the member, judged on anyone\'s money', function () {
    $owner = User::factory()->create(['timezone' => 'UTC']);
    $member = User::factory()->create(['timezone' => 'UTC']);
    $quiet = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create(['name' => 'Quiet trip', 'currency' => 'EUR']);
    $kept = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create(['name' => 'Kept up', 'currency' => 'EUR']);
    sharedDashboardRow($quiet, $owner, 300, '2026-09-01 10:00');
    sharedDashboardRow($kept, $owner, 300, '2026-09-01 10:00');
    // The member's money keeps it off the list for the owner too
    sharedDashboardRow($kept, $member, 20, '2026-10-10 10:00');

    foreach ([$owner, $member] as $viewer) {
        $rows = sharedDashboard()->goneQuietPiggyBanks($viewer)['rows'];

        expect($rows->pluck('piggy_bank_name')->all())->toBe(['Quiet trip'])
            ->and($rows->first()['shared'])->toBeTrue();
    }
});

it('lists a shared piggy bank nobody has put money in as not started, for the member too', function () {
    $owner = User::factory()->create(['timezone' => 'UTC']);
    $member = User::factory()->create(['timezone' => 'UTC']);
    PiggyBank::factory()->for($owner)->classic()->sharedWith($member)
        ->create(['name' => 'Empty pot', 'created_at' => Carbon::parse('2026-08-01 10:00', 'UTC')]);

    expect(sharedDashboard()->notStartedPiggyBanks($member)['rows']->pluck('piggy_bank_name')->all())->toBe(['Empty pot']);
});

it('judges a shared piggy bank\'s reminder in the owner\'s timezone for a member, and shows its Coming up row to the owner only', function () {
    $owner = User::factory()->create(['timezone' => 'Europe/Istanbul']);
    $member = User::factory()->create(['timezone' => 'America/New_York']);
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->withClassicReminder('25.00', 'weeks', 1)
        ->sharedWith($member)->create(['name' => 'Rome trip', 'currency' => 'EUR', 'classic_reminder_changed_at' => '2026-06-01 00:00:00']);
    // Last money on Friday 25 September; Mondays 28 September, 5 and 12 October passed since
    sharedDashboardRow($piggyBank, $owner, 50, '2026-09-25 10:00');

    expect(sharedDashboard()->goneQuietPiggyBanks($member)['rows']->pluck('piggy_bank_name')->all())->toBe(['Rome trip'])
        ->and(sharedDashboard()->goneQuietPiggyBanks($owner)['rows']->pluck('piggy_bank_name')->all())->toBe(['Rome trip'])
        ->and(sharedDashboard()->upcomingSavings($owner)['rows']->pluck('piggy_bank_name')->all())->toContain('Rome trip')
        ->and(sharedDashboard()->upcomingSavings($member)['rows'])->toBeEmpty();
});

it('shows the populated dashboard to someone whose only piggy bank is shared, and the shared icon on its row', function () {
    $owner = User::factory()->create(['timezone' => 'UTC']);
    $member = User::factory()->create(['timezone' => 'UTC']);
    $piggyBank = PiggyBank::factory()->for($owner)->classic()->sharedWith($member)->create(['name' => 'Quiet trip']);
    sharedDashboardRow($piggyBank, $owner, 300, '2026-09-01 10:00');

    actingAs($member)->get('/en/dashboard')
        ->assertOk()
        ->assertViewHas('hasNoPiggyBanks', false)
        ->assertSee('Quiet trip')
        ->assertSee('data-piggy-bank-shared', false);
});

it('still shows the first-run layout to someone in no piggy bank at all', function () {
    actingAs(User::factory()->create())->get('/en/dashboard')->assertViewHas('hasNoPiggyBanks', true);
});
