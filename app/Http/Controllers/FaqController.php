<?php

namespace App\Http\Controllers;

use App\Enums\FaqCategory;
use App\Models\Faq;
use Illuminate\View\View;

class FaqController extends Controller
{
    /**
     * The public FAQ page: the current locale's published FAQs under their topic groups.
     * The groups come in enum order and an empty one is left out. Rows that have no group
     * yet come last, in a group with a null category, which the page shows with no heading.
     */
    public function __invoke(): View
    {
        $faqs = Faq::query()->published(app()->getLocale())->get();

        $groups = collect(FaqCategory::cases())
            ->map(fn (FaqCategory $category) => [
                'category' => $category,
                'faqs' => $faqs->where('category', $category)->values(),
            ])
            ->push(['category' => null, 'faqs' => $faqs->whereNull('category')->values()])
            ->filter(fn (array $group) => $group['faqs']->isNotEmpty())
            ->values();

        return view('faq', [
            'groups' => $groups,
            'faqs' => $groups->flatMap(fn (array $group) => $group['faqs']),
        ]);
    }
}
