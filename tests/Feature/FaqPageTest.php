<?php

use App\Enums\FaqCategory;
use App\Models\Faq;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/*
 * The content migration loads the real FAQs into every test database; these tests build
 * their own rows, so each starts from an empty table.
 */
beforeEach(fn () => Faq::query()->delete());

/**
 * The public FAQ page (#350): one URL per locale, published rows of that locale only,
 * rendered escaped, with FAQPage JSON-LD and a closing button into the chat. Since #913 the
 * rows sit under their topic groups, in group order and then sort_order, with topic links
 * that jump to each group.
 */

/**
 * @return array<string, mixed>|null
 */
function faqSchemaFrom(TestResponse $response): ?array
{
    if (! preg_match('#<script type="application/ld\+json">(.*?)</script>#s', $response->getContent(), $match)) {
        return null;
    }

    $decoded = json_decode($match[1], true);

    return ($decoded['@type'] ?? null) === 'FAQPage' ? $decoded : null;
}

it('loads the page in each locale with its own title and heading', function (string $url, string $title, string $heading) {
    $this->get($url)
        ->assertOk()
        ->assertSee($title)
        ->assertSee($heading);
})->with([
    'english' => ['/en/faq', 'Savings Tracker FAQ - Akluma', 'Frequently Asked Questions'],
    'turkish' => ['/tr/sss', 'Sıkça Sorulan Sorular - Akluma', 'Akluma hakkında, kayıt olmadan önce'],
    'french' => ['/fr/questions-frequentes', "Questions fréquentes sur le suivi d'épargne en ligne - Akluma", 'avant et après l'],
]);

it('renders the meta description in each locale', function (string $url, string $description) {
    $this->get($url)->assertOk()->assertSee($description);
})->with([
    'english' => ['/en/faq', 'Answers about Akluma, the free online savings tracker'],
    'turkish' => ['/tr/sss', 'Akluma hakkında sık sorulan sorular'],
    'french' => ['/fr/questions-frequentes', "Tout sur Akluma, le suivi d'épargne en ligne gratuit"],
]);

it('shows only published FAQs of the page locale, in group order and then sort_order', function (string $locale, string $url) {
    Faq::factory()->published()->create(['locale' => $locale, 'category' => FaqCategory::Plans, 'question' => 'Third question', 'sort_order' => 1]);
    Faq::factory()->published()->create(['locale' => $locale, 'category' => FaqCategory::About, 'question' => 'Second question', 'sort_order' => 2]);
    Faq::factory()->published()->create(['locale' => $locale, 'category' => FaqCategory::About, 'question' => 'First question', 'sort_order' => 1]);
    Faq::factory()->create(['locale' => $locale, 'question' => 'Draft question']);
    Faq::factory()->published()->create([
        'locale' => $locale === 'en' ? 'fr' : 'en',
        'question' => 'Other language question',
    ]);

    $this->get($url)
        ->assertOk()
        ->assertSeeInOrder(['First question', 'Second question', 'Third question'])
        ->assertDontSee('Draft question')
        ->assertDontSee('Other language question');
})->with([
    'english' => ['en', '/en/faq'],
    'turkish' => ['tr', '/tr/sss'],
    'french' => ['fr', '/fr/questions-frequentes'],
]);

it('shows each group as a heading over its questions, in group order, in the page language', function (string $locale, string $url, array $headings) {
    foreach (array_reverse(FaqCategory::cases()) as $category) {
        Faq::factory()->published()->create(['locale' => $locale, 'category' => $category, 'question' => "Question about {$category->value}"]);
    }

    $expected = [];
    foreach (FaqCategory::cases() as $index => $category) {
        array_push(
            $expected,
            '<section',
            'id="topic-'.$category->value.'"',
            'aria-labelledby="topic-'.$category->value.'-h"',
            '<h2 id="topic-'.$category->value.'-h"',
            e($headings[$index]),
            '<details',
            "Question about {$category->value}",
        );
    }

    $response = $this->get($url)->assertOk()->assertSeeInOrder($expected, false);

    expect(substr_count($response->getContent(), '<h2 id="topic-'))->toBe(4);
})->with([
    'english' => ['en', '/en/faq', ['About Akluma', 'Plans and saving', 'Reminders', 'Your piggy banks and account']],
    'turkish' => ['tr', '/tr/sss', ['Akluma hakkında', 'Planlar ve birikim', 'Hatırlatmalar', 'Kumbaraların ve hesabın']],
    'french' => ['fr', '/fr/questions-frequentes', ["À propos d'Akluma", 'Plans et épargne', 'Rappels', 'Vos tirelires et votre compte']],
]);

