<?php

use App\Models\ChatConversation;
use App\Models\User;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Broadcast;

/*
 * One private channel per support chat conversation (#771). It admits the conversation's
 * user, the guest whose cookie belongs to it (the chat-guest guard, see AppServiceProvider),
 * and an admin. The callback takes Authenticatable rather than User, so the guest path
 * passes the type check.
 */
Broadcast::channel('chat.conversation.{conversation}', function (Authenticatable $chatter, ChatConversation $conversation) {
    if ($chatter instanceof User) {
        return $chatter->isAdmin() || $conversation->user_id === $chatter->id;
    }

    return $chatter instanceof GenericUser
        && $conversation->isGuest()
        && $chatter->chat_conversation_id === $conversation->id;
}, ['guards' => ['web', 'chat-guest']]);

/*
 * The founder's inbox (#771): every admin page listens, so the sidebar count and an open
 * inbox list change as messages arrive.
 */
Broadcast::channel('chat.inbox', fn (Authenticatable $chatter) => $chatter instanceof User && $chatter->isAdmin());
