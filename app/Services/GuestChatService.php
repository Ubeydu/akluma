<?php

namespace App\Services;

use App\Models\ChatConversation;
use App\Models\ChatMessageImage;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie as SymfonyCookie;
use Throwable;

/**
 * How a guest is recognised in the support chat (#771). A guest has no account, so their
 * conversation is found through a random token in an encrypted, HttpOnly cookie. The
 * conversation is looked up by the token's sha256 hash. An encrypted copy of the token is
 * kept as well, so the signed link in a reply email can set the same cookie on another
 * device, and every device the guest uses keeps working.
 */
class GuestChatService
{
    public const COOKIE_NAME = 'akluma_chat';

    /** Twelve months, the same as how long a guest conversation is kept after its last message. */
    public const COOKIE_MINUTES = 60 * 24 * 365;

    /**
     * The conversation the request's guest cookie belongs to, or null when there is no
     * cookie or its token matches nothing (a pruned conversation, or a forged value).
     */
    public function conversation(Request $request): ?ChatConversation
    {
        $token = $request->cookie(self::COOKIE_NAME);

        if (! is_string($token) || $token === '') {
            return null;
        }

        return ChatConversation::query()
            ->whereNull('user_id')
            ->where('guest_token_hash', self::hash($token))
            ->first();
    }

    /**
     * A new random token for a guest conversation.
     */
    public function newToken(): string
    {
        return Str::random(40);
    }

    /**
     * The link in a reply email that brings the guest back to the conversation on any
     * device. It never expires; it stops working when the conversation is deleted.
     */
    public function continueUrl(ChatConversation $conversation): string
    {
        return URL::signedRoute('chat.guest.continue', ['conversation' => $conversation->id]);
    }

    /**
     * Moves a guest's conversation into the account that just signed in on the same device
     * (#771). Both must hold: this device carries the guest cookie, and the email the guest
     * gave is the account's email. The cookie keeps a stranger who registers with someone
     * else's address (email verification is optional) from receiving their chat; the email
     * keeps a shared device from handing one person's chat to another.
     *
     * Without an account conversation the guest one becomes the account's; otherwise its
     * messages move into the account's and it is deleted. Pictures are copied to the user's
     * folder before anything in the database changes, so a storage failure leaves the
     * guest chat untouched, to be claimed at the next sign-in.
     */
    public function claim(User $user, Request $request): void
    {
        $guestConversation = $this->conversation($request);

        if ($guestConversation === null || mb_strtolower((string) $guestConversation->guest_email) !== mb_strtolower($user->email)) {
            return;
        }

        $images = ChatMessageImage::query()
            ->whereIn('chat_message_id', $guestConversation->messages()->select('id'))
            ->get();
        $copies = [];

        try {
            foreach ($images as $image) {
                $copy = "users/{$user->id}/chat/".basename($image->path);
                Storage::copy($image->path, $copy);
                $copies[$image->id] = $copy;
            }

            DB::transaction(function () use ($user, $guestConversation, $images, $copies) {
                foreach ($images as $image) {
                    $image->update(['path' => $copies[$image->id]]);
                }

                $accountConversation = $user->chatConversation()->first();

                if ($accountConversation === null) {
                    $guestConversation->update([
                        'user_id' => $user->id,
                        'guest_email' => null,
                        'guest_token_hash' => null,
                        'guest_token' => null,
                    ]);

                    return;
                }

                $guestConversation->messages()->update(['chat_conversation_id' => $accountConversation->id]);
                $accountConversation->update([
                    'last_message_at' => max($accountConversation->last_message_at, $guestConversation->last_message_at),
                ]);
                $guestConversation->delete();
            });
        } catch (Throwable $exception) {
            Storage::delete(array_values($copies));
            report($exception);

            return;
        }

        Storage::deleteDirectory(ChatConversation::GUEST_IMAGE_ROOT.'/'.$guestConversation->id);
        Cookie::queue(Cookie::forget(self::COOKIE_NAME));
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * The cookie that lets this device return to the conversation.
     */
    public function cookie(string $token): SymfonyCookie
    {
        return cookie(self::COOKIE_NAME, $token, self::COOKIE_MINUTES, httpOnly: true, sameSite: 'lax');
    }
}
