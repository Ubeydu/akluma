<?php

namespace App\Services;

use App\Enums\PiggyBankEventType;
use App\Models\PiggyBank;
use App\Models\PiggyBankInvite;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Who is in a shared piggy bank (#576): joining through an invite link, and the reasons a
 * link can be refused.
 */
class SharedPiggyBankService
{
    public const REFUSED_OWNER = 'owner';

    public const REFUSED_MEMBER = 'member';

    public const REFUSED_USED = 'used';

    public const REFUSED_CANCELLED = 'cancelled';

    public const REFUSED_EXPIRED = 'expired';

    public const REFUSED_CLOSED = 'closed';

    public const REFUSED_FULL = 'full';

    /** Why someone left, kept in the event's context. */
    public const REASON_LEFT = 'left';

    public const REASON_ACCOUNT_DELETED = 'account_deleted';

    public function __construct(private PiggyBankEventService $events) {}

    /**
     * Why this link cannot take this person, or null when it can. A signed-out visitor is
     * judged on the link and the piggy bank alone; owner and member are known only once
     * they sign in. Being already in the piggy bank comes first, so someone who opens the
     * link they used is told they are in rather than that it was used.
     */
    public function refusal(PiggyBankInvite $invite, ?User $user): ?string
    {
        $piggyBank = $invite->piggyBank;

        if ($user !== null && $user->id === $piggyBank->user_id) {
            return self::REFUSED_OWNER;
        }

        if ($user !== null && $piggyBank->hasMember($user)) {
            return self::REFUSED_MEMBER;
        }

        return match (true) {
            $invite->accepted_at !== null => self::REFUSED_USED,
            $invite->revoked_at !== null => self::REFUSED_CANCELLED,
            $invite->expires_at->isPast() => self::REFUSED_EXPIRED,
            ! $piggyBank->isClassic() || $piggyBank->status !== 'active' => self::REFUSED_CLOSED,
            $piggyBank->members()->count() >= PiggyBank::MAX_MEMBERS => self::REFUSED_FULL,
            default => null,
        };
    }

    /**
     * Add the person to the piggy bank and use up the link. Every refusal is checked again
     * with the invite and the piggy bank locked, so two people opening one link, or two
     * links racing for the last place, cannot both get in. Returns the refusal, or null
     * once the person has joined.
     */
    public function join(PiggyBankInvite $invite, User $user, string $name): ?string
    {
        return DB::transaction(function () use ($invite, $user, $name) {
            $invite = PiggyBankInvite::whereKey($invite->id)->lockForUpdate()->firstOrFail();
            $piggyBank = PiggyBank::whereKey($invite->piggy_bank_id)->lockForUpdate()->firstOrFail();
            $invite->setRelation('piggyBank', $piggyBank);

            $refusal = $this->refusal($invite, $user);

            if ($refusal !== null) {
                return $refusal;
            }

            $user->forceFill(['name' => $name])->save();

            $piggyBank->members()->attach($user->id, ['joined_at' => now()]);

            // Set by the first join only and never cleared, so it is assigned rather than
            // mass-filled: shared_at is deliberately not in PiggyBank::$fillable
            if (! $piggyBank->isShared()) {
                $piggyBank->shared_at = now();
                $piggyBank->save();
            }

            $invite->forceFill([
                'accepted_by_user_id' => $user->id,
                'accepted_at' => now(),
                'token_encrypted' => null,
            ])->save();

            $this->events->record($piggyBank, PiggyBankEventType::MemberJoined, null, ['member_user_id' => $user->id], ['invite_id' => $invite->id]);

            return null;
        });
    }

    /**
     * Pass the piggy bank to the member who joined first (then the lowest member row), when
     * its owner leaves or deletes their account. That member stops being a member and
     * becomes the owner. The classic reminder is switched off, because it was the old
     * owner's rule, and the old owner's pending links are cancelled, because the new owner
     * never chose them. The event keeps the old owner's name, so the sharing card can say
     * who left even after that account is gone. Returns the new owner, or null when nobody
     * is left to take over.
     */
    public function handOver(PiggyBank $piggyBank, string $reason): ?User
    {
        return DB::transaction(function () use ($piggyBank, $reason) {
            $piggyBank = PiggyBank::whereKey($piggyBank->id)->lockForUpdate()->firstOrFail();
            $previousOwner = $piggyBank->user;

            $newOwner = $piggyBank->members()
                ->orderBy('piggy_bank_members.joined_at')
                ->orderBy('piggy_bank_members.id')
                ->first();

            if ($newOwner === null) {
                return null;
            }

            $piggyBank->members()->detach($newOwner->id);

            // user_id moves only here, so it is assigned rather than mass-filled
            $piggyBank->user_id = $newOwner->id;
            $piggyBank->classic_reminder_enabled = false;
            $piggyBank->save();

            $piggyBank->invites()->pending()->get()->each->revoke();

            $this->events->record(
                $piggyBank,
                PiggyBankEventType::OwnershipTransferred,
                ['owner_user_id' => $previousOwner->id],
                ['owner_user_id' => $newOwner->id],
                ['reason' => $reason, 'previous_owner_name' => $previousOwner->name],
            );

            return $newOwner;
        });
    }

    /**
     * Before an account is deleted (profile page or admin panel): hand over every piggy bank
     * it owns that has members, and log its leaving every piggy bank it has joined. The
     * member rows themselves go with the account, by cascade.
     */
    public function releaseAccount(User $user): void
    {
        foreach ($user->piggyBanks()->whereHas('members')->get() as $piggyBank) {
            $this->handOver($piggyBank, self::REASON_ACCOUNT_DELETED);
        }

        foreach ($user->sharedPiggyBanks()->get() as $piggyBank) {
            $this->events->record(
                $piggyBank,
                PiggyBankEventType::MemberLeft,
                null,
                ['member_user_id' => $user->id],
                ['reason' => self::REASON_ACCOUNT_DELETED, 'member_name' => $user->name],
            );
        }
    }

    /**
     * Everything the sharing card on a classic piggy bank page shows the viewer (#576), or
     * null when the card has nothing to show: a piggy bank nobody joined is shown only to
     * its owner while it is active. Pending links, with their URLs, are the owner's only.
     *
     * @return array{
     *     isOwner: bool,
     *     owner: User,
     *     members: Collection<int, User>,
     *     nextOwner: ?User,
     *     pendingInvites: Collection<int, array{invite: PiggyBankInvite, url: string}>,
     *     newInvite: ?array{invite: PiggyBankInvite, url: string},
     *     canInvite: bool,
     *     placesLeft: int,
     *     handover: ?array{newOwnerName: string, previousOwnerName: string, at: Carbon, newOwnerIsViewer: bool},
     *     reminderOffNote: bool,
     * }|null
     */
    public function sharingCard(PiggyBank $piggyBank, User $viewer, ?int $newInviteId = null): ?array
    {
        $isOwner = $viewer->id === $piggyBank->user_id;

        if (! $piggyBank->isClassic() || (! $piggyBank->isShared() && ! ($isOwner && $piggyBank->status === 'active'))) {
            return null;
        }

        $members = $piggyBank->members()
            ->orderBy('piggy_bank_members.joined_at')
            ->orderBy('piggy_bank_members.id')
            ->get();

        $pendingInvites = $isOwner
            ? $piggyBank->invites()->pending()->orderBy('created_at')->orderBy('id')->get()
                ->map(fn (PiggyBankInvite $invite) => [
                    'invite' => $invite,
                    'url' => localizedRoute('localized.join.link', ['token' => $invite->token_encrypted]),
                ])
            : collect();

        $placesLeft = max(0, PiggyBank::MAX_MEMBERS - $members->count() - $pendingInvites->count());

        $transfer = $piggyBank->events()
            ->where('event_type', PiggyBankEventType::OwnershipTransferred)
            ->latest('id')
            ->first();

        $handover = $transfer === null ? null : [
            'newOwnerName' => $piggyBank->user->name,
            'previousOwnerName' => $transfer->context['previous_owner_name'] ?? '',
            'at' => $transfer->created_at,
            'newOwnerIsViewer' => ($transfer->new_values['owner_user_id'] ?? null) === $viewer->id,
        ];

        return [
            'isOwner' => $isOwner,
            'owner' => $piggyBank->user,
            'members' => $members,
            'nextOwner' => $members->first(),
            'pendingInvites' => $pendingInvites,
            'newInvite' => $pendingInvites->first(fn (array $pending) => $pending['invite']->id === $newInviteId),
            'canInvite' => $isOwner && $placesLeft > 0 && Gate::forUser($viewer)->allows('share', $piggyBank),
            'placesLeft' => $placesLeft,
            'handover' => $handover,
            'reminderOffNote' => $isOwner
                && $transfer !== null
                && ($transfer->new_values['owner_user_id'] ?? null) === $viewer->id
                && ! $piggyBank->classic_reminder_enabled,
        ];
    }

    /**
     * "Who put in what" on a shared piggy bank (#576): each person's money put in and taken
     * out, summed from the ledger rows they made. The owner comes first, then the members in
     * the order they joined, then people who left or were removed (their account still
     * names them, marked as left), then one "Deleted account" line for rows whose account was
     * deleted. A
     * person in the piggy bank who has not moved money yet shows with zeros. The put-in
     * totals minus the taken-out totals equal the balance.
     *
     * @return Collection<int, array{name: ?string, left: bool, deletedAccount: bool, putIn: float, takenOut: float}>
     */
    public function contributions(PiggyBank $piggyBank): Collection
    {
        $totals = $this->ledgerTotalsByMaker($piggyBank);

        $people = collect([$piggyBank->user])->concat(
            $piggyBank->members()->orderBy('piggy_bank_members.joined_at')->orderBy('piggy_bank_members.id')->get()
        );

        $leftIds = $totals->keys()->filter()->diff($people->pluck('id'));
        $people = $people->concat(User::whereKey($leftIds->all())->orderBy('name')->get());

        $rows = $people->map(fn (User $user) => [
            'name' => $user->name,
            'left' => $leftIds->contains($user->id),
            'deletedAccount' => false,
            'putIn' => (float) ($totals[$user->id]->put_in ?? 0),
            'takenOut' => (float) ($totals[$user->id]->taken_out ?? 0),
        ]);

        if ($totals->has(0)) {
            $rows->push([
                'name' => null,
                'left' => false,
                'deletedAccount' => true,
                'putIn' => (float) $totals[0]->put_in,
                'takenOut' => (float) $totals[0]->taken_out,
            ]);
        }

        return $rows->values();
    }

    /**
     * Everyone other than the owner who loses something when the piggy bank is deleted
     * (#839): the current members in the order they joined, then people who left or were
     * removed and still have ledger rows in it, by name, marked as left. Each comes with the
     * money they put in and took out. Rows of a deleted account have nobody to tell and are left out, and a
     * piggy bank that was never shared returns nobody.
     *
     * @return Collection<int, array{user: User, left: bool, putIn: float, takenOut: float}>
     */
    public function deletionStakeholders(PiggyBank $piggyBank): Collection
    {
        if (! $piggyBank->isShared()) {
            return collect();
        }

        $totals = $this->ledgerTotalsByMaker($piggyBank);

        $members = $piggyBank->members()
            ->orderBy('piggy_bank_members.joined_at')
            ->orderBy('piggy_bank_members.id')
            ->get();

        $leftIds = $totals->keys()->filter()->diff($members->pluck('id'))->diff([$piggyBank->user_id]);

        return $members
            ->concat(User::whereKey($leftIds->all())->orderBy('name')->get())
            ->map(fn (User $user) => [
                'user' => $user,
                'left' => $leftIds->contains($user->id),
                'putIn' => (float) ($totals[$user->id]->put_in ?? 0),
                'takenOut' => (float) ($totals[$user->id]->taken_out ?? 0),
            ])
            ->values();
    }

    /**
     * Money put in and taken out per maker, from the piggy bank's ledger rows, keyed by the
     * maker's user id. Rows whose account was deleted are summed under the key 0.
     *
     * @return Collection<int, object{user_id: ?int, put_in: string, taken_out: string}>
     */
    private function ledgerTotalsByMaker(PiggyBank $piggyBank): Collection
    {
        return $piggyBank->transactions()
            ->selectRaw('user_id, SUM(CASE WHEN amount > 0 THEN amount ELSE 0 END) AS put_in, SUM(CASE WHEN amount < 0 THEN -amount ELSE 0 END) AS taken_out')
            ->groupBy('user_id')
            ->get()
            ->keyBy(fn ($row) => $row->user_id ?? 0);
    }

    /**
     * What deleting this account would do to shared piggy banks (#576), for the delete form:
     * each piggy bank it owns with members, and the member who would become its owner (the
     * same choice handOver() makes), and each piggy bank it has joined, with its owner.
     *
     * @return array{handedOver: Collection<int, array{name: string, newOwner: string}>, left: Collection<int, array{name: string, owner: string}>}
     */
    public function accountReleasePreview(User $user): array
    {
        $handedOver = $user->piggyBanks()->whereHas('members')->orderBy('name')->get()
            ->map(fn (PiggyBank $piggyBank) => [
                'name' => $piggyBank->name,
                'newOwner' => $piggyBank->members()
                    ->orderBy('piggy_bank_members.joined_at')
                    ->orderBy('piggy_bank_members.id')
                    ->first()
                    ->name,
            ]);

        $left = $user->sharedPiggyBanks()->with('user')->orderBy('name')->get()
            ->map(fn (PiggyBank $piggyBank) => [
                'name' => $piggyBank->name,
                'owner' => $piggyBank->user->name,
            ]);

        return ['handedOver' => $handedOver, 'left' => $left];
    }

    /**
     * A member leaves. Their ledger rows stay in the piggy bank under their name.
     */
    public function leave(PiggyBank $piggyBank, User $member): void
    {
        DB::transaction(function () use ($piggyBank, $member) {
            $piggyBank->members()->detach($member->id);

            $this->events->record($piggyBank, PiggyBankEventType::MemberLeft, null, ['member_user_id' => $member->id], ['reason' => self::REASON_LEFT]);
        });
    }

    /**
     * The owner removes a member. Their ledger rows stay in the piggy bank under their name.
     */
    public function remove(PiggyBank $piggyBank, User $member): void
    {
        DB::transaction(function () use ($piggyBank, $member) {
            $piggyBank->members()->detach($member->id);

            $this->events->record($piggyBank, PiggyBankEventType::MemberRemoved, null, ['member_user_id' => $member->id]);
        });
    }
}
