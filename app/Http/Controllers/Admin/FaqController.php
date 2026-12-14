<?php

namespace App\Http\Controllers\Admin;

use App\Enums\FaqCategory;
use App\Helpers\RouteSlugHelper;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\MoveFaqRequest;
use App\Http\Requests\Admin\StoreFaqRequest;
use App\Http\Requests\Admin\UpdateFaqRequest;
use App\Models\Faq;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class FaqController extends Controller
{
    /**
     * One locale's FAQs in page order: the groups in enum order, then the rows that have
     * no group yet. Admin routes carry no locale and app()->getLocale() differs between
     * environments, so the list opens on English unless the query names another site
     * language.
     */
    public function index(Request $request): View
    {
        $locale = $this->localeFilter($request->locale);

        $faqs = Faq::query()
            ->where('locale', $locale)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $groups = collect(FaqCategory::cases())
            ->map(fn (FaqCategory $category) => [
                'heading' => __('faq.category.'.$category->value, [], 'en'),
                'faqs' => $faqs->where('category', $category)->values(),
            ])
            ->push(['heading' => 'No group', 'faqs' => $faqs->whereNull('category')->values()])
            ->filter(fn (array $group) => $group['faqs']->isNotEmpty())
            ->values();

        $counts = Faq::query()
            ->selectRaw('locale, count(*) as total')
            ->groupBy('locale')
            ->pluck('total', 'locale');

        return view('admin.faqs.index', [
            'groups' => $groups,
            'locale' => $locale,
            'locales' => RouteSlugHelper::getAvailableLocales(),
            'counts' => $counts,
        ]);
    }

    public function create(Request $request): View
    {
        return view('admin.faqs.create', [
            'locale' => $this->localeFilter($request->locale),
            'locales' => RouteSlugHelper::getAvailableLocales(),
        ]);
    }

    /**
     * A new FAQ goes to the bottom of its group.
     */
    public function store(StoreFaqRequest $request): RedirectResponse
    {
        $locale = $request->validated('locale');
        $category = $request->enum('category', FaqCategory::class);

        Faq::create([
            'question' => $request->validated('question'),
            'answer' => $request->validated('answer'),
            'locale' => $locale,
            'category' => $category,
            'sort_order' => $this->nextSortOrder($locale, $category),
            'is_published' => $request->boolean('is_published'),
        ]);

        return redirect()
            ->route('admin.faqs.index', ['locale' => $locale])
            ->with('success', 'FAQ created.');
    }

    public function edit(Faq $faq): View
    {
        return view('admin.faqs.edit', [
            'faq' => $faq,
            'locales' => RouteSlugHelper::getAvailableLocales(),
        ]);
    }

    /**
     * A FAQ moved to another locale or group goes to the bottom of its new group, and the
     * group it left is numbered 1..n again.
     */
    public function update(UpdateFaqRequest $request, Faq $faq): RedirectResponse
    {
        $locale = $request->validated('locale');
        $category = $request->enum('category', FaqCategory::class);
        $oldLocale = $faq->locale;
        $oldCategory = $faq->category;
        $stays = $locale === $oldLocale && $category === $oldCategory;

        DB::transaction(function () use ($request, $faq, $locale, $category, $oldLocale, $oldCategory, $stays) {
            $faq->update([
                'question' => $request->validated('question'),
                'answer' => $request->validated('answer'),
                'locale' => $locale,
                'category' => $category,
                'sort_order' => $stays ? $faq->sort_order : $this->nextSortOrder($locale, $category),
                'is_published' => $request->boolean('is_published'),
            ]);

            if (! $stays) {
                $this->renumber($oldLocale, $oldCategory);
            }
        });

        return redirect()
            ->route('admin.faqs.index', ['locale' => $locale])
            ->with('success', 'FAQ saved.');
    }

    public function destroy(Faq $faq): RedirectResponse
    {
        $faq->delete();

        return redirect()
            ->route('admin.faqs.index', ['locale' => $faq->locale])
            ->with('success', 'FAQ deleted.');
    }

    /**
     * Swaps the FAQ with its neighbour in the same group of the same locale. The group is
     * renumbered 1..n in the same transaction, so equal or gapped sort_order values never
     * block a move. The first row of a group does not move into the group above it.
     */
    public function move(MoveFaqRequest $request, Faq $faq): RedirectResponse
    {
        DB::transaction(function () use ($request, $faq) {
            $ids = $this->group($faq->locale, $faq->category)->lockForUpdate()->pluck('id')->all();

            $position = array_search($faq->id, $ids, true);
            $target = $request->validated('direction') === 'up' ? $position - 1 : $position + 1;

            if (isset($ids[$target])) {
                [$ids[$position], $ids[$target]] = [$ids[$target], $ids[$position]];
            }

            foreach ($ids as $index => $id) {
                Faq::query()->whereKey($id)->update(['sort_order' => $index + 1]);
            }
        });

        return redirect()->route('admin.faqs.index', ['locale' => $faq->locale]);
    }

    private function localeFilter(?string $locale): string
    {
        return in_array($locale, RouteSlugHelper::getAvailableLocales(), true) ? $locale : 'en';
    }

    private function nextSortOrder(string $locale, FaqCategory $category): int
    {
        return (int) Faq::query()->where('locale', $locale)->where('category', $category)->max('sort_order') + 1;
    }

    /**
     * The rows of one group of one locale, in page order. A null category is the rows that
     * have no group yet.
     *
     * @return Builder<Faq>
     */
    private function group(string $locale, ?FaqCategory $category): Builder
    {
        return Faq::query()
            ->where('locale', $locale)
            ->where(fn (Builder $query) => $category === null ? $query->whereNull('category') : $query->where('category', $category))
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    /**
     * Numbers one group of one locale 1..n in its current order.
     */
    private function renumber(string $locale, ?FaqCategory $category): void
    {
        $ids = $this->group($locale, $category)->lockForUpdate()->pluck('id');

        foreach ($ids as $index => $id) {
            Faq::query()->whereKey($id)->update(['sort_order' => $index + 1]);
        }
    }
}
