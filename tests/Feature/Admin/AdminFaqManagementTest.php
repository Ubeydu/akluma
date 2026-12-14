<?php

use App\Enums\FaqCategory;
use App\Models\Faq;
use App\Models\User;

/*
 * The content migration loads the real FAQs into every test database; these tests build
 * their own rows, so each starts from an empty table.
 */
beforeEach(fn () => Faq::query()->delete());

/**
 * The admin FAQ screens (#350). The test locale is tr, so every request names its locale
 * explicitly and nothing relies on app()->getLocale().
 */
function faqAdmin(): User
{
    return User::factory()->admin()->create();
}

/**
 * @return list<int>
 */
function faqIdsInOrder(string $locale): array
{
    return Faq::query()->where('locale', $locale)->orderBy('sort_order')->orderBy('id')->pluck('id')->all();
}

test('guests and regular users cannot access the FAQ admin', function () {
    $faq = Faq::factory()->create();

    $this->get('/admin/faqs')->assertRedirect();
    $this->post('/admin/faqs', [])->assertRedirect();

    $user = User::factory()->create();
    $this->actingAs($user)->get('/admin/faqs')->assertForbidden();
    $this->actingAs($user)->post('/admin/faqs', [])->assertForbidden();
    $this->actingAs($user)->patch("/admin/faqs/{$faq->id}/move", ['direction' => 'up'])->assertForbidden();
    $this->actingAs($user)->delete("/admin/faqs/{$faq->id}")->assertForbidden();

    expect(Faq::count())->toBe(1);
});

test('the list opens on English and shows only that language', function () {
    Faq::factory()->create(['question' => 'Is Akluma free?']);
    Faq::factory()->create(['locale' => 'fr', 'question' => 'Akluma est-il gratuit ?']);

    $this->actingAs(faqAdmin())->get('/admin/faqs')
        ->assertOk()
        ->assertSeeText('Is Akluma free?')
        ->assertDontSeeText('Akluma est-il gratuit');
});

test('the locale filter switches language and ignores unknown values', function () {
    Faq::factory()->create(['question' => 'Is Akluma free?']);
    Faq::factory()->create(['locale' => 'fr', 'question' => 'Akluma est-il gratuit ?']);
    $admin = faqAdmin();

    $this->actingAs($admin)->get('/admin/faqs?locale=fr')
        ->assertSeeText('Akluma est-il gratuit')
        ->assertDontSeeText('Is Akluma free?');

    $this->actingAs($admin)->get('/admin/faqs?locale=de')
        ->assertSeeText('Is Akluma free?');
});

test('the list shows the empty state for a language with no FAQs', function () {
    $this->actingAs(faqAdmin())->get('/admin/faqs?locale=tr')
        ->assertSeeText('No FAQs in this language yet.');
});

test('the list shows one headed table per group, in group order, and skips an empty group', function () {
    Faq::factory()->create(['category' => FaqCategory::Account, 'question' => 'Can I delete it?']);
    Faq::factory()->create(['category' => FaqCategory::About, 'question' => 'Is Akluma free?']);
    Faq::factory()->create(['category' => FaqCategory::Reminders, 'question' => 'When do emails arrive?']);

    $response = $this->actingAs(faqAdmin())->get('/admin/faqs');

    $response->assertSeeInOrder([
        '<h2', 'About Akluma', 'Is Akluma free?',
        '<h2', 'Reminders', 'When do emails arrive?',
        '<h2', 'Your piggy banks and account', 'Can I delete it?',
    ], false)
        ->assertDontSee('Plans and saving')
        ->assertDontSee('No group')
        ->assertSeeText('The arrows move a question within its group.');

    expect(substr_count($response->getContent(), '<table'))->toBe(3);
});

test('the list puts FAQs without a group last, under "No group"', function () {
    Faq::factory()->create(['category' => null, 'question' => 'An edited question?']);
    Faq::factory()->create(['category' => FaqCategory::Account, 'question' => 'Can I delete it?']);

    $this->actingAs(faqAdmin())->get('/admin/faqs')
        ->assertSeeInOrder(['Your piggy banks and account', 'Can I delete it?', 'No group', 'An edited question?']);
});

test('the list offers arrows only for moves inside a group', function () {
    $only = Faq::factory()->create(['category' => FaqCategory::About, 'sort_order' => 1]);
    $first = Faq::factory()->create(['category' => FaqCategory::Plans, 'sort_order' => 1]);
    $last = Faq::factory()->create(['category' => FaqCategory::Plans, 'sort_order' => 2]);

    $html = $this->actingAs(faqAdmin())->get('/admin/faqs')->getContent();

    expect(substr_count($html, 'aria-label="Move up"'))->toBe(1)
        ->and(substr_count($html, 'aria-label="Move down"'))->toBe(1)
        ->and(substr_count($html, route('admin.faqs.move', $only)))->toBe(0)
        ->and(substr_count($html, route('admin.faqs.move', $first)))->toBe(1)
        ->and(substr_count($html, route('admin.faqs.move', $last)))->toBe(1);
});