it('links each group from a row of topic links under the intro', function (string $url, string $label) {
    Faq::factory()->published()->create(['locale' => substr($url, 1, 2), 'category' => FaqCategory::About]);
    Faq::factory()->published()->create(['locale' => substr($url, 1, 2), 'category' => FaqCategory::Reminders]);

    $response = $this->get($url)->assertOk();
    $html = $response->getContent();

    $response->assertSeeInOrder([
        '<h1',
        '<nav aria-label="'.$label.'"',
        'href="#topic-about"',
        'href="#topic-reminders"',
        '</nav>',
        'id="topic-about"',
        'id="topic-reminders"',
    ], false);

    preg_match_all('/href="#(topic-[a-z]+)"/', $html, $links);
    expect($links[1])->toBe(['topic-about', 'topic-reminders']);

    foreach ($links[1] as $target) {
        expect(substr_count($html, 'id="'.$target.'"'))->toBe(1);
    }
})->with([
    'english' => ['/en/faq', 'Topics'],
    'turkish' => ['/tr/sss', 'Konular'],
    'french' => ['/fr/questions-frequentes', 'Thèmes'],
]);

it('renders neither a heading nor a topic link for a group with no published FAQ', function () {
    Faq::factory()->published()->create(['category' => FaqCategory::About]);
    Faq::factory()->create(['category' => FaqCategory::Plans]);

    $this->get('/en/faq')
        ->assertOk()
        ->assertSee('About Akluma')
        ->assertDontSee('Plans and saving')
        ->assertDontSee('topic-plans')
        ->assertDontSee('Reminders')
        ->assertDontSee('Your piggy banks and account');
});

it('shows a FAQ without a group after the groups, with no heading and no topic link', function () {
    Faq::factory()->published()->create(['category' => null, 'question' => 'Edited question', 'sort_order' => 1]);
    Faq::factory()->published()->create(['category' => FaqCategory::Account, 'question' => 'Account question', 'sort_order' => 9]);

    $response = $this->get('/en/faq')->assertOk();

    $response->assertSeeInOrder(['Your piggy banks and account', 'Account question', '<section', 'Edited question'], false);

    expect(substr_count($response->getContent(), '<h2 id="topic-'))->toBe(1)
        ->and(substr_count($response->getContent(), 'href="#topic-'))->toBe(1)
        ->and(array_column(faqSchemaFrom($response)['mainEntity'], 'name'))->toBe(['Account question', 'Edited question']);
});

it('keeps the search field hidden until JavaScript runs, with every answer still in the HTML', function () {
    Faq::factory()->published()->create(['category' => FaqCategory::About, 'answer' => 'Answer about Akluma.']);
    Faq::factory()->published()->create(['category' => FaqCategory::Reminders, 'answer' => 'Answer about reminders.']);

    $response = $this->get('/en/faq')->assertOk();

    $response->assertSeeInOrder([
        '<div x-cloak',
        '<label for="faq-search"',
        '<input id="faq-search" type="search"',
        '</div>',
        '<p role="status" x-cloak',
        '<nav aria-label="Topics"',
    ], false)
        ->assertSee('Answer about Akluma.')
        ->assertSee('Answer about reminders.');

    expect(substr_count($response->getContent(), '<details data-faq-row'))->toBe(2)
        ->and(substr_count($response->getContent(), 'data-faq-question'))->toBe(2)
        ->and(substr_count($response->getContent(), 'data-faq-answer'))->toBe(2)
        ->and(substr_count($response->getContent(), 'data-faq-group'))->toBe(2);
});

