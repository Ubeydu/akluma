@props(['plan', 'model' => 'plan', 'keepClass' => 'text-blue-700', 'cards' => false])

{{-- The two plan choices a money move can carry (#1105): keep the plan, or change the pending
     savings so the plan ends at the goal. `plan` names an Alpine expression holding what the
     money preview returns as `plan`, and `model` the Alpine variable holding the picked value.
     The Add Money dialog shows them as rows under "Extra money"; the Take Out confirmation
     shows them as cards. Each label covers only its title: the "new amounts" link sits beside
     it and must not select the radio. The page shows what the server sent and does no arithmetic. --}}
<template x-if="{{ $plan }}">
    <fieldset class="flex flex-col gap-3 text-left">
        <div @class(['flex items-start', 'gap-3 rounded-xl border-2 p-4' => $cards, 'min-h-11 gap-2.5' => ! $cards])
             @if($cards) :class="{{ $model }} === 'keep' ? 'border-blue-600' : 'border-gray-200'" @endif>
            <input type="radio" name="money_plan" id="money-plan-keep" value="keep" x-model="{{ $model }}"
                   class="mt-0.5 h-5 w-5 shrink-0 cursor-pointer text-blue-600 border-gray-300 focus:ring-0 focus:ring-offset-0 focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-blue-500">
            <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                <label for="money-plan-keep" @class(['cursor-pointer font-semibold text-gray-900', 'text-[15px]' => ! $cards]) x-text="{{ $plan }}.keep.label"></label>
                <span class="text-sm font-semibold {{ $keepClass }}" x-text="{{ $plan }}.keep.result"></span>
            </div>
        </div>

        <div @class(['flex items-start', 'gap-3 rounded-xl border-2 p-4' => $cards, 'gap-2.5' => ! $cards])
             @if($cards) :class="{{ $model }} === {{ $plan }}.change.value ? 'border-blue-600' : 'border-gray-200'" @endif>
            <input type="radio" name="money_plan" id="money-plan-change" :value="{{ $plan }}.change.value" x-model="{{ $model }}"
                   class="mt-0.5 h-5 w-5 shrink-0 cursor-pointer text-blue-600 border-gray-300 focus:ring-0 focus:ring-offset-0 focus-visible:ring-2 focus-visible:ring-offset-2 focus-visible:ring-blue-500">
            <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                <label for="money-plan-change" @class(['cursor-pointer font-semibold text-gray-900', 'text-[15px]' => ! $cards]) x-text="{{ $plan }}.change.label"></label>
                <span class="text-sm font-semibold text-green-700" x-text="{{ $plan }}.change.result"></span>
                <x-spread-amounts :detail="$plan.'.change.detail'" box-class="border-gray-200 bg-gray-50" sentence-inside />
                <span x-show="{{ $model }} === {{ $plan }}.change.value" class="text-sm text-gray-600">{{ __('skip_dialog_unchanged') }}</span>
            </div>
        </div>
    </fieldset>
</template>
