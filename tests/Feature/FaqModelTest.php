<?php

use App\Enums\FaqCategory;
use App\Models\Faq;

/*
 * The content migration loads the real FAQs into every test database; these tests build
 * their own rows, so each starts from an empty table.
 */
beforeEach(fn () => Faq::query()->delete());

/**
 * The faqs table (#350): defaults hold on a fresh model, and the published scope returns
 * one locale's published rows in page order.
 */
it('reads the column defaults on a fresh model', function () {
    $faq = new Faq;

    expect($faq->is_published)->toBeFalse()
        ->and($faq->sort_order)->toBe(0);
});

it('keeps the defaults after an insert that omits them', function () {
    $faq = Faq::create(['question' => 'Is it free?', 'answer' => 'Yes.', 'locale' => 'en']);

    expect($faq->is_published)->toBeFalse()
        ->and($faq->sort_order)->toBe(0);
});

it('returns only published rows of the given locale, ordered by sort_order', function () {
    $second = Faq::factory()->published()->create(['sort_order' => 2]);
    $first = Faq::factory()->published()->create(['sort_order' => 1]);
    Faq::factory()->create(['sort_order' => 0]);
    Faq::factory()->published()->create(['locale' => 'fr', 'sort_order' => 0]);

    expect(Faq::query()->published('en')->pluck('id')->all())->toBe([$first->id, $second->id]);
});

it('reads the stored group back as its enum case, and no group as null', function () {
    $grouped = Faq::factory()->create(['category' => FaqCategory::Reminders]);
    $ungrouped = Faq::factory()->create(['category' => null]);

    $this->assertDatabaseHas('faqs', ['id' => $grouped->id, 'category' => 'reminders']);

    expect($grouped->fresh()->category)->toBe(FaqCategory::Reminders)
        ->and($ungrouped->fresh()->category)->toBeNull()
        ->and(Faq::factory()->create()->fresh()->category)->toBe(FaqCategory::About);
});

/**
 * The topic groups (#913): their order is the page order, and each has a heading in
 * every site language.
 */
it('lists the groups in page order', function () {
    expect(array_column(FaqCategory::cases(), 'value'))->toBe(['about', 'plans', 'reminders', 'account']);
});

it('gives each group its heading in the page language', function (string $locale, array $headings) {
    app()->setLocale($locale);

    expect(array_map(fn (FaqCategory $category) => $category->label(), FaqCategory::cases()))->toBe($headings);
})->with([
    'en' => ['en', ['About Akluma', 'Plans and saving', 'Reminders', 'Your piggy banks and account']],
    'fr' => ['fr', ["À propos d'Akluma", 'Plans et épargne', 'Rappels', 'Vos tirelires et votre compte']],
    'tr' => ['tr', ['Akluma hakkında', 'Planlar ve birikim', 'Hatırlatmalar', 'Kumbaraların ve hesabın']],
]);

it('keeps dashes out of the group headings', function (string $locale) {
    app()->setLocale($locale);

    foreach (FaqCategory::cases() as $category) {
        expect($category->label())->not->toMatch('/—|–|-/u');
    }
})->with(['en', 'fr', 'tr']);