it('renders the search strings in the page language', function (string $url, array $strings) {
    Faq::factory()->published()->create(['locale' => substr($url, 1, 2)]);

    $response = $this->get($url)->assertOk();

    foreach ($strings as $string) {
        $response->assertSee($string);
    }

    $response->assertSeeInOrder(['x-cloak x-show="none"', $strings[5], $strings[6], "\$dispatch('open-support-chat')"], false);
})->with([
    'english' => ['/en/faq', [
        'Search the questions', 'Clear the search', '1 question matches', ':count questions match',
        'Topics', 'No question matches that search.', 'Try another word, or ask me in the chat below.',
    ]],
    'turkish' => ['/tr/sss', [
        'Sorularda ara', 'Aramayı temizle', '1 soru bulundu', ':count soru bulundu',
        'Konular', 'Bu aramayla eşleşen soru yok.', 'Başka bir kelime dene ya da aşağıdaki sohbetten bana yaz.',
    ]],
    'french' => ['/fr/questions-frequentes', [
        'Rechercher dans les questions', 'Effacer la recherche', '1 question correspond', ':count questions correspondent',
        'Thèmes', 'Aucune question ne correspond à cette recherche.', 'Essayez un autre mot, ou posez votre question dans la discussion ci-dessous.',
    ]],
]);

it('hands the search its match count labels, with French in the singular at 0 and at 1', function (string $url, array $labels) {
    Faq::factory()->published()->create(['locale' => substr($url, 1, 2)]);

    preg_match('#x-data="faqSearch\\(JSON\\.parse\\(\'(.*?)\'\\)\\)"#', $this->get($url)->assertOk()->getContent(), $match);

    expect(json_decode(json_decode('"'.$match[1].'"'), true))->toBe(['labels' => $labels]);
})->with([
    'english' => ['/en/faq', ['zero' => '0 questions match', 'one' => '1 question matches', 'other' => ':count questions match']],
    'turkish' => ['/tr/sss', ['zero' => '0 soru bulundu', 'one' => '1 soru bulundu', 'other' => ':count soru bulundu']],
    'french' => ['/fr/questions-frequentes', ['zero' => '0 question correspond', 'one' => '1 question correspond', 'other' => ':count questions correspondent']],
]);

it('styles the search highlight under the name the search registers it with', function () {
    expect(file_get_contents(resource_path('js/faq-search.js')))->toContain("const HIGHLIGHT = 'faq-search';")
        ->and(file_get_contents(resource_path('css/app.css')))->toContain('::highlight(faq-search)');
});

it('keeps dashes out of the group, topic and search strings', function (string $locale) {
    $strings = collect(json_decode(file_get_contents(lang_path($locale.'.json')), true))
        ->filter(fn (string $text, string $key) => str_starts_with($key, 'faq.category.')
            || str_starts_with($key, 'faq.search_')
            || $key === 'faq.topics_label');

    expect($strings)->toHaveCount(13);

    $strings->each(fn (string $text) => expect($text)->not->toMatch('/—|–|--| - /u'));
})->with(['en', 'fr', 'tr']);

it('keeps the page light only', function () {
    Faq::factory()->published()->create();

    preg_match('#<h1.*?google-play-badge#s', $this->get('/en/faq')->getContent(), $page);

    expect($page[0])->not->toContain('dark:');
});

it('puts each FAQ in a details element with the answer in the HTML', function () {
    Faq::factory()->published()->create(['question' => 'Is Akluma free?', 'answer' => 'Yes, right now.']);

    $this->get('/en/faq')
        ->assertOk()
        ->assertSee('<details', false)
        ->assertSee('Is Akluma free?')
        ->assertSee('Yes, right now.');
});

it('keeps line breaks in answers through whitespace-pre-line', function () {
    Faq::factory()->published()->create(['answer' => "First line.\nSecond line."]);

    $this->get('/en/faq')
        ->assertSee('whitespace-pre-line', false)
        ->assertSee("First line.\nSecond line.", false);
});

