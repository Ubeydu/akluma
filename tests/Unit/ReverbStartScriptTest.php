<?php

namespace Tests\Unit;

use Tests\TestCase;

uses(TestCase::class);

/**
 * Guards the Reverb start script's permissions in the Fly image (#771).
 *
 * Supervisor runs `start-reverb` as www-data, which owns none of /usr/local/bin, so the
 * script must be executable for others. With 754 every start failed with exit 126 and
 * Supervisor restarted it in a loop on staging. Sail never builds this Dockerfile, so
 * only this test catches the line changing back.
 */
it('makes the Reverb start script executable for www-data', function () {
    $dockerfile = file_get_contents(base_path('Dockerfile'));

    expect($dockerfile)->toMatch('/chmod 755 \/usr\/local\/bin\/start-reverb$/m')
        ->not->toMatch('/chmod 75[0-4][^\n]*start-reverb/');
});
