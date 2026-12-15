# Akluma

Akluma is a savings-goal tracker, live at [akluma.com](https://akluma.com) and on Google Play. A user sets a goal, either on a schedule with reminders or as a simple piggy bank they add to by hand, and follows it to the end. The app runs in English, Turkish and French and handles 152 currencies. On 15 December 2026 it had 201 registered users.

I build and run it on my own, using Claude Code as my main development tool. Development since November 2024 continues in a private repository; this is a published snapshot of it.

## Where to look

These are the parts of the code that carry the most weight. Each one runs in production.

- **Support chat.** Users and guests write to me from any page, and I answer from an admin inbox. Messages arrive live over Laravel Reverb. A reply still unread after ten minutes goes out by email in the person's language, and a Reverb outage never blocks a message from being saved. See `app/Http/Controllers/ChatController.php`, `app/Services/GuestChatService.php` and `app/Services/ChatBroadcastService.php`.
- **Billing and webhooks.** Premium is sold through Paddle Billing, integrated by hand with no SDK. Webhooks pass a signature check before anything is read. Events that arrive out of order are skipped instead of applied, and a second subscription bought by someone who already pays raises an alert. A refund that leaves no paid period cancels the subscription through a queued job. Access is decided by the app's own grants table, never by a call to the payment provider during a request. See `app/Http/Middleware/VerifyPaddleSignature.php`, `app/Services/PaddleWebhookHandler.php` and `app/Jobs/CancelRefundedPaddleSubscriptionJob.php`.
- **Reminders and email.** Saving reminders are queued jobs, sent through Postmark in each user's language and time zone, and every reminder email carries a one-click stop link. See `app/Jobs/SendSavingReminderJob.php` and `app/Mail/`.
- **Admin tools.** User management, Premium grants, cohorts, a weekly metrics email and an FAQ editor, all behind `routes/admin.php`.
- **Localized routing.** Every route exists in three languages with translated URL slugs, for example `/en/dashboard` and `/fr/tableau-de-bord`. See `app/Services/LocalizedRouteService.php` and `config/route-slugs.php`.

## Tests

The suite has about 4,600 Pest tests and runs in under a minute in parallel. Production deploys run the full suite first and stop on a failure.

## Writing

Three posts from building Akluma, each about a problem that looked like one thing and turned out to be another:

- [The Feedback Google Couldn't See](docs/blog/posts/2026-09-22-the-feedback-google-couldnt-see.md)
- [Reading the Laravel Session Without Saving It](docs/blog/posts/2026-10-13-reading-the-laravel-session-without-saving-it.md)
- [A Green Deploy That Ships the Old PHP](docs/blog/posts/2026-10-22-green-deploy-ships-old-php.md)

## Stack

- PHP 8.5 and Laravel 13
- MySQL 8
- Blade, Alpine.js 3 and Tailwind CSS 4, built with Vite
- Pest 5 for tests
- Laravel Reverb for the live chat
- Postmark for email, Paddle Billing for payments
- Hosted on Fly.io (`Dockerfile`, `fly.*.toml`, `.fly/`)

## Run it locally

The project uses Laravel Sail (Docker) for PHP and MySQL. Node runs on the host.

```bash
cp .env.example .env
composer install
./vendor/bin/sail up -d
./vendor/bin/sail artisan key:generate
./vendor/bin/sail artisan migrate --seed
npm ci
npm run dev
```

The app is then on http://localhost.

## Run the tests

Tests need a MySQL database named `akluma2_testing` and built front-end assets. Copy `.env.testing.example` to `.env.testing`, set `APP_KEY` and the database credentials, then:

```bash
npm run build
./vendor/bin/sail artisan test --parallel
```

Run the tests inside Sail. A few timezone and currency-name tests expect the ICU version in the Sail image and fail with a newer ICU on the host.

All rights reserved. Published for review only.
