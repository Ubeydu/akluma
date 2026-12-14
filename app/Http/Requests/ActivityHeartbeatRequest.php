<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;

class ActivityHeartbeatRequest extends FormRequest
{
    /**
     * Only a signed-in user may send a heartbeat. The route has no auth middleware,
     * because its redirect to login stores a page to return to (#1050), so the
     * check lives here and runs before validation.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Answers a guest with an empty 401. Nothing reads the answer: the page that
     * sent the heartbeat is usually unloading, typically after a sign-out.
     */
    protected function failedAuthorization(): never
    {
        throw new HttpResponseException(response()->noContent(401));
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * The seconds ceiling is one 45-second heartbeat interval plus generous
     * slack; the client can never legitimately accumulate more between pings.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'seconds' => ['required', 'integer', 'min:0', 'max:90'],
            'source' => ['required', 'in:app,web'],
        ];
    }
}
