<?php

use App\Models\PiggyBank;

/*
 * PiggyBank::canTakeMoney() is the one rule for whether money can move (#1024): the money
 * form, its preview and save, and Match my bank's list of piggy banks all ask it.
 */
it('says whether a piggy bank can take money', function (string $type, string $status, bool $expected) {
    $piggyBank = new PiggyBank;
    $piggyBank->type = $type;
    $piggyBank->status = $status;

    expect($piggyBank->canTakeMoney())->toBe($expected);
})->with([
    'active scheduled' => ['scheduled', 'active', true],
    'paused scheduled' => ['scheduled', 'paused', false],
    'done scheduled' => ['scheduled', 'done', false],
    'cancelled scheduled' => ['scheduled', 'cancelled', false],
    'active classic' => ['classic', 'active', true],
    'paused classic' => ['classic', 'paused', true],
    'done classic' => ['classic', 'done', false],
    'cancelled classic' => ['classic', 'cancelled', false],
]);
