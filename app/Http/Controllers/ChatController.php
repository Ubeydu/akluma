<?php

namespace App\Http\Controllers;

use App\Enums\ChatSender;
use App\Helpers\RouteHelper;
use App\Http\Requests\ListChatMessagesRequest;
use App\Http\Requests\MarkChatReadRequest;
use App\Http\Requests\SendChatMessageRequest;
use App\Http\Requests\StartGuestChatRequest;
use App\Http\Resources\ChatMessageResource;
use App\Models\ChatConversation;
use App\Models\ChatMessage;
use App\Services\ChatBroadcastService;
use App\Services\ChatMessageWriter;
use App\Services\FounderChatNotifier;
use App\Services\FounderPresenceService;
use App\Services\GuestChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/**
 * The user side of the support chat (#771): the panel reads its conversation and sends
 * messages, for logged-in users and for guests. A conversation is created by its first
 * message, never by opening the panel.
 */
class ChatController extends Controller
{
    public function __construct(
        private GuestChatService $guestChat,
        private ChatBroadcastService $broadcasts,
        private FounderPresenceService $presence,
        private FounderChatNotifier $notifier,
        private ChatMessageWriter $writer,
    ) {}

    public function index(ListChatMessagesRequest $request): JsonResponse
    {
        $conversation = $this->conversation($request);

        $founderOnlineUntil = $this->presence->onlineUntil()?->toIso8601String();

        if ($conversation === null) {
            return response()->json(['started' => false, 'messages' => [], 'founder_online_until' => $founderOnlineUntil]);
        }

        $messages = $conversation->messages()
            ->where('id', '>', $request->validated('after') ?? 0)
            ->with('images')
            ->orderBy('id')
            ->get();

        return response()->json([
            'started' => true,
            'conversation_id' => $conversation->id,
            'messages' => ChatMessageResource::collection($messages),
            'founder_online_until' => $founderOnlineUntil,
        ]);
    }

    /**
     * A message from a logged-in user, or from a guest who already started a conversation.
     * A guest without one must go through startGuest(), which asks for an email.
     */
    public function store(SendChatMessageRequest $request): JsonResponse
    {
        $user = $request->user();

        if ($user === null) {
            $conversation = $this->guestChat->conversation($request);
            abort_if($conversation === null, 403);

            return $this->created($this->addMessage($conversation, $request->validated('body'), $request->pictures()));
        }

        $message = DB::transaction(function () use ($request, $user) {
            $conversation = ChatConversation::query()->createOrFirst(
                ['user_id' => $user->id],
                ['locale' => app()->getLocale(), ...$request->openedFrom()],
            );

            return $this->addMessage($conversation, $request->validated('body'), $request->pictures());
        });

        return $this->created($message);
    }

    /**
     * A guest's first message, with the email the founder's reply goes to. It sets the
     * cookie that lets this device return to the conversation.
     */
    public function startGuest(StartGuestChatRequest $request): JsonResponse
    {
        $existing = $this->guestChat->conversation($request);

        if ($existing !== null) {
            return $this->created($this->addMessage($existing, $request->validated('body')));
        }

        $token = $this->guestChat->newToken();

        $message = DB::transaction(function () use ($request, $token) {
            $conversation = ChatConversation::query()->create([
                'guest_email' => $request->validated('email'),
                'guest_token_hash' => GuestChatService::hash($token),
                'guest_token' => $token,
                'locale' => app()->getLocale(),
                ...$request->openedFrom(),
            ]);

            return $this->addMessage($conversation, $request->validated('body'));
        });

        return $this->created($message)->withCookie($this->guestChat->cookie($token));
    }

    /**
     * The signed link in a reply email. It puts the guest's cookie on this device and
     * opens the welcome page in the conversation's language with the chat open. A user's
     * conversation has no such link, because the user logs in instead.
     */
    public function continueGuest(Request $request, int $conversation): RedirectResponse
    {
        $found = $request->hasValidSignature() ? ChatConversation::query()->find($conversation) : null;

        // Still a guest's: put the cookie on this device and open the chat.
        if ($found !== null && $found->isGuest() && $found->guest_token !== null) {
            return redirect(RouteHelper::localizedRoute('localized.welcome', ['chat' => 'open'], $found->locale))
                ->withCookie($this->guestChat->cookie($found->guest_token));
        }

        $locale = $found?->languageCode() ?? app()->getLocale();
        $accountChat = RouteHelper::localizedRoute('localized.dashboard', ['chat' => 'open'], $locale);

        // Moved into an account when its owner signed in: the chat is there now.
        if ($found !== null) {
            if ($request->user() !== null) {
                return redirect($accountChat);
            }

            redirect()->setIntendedUrl($accountChat);

            return redirect(RouteHelper::localizedRoute('localized.login', [], $locale));
        }

        // Gone (pruned, merged) or a damaged link: never an error page, an open chat instead.
        $page = $request->user() !== null
            ? $accountChat
            : RouteHelper::localizedRoute('localized.welcome', ['chat' => 'open'], $locale);

        return redirect($page)->with('info', __('chat.link_unavailable'));
    }

    /**
     * The panel showed the founder's messages up to a given id. The panel only calls this
     * while it is open and the page is visible, so a message counts as read only when the
     * person could see it.
     */
    public function markRead(MarkChatReadRequest $request): Response
    {
        $conversation = $this->conversation($request);

        if ($conversation !== null) {
            $now = now();

            $marked = $conversation->messages()
                ->where('sender', ChatSender::Admin)
                ->where('id', '<=', $request->validated('up_to'))
                ->whereNull('read_at')
                ->update(['read_at' => $now]);

            $conversation->update(['user_last_read_at' => $now]);

            if ($marked > 0) {
                $this->broadcasts->announceRead($conversation, ChatSender::User, $request->validated('up_to'));
            }
        }

        return response()->noContent();
    }

    /**
     * The conversation of the logged-in user, or of the guest the cookie belongs to.
     */
    private function conversation(Request $request): ?ChatConversation
    {
        $user = $request->user();

        return $user !== null ? $user->chatConversation : $this->guestChat->conversation($request);
    }

    /**
     * @param  array<int, UploadedFile>  $pictures
     */
    private function addMessage(ChatConversation $conversation, ?string $body, array $pictures = []): ChatMessage
    {
        $message = $this->writer->write($conversation, ChatSender::User, $body, $pictures);

        $this->broadcasts->announce($message);
        $this->notifier->messageArrived($message);

        return $message;
    }

    private function created(ChatMessage $message): JsonResponse
    {
        return (new ChatMessageResource($message))->response()->setStatusCode(201);
    }
}
