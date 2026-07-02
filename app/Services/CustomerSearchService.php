<?php

namespace App\Services;

use App\Models\Customer;
use Illuminate\Database\Eloquent\Builder;

class CustomerSearchService
{
    /**
     * MySQL's default InnoDB FULLTEXT stopword list (INFORMATION_SCHEMA.INNODB_FT_DEFAULT_STOPWORD).
     * These words are never indexed, so they must never be used as a mandatory search term.
     */
    private const FULLTEXT_STOPWORDS = [
        'a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en',
        'for', 'from', 'how', 'i', 'in', 'is', 'it', 'la', 'of', 'on', 'or',
        'that', 'the', 'this', 'to', 'was', 'what', 'when', 'where', 'who',
        'will', 'with', 'und', 'www',
    ];

    /**
     * Build a query for customers matching the given search term.
     */
    public function search(?string $term): Builder
    {
        $query = Customer::query();

        if (! $term) {
            return $query;
        }

        $boolean = $this->toBooleanModeQuery($term);

        if ($boolean !== '') {
            $query->whereRaw(
                'MATCH(name, email, phone, company) AGAINST (? IN BOOLEAN MODE)',
                [$boolean]
            );
        }

        return $query;
    }

    /**
     * Convert free-text input into a MySQL boolean-mode FULLTEXT query.
     *
     * Splits on the same word boundaries MySQL's FULLTEXT parser uses (any
     * non-alphanumeric character), so multi-part terms like a full email
     * address or a punctuated phone number tokenize the same way the indexed
     * data does. Words shorter than innodb_ft_min_token_size (3) and MySQL's
     * default stopwords (e.g. "com", "the", "www") are dropped since neither
     * is ever present in the index, so requiring them as a mandatory ("+")
     * term would force zero matches every time.
     */
    private function toBooleanModeQuery(string $term): string
    {
        return collect(preg_split('/[^\p{L}\p{N}]+/u', $term))
            ->filter(fn ($word) => mb_strlen($word) >= 3)
            ->reject(fn ($word) => in_array(mb_strtolower($word), self::FULLTEXT_STOPWORDS, true))
            ->map(fn ($word) => '+'.$word.'*')
            ->implode(' ');
    }
}
