<?php

use App\Http\Controllers\Admin\CohortController;
use App\Http\Controllers\Admin\FaqController;
use App\Http\Controllers\Admin\FounderPresenceController;
use App\Http\Controllers\Admin\InboxController;
use App\Http\Controllers\Admin\PremiumGrantController;
use App\Http\Controllers\Admin\StatsController;
use App\Http\Controllers\Admin\UserController;
use Illuminate\Support\Facades\Route;

Route::prefix('admin')
    ->name('admin.')
    ->middleware(['auth', 'ensure.admin'])
    ->group(function () {
        Route::get('/', [StatsController::class, 'index'])->name('stats');

        Route::get('/users', [UserController::class, 'index'])->name('users.index');
        Route::get('/users/{user}', [UserController::class, 'show'])->name('users.show');
        Route::patch('/users/{user}/suspend', [UserController::class, 'suspend'])->name('users.suspend');
        Route::patch('/users/{user}/unsuspend', [UserController::class, 'unsuspend'])->name('users.unsuspend');
        Route::patch('/users/{user}/exclude', [UserController::class, 'exclude'])->name('users.exclude');
        Route::patch('/users/{user}/include', [UserController::class, 'include'])->name('users.include');
        Route::delete('/users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
        Route::post('/users/{user}/premium-grants', [PremiumGrantController::class, 'store'])->name('users.premium-grants.store');
        Route::patch('/users/{user}/premium-grants/{grant}/revoke', [PremiumGrantController::class, 'revoke'])->name('users.premium-grants.revoke');

        Route::get('/cohorts', [CohortController::class, 'index'])->name('cohorts.index');
        Route::post('/cohorts', [CohortController::class, 'store'])->name('cohorts.store');
        Route::get('/cohorts/{cohort}', [CohortController::class, 'show'])->name('cohorts.show');
        Route::patch('/cohorts/{cohort}', [CohortController::class, 'update'])->name('cohorts.update');
        Route::delete('/cohorts/{cohort}', [CohortController::class, 'destroy'])->name('cohorts.destroy');
        Route::post('/cohorts/{cohort}/entries', [CohortController::class, 'storeEntries'])->name('cohorts.entries.store');
        Route::delete('/cohorts/{cohort}/entries/{entry}', [CohortController::class, 'destroyEntry'])
            ->scopeBindings()
            ->name('cohorts.entries.destroy');

        Route::get('/inbox', [InboxController::class, 'index'])->name('inbox.index');
        Route::get('/inbox/list', [InboxController::class, 'list'])->name('inbox.list');
        Route::post('/inbox/presence', FounderPresenceController::class)->name('inbox.presence');
        Route::get('/inbox/{conversation}', [InboxController::class, 'show'])
            ->missing(fn () => redirect()->route('admin.inbox.index')->with('error', 'That conversation no longer exists.'))
            ->name('inbox.show');
        Route::get('/inbox/{conversation}/messages', [InboxController::class, 'messages'])->name('inbox.messages');
        Route::post('/inbox/{conversation}/messages', [InboxController::class, 'reply'])->name('inbox.reply');

        Route::get('/faqs', [FaqController::class, 'index'])->name('faqs.index');
        Route::get('/faqs/create', [FaqController::class, 'create'])->name('faqs.create');
        Route::post('/faqs', [FaqController::class, 'store'])->name('faqs.store');
        Route::get('/faqs/{faq}/edit', [FaqController::class, 'edit'])->name('faqs.edit');
        Route::patch('/faqs/{faq}', [FaqController::class, 'update'])->name('faqs.update');
        Route::delete('/faqs/{faq}', [FaqController::class, 'destroy'])->name('faqs.destroy');
        Route::patch('/faqs/{faq}/move', [FaqController::class, 'move'])->name('faqs.move');
    });
