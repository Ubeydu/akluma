<?php

namespace App\Enums;

/**
 * Who wrote a support chat message (#771). Stored as its string value in
 * chat_messages.sender and cast by ChatMessage.
 */
enum ChatSender: string
{
    /** The user or the guest who owns the conversation. */
    case User = 'user';

    /** The founder, from the admin inbox. */
    case Admin = 'admin';
}
