<?php

namespace Tests\Unit;

use Tests\TestCase;

uses(TestCase::class);

/**
 * Guards the security settings in the Fly FPM pool config (#871).
 *
 * Sail never loads `.fly/`, so this cannot prove PHP applies the setting; `php-fpm -tt`
 * on the Fly machine does that. It only fails when the line goes missing, for example
 * after `.fly/` is regenerated from Fly's scaffolding or `www.conf` is replaced during a
 * PHP upgrade.
 */
it('keeps session upload progress turned off in the FPM pool', function () {
    $config = file_get_contents(base_path('.fly/fpm/pool.d/www.conf'));

    expect($config)->toMatch('/^php_admin_flag\[session\.upload_progress\.enabled\] = off$/m');
});
