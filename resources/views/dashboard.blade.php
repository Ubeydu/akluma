@section('title', __('Dashboard') . ' - ' . __('app_name'))

<x-app-layout>
    <x-slot name="header">
        <h2 class="font-semibold text-xl text-gray-900 leading-tight">
            {{ __('Dashboard') }}
        </h2>
    </x-slot>

    <div class="py-4 px-4">
        <div class="max-w-7xl mx-auto sm:px-6 lg:px-8 relative">

            @if($hasNoPiggyBanks)
                @include('partials.dashboard-first-run')
            @else
                @include('partials.dashboard-content')
                {{-- What this page counts of shared piggy banks (#576), at the foot of the page --}}
                @if($showSharedNote)
                    @include('partials.shared-piggy-banks-note', ['noteKey' => 'dashboard'])
                @endif
            @endif

        </div>
    </div>
</x-app-layout>
