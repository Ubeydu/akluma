# Akluma

Akluma is a savings-goal tracker, live at [akluma.com](https://akluma.com). A user sets a goal, either on a schedule with reminders or as a simple piggy bank they add to by hand, and follows it to the end. The app runs in English, Turkish and French, handles 152 currencies, and is also published on Google Play.

Development since November 2024 continues in a private repository; this is a published snapshot of it.

## Stack

- PHP 8.5 and Laravel 13
- MySQL 8
- Blade, Alpine.js 3 and Tailwind CSS 4, built with Vite
- Pest 5 for tests
- Laravel Reverb for the live support chat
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