test('the create and edit pages render', function () {
    $faq = Faq::factory()->create(['question' => 'Is Akluma free?']);
    $admin = faqAdmin();

    $this->actingAs($admin)->get('/admin/faqs/create?locale=fr')->assertOk()->assertSeeText('Create FAQ');
    $this->actingAs($admin)->get("/admin/faqs/{$faq->id}/edit")->assertOk()->assertSee('Is Akluma free?');
});

test('admin can create a FAQ, which goes to the bottom of its group', function () {
    Faq::factory()->create(['sort_order' => 4]);

    $response = $this->actingAs(faqAdmin())->post('/admin/faqs', [
        'locale' => 'en',
        'category' => 'about',
        'question' => 'Is Akluma free?',
        'answer' => "Yes.\nNo card needed.",
        'is_published' => '1',
    ]);

    $response->assertRedirect(route('admin.faqs.index', ['locale' => 'en']));
    $faq = Faq::where('question', 'Is Akluma free?')->firstOrFail();
    expect($faq->answer)->toBe("Yes.\nNo card needed.")
        ->and($faq->is_published)->toBeTrue()
        ->and($faq->sort_order)->toBe(5);
});

test('a FAQ posted with is_published 0 is saved unpublished', function () {
    $this->actingAs(faqAdmin())->post('/admin/faqs', [
        'locale' => 'en',
        'category' => 'about',
        'question' => 'Is Akluma free?',
        'answer' => 'Yes.',
        'is_published' => '0',
    ])->assertRedirect();

    expect(Faq::firstOrFail()->is_published)->toBeFalse();
});

test('creating a FAQ validates the required fields and the locale', function () {
    $this->actingAs(faqAdmin())->post('/admin/faqs', [
        'locale' => 'de',
        'question' => '',
        'answer' => '',
    ])->assertSessionHasErrors(['locale', 'category', 'question', 'answer']);

    expect(Faq::count())->toBe(0);
});

test('creating a FAQ requires one of the groups', function (array $group) {
    $payload = ['locale' => 'en', 'question' => 'Is Akluma free?', 'answer' => 'Yes.'] + $group;

    $this->actingAs(faqAdmin())->post('/admin/faqs', $payload)->assertSessionHasErrors('category');

    expect(Faq::count())->toBe(0);
})->with([
    'no group' => [[]],
    'empty group' => [['category' => '']],
    'unknown group' => [['category' => 'pricing']],
]);

test('a missing group is reported as "Pick a group."', function () {
    $this->actingAs(faqAdmin())->post('/admin/faqs', ['locale' => 'en', 'question' => 'Is Akluma free?', 'answer' => 'Yes.'])
        ->assertSessionHasErrors(['category' => 'Pick a group.']);
});

test('the form offers the four groups, with an empty first choice only while the FAQ has none', function () {
    $grouped = Faq::factory()->create(['category' => FaqCategory::Reminders]);
    $ungrouped = Faq::factory()->create(['category' => null]);
    $admin = faqAdmin();

    $this->actingAs($admin)->get('/admin/faqs/create')
        ->assertSeeInOrder(['Pick a group', 'About Akluma', 'Plans and saving', 'Reminders', 'Your piggy banks and account']);
    $this->actingAs($admin)->get("/admin/faqs/{$ungrouped->id}/edit")->assertSee('Pick a group');
    $this->actingAs($admin)->get("/admin/faqs/{$grouped->id}/edit")
        ->assertDontSee('Pick a group')
        ->assertSee('<option value="reminders" selected>', false);
});

test('a new FAQ goes to the bottom of its own group', function () {
    Faq::factory()->create(['category' => FaqCategory::About, 'sort_order' => 9]);
    Faq::factory()->create(['category' => FaqCategory::Reminders, 'sort_order' => 2]);
    Faq::factory()->create(['locale' => 'fr', 'category' => FaqCategory::Reminders, 'sort_order' => 6]);

    $this->actingAs(faqAdmin())->post('/admin/faqs', [
        'locale' => 'en',
        'category' => 'reminders',
        'question' => 'When do reminders arrive?',
        'answer' => 'At 9 am.',
    ])->assertRedirect();

    $faq = Faq::where('question', 'When do reminders arrive?')->firstOrFail();
    expect($faq->category)->toBe(FaqCategory::Reminders)
        ->and($faq->sort_order)->toBe(3);
});

