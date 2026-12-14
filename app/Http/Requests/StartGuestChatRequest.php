<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;

/**
 * A guest's first message (#771). Guests must give an email so the founder's reply can
 * reach them after they leave.
 */
class StartGuestChatRequest extends SendChatMessageRequest
{
    /**
     * The honeypot field. It is hidden from people, so only a bot fills it.
     */
    public const HONEYPOT_FIELD = 'website';

    /**
     * Only guests start a conversation this way; a logged-in user's first message creates
     * their conversation directly.
     */
    public function authorize(): bool
    {
        return $this->user() === null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'email' => ['required', 'string', 'email', 'max:255'],
            self::HONEYPOT_FIELD => ['prohibited'],
        ];
    }
}
