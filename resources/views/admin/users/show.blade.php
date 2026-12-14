<x-admin-layout>
    @section('title', $user->name)

    <div class="space-y-6 max-w-2xl">

        {{-- Back link --}}
        <a href="{{ route('admin.users.index') }}"
           class="inline-flex items-center gap-1 text-sm text-gray-500 hover:text-gray-700 dark:text-gray-400 dark:hover:text-gray-200">
            ← Back to Users
        </a>

        {{-- User card --}}
        <div class="rounded-xl border border-gray-200 bg-white p-6 dark:border-gray-800 dark:bg-gray-900">
            <div class="flex items-center gap-4">
                <div class="flex size-14 shrink-0 items-center justify-center rounded-full bg-violet-100 text-xl font-bold text-violet-700 dark:bg-violet-900/40 dark:text-violet-300">
                    {{ strtoupper(substr($user->name, 0, 1)) }}
                </div>
                <div>
                    <h2 class="text-xl font-bold text-gray-900 dark:text-white flex flex-wrap items-center gap-2">
                        {{ $user->name }}
                        @if($user->isAdmin())
                            <span class="inline-flex items-center rounded-full bg-violet-100 px-2 py-0.5 text-xs font-medium text-violet-700 dark:bg-violet-900/40 dark:text-violet-300">Admin</span>
                        @endif
                        @if($user->isSuspended())
                            <span class="inline-flex items-center rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium text-red-700 dark:bg-red-900/30 dark:text-red-400">Suspended</span>
                        @endif
                        @if($user->isExcludedFromMetrics())
                            <span class="inline-flex items-center rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-600 dark:bg-gray-800 dark:text-gray-300" title="Left out of every admin number">Excluded</span>
                        @endif
                    </h2>
                    <p class="flex items-center gap-1.5 text-sm text-gray-500 dark:text-gray-400">
                        {{ $user->email }}
                        @if($user->google_id)
                            <x-google-icon class="size-4 shrink-0" title="Google sign-in" />
                        @endif
                    </p>
                </div>
            </div>

            <dl class="mt-6 grid grid-cols-1 gap-4 border-t border-gray-100 pt-6 sm:grid-cols-2 dark:border-gray-800">
                <div>
                    <dt class="text-xs font-medium uppercase text-gray-400">Joined</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $user->created_at->format('M j, Y') }}</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase text-gray-400">Language</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white uppercase">{{ $user->language ?? '—' }}</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase text-gray-400">Currency</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $user->currency ?? '—' }}</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase text-gray-400">Timezone</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $user->timezone ?? '—' }}</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase text-gray-400">Piggy Banks</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $user->piggy_banks_count }} total · {{ $user->active_piggy_banks_count }} active</dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase text-gray-400">Vaults</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $user->vaults_count }} total · {{ $user->connected_piggy_banks_count }} active connected</dd>
                </div>
                @php
                    $formatLifetime = function (?int $seconds): string {
                        $seconds = $seconds ?? 0;
                        if ($seconds >= 3600) {
                            return intdiv($seconds, 3600).'h '.intdiv($seconds % 3600, 60).'m';
                        }
                        if ($seconds >= 60) {
                            return intdiv($seconds, 60).'m';
                        }

                        return $seconds.'s';
                    };
                @endphp
                <div>
                    <dt class="text-xs font-medium uppercase text-gray-400">Active Days Total</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">{{ $user->active_days_total_count }} <span class="text-xs text-gray-400">since Aug 3, 2026</span></dd>
                </div>
                <div>
                    <dt class="text-xs font-medium uppercase text-gray-400">Time Total</dt>
                    <dd class="mt-1 text-sm text-gray-900 dark:text-white">app {{ $formatLifetime($user->seconds_app_total_sum) }} · web {{ $formatLifetime($user->seconds_web_total_sum) }}</dd>
                </div>
                @if($user->isSuspended())
                    <div class="col-span-2">
                        <dt class="text-xs font-medium uppercase text-gray-400">Suspended At</dt>
                        <dd class="mt-1 text-sm text-red-600 dark:text-red-400">{{ $user->suspended_at->format('M j, Y H:i') }}</dd>
                    </div>
                @endif
            </dl>
        </div>

        {{-- Activity (last 30 days) --}}
        @php
            $formatSeconds = function (?int $seconds): string {
                $seconds = $seconds ?? 0;
                if ($seconds < 60) {
                    return $seconds.'s';
                }

                return intdiv($seconds, 60).'m';
            };
        @endphp
        <div class="rounded-xl border border-gray-200 bg-white p-6 dark:border-gray-800 dark:bg-gray-900">
            <h3 class="text-sm font-semibold text-gray-900 dark:text-white">Activity — last 30 days</h3>
            <div class="mt-4 flex flex-wrap gap-1">
                @foreach($calendar as $cell)
                    @php
                        $day = $cell['day'];
                        if (! $day) {
                            $classes = 'border border-dashed border-gray-300 dark:border-gray-700';
                            $tooltip = $cell['label'].' · no activity';
                        } elseif ($day->via_app && $day->via_web) {
                            $classes = 'bg-gradient-to-br from-violet-500 to-sky-500';
                            $tooltip = $cell['label'].' · app '.$formatSeconds($day->seconds_via_app).' · web '.$formatSeconds($day->seconds_via_web);
                        } elseif ($day->via_app) {
                            $classes = 'bg-violet-500';
                            $tooltip = $cell['label'].' · app '.$formatSeconds($day->seconds_via_app);
                        } elseif ($day->via_web) {
                            $classes = 'bg-sky-500';
                            $tooltip = $cell['label'].' · web '.$formatSeconds($day->seconds_via_web);
                        } else {
                            $classes = 'bg-gray-400 dark:bg-gray-600';
                            $tooltip = $cell['label'].' · seen, source unknown';
                        }
                    @endphp
                    <div class="size-6 rounded {{ $classes }}" title="{{ $tooltip }}"></div>
                @endforeach
            </div>
            <p class="mt-1 flex justify-between text-[10px] text-gray-400 dark:text-gray-500">
                <span>{{ $calendar->first()['label'] }}</span>
                <span>{{ $calendar->last()['label'] }}</span>
            </p>
            <div class="mt-4 flex flex-wrap gap-4 text-xs text-gray-500 dark:text-gray-400">
                <span class="inline-flex items-center gap-1.5"><span class="size-3 rounded bg-violet-500"></span> app</span>
                <span class="inline-flex items-center gap-1.5"><span class="size-3 rounded bg-sky-500"></span> web</span>
                <span class="inline-flex items-center gap-1.5"><span class="size-3 rounded bg-gradient-to-br from-violet-500 to-sky-500"></span> both</span>
                <span class="inline-flex items-center gap-1.5"><span class="size-3 rounded bg-gray-400 dark:bg-gray-600"></span> seen, source unknown</span>
                <span class="inline-flex items-center gap-1.5"><span class="size-3 rounded border border-dashed border-gray-300 dark:border-gray-700"></span> no activity</span>
            </div>
            <p class="mt-3 text-xs text-gray-400 dark:text-gray-500">
                Hover a day for time spent. A colored day with 0s is real: the visit was too short to measure, or on a page without the tracking script. Days follow the user's timezone; recording started Aug 3, 2026.
            </p>
        </div>

        {{-- Premium (#984): every grant, a gift form and revoke for gifts; shown on the admin's own account too --}}
        @php
            $inputClasses = 'mt-1 w-full rounded-lg border border-gray-300 bg-white px-3 py-2 text-sm shadow-xs focus:border-violet-500 focus:ring-violet-500 dark:border-gray-700 dark:bg-gray-950 dark:text-white dark:placeholder-gray-500';
            $hasPremium = $premiumEnd !== null;
            $canFollow = $hasPremium && $premiumEnd['ends_at'] !== null;
        @endphp
        <div id="premium" class="scroll-mt-4 rounded-xl border border-gray-200 bg-white p-6 dark:border-gray-800 dark:bg-gray-900">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <h3 class="text-sm font-semibold text-gray-900 dark:text-white">Premium</h3>
                @if(! $hasPremium)
                    <span class="inline-flex items-center rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-600 dark:bg-gray-800 dark:text-gray-300">No Premium</span>
                @elseif($premiumEnd['ends_at'] === null)
                    <span class="inline-flex items-center rounded-full bg-indigo-100 px-2 py-0.5 text-xs font-medium text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300">Active, no end date</span>
                @else
                    <span class="inline-flex items-center rounded-full bg-indigo-100 px-2 py-0.5 text-xs font-medium text-indigo-700 dark:bg-indigo-900/40 dark:text-indigo-300">Active until {{ $premiumEnd['ends_at']->format('M j, Y') }}</span>
                @endif
            </div>

            {{-- Paid subscriptions as the provider last described them (#985). Wording only: access comes from the grants below. --}}
            @if($premiumSubscriptions->isNotEmpty())
                <div class="mt-4 border-t border-gray-100 pt-4 dark:border-gray-800" data-premium-subscriptions>
                    <p class="text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Subscriptions</p>
                    <ul class="mt-2 space-y-2">
                        @foreach($premiumSubscriptions as $subscription)
                            @php
                                $status = $subscription->status;
                                $cancelling = $status === \App\Enums\PremiumSubscriptionStatus::Active && $subscription->scheduled_cancel_at !== null;
                            @endphp
                            <li class="flex items-start justify-between gap-3 rounded-lg bg-gray-50 p-3 dark:bg-gray-800/60 {{ $status === \App\Enums\PremiumSubscriptionStatus::Canceled ? 'opacity-70' : '' }}">
                                <div class="min-w-0">
                                    <p class="text-sm text-gray-900 dark:text-white">Subscription · <span class="font-mono text-xs">{{ $subscription->provider }}</span></p>
                                    <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                        @if($cancelling)
                                            Cancelled {{ $subscription->cancel_requested_at?->format('M j, Y') ?? 'date unknown' }} ·
                                        @elseif($status === \App\Enums\PremiumSubscriptionStatus::Active && $subscription->next_billed_at)
                                            Renews {{ $subscription->next_billed_at->format('M j, Y') }} ·
                                        @elseif($status === \App\Enums\PremiumSubscriptionStatus::PastDue && $subscription->past_due_since)
                                            Since {{ $subscription->past_due_since->format('M j, Y') }} ·
                                        @endif
                                        last event {{ $subscription->last_event_at->format('M j, Y H:i') }}
                                    </p>
                                    <p class="mt-0.5 break-all font-mono text-xs text-gray-500 dark:text-gray-400">{{ $subscription->provider_subscription_id }} · {{ $subscription->provider_customer_id ?? 'no customer id' }}</p>
                                </div>
                                @if($cancelling)
                                    <span class="shrink-0 rounded-full bg-amber-100 px-2 py-0.5 text-xs font-medium text-amber-800 dark:bg-amber-900/30 dark:text-amber-300">Cancels {{ $subscription->scheduled_cancel_at->format('M j, Y') }}</span>
                                @elseif($status === \App\Enums\PremiumSubscriptionStatus::Active)
                                    <span class="shrink-0 rounded-full bg-green-100 px-2 py-0.5 text-xs font-medium text-green-800 dark:bg-green-900/30 dark:text-green-300">Active</span>
                                @elseif($status === \App\Enums\PremiumSubscriptionStatus::PastDue)
                                    <span class="shrink-0 rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium text-red-700 dark:bg-red-900/30 dark:text-red-400">Past due</span>
                                @elseif($status === \App\Enums\PremiumSubscriptionStatus::Paused)
                                    <span class="shrink-0 rounded-full bg-gray-200 px-2 py-0.5 text-xs font-medium text-gray-700 dark:bg-gray-700 dark:text-gray-300">Paused</span>
                                @else
                                    <span class="shrink-0 rounded-full bg-gray-100 px-2 py-0.5 text-xs font-medium text-gray-600 dark:bg-gray-800 dark:text-gray-300">Canceled</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endif

            @if($premiumGrants->isEmpty())
                <p class="mt-4 border-t border-gray-100 pt-4 text-sm text-gray-400 dark:border-gray-800">No grants yet.</p>
            @else
                <ul class="mt-4 divide-y divide-gray-100 border-t border-gray-100 dark:divide-gray-800 dark:border-gray-800" data-premium-grants>
                    @foreach($premiumGrants as $grant)
                        @php
                            $isGift = $grant->source === \App\Enums\PremiumGrantSource::Gift;
                            $isOver = $grant->ends_at !== null && $grant->ends_at->isPast();
                        @endphp
                        <li class="py-3" x-data="{ revoking: @js((int) old('revoking') === $grant->id) }">
                            <div class="flex items-start justify-between gap-3 {{ $grant->revoked_at || $isOver ? 'opacity-60' : '' }}">
                                <div class="min-w-0">
                                    <p class="text-sm text-gray-900 dark:text-white {{ $grant->revoked_at ? 'line-through' : '' }}">
                                        {{ $isGift ? 'Gift' : 'Purchase' }} ·
                                        <span class="font-mono text-xs">{{ $isGift ? $grant->campaign : $grant->provider }}</span>
                                    </p>
                                    <p class="mt-0.5 text-xs text-gray-500 dark:text-gray-400">
                                        {{ $grant->starts_at->format('M j, Y') }} → {{ $grant->ends_at?->format('M j, Y') ?? 'no end' }}
                                    </p>
                                    <p class="mt-0.5 break-words text-xs text-gray-400">
                                        @if($isGift)
                                            {{ $grant->grantedBy ? 'by '.$grant->grantedBy->name : 'by command' }}@if($grant->note) · “{{ $grant->note }}”@endif
                                        @else
                                            <span class="font-mono">{{ $grant->provider_reference }}</span>
                                        @endif
                                    </p>
                                    @if($grant->revoked_at)
                                        <p class="mt-0.5 break-words text-xs text-red-600 dark:text-red-400">Revoked {{ $grant->revoked_at->format('M j, Y') }}: {{ $grant->revoke_reason }}</p>
                                    @endif
                                </div>
                                @if($grant->revoked_at)
                                    <span class="shrink-0 rounded-full bg-red-100 px-2 py-0.5 text-xs font-medium text-red-700 dark:bg-red-900/30 dark:text-red-400">Revoked</span>
                                @elseif($isOver)
                                    <span class="shrink-0 text-xs text-gray-400">Ended</span>
                                @elseif($isGift)
                                    <button type="button" x-on:click="revoking = ! revoking"
                                            class="shrink-0 cursor-pointer rounded-lg border border-gray-300 px-3 py-1 text-xs font-medium text-gray-700 hover:bg-gray-50 transition-colors dark:border-gray-700 dark:text-gray-300 dark:hover:bg-gray-800">
                                        Revoke
                                    </button>
                                @else
                                    <span class="shrink-0 text-xs text-gray-400">refund via provider</span>
                                @endif
                            </div>
                            @if($isGift && ! $grant->revoked_at && ! $isOver)
                                <form x-show="revoking" x-cloak method="POST"
                                      action="{{ route('admin.users.premium-grants.revoke', [$user, $grant]) }}"
                                      class="mt-2 rounded-lg bg-gray-50 p-2 dark:bg-gray-800/60">
                                    @csrf @method('PATCH')
                                    <input type="hidden" name="revoking" value="{{ $grant->id }}">
                                    <div class="flex gap-2">
                                        <input type="text" name="reason" required maxlength="255" placeholder="Reason (required)"
                                               value="{{ (int) old('revoking') === $grant->id ? old('reason') : '' }}"
                                               class="min-w-0 flex-1 rounded-md border border-gray-300 bg-white px-2 py-1 text-xs dark:border-gray-700 dark:bg-gray-950 dark:text-white">
                                        <button type="submit"
                                                class="shrink-0 cursor-pointer rounded-md bg-red-600 px-3 py-1 text-xs font-medium text-white hover:bg-red-700 transition-colors">
                                            Confirm revoke
                                        </button>
                                    </div>
                                    @if((int) old('revoking') === $grant->id)
                                        @error('reason')
                                            <p class="mt-1 text-xs text-red-500">{{ $message }}</p>
                                        @enderror
                                    @endif
                                </form>
                            @endif
                        </li>
                    @endforeach
                </ul>
            @endif

            <details class="mt-4 border-t border-gray-100 pt-4 dark:border-gray-800" @if($errors->hasAny(['months', 'starts', 'campaign', 'note'])) open @endif>
                <summary class="cursor-pointer text-sm font-medium text-violet-700 dark:text-violet-300">Gift Premium</summary>
                <form method="POST" action="{{ route('admin.users.premium-grants.store', $user) }}" class="mt-4 space-y-4">
                    @csrf
                    <div class="grid grid-cols-2 gap-3">
                        <label class="block">
                            <span class="text-xs font-medium uppercase text-gray-400">Months</span>
                            <input type="number" name="months" min="1" max="120" required value="{{ old('months', 1) }}" class="{{ $inputClasses }}">
                            @error('months')
                                <span class="mt-1 block text-xs text-red-500">{{ $message }}</span>
                            @enderror
                        </label>
                        <label class="block">
                            <span class="text-xs font-medium uppercase text-gray-400">Campaign</span>
                            <input type="text" name="campaign" maxlength="64" required placeholder="x-thread-nov" value="{{ old('campaign') }}" class="{{ $inputClasses }} font-mono">
                            @error('campaign')
                                <span class="mt-1 block text-xs text-red-500">{{ $message }}</span>
                            @enderror
                        </label>
                    </div>
                    <fieldset>
                        <legend class="text-xs font-medium uppercase text-gray-400">Starts</legend>
                        <label class="mt-2 flex items-center gap-2 text-sm text-gray-900 dark:text-white">
                            <input type="radio" name="starts" value="now" @checked(old('starts', 'now') === 'now')> Now
                        </label>
                        @if($canFollow)
                            <label class="mt-1 flex items-center gap-2 text-sm text-gray-900 dark:text-white">
                                <input type="radio" name="starts" value="after_current" @checked(old('starts') === 'after_current')>
                                When current Premium ends ({{ $premiumEnd['ends_at']->format('M j, Y') }})
                            </label>
                        @endif
                    </fieldset>
                    <label class="block">
                        <span class="text-xs font-medium uppercase text-gray-400">Note (only admins see it)</span>
                        <textarea name="note" rows="2" maxlength="1000" class="{{ $inputClasses }}">{{ old('note') }}</textarea>
                    </label>
                    <label class="flex items-center gap-2 text-sm text-gray-900 dark:text-white">
                        <input type="checkbox" name="notify" value="1" @checked(old('notify', $errors->any() ? null : '1'))> Email the user
                    </label>
                    <button type="submit"
                            class="w-full cursor-pointer rounded-lg bg-violet-600 px-4 py-2 text-sm font-medium text-white hover:bg-violet-700 transition-colors sm:w-auto">
                        Gift Premium
                    </button>
                </form>
            </details>
        </div>

        {{-- Actions --}}
        @if(!$user->is(auth()->user()))
            <div class="flex flex-wrap gap-3">

                @if($user->isSuspended())
                    <form method="POST" action="{{ route('admin.users.unsuspend', $user) }}">
                        @csrf @method('PATCH')
                        <button type="submit"
                                class="cursor-pointer rounded-lg bg-green-600 px-4 py-2 text-sm font-medium text-white hover:bg-green-700 transition-colors">
                            Unsuspend User
                        </button>
                    </form>
                @else
                    <form method="POST" action="{{ route('admin.users.suspend', $user) }}">
                        @csrf @method('PATCH')
                        <button type="submit"
                                class="cursor-pointer rounded-lg bg-amber-500 px-4 py-2 text-sm font-medium text-white hover:bg-amber-600 transition-colors">
                            Suspend User
                        </button>
                    </form>
                @endif

                @if($user->isExcludedFromMetrics())
                    <form method="POST" action="{{ route('admin.users.include', $user) }}">
                        @csrf @method('PATCH')
                        <button type="submit"
                                class="cursor-pointer rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 transition-colors dark:border-gray-700 dark:text-gray-300 dark:hover:bg-gray-800">
                            Count in Metrics
                        </button>
                    </form>
                @else
                    <form method="POST" action="{{ route('admin.users.exclude', $user) }}">
                        @csrf @method('PATCH')
                        <button type="submit"
                                class="cursor-pointer rounded-lg border border-gray-300 px-4 py-2 text-sm font-medium text-gray-700 hover:bg-gray-50 transition-colors dark:border-gray-700 dark:text-gray-300 dark:hover:bg-gray-800">
                            Exclude from Metrics
                        </button>
                    </form>
                @endif

                <form method="POST" action="{{ route('admin.users.destroy', $user) }}"
                      onsubmit="return confirm('Permanently delete ' + @js($user->name) + '? This cannot be undone.')">
                    @csrf @method('DELETE')
                    <button type="submit"
                            class="cursor-pointer rounded-lg bg-red-600 px-4 py-2 text-sm font-medium text-white hover:bg-red-700 transition-colors">
                        Delete User
                    </button>
                </form>

            </div>
        @else
            <p class="text-sm text-gray-400">You cannot modify your own account.</p>
        @endif

    </div>
</x-admin-layout>
