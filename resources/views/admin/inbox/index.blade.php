<x-admin-layout flush>
    @section('title', 'Inbox')

    <div class="flex min-h-0 w-full">
        <section x-data="inboxList(@js(['url' => route('admin.inbox.list')]))"
                 class="w-full overflow-y-auto border-gray-200 lg:w-80 lg:shrink-0 lg:border-r dark:border-gray-800">
            @include('admin.inbox.partials.list')
        </section>

        <div class="hidden grow items-center justify-center text-sm text-gray-500 lg:flex dark:text-gray-400">
            Choose a conversation.
        </div>
    </div>
</x-admin-layout>
