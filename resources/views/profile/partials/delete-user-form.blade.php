<section class="space-y-6">
    <header>
        <h2 class="text-lg font-medium text-gray-900">
            {{ __('Delete Account') }}
        </h2>

        <p class="mt-1 text-sm text-gray-600">
            {{ __('Once your account is deleted, all of its resources and data will be permanently deleted. Before deleting your account, please download any data or information that you wish to retain.') }}
        </p>
    </header>

    <x-danger-button
        x-data=""
        x-on:click.prevent="$dispatch('open-modal', 'confirm-user-deletion')"
    >{{ __('Delete Account') }}</x-danger-button>

    <x-modal name="confirm-user-deletion" :show="$errors->userDeletion->isNotEmpty()" focusable>
        <form method="post" action="{{ route('localized.profile.destroy.' . app()->getLocale(), ['locale' => app()->getLocale()]) }}" class="p-6">
            @csrf
            @method('delete')

            <h2 class="text-lg font-medium text-gray-900">
                {{ __('Are you sure you want to delete your account?') }}
            </h2>

            {{-- What happens to shared piggy banks (#576) --}}
            @php
                $hasSharedRelease = isset($sharedRelease) && ($sharedRelease['handedOver']->isNotEmpty() || $sharedRelease['left']->isNotEmpty());
            @endphp
            @if($hasSharedRelease)
                <div class="mt-4 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm text-amber-900" data-delete-shared>
                    <p class="font-semibold">{{ __('delete_shared_title') }}</p>
                    @if($sharedRelease['handedOver']->isNotEmpty())
                        <p class="mt-2">{{ __('delete_shared_handover_intro') }}</p>
                        <ul class="mt-1 list-disc space-y-1 pl-5">
                            @foreach($sharedRelease['handedOver'] as $handedOver)
                                <li>{{ __('delete_shared_handover_item', ['name' => $handedOver['name'], 'new_owner' => $handedOver['newOwner']]) }}</li>
                            @endforeach
                        </ul>
                    @endif
                    @foreach($sharedRelease['left'] as $left)
                        {{-- "also" only follows a list of piggy banks that pass on --}}
                        <p class="mt-2">{{ __($sharedRelease['handedOver']->isNotEmpty() ? 'delete_shared_leave_item' : 'delete_shared_leave_item_only', ['name' => $left['name'], 'owner' => $left['owner']]) }}</p>
                    @endforeach
                    <p class="mt-2">{{ __('delete_shared_money') }}</p>
                </div>
            @endif

            @if (auth()->user()->hasPassword())
                <p class="mt-1 text-sm text-gray-600">
                    {{ __('Once your account is deleted, all of its resources and data will be permanently deleted. Please enter your password to confirm you would like to permanently delete your account.') }}
                </p>
                @if($hasSharedRelease)
                    <p class="mt-1 text-sm text-gray-600" data-delete-shared-kept>{{ __('delete_shared_kept') }}</p>
                @endif

                <div class="mt-6">
                    <x-input-label for="password" value="{{ __('Password') }}" class="sr-only" />

                    <x-auth.password-input
                        id="password"
                        name="password"
                        variant="app"
                        wrapper-class="w-3/4"
                        autocomplete="current-password"
                        placeholder="{{ __('Password') }}"
                    />

                    <x-auth.input-error :messages="$errors->userDeletion->get('password')" class="mt-2" />
                </div>
            @else
                <p class="mt-1 text-sm text-gray-600">
                    {{ __('Once your account is deleted, all of its resources and data will be permanently deleted. Please type DELETE to confirm.') }}
                </p>
                @if($hasSharedRelease)
                    <p class="mt-1 text-sm text-gray-600" data-delete-shared-kept>{{ __('delete_shared_kept') }}</p>
                @endif

                <div class="mt-6">
                    <x-input-label for="delete_confirmation" value="{{ __('Type DELETE to confirm') }}" class="sr-only" />

                    <x-text-input
                        id="delete_confirmation"
                        name="delete_confirmation"
                        type="text"
                        class="mt-1 block w-3/4"
                        placeholder="{{ __('Type DELETE to confirm') }}"
                    />

                    <x-input-error :messages="$errors->userDeletion->get('delete_confirmation')" class="mt-2" />
                </div>
            @endif

            <div class="mt-6 flex justify-end">
                <x-secondary-button x-on:click="$dispatch('close')">
                    {{ __('Cancel') }}
                </x-secondary-button>

                <x-danger-button class="ms-3">
                    {{ __('Delete Account') }}
                </x-danger-button>
            </div>
        </form>
    </x-modal>
</section>
