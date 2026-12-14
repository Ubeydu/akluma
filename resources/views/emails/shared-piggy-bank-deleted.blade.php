<x-mail::message>
{{ __('saving_reminder_greeting', ['name' => $recipientName]) }}

{{ __($left ? 'shared_piggy_bank_deleted_email_line_1_left' : 'shared_piggy_bank_deleted_email_line_1', ['owner' => $ownerName, 'name' => $piggyBankName]) }}

{{ __('shared_piggy_bank_deleted_email_line_2', ['put_in' => $formattedPutIn, 'taken_out' => $formattedTakenOut]) }}

{{ __('shared_piggy_bank_deleted_email_line_3') }}

{{ config('app.name') }}
</x-mail::message>