it('renders question and answer text escaped', function () {
    Faq::factory()->published()->create([
        'question' => 'Is <b>this</b> bold?',
        'answer' => '<script>alert(1)</script> & more',
    ]);

    $this->get('/en/faq')
        ->assertOk()
        ->assertSee('Is &lt;b&gt;this&lt;/b&gt; bold?', false)
        ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt; &amp; more', false)
        ->assertDontSee('<script>alert(1)', false)
        ->assertDontSee('<b>this</b>', false);
});

it('puts a no-break space before French ? ! : and ;', function () {
    Faq::factory()->published()->create([
        'locale' => 'fr',
        'question' => 'Akluma est-il gratuit ?',
        'answer' => 'Oui ! Deux choses : rien ; tout.',
    ]);

    $this->get('/fr/questions-frequentes')
        ->assertSee("Akluma est-il gratuit\u{00A0}?")
        ->assertSee("Oui\u{00A0}! Deux choses\u{00A0}: rien\u{00A0}; tout.")
        ->assertDontSee('Akluma est-il gratuit ?');
});

it('leaves English punctuation spacing as typed', function () {
    Faq::factory()->published()->create(['question' => 'Is it free ?']);

    $this->get('/en/faq')->assertSee('Is it free ?');
});

it('emits FAQPage JSON-LD built from the published FAQs', function () {
    Faq::factory()->published()->create(['question' => 'Is Akluma free?', 'answer' => 'Yes.', 'sort_order' => 1]);
    Faq::factory()->published()->create(['question' => 'Which currencies?', 'answer' => 'Many.', 'sort_order' => 2]);
    Faq::factory()->create(['question' => 'Draft question']);

    $schema = faqSchemaFrom($this->get('/en/faq'));

    expect($schema['mainEntity'])->toHaveCount(2)
        ->and($schema['mainEntity'][0])->toBe([
            '@type' => 'Question',
            'name' => 'Is Akluma free?',
            'acceptedAnswer' => ['@type' => 'Answer', 'text' => 'Yes.'],
        ])
        ->and($schema['mainEntity'][1]['name'])->toBe('Which currencies?');
});

it('lists every published FAQ in the JSON-LD, in the order the page shows them', function () {
    Faq::factory()->published()->create(['category' => FaqCategory::Account, 'question' => 'Fourth', 'sort_order' => 1]);
    Faq::factory()->published()->create(['category' => FaqCategory::Reminders, 'question' => 'Third', 'sort_order' => 1]);
    Faq::factory()->published()->create(['category' => FaqCategory::About, 'question' => 'Second', 'sort_order' => 2]);
    Faq::factory()->published()->create(['category' => FaqCategory::About, 'question' => 'First', 'sort_order' => 1]);
    Faq::factory()->published()->create(['category' => null, 'question' => 'Fifth', 'sort_order' => 1]);

    $response = $this->get('/en/faq');

    $response->assertSeeInOrder(['<details', 'First', '<details', 'Second', '<details', 'Third', '<details', 'Fourth', '<details', 'Fifth'], false);
    expect(array_column(faqSchemaFrom($response)['mainEntity'], 'name'))->toBe(['First', 'Second', 'Third', 'Fourth', 'Fifth']);
});

it('hex-encodes tags and ampersands inside the JSON-LD', function () {
    Faq::factory()->published()->create(['answer' => '</script><script>alert(1)</script> & more']);

    $response = $this->get('/en/faq');

    $response->assertSee('\\u003C\\/script\\u003E\\u003Cscript\\u003Ealert(1)\\u003C\\/script\\u003E \\u0026 more', false);
    expect(faqSchemaFrom($response)['mainEntity'][0]['acceptedAnswer']['text'])
        ->toBe('</script><script>alert(1)</script> & more');
});

it('keeps accented letters readable in the JSON-LD', function () {
    Faq::factory()->published()->create(['locale' => 'tr', 'question' => 'Kumbaramı nasıl silerim?']);

    $this->get('/tr/sss')->assertSee('"name":"Kumbaramı nasıl silerim?"', false);
});

it('shows the empty state and no JSON-LD when the locale has no published FAQs', function () {
    Faq::factory()->create(['question' => 'Draft question']);

    $response = $this->get('/en/faq');

    $response->assertOk()
        ->assertSee('There are no questions here yet.')
        ->assertDontSee('Draft question');
    expect(faqSchemaFrom($response))->toBeNull();
});

