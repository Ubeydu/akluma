<?php

namespace App\Models;

use App\Enums\FaqCategory;
use Database\Factories\FaqFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One question and answer on the public FAQ page, in one locale (#350).
 *
 * @property int $id
 * @property string $question
 * @property string $answer
 * @property string $locale
 * @property FaqCategory|null $category
 * @property int $sort_order
 * @property bool $is_published
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Faq extends Model
{
    /** @use HasFactory<FaqFactory> */
    use HasFactory;

    protected $fillable = [
        'question',
        'answer',
        'locale',
        'category',
        'sort_order',
        'is_published',
    ];

    /**
     * Mirrors the column defaults, which Eloquent does not read back after an insert.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'sort_order' => 0,
        'is_published' => false,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'category' => FaqCategory::class,
            'sort_order' => 'integer',
            'is_published' => 'boolean',
        ];
    }

    /**
     * Text ready for display. French puts a space before ?, !, : and ;, and an ordinary
     * space lets the browser wrap the mark onto its own line, so in French that space
     * becomes a no-break space (U+00A0, as in lang/fr.json). The admin types a plain space.
     */
    public function display(string $attribute): string
    {
        $text = (string) $this->getAttribute($attribute);

        if ($this->locale !== 'fr') {
            return $text;
        }

        return preg_replace('/ ([?!:;])/u', "\u{00A0}$1", $text);
    }

    /**
     * The FAQs the public page shows for one locale, in page order.
     */
    public function scopePublished(Builder $query, string $locale): void
    {
        $query->where('locale', $locale)
            ->where('is_published', true)
            ->orderBy('sort_order')
            ->orderBy('id');
    }
}
