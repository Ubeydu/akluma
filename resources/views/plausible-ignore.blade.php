{{--
    Hidden page that stops Plausible counting this browser (#776). Standalone on purpose:
    both layouts include the Plausible partial, and this page must not send a visit.
    English only, like the other /stats routes, because only the owner opens it.
--}}
<!DOCTYPE html>
<html lang="en">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="robots" content="noindex, nofollow">

        <title>{{ config('app.name') }}</title>

        @vite(['resources/css/app.css'])
    </head>
    <body class="font-sans text-akluma-navy antialiased bg-akluma-lavender">
        <div class="min-h-screen flex flex-col items-center px-4 pt-9 pb-6 sm:justify-center sm:pt-6">
            <div class="w-full sm:max-w-md px-6 py-7 bg-white rounded-[20px] shadow-[0_1px_2px_rgba(31,33,66,0.06),0_12px_32px_rgba(31,33,66,0.08)]">
                <h1 class="text-lg font-semibold">Plausible on this browser</h1>

                <p id="plausible-ignore-status" class="mt-3 text-sm text-gray-700">Checking this browser…</p>

                <x-primary-button type="button" id="plausible-ignore-toggle" class="mt-5 hidden">
                    Count this browser again
                </x-primary-button>
            </div>
        </div>

        <script>
            (function () {
                var status = document.getElementById('plausible-ignore-status');
                var toggle = document.getElementById('plausible-ignore-toggle');

                function render() {
                    var ignored = localStorage.getItem('plausible_ignore') === 'true';

                    status.textContent = ignored
                        ? 'This browser is ignored. Plausible does not count your visits from it.'
                        : 'This browser is counted. Plausible counts your logged-out visits from it.';
                    toggle.textContent = ignored ? 'Count this browser again' : 'Ignore this browser';
                    toggle.classList.remove('hidden');
                }

                try {
                    localStorage.setItem('plausible_ignore', 'true');
                    render();

                    toggle.addEventListener('click', function () {
                        if (localStorage.getItem('plausible_ignore') === 'true') {
                            localStorage.removeItem('plausible_ignore');
                        } else {
                            localStorage.setItem('plausible_ignore', 'true');
                        }

                        render();
                    });
                } catch (e) {
                    status.textContent = 'This browser blocks storage for this site, so the setting could not be saved.';
                }
            })();
        </script>
    </body>
</html>
