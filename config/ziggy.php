<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Excluded Routes
    |--------------------------------------------------------------------------
    |
    | Route names left out of `resources/js/ziggy.js` and the `@routes`
    | directive. Development packages such as Laravel Boost register these
    | routes locally only, so they must not ship in the production bundle
    | when `ziggy:generate` runs on a development machine.
    |
    */

    'except' => ['boost.*'],

];
