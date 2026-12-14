@if($fromLink)
    {{-- The address held the invite token. Swap it for the clean one, which shows the same invite from the session (#576). --}}
    <script>
        history.replaceState(null, '', @json(localizedRoute('localized.join')));
    </script>
@endif
