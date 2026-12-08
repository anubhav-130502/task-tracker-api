<?php

declare(strict_types=1);

namespace App\Repositories;

/**
 * Text matching shared by Global Search (SearchRepository) and the project
 * task list (TaskRepository): FULLTEXT for the words the index holds, LIKE
 * for the short words and stopwords it never indexes.
 */
final class FullTextSearch
{
    /**
     * InnoDB's built-in FULLTEXT stopword list (INFORMATION_SCHEMA.
     * INNODB_FT_DEFAULT_STOPWORD). These words are never indexed, so a
     * required "+the*" can never match anything.
     */
    public const FT_STOPWORDS = [
        'a', 'about', 'an', 'are', 'as', 'at', 'be', 'by', 'com', 'de', 'en', 'for', 'from', 'how', 'i',
        'in', 'is', 'it', 'la', 'of', 'on', 'or', 'that', 'the', 'this', 'to', 'was', 'what', 'when',
        'where', 'who', 'will', 'with', 'und', 'www',
    ];

    /** innodb_ft_min_token_size's default: shorter words are not indexed either. */
    public const FT_MIN_WORD_LENGTH = 3;

    /**
     * The text-matching condition for a search term over $columns.
     *
     * Every word is required (AND - a multi-word search narrows, it doesn't
     * broaden), each a prefix match so "complet" already finds "completed".
     * FULLTEXT operators in the raw query (+-*"()~<>@) are stripped first so
     * user input can never break the MATCH syntax or turn "narrow" into
     * "broaden" (a bare `-word` would exclude it). Words FULLTEXT can find go into one
     * MATCH ... AGAINST; words it never indexes - shorter than 3 characters
     * ("QA", "UI", "v2") or stopwords ("to", "it") - are matched with LIKE
     * instead. Previously those were sent to MATCH as required terms too,
     * which can never be satisfied, so a search for "QA" or "to do" returned
     * nothing at all.
     *
     * @param string $matchColumns The FULLTEXT index's columns, e.g. "t.title, t.description".
     * @param string $likeExpr     What to LIKE short words against, e.g. "CONCAT_WS(' ', t.title, ...)".
     * @param string $prefix       Placeholder prefix, unique per query.
     *
     * @return array{sql: ?string, bindings: array<string, string>, boolean: string}
     *         sql is null when the term has no usable words at all.
     */
    public static function condition(string $term, string $matchColumns, string $likeExpr, string $prefix): array
    {
        $clean = preg_replace('/[+\-<>()~*"@]+/', ' ', $term) ?? '';
        $words = array_values(array_filter(preg_split('/\s+/', trim($clean)) ?: [], static fn (string $w): bool => $w !== ''));

        $indexed  = [];
        $parts    = [];
        $bindings = [];

        foreach ($words as $i => $word) {
            if (mb_strlen($word) >= self::FT_MIN_WORD_LENGTH && !in_array(mb_strtolower($word), self::FT_STOPWORDS, true)) {
                $indexed[] = '+' . $word . '*';

                continue;
            }

            $key            = "{$prefix}_like{$i}";
            $parts[]        = "{$likeExpr} LIKE :{$key}";
            $bindings[$key] = '%' . addcslashes($word, '%_\\') . '%';
        }

        $boolean = implode(' ', $indexed);

        if ($boolean !== '') {
            array_unshift($parts, "MATCH({$matchColumns}) AGAINST(:{$prefix}_bool IN BOOLEAN MODE)");
            $bindings["{$prefix}_bool"] = $boolean;
        }

        return [
            'sql'      => $parts === [] ? null : '(' . implode(' AND ', $parts) . ')',
            'bindings' => $bindings,
            'boolean'  => $boolean,
        ];
    }
}
