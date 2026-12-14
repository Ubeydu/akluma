<?php

namespace App\Http\Controllers;

use App\Enums\Feature;
use App\Helpers\RouteHelper;
use App\Http\Requests\JoinPiggyBankRequest;
use App\Http\Requests\StorePiggyBankInviteRequest;
use App\Models\PiggyBank;
use App\Models\PiggyBankInvite;
use App\Services\SharedPiggyBankService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * Every action of a shared piggy bank (#576): invite links, joining, leaving and removing
 * a member. storeInvite() is the one action the paid plan will gate (#41), so its check
 * stays the single place that decides who may invite.
 */
class PiggyBankShareController extends Controller
{
    /**
     * The id of the invite a visitor opened, kept until they join or the link is refused.
     */
    public const PENDING_INVITE_SESSION_KEY = 'pending_piggy_bank_invite';

    /**
     * Create an invite link. Pending links and members together never exceed
     * PiggyBank::MAX_MEMBERS, so every pending link has a place waiting for it.
     */
    public function storeInvite(StorePiggyBankInviteRequest $request, $piggy_id): RedirectResponse
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('share', $piggyBank)) {
            abort(403);
        }

        // The paid entry point of sharing (#951). Joining stays free.
        if (! $request->user()->canUse(Feature::SharedPiggyBankInvites)) {
            return $this->backToSharing($piggyBank)->with('error', __('share_invite_premium'));
        }

        $placesTaken = $piggyBank->members()->count() + $piggyBank->invites()->pending()->count();

        if ($placesTaken >= PiggyBank::MAX_MEMBERS) {
            return $this->backToSharing($piggyBank)
                ->with('error', __('share_invite_no_places', ['max' => PiggyBank::MAX_MEMBERS]));
        }

        [$invite] = PiggyBankInvite::issue($piggyBank, $request->user(), $request->validated('label'));

        return $this->backToSharing($piggyBank)
            ->with('new_invite_id', $invite->id)
            ->with('success', __('share_invite_created'));
    }

    /**
     * Cancel a pending link. Owner only, like everything that reshapes who is in it.
     */
    public function destroyInvite($piggy_id, $invite_id): RedirectResponse
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('update', $piggyBank)) {
            abort(403);
        }

        $piggyBank->invites()->pending()->findOrFail($invite_id)->revoke();

        return $this->backToSharing($piggyBank)->with('success', __('share_invite_cancelled'));
    }

    /**
     * The invite page. Opened from a link (/join/{token}) it is rendered at that address,
     * so a chat app's preview robot, which has no session, can read the owner's name in
     * the preview tags. The page then swaps the address for the clean /join with
     * history.replaceState(), and loads no analytics, so the token stays out of the
     * history and out of third-party hands. The invite's id is kept in the session, which
     * /join, the Join form and every sign-in path read.
     */
    public function showJoin(SharedPiggyBankService $sharing, ?string $token = null): Response
    {
        $fromLink = $token !== null;

        $invite = $fromLink
            ? PiggyBankInvite::where('token_hash', PiggyBankInvite::hashToken($token))->first()
            : PiggyBankInvite::find(session(self::PENDING_INVITE_SESSION_KEY));

        if ($invite === null) {
            session()->forget(self::PENDING_INVITE_SESSION_KEY);

            return $this->joinResponse(response()->view('piggy-banks.join-invalid', [], 404));
        }

        $user = auth()->user();
        $refusal = $sharing->refusal($invite, $user);

        if ($refusal === null) {
            session()->put(self::PENDING_INVITE_SESSION_KEY, $invite->id);
        } else {
            session()->forget(self::PENDING_INVITE_SESSION_KEY);
        }

        if ($fromLink) {
            request()->attributes->set('without_analytics', true);
        }

        $view = $user === null ? 'piggy-banks.join-guest' : 'piggy-banks.join';

        return $this->joinResponse(response()->view($view, [
            'invite' => $invite,
            'piggyBank' => $invite->piggyBank,
            'owner' => $invite->piggyBank->user,
            'refusal' => $refusal,
            'fromLink' => $fromLink,
            'memberSince' => $refusal === SharedPiggyBankService::REFUSED_MEMBER
                ? $invite->piggyBank->members()->whereKey($user->id)->first()?->pivot->joined_at
                : null,
        ]));
    }

    /**
     * Join the piggy bank whose invite the session holds, saving the name the others will see.
     */
    public function acceptJoin(JoinPiggyBankRequest $request, SharedPiggyBankService $sharing): RedirectResponse
    {
        $invite = PiggyBankInvite::find(session(self::PENDING_INVITE_SESSION_KEY));

        if ($invite === null) {
            return redirect(localizedRoute('localized.join'));
        }

        $refusal = $sharing->join($invite, $request->user(), $request->validated('name'));

        if ($refusal !== null) {
            // The page shows why, judged again on the fresh state
            return redirect(localizedRoute('localized.join'));
        }

        session()->forget(self::PENDING_INVITE_SESSION_KEY);
        $piggyBank = $invite->piggyBank;

        return redirect(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]))
            ->with('success', __('join_success', ['name' => $piggyBank->name]));
    }

    /**
     * Where a sign-in goes when the visitor opened an invite link first: back to the invite
     * page, in the user's language. Every sign-in finisher calls this after the classic
     * piggy bank stash and before redirect()->intended(), as guest-sign-in-resume.md lists.
     */
    public static function pendingInviteRedirect(?string $language = null): ?RedirectResponse
    {
        if (! session()->has(self::PENDING_INVITE_SESSION_KEY)) {
            return null;
        }

        return redirect(RouteHelper::localizedRoute('localized.join', [], $language));
    }

    /**
     * Leave a shared piggy bank. A member simply leaves. The owner hands the piggy bank to
     * the member who joined first; an owner nobody has joined cannot leave, and cancels
     * instead. Either way the money they moved stays in it under their name.
     */
    public function leave(SharedPiggyBankService $sharing, $piggy_id): RedirectResponse
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);
        $user = auth()->user();

        if ($user->id === $piggyBank->user_id) {
            $newOwner = $sharing->handOver($piggyBank, SharedPiggyBankService::REASON_LEFT);

            if ($newOwner === null) {
                return $this->backToSharing($piggyBank)->with('error', __('share_owner_cannot_leave'));
            }

            return redirect(localizedRoute('localized.piggy-banks.index'))
                ->with('success', __('share_left_owner', ['name' => $piggyBank->name, 'new_owner' => $newOwner->name]))
                ->with('success_duration', 7000);
        }

        if (! $piggyBank->hasMember($user)) {
            abort(403);
        }

        $sharing->leave($piggyBank, $user);

        return redirect(localizedRoute('localized.piggy-banks.index'))
            ->with('success', __('share_left_member', ['name' => $piggyBank->name]))
            ->with('success_duration', 7000);
    }

    /**
     * The owner removes a member.
     */
    public function removeMember(SharedPiggyBankService $sharing, $piggy_id, $user_id): RedirectResponse
    {
        $piggyBank = PiggyBank::findOrFail($piggy_id);

        if (! Gate::allows('update', $piggyBank)) {
            abort(403);
        }

        $member = $piggyBank->members()->whereKey($user_id)->firstOrFail();
        $sharing->remove($piggyBank, $member);

        return $this->backToSharing($piggyBank)->with('success', __('share_member_removed', ['member' => $member->name]));
    }

    /**
     * The address is a secret while it holds a token: no referrer leaves the page, nothing
     * caches it, and search engines leave it alone.
     */
    private function joinResponse(Response $response): Response
    {
        return $response->withHeaders([
            'Referrer-Policy' => 'no-referrer',
            'Cache-Control' => 'no-store, private',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    private function backToSharing(PiggyBank $piggyBank): RedirectResponse
    {
        return redirect()->to(localizedRoute('localized.piggy-banks.show', ['piggy_id' => $piggyBank->id]).'#sharing');
    }
}