test('question and answer reject em dashes, en dashes and doubled hyphens', function (string $field, string $text) {
    $payload = ['locale' => 'en', 'category' => 'about', 'question' => 'Is Akluma free?', 'answer' => 'Yes.'];
    $payload[$field] = $text;

    $this->actingAs(faqAdmin())->post('/admin/faqs', $payload)->assertSessionHasErrors($field);

    expect(Faq::count())->toBe(0);
})->with([
    'em dash in answer' => ['answer', 'Yes — always.'],
    'en dash in answer' => ['answer', 'From 1 – 10.'],
    'doubled hyphen in answer' => ['answer', 'Yes -- always.'],
    'em dash in question' => ['question', 'Free — really?'],
]);

test('a single hyphen is accepted', function () {
    $this->actingAs(faqAdmin())->post('/admin/faqs', [
        'locale' => 'en',
        'category' => 'about',
        'question' => 'Is it a long-term tracker?',
        'answer' => 'Yes, a long-term one.',
    ])->assertSessionHasNoErrors();

    expect(Faq::count())->toBe(1);
});

test('admin can edit a FAQ and keeps its position', function () {
    $faq = Faq::factory()->published()->create(['sort_order' => 3]);

    $this->actingAs(faqAdmin())->patch("/admin/faqs/{$faq->id}", [
        'locale' => 'en',
        'category' => 'about',
        'question' => 'Is Akluma free right now?',
        'answer' => 'Yes.',
        'is_published' => '0',
    ])->assertRedirect(route('admin.faqs.index', ['locale' => 'en']));

    $faq->refresh();
    expect($faq->question)->toBe('Is Akluma free right now?')
        ->and($faq->is_published)->toBeFalse()
        ->and($faq->sort_order)->toBe(3);
});

test('moving a FAQ to another language puts it at the bottom there', function () {
    Faq::factory()->create(['locale' => 'fr', 'sort_order' => 7]);
    $faq = Faq::factory()->create(['sort_order' => 1]);

    $this->actingAs(faqAdmin())->patch("/admin/faqs/{$faq->id}", [
        'locale' => 'fr',
        'category' => 'about',
        'question' => 'Akluma est-il gratuit ?',
        'answer' => 'Oui.',
    ])->assertRedirect(route('admin.faqs.index', ['locale' => 'fr']));

    expect($faq->refresh()->sort_order)->toBe(8);
});

test('changing the group puts a FAQ at the bottom of the new group and closes the gap it left', function () {
    $first = Faq::factory()->create(['category' => FaqCategory::About, 'sort_order' => 1]);
    $moved = Faq::factory()->create(['category' => FaqCategory::About, 'sort_order' => 2]);
    $third = Faq::factory()->create(['category' => FaqCategory::About, 'sort_order' => 3]);
    Faq::factory()->create(['category' => FaqCategory::Plans, 'sort_order' => 4]);

    $this->actingAs(faqAdmin())->patch("/admin/faqs/{$moved->id}", [
        'locale' => 'en',
        'category' => 'plans',
        'question' => $moved->question,
        'answer' => $moved->answer,
    ])->assertRedirect(route('admin.faqs.index', ['locale' => 'en']));

    $moved->refresh();
    expect($moved->category)->toBe(FaqCategory::Plans)
        ->and($moved->sort_order)->toBe(5)
        ->and($first->refresh()->sort_order)->toBe(1)
        ->and($third->refresh()->sort_order)->toBe(2);
});

test('a FAQ without a group can be given one', function () {
    $faq = Faq::factory()->create(['category' => null, 'sort_order' => 12]);
    Faq::factory()->create(['category' => FaqCategory::Account, 'sort_order' => 1]);

    $this->actingAs(faqAdmin())->patch("/admin/faqs/{$faq->id}", [
        'locale' => 'en',
        'category' => 'account',
        'question' => $faq->question,
        'answer' => $faq->answer,
    ])->assertSessionHasNoErrors();

    $faq->refresh();
    expect($faq->category)->toBe(FaqCategory::Account)
        ->and($faq->sort_order)->toBe(2);
});

test('editing a FAQ requires a group', function () {
    $faq = Faq::factory()->create(['category' => FaqCategory::Plans]);

    $this->actingAs(faqAdmin())->patch("/admin/faqs/{$faq->id}", [
        'locale' => 'en',
        'category' => '',
        'question' => 'Is Akluma free?',
        'answer' => 'Yes.',
    ])->assertSessionHasErrors(['category' => 'Pick a group.']);

    expect($faq->refresh()->category)->toBe(FaqCategory::Plans);
});

test('editing a FAQ is validated like creating one', function () {
    $faq = Faq::factory()->create(['answer' => 'Yes.']);

    $this->actingAs(faqAdmin())->patch("/admin/faqs/{$faq->id}", [
        'locale' => 'en',
        'category' => 'about',
        'question' => 'Is Akluma free?',
        'answer' => 'Yes — always.',
    ])->assertSessionHasErrors('answer');

    expect($faq->refresh()->answer)->toBe('Yes.');
});

