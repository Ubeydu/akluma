<?php

use App\Models\PiggyBank;
use App\Models\User;
use App\Models\Vault;
use Illuminate\Support\Facades\File;

use function Pest\Laravel\actingAs;

/**
 * String-level fixes in the language files (#909): the Turkish throttle placeholder, the
 * French vault keys, and the app-copy rule against em dashes in any locale.
 */
it('fills the seconds into the Turkish login throttle message', function () {
    $message = trans('auth.throttle', ['seconds' => 42, 'minutes' => 1], 'tr');

    expect($message)->toBe('Kısa süre içinde çok fazla giriş denemesi yaptın. Lütfen 42 saniye sonra tekrar dene.')
        ->and($message)->not->toContain(':');
});

it('names the vault in French on a piggy bank card', function () {
    $user = User::factory()->create(['timezone' => 'UTC', 'language' => 'fr']);
    $vault = Vault::factory()->for($user)->create(['name' => 'Banque']);
    PiggyBank::factory()->create(['user_id' => $user->id, 'status' => 'active', 'currency' => 'EUR', 'vault_id' => $vault->id]);

    actingAs($user)->get('/fr/mes-tirelires')
        ->assertOk()
        ->assertSee('Coffre-fort: Banque')
        ->assertDontSee('Vault: Banque');
});

it('has French values for the vault keys', function () {
    expect(__('Vault', [], 'fr'))->toBe('Coffre-fort')
        ->and(__('No vault selected', [], 'fr'))->toBe('Aucun coffre-fort sélectionné');
});

it('separates the app name with a colon in every locale', function (string $locale, string $name) {
    expect(__('app_name', [], $locale))->toBe($name);
})->with([
    'en' => ['en', 'Akluma: Savings Tracker'],
    'fr' => ['fr', "Akluma: Suivi d'Épargne"],
    'tr' => ['tr', 'Akluma: Akıllı Kumbara'],
]);

it('keeps em dashes out of every language file', function () {
    $files = array_merge(glob(lang_path('*.json')), glob(lang_path('*/*.php')));

    expect($files)->not->toBeEmpty();

    foreach ($files as $file) {
        expect(File::get($file))->not->toContain("\u{2014}", basename(dirname($file)).'/'.basename($file).' contains an em dash');
    }
});
