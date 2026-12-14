<?php

namespace App\Http\Requests\Admin;

use App\Http\Requests\SendChatMessageRequest;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class ReplyToChatRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     * Authorization is handled by the ensure.admin middleware on the route.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'body' => ['required_without:images', 'nullable', 'string', 'max:'.SendChatMessageRequest::MAX_BODY_LENGTH],
            ...SendChatMessageRequest::imageRules(allowed: true),
        ];
    }

    public function messages(): array
    {
        return [
            'body.required_without' => 'Write a reply or add a picture first.',
            'body.max' => 'A reply can be at most :max characters.',
            ...SendChatMessageRequest::imageMessages(),
        ];
    }

    /**
     * @return array<int, UploadedFile>
     */
    public function pictures(): array
    {
        return $this->file('images', []);
    }
}
