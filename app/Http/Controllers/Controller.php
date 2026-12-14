<?php

namespace App\Http\Controllers;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\RedirectResponse;

abstract class Controller
{
    /**
     * Send a failed form back with its field errors and input, and show the first error in
     * the flash popup too.
     *
     * The inline error under a field is easy to miss when the field sits far down a long
     * page, most of all on a phone, where the page reloads at the top and looks as if nothing
     * happened (#594). The popup is the existing <x-flash-message>, fixed to the top of the
     * screen; the inline errors stay.
     */
    protected function backWithValidationErrors(Validator $validator): RedirectResponse
    {
        return back()
            ->withErrors($validator)
            ->withInput()
            ->with('error', $validator->errors()->first());
    }
}
