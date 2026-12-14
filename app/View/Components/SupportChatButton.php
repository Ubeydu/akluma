<?php

namespace App\View\Components;

use App\Enums\ChatSender;
use App\Models\ChatMessage;
use App\Services\GuestChatService;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\View\Component;

/**
 * The header icon that opens the support chat (#771), with the number of founder replies
 * the person has not read yet. Headers render the icon twice (phone and wide screen), so
 * the count is queried once per request.
 */
class SupportChatButton extends Component
{
    public int $unreadCount;

    public function __construct(Request $request, GuestChatService $guestChat)
    {
        $this->unreadCount = once(fn () => $this->countUnread($request, $guestChat));
    }

    private function countUnread(Request $request, GuestChatService $guestChat): int
    {
        $user = $request->user();

        if ($user !== null) {
            return ChatMessage::query()
                ->where('sender', ChatSender::Admin)
                ->whereNull('read_at')
                ->whereHas('conversation', fn (Builder $query) => $query->where('user_id', $user->id))
                ->count();
        }

        $conversation = $guestChat->conversation($request);

        return $conversation === null ? 0 : $conversation->messages()
            ->where('sender', ChatSender::Admin)
            ->whereNull('read_at')
            ->count();
    }

    /**
     * Get the view / contents that represent the component.
     */
    public function render(): View|Closure|string
    {
        return view('components.support-chat-button');
    }
}
