<?php

namespace App\View\Components;

use App\Models\ChatConversation;
use App\Services\ChatBroadcastService;
use Illuminate\View\Component;
use Illuminate\View\View;

class AdminLayout extends Component
{
    /**
     * @param  bool  $flush  Drop the page padding, for screens that fill the whole content
     *                       area, such as the inbox.
     */
    public function __construct(public bool $flush = false) {}

    public function render(): View
    {
        return view('admin.layouts.app', [
            'inboxUnreadCount' => ChatConversation::unreadForAdminCount(),
            'echoSettings' => app(ChatBroadcastService::class)->echoSettings(),
        ]);
    }
}
