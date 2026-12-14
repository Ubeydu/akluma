{{--
    Shown to a user who owns no piggy banks in any status.

    Production held 17 such users out of 55 non-admin accounts when this was designed, which
    made it the second most common dashboard in the app, so it gets a designed state rather
    than the populated layout with everything switched off. The copy says what the page will
    show once there is something to show, since a first-run visitor has no way to know.

    Reuses the same <x-empty-state> component as the piggy banks and drafts lists, so all
    three read as one app, and points at the same choose-type gateway.
--}}
<x-empty-state
    :title="__('dashboard.empty_state.title')"
    :message="__('dashboard.empty_state.message')"
    :buttonText="__('dashboard.empty_state.button_text')"
    buttonLink="{{ localizedRoute('localized.create-piggy-bank.choose-type') }}"
/>
