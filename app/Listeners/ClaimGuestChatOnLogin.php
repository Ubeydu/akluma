<?php

namespace App\Listeners;

use App\Models\User;
use App\Services\GuestChatService;
use Illuminate\Auth\Events\Login;

/**
 * Moves the guest chat this device started into the account that signs in, when the
 * guest's email is the account's (#771). Every way in fires Login: password, Google, the
 * email code, and registration, which logs the new user in.
 */
class ClaimGuestChatOnLogin
{
    public function __construct(private GuestChatService $guestChat) {}

    public function handle(Login $event): void
    {
        if ($event->user instanceof User) {
            $this->guestChat->claim($event->user, request());
        }
    }
}