it('ends with a button that opens the support chat', function (string $url, string $line, string $button) {
    $this->get($url)
        ->assertOk()
        ->assertSeeInOrder([$line, "\$dispatch('open-support-chat')", $button], false);
})->with([
    'english' => ['/en/faq', 'Still have a question?', 'Ask me in the chat'],
    'turkish' => ['/tr/sss', 'Başka bir sorun mu var?', 'Sohbetten bana yaz'],
    'french' => ['/fr/questions-frequentes', "Vous avez encore une question\u{00A0}?", 'Posez-la dans la discussion'],
]);

it('offers the chat first, then creating a piggy bank, then the Google Play badge', function (string $locale, string $url, string $chat, string $create) {
    $this->get($url)
        ->assertOk()
        ->assertSeeInOrder([
            $chat,
            'href="'.localizedRoute('localized.create-piggy-bank.choose-type', [], $locale).'"',
            $create,
            'href="https://play.google.com/store/apps/details?id=com.akluma.app&amp;referrer=utm_source%3Dakluma.com%26utm_medium%3Dfaq"',
            'images/google-play-badge-'.$locale.'.png',
        ], false);
})->with([
    'english' => ['en', '/en/faq', 'Ask me in the chat', 'Create a piggy bank'],
    'turkish' => ['tr', '/tr/sss', 'Sohbetten bana yaz', 'Kumbara oluştur'],
    'french' => ['fr', '/fr/questions-frequentes', 'Posez-la dans la discussion', 'Créer une tirelire'],
]);

it('stretches the two closing buttons to equal width in one wrapping row', function () {
    $html = $this->get('/en/faq')->assertOk()->getContent();

    preg_match('#Still have a question\\?</p>\s*<div class="([^"]*)">(.*?)</div>#s', $html, $row);
    preg_match_all('#<(?:button|a)\b[^>]*class="([^"]*)"#s', $row[2], $controls);

    expect(explode(' ', $row[1]))->toContain('flex', 'flex-wrap', 'gap-3')
        ->and($controls[1])->toHaveCount(2);

    foreach ($controls[1] as $classes) {
        expect(explode(' ', $classes))->toContain('flex-[1_1_200px]')
            ->not->toContain('w-full')
            ->not->toContain('sm:w-auto');
    }
});

it('loads for a signed-in user', function () {
    $user = User::factory()->create(['language' => 'en']);
    Faq::factory()->published()->create(['question' => 'Is Akluma free?']);

    $this->actingAs($user)->get('/en/faq')
        ->assertOk()
        ->assertSee('Is Akluma free?');
});

it('lists the page in the sitemap for every locale', function () {
    $this->get('/sitemap.xml')
        ->assertOk()
        ->assertSee('/en/faq', false)
        ->assertSee('/tr/sss', false)
        ->assertSee('/fr/questions-frequentes', false);
});

it('links the page from the guest header and the footer', function (string $locale, string $page, string $label) {
    $content = $this->get($page)->assertOk()->getContent();
    $href = 'href="'.localizedRoute('localized.faq', [], $locale).'"';

    expect(substr_count($content, $href))->toBe(3)
        ->and($content)->toContain($label);
})->with([
    'english' => ['en', '/en/terms-of-service', 'FAQ'],
    'turkish' => ['tr', '/tr/hakkinda', 'SSS'],
    'french' => ['fr', '/fr/a-propos', 'FAQ'],
]);

it('links the page from the profile menu, the mobile menu and the footer for a signed-in user', function () {
    $user = User::factory()->create(['language' => 'en']);
    $href = 'href="'.localizedRoute('localized.faq', [], 'en').'"';

    $content = $this->actingAs($user)->get('/en/dashboard')->assertOk()->getContent();

    expect(substr_count($content, $href))->toBe(3);
    $this->actingAs($user)->get('/en/dashboard')->assertSeeInOrder([$href, 'Get Help', $href, 'Get Help'], false);
});
