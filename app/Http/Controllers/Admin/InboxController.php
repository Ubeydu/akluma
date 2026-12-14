<?php

namespace App\Http\Controllers\Admin;

use App\Enums\ChatSender;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\ReplyToChatRequest;
use App\Http\Requests\ListChatMessagesRequest;
use App\Http\Resources\ChatMessageResource;
use App\Jobs\SendChatReplyEmailJob;
use App\Models\ChatConversation;
use App\Models\PiggyBank;
use App\Services\AdminMetricsService;
use App\Services\ChatBroadcastService;
use App\Services\ChatMessageWriter;
use App\Services\FounderChatNotifier;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;
use Throwable;

/**
 * The founder's side of the support chat (#771): one row per person, newest first, with
 * conversations that have unread messages in bold. There are no conversation states.
 */
class InboxController extends Controller
{
    /**
     * Readable names for the pages a chat is most often opened on. Any other page shows
     * its path.
     *
     * @var array<string, string>
     */
    private const PAGE_LABELS = [
        'localized.welcome' => 'Welcome page',
        'localized.dashboard' => 'Dashboard',
        'localized.piggy-banks.index' => 'My piggy banks',
        'localized.piggy-banks.show' => 'Piggy bank details',
        'localized.draft-piggy-banks.index' => 'My drafts',
        'localized.vaults.index' => 'My vaults',
        'localized.profile.edit' => 'Profile',
        'localized.about' => 'About',
        'localized.create-piggy-bank.choose-type' => 'Create piggy bank',
    ];

    public function index(): View
    {
        return view('admin.inbox.index', [
            'conversations' => $this->conversations(),
        ]);
    }

    /**
     * Opening a conversation marks the person's messages as read.
     */
    public function show(ChatConversation $conversation, AdminMetricsService $metrics, ChatBroadcastService $broadcasts): View
    {
        $this->markRead($conversation);

        $conversation->load(['user', 'messages' => fn ($messages) => $messages->orderBy('id')->with('images')]);

        if ($conversation->user !== null) {
            $metrics->loadUserTotals($conversation->user);
        }

        return view('admin.inbox.show', [
            'conversations' => $this->conversations(),
            'active' => $conversation,
            'openedFrom' => $this->openedFromLabel($conversation),
            'languageName' => config('app.available_languages')[$conversation->languageCode()] ?? mb_strtoupper($conversation->languageCode()),
            'echoSettings' => $broadcasts->echoSettings(),
        ]);
    }

    /**
     * The conversation list on its own, which an open inbox reloads when a message
     * arrives. $active keeps the open conversation highlighted.
     */
    public function list(Request $request): View
    {
        return view('admin.inbox.partials.list', [
            'conversations' => $this->conversations(),
            'active' => ChatConversation::query()->find($request->integer('active')),
        ]);
    }

    /**
     * The thread's messages after a given id, for an open thread catching up. The thread
     * asks only while the page is visible, so this marks the person's messages read.
     */
    public function messages(ListChatMessagesRequest $request, ChatConversation $conversation): JsonResponse
    {
        $this->markRead($conversation);

        $messages = $conversation->messages()
            ->where('id', '>', $request->validated('after') ?? 0)
            ->with('images')
            ->orderBy('id')
            ->get();

        return response()->json([
            'messages' => ChatMessageResource::collection($messages),
            'unread_conversations' => ChatConversation::unreadForAdminCount(),
        ]);
    }

    /**
     * The founder's reply. It reaches an open panel at once over Reverb.
     */
    public function reply(ReplyToChatRequest $request, ChatConversation $conversation, ChatBroadcastService $broadcasts, ChatMessageWriter $writer): JsonResponse|RedirectResponse
    {
        $message = $writer->write($conversation, ChatSender::Admin, $request->validated('body'), $request->pictures());

        $broadcasts->announce($message);
        SendChatReplyEmailJob::dispatch($message)->delay(now()->addMinutes(SendChatReplyEmailJob::DELAY_MINUTES));

        if ($request->expectsJson()) {
            return (new ChatMessageResource($message))->response()->setStatusCode(201);
        }

        return redirect()->route('admin.inbox.show', $conversation);
    }

    private function markRead(ChatConversation $conversation): void
    {
        $now = now();
        $unread = $conversation->messages()
            ->where('sender', ChatSender::User)
            ->whereNull('read_at');
        $upTo = (clone $unread)->max('id');

        if ($upTo === null) {
            return;
        }

        $unread->update(['read_at' => $now]);
        $conversation->update(['admin_last_read_at' => $now]);
        app(FounderChatNotifier::class)->conversationRead($conversation);

        app(ChatBroadcastService::class)->announceRead($conversation, ChatSender::Admin, (int) $upTo);
    }

    /**
     * @return LengthAwarePaginator<int, ChatConversation>
     */
    private function conversations(): LengthAwarePaginator
    {
        return ChatConversation::query()
            ->with(['user', 'latestMessage'])
            ->withUnreadForAdmin()
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->paginate(50)
            ->withPath(route('admin.inbox.index'));
    }

    /**
     * The page the chat was opened on, as the founder reads it: "Piggy bank details:
     * Vacances" rather than /mes-tirelires/12. Falls back to the stored path.
     */
    private function openedFromLabel(ChatConversation $conversation): ?string
    {
        $label = self::PAGE_LABELS[$conversation->opened_from_route] ?? null;

        if ($label === null) {
            return $conversation->opened_from_path;
        }

        if ($conversation->opened_from_route === 'localized.piggy-banks.show' && $conversation->user_id !== null) {
            $name = PiggyBank::query()
                ->where('user_id', $conversation->user_id)
                ->whereKey($this->routeParameter($conversation, 'piggy_id'))
                ->value('name');

            return $name === null ? $label : "{$label}: {$name}";
        }

        return $label;
    }

    private function routeParameter(ChatConversation $conversation, string $name): ?string
    {
        try {
            $path = '/'.$conversation->locale.$conversation->opened_from_path;

            return Route::getRoutes()->match(Request::create($path))->parameter($name);
        } catch (Throwable) {
            return null;
        }
    }
}
