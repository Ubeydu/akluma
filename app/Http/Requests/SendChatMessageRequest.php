<?php

namespace App\Http\Requests;

use App\Services\ImageUploadService;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Throwable;

class SendChatMessageRequest extends FormRequest
{
    public const MAX_BODY_LENGTH = 2000;

    public const MAX_IMAGES = 3;

    /**
     * Determine if the user is authorized to make this request.
     * The conversation is always the requester's own, so there is nothing to check here.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * page is the path of the page the chat was opened on. It is only stored with the first
     * message, as context for the founder. A message is text, pictures, or both; guests
     * cannot send pictures.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'body' => ['required_without:images', 'nullable', 'string', 'max:'.self::MAX_BODY_LENGTH],
            'page' => ['nullable', 'string', 'max:2048'],
            ...self::imageRules(allowed: $this->user() !== null),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return self::imageMessages();
    }

    /**
     * Up to three pictures through ImageUploadService, for the panel and the inbox.
     *
     * @return array<string, array<int, mixed>>
     */
    public static function imageRules(bool $allowed): array
    {
        if (! $allowed) {
            return ['images' => ['prohibited']];
        }

        return [
            'images' => ['nullable', 'array', 'max:'.self::MAX_IMAGES],
            'images.*' => app(ImageUploadService::class)->rules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function imageMessages(): array
    {
        return [
            'images.max' => __('chat.too_many_images', ['count' => self::MAX_IMAGES]),
            'images.prohibited' => __('chat.images_need_account'),
            ...app(ImageUploadService::class)->messages('images.*'),
        ];
    }

    /**
     * @return array<int, UploadedFile>
     */
    public function pictures(): array
    {
        return $this->file('images', []);
    }

    /**
     * The page the chat was opened on, as stored on a new conversation: the path without
     * its locale prefix, and the matched route name without its locale suffix, so
     * /fr/mes-tirelires/12 becomes /mes-tirelires/12 and localized.piggy-banks.show.
     * The inbox turns these into a readable label.
     *
     * @return array{opened_from_path: string|null, opened_from_route: string|null}
     */
    public function openedFrom(): array
    {
        $page = $this->validated('page');

        if ($page === null) {
            return ['opened_from_path' => null, 'opened_from_route' => null];
        }

        $path = '/'.ltrim((string) parse_url($page, PHP_URL_PATH), '/');
        $locales = implode('|', array_keys(config('app.available_languages', [])));

        try {
            $routeName = Route::getRoutes()->match(Request::create($path))->getName();
        } catch (Throwable) {
            $routeName = null;
        }

        return [
            'opened_from_path' => mb_substr(preg_replace("#^/({$locales})(?=/|$)#", '', $path) ?: '/', 0, 255),
            'opened_from_route' => $routeName === null ? null : preg_replace("/\.({$locales})$/", '', $routeName),
        ];
    }
}