test('admin can delete a FAQ', function () {
    $faq = Faq::factory()->create(['locale' => 'fr']);

    $this->actingAs(faqAdmin())->delete("/admin/faqs/{$faq->id}")
        ->assertRedirect(route('admin.faqs.index', ['locale' => 'fr']));

    expect(Faq::count())->toBe(0);
});

test('moving up and down swaps a FAQ with its neighbour in the same language and group', function () {
    $a = Faq::factory()->create(['sort_order' => 10]);
    $b = Faq::factory()->create(['sort_order' => 20]);
    $c = Faq::factory()->create(['sort_order' => 30]);
    $french = Faq::factory()->create(['locale' => 'fr', 'sort_order' => 15]);
    $admin = faqAdmin();

    $this->actingAs($admin)->patch("/admin/faqs/{$c->id}/move", ['direction' => 'up'])
        ->assertRedirect(route('admin.faqs.index', ['locale' => 'en']));
    expect(faqIdsInOrder('en'))->toBe([$a->id, $c->id, $b->id]);

    $this->actingAs($admin)->patch("/admin/faqs/{$a->id}/move", ['direction' => 'down']);
    expect(faqIdsInOrder('en'))->toBe([$c->id, $a->id, $b->id])
        ->and($french->refresh()->sort_order)->toBe(15);
});

test('moving the first FAQ of a group up or the last down changes nothing', function () {
    $a = Faq::factory()->create(['sort_order' => 1]);
    $b = Faq::factory()->create(['sort_order' => 2]);
    $admin = faqAdmin();

    $this->actingAs($admin)->patch("/admin/faqs/{$a->id}/move", ['direction' => 'up'])->assertRedirect();
    $this->actingAs($admin)->patch("/admin/faqs/{$b->id}/move", ['direction' => 'down'])->assertRedirect();

    expect(faqIdsInOrder('en'))->toBe([$a->id, $b->id]);
});

test('a move stays inside the group and leaves the other groups alone', function () {
    $aboutLast = Faq::factory()->create(['category' => FaqCategory::About, 'sort_order' => 5]);
    $plansFirst = Faq::factory()->create(['category' => FaqCategory::Plans, 'sort_order' => 1]);
    $plansLast = Faq::factory()->create(['category' => FaqCategory::Plans, 'sort_order' => 2]);
    $remindersFirst = Faq::factory()->create(['category' => FaqCategory::Reminders, 'sort_order' => 3]);
    $admin = faqAdmin();

    $this->actingAs($admin)->patch("/admin/faqs/{$plansFirst->id}/move", ['direction' => 'up'])->assertRedirect();
    $this->actingAs($admin)->patch("/admin/faqs/{$plansLast->id}/move", ['direction' => 'down'])->assertRedirect();

    expect($plansFirst->refresh()->sort_order)->toBe(1)
        ->and($plansLast->refresh()->sort_order)->toBe(2)
        ->and($aboutLast->refresh()->sort_order)->toBe(5)
        ->and($remindersFirst->refresh()->sort_order)->toBe(3);

    $this->actingAs($admin)->patch("/admin/faqs/{$plansLast->id}/move", ['direction' => 'up']);

    expect($plansLast->refresh()->sort_order)->toBe(1)
        ->and($plansFirst->refresh()->sort_order)->toBe(2)
        ->and($aboutLast->refresh()->sort_order)->toBe(5)
        ->and($remindersFirst->refresh()->sort_order)->toBe(3);
});

test('a FAQ without a group moves only among the FAQs without a group', function () {
    $grouped = Faq::factory()->create(['category' => FaqCategory::About, 'sort_order' => 2]);
    $a = Faq::factory()->create(['category' => null, 'sort_order' => 1]);
    $b = Faq::factory()->create(['category' => null, 'sort_order' => 3]);

    $this->actingAs(faqAdmin())->patch("/admin/faqs/{$b->id}/move", ['direction' => 'up']);

    expect($b->refresh()->sort_order)->toBe(1)
        ->and($a->refresh()->sort_order)->toBe(2)
        ->and($grouped->refresh()->sort_order)->toBe(2);
});

test('moving works when FAQs share the same sort_order', function () {
    $a = Faq::factory()->create(['sort_order' => 0]);
    $b = Faq::factory()->create(['sort_order' => 0]);

    $this->actingAs(faqAdmin())->patch("/admin/faqs/{$b->id}/move", ['direction' => 'up']);

    expect(faqIdsInOrder('en'))->toBe([$b->id, $a->id]);
});

test('move rejects an unknown direction', function () {
    $faq = Faq::factory()->create();

    $this->actingAs(faqAdmin())->patch("/admin/faqs/{$faq->id}/move", ['direction' => 'sideways'])
        ->assertSessionHasErrors('direction');
});
