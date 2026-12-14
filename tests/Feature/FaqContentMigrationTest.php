<?php

use App\Enums\FaqCategory;
use App\Http\Requests\Admin\StoreFaqRequest;
use App\Models\Faq;

/**
 * The reviewed FAQ content migration (#350): every locale gets its full list, published,
 * and nothing in it would fail the admin form's dash rule. The group migration (#913) then
 * gives every row its topic group and numbers each group 1..n in page order.
 */
it('loads the reviewed FAQs for every locale', function () {
    expect(Faq::query()->where('locale', 'en')->count())->toBe(21)
        ->and(Faq::query()->where('locale', 'fr')->count())->toBe(19)
        ->and(Faq::query()->where('locale', 'tr')->count())->toBe(16)
        ->and(Faq::query()->where('is_published', false)->exists())->toBeFalse();
});

it('gives every shipped FAQ its group', function () {
    expect(Faq::query()->whereNull('category')->exists())->toBeFalse();
});

it('puts the agreed number of FAQs in each group', function (string $locale, array $counts) {
    $actual = array_map(
        fn (FaqCategory $category) => Faq::query()->where('locale', $locale)->where('category', $category)->count(),
        FaqCategory::cases(),
    );

    expect($actual)->toBe($counts);
})->with([
    'en' => ['en', [7, 5, 3, 6]],
    'fr' => ['fr', [6, 4, 3, 6]],
    'tr' => ['tr', [5, 4, 3, 4]],
]);

it('numbers each group 1..n in page order', function (string $locale) {
    foreach (FaqCategory::cases() as $category) {
        $orders = Faq::query()
            ->where('locale', $locale)
            ->where('category', $category)
            ->orderBy('sort_order')
            ->pluck('sort_order')
            ->all();

        expect($orders)->toBe(range(1, count($orders)));
    }
})->with(['en', 'fr', 'tr']);

it('keeps the order agreed for a group', function () {
    $questions = Faq::query()
        ->where('locale', 'en')
        ->where('category', FaqCategory::Account)
        ->orderBy('sort_order')
        ->pluck('question')
        ->all();

    expect($questions)->toBe([
        'I entered the wrong amount. How do I fix it?',
        'Can I change a piggy bank after creating it?',
        'Can I delete a piggy bank?',
        'What happens when I reach my goal?',
        'Can I share a piggy bank with my partner?',
        'Is my data safe, and can I delete it?',
    ]);
});

it('holds no text the admin form would reject', function () {
    Faq::query()->each(function (Faq $faq) {
        expect(preg_match(StoreFaqRequest::DASH_PATTERN, $faq->question.$faq->answer))->toBe(0)
            ->and(mb_strlen($faq->question))->toBeLessThanOrEqual(255);
    });
});
