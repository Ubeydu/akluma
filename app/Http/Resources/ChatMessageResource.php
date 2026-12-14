<?php

namespace App\Http\Resources;

use App\Models\ChatMessage;
use App\Services\ImageUploadService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A support chat message as the panel and the inbox receive it (#771).
 *
 * @mixin ChatMessage
 */
class ChatMessageResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sender' => $this->sender->value,
            'body' => $this->body,
            'created_at' => $this->created_at->toIso8601String(),
            'read_at' => $this->read_at?->toIso8601String(),
            // Links last an hour, since the bucket is private; a page open longer fetches
            // the messages again to get fresh ones.
            'images_removed' => $this->images_removed ?? 0,
            'images' => $this->whenLoaded('images', fn () => $this->images->map(fn ($image) => [
                'id' => $image->id,
                'url' => app(ImageUploadService::class)->url($image->path),
            ])->values(), []),
        ];
    }
}
