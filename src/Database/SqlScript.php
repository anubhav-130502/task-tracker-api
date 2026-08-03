<?php

declare(strict_types=1);

namespace App\Database;

/**
 * Splits a .sql file into its @UP / @DOWN sections and into individual
 * statements.
 *
 * Naive explode(';') breaks on semicolons inside string literals and comments,
 * so this walks the script character by character while tracking quoting state.
 */
final class SqlScript
{
    /**
     * @return array{up: list<string>, down: list<string>}
     */
    public static function parse(string $sql): array
    {
        $sections = ['up' => '', 'down' => ''];
        $current  = 'up';

        foreach (preg_split('/\R/', $sql) ?: [] as $line) {
            $marker = strtolower(trim($line));

            if ($marker === '-- @up') {
                $current = 'up';

                continue;
            }

            if ($marker === '-- @down') {
                $current = 'down';

                continue;
            }

            $sections[$current] .= $line . "\n";
        }

        return [
            'up'   => self::statements($sections['up']),
            'down' => self::statements($sections['down']),
        ];
    }

    /**
     * @return list<string>
     */
    public static function statements(string $sql): array
    {
        $statements = [];
        $buffer     = '';
        $quote      = null;   // active quote character, if inside a literal
        $lineComment = false;
        $blockComment = false;
        $length     = strlen($sql);

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if ($lineComment) {
                if ($char === "\n") {
                    $lineComment = false;
                    $buffer .= $char;
                }

                continue;
            }

            if ($blockComment) {
                if ($char === '*' && $next === '/') {
                    $blockComment = false;
                    $i++;
                }

                continue;
            }

            if ($quote === null) {
                // Comments only start outside string literals.
                if ($char === '-' && $next === '-') {
                    $lineComment = true;
                    $i++;

                    continue;
                }

                if ($char === '#') {
                    $lineComment = true;

                    continue;
                }

                if ($char === '/' && $next === '*') {
                    $blockComment = true;
                    $i++;

                    continue;
                }

                if ($char === '"' || $char === "'" || $char === '`') {
                    $quote = $char;
                    $buffer .= $char;

                    continue;
                }

                if ($char === ';') {
                    $statement = trim($buffer);

                    if ($statement !== '') {
                        $statements[] = $statement;
                    }

                    $buffer = '';

                    continue;
                }

                $buffer .= $char;

                continue;
            }

            // Inside a literal: consume escapes verbatim, then look for the closer.
            $buffer .= $char;

            if ($char === '\\' && $quote !== '`') {
                $buffer .= $next;
                $i++;

                continue;
            }

            if ($char === $quote) {
                // A doubled quote is an escaped quote, not the end of the literal.
                if ($next === $quote) {
                    $buffer .= $next;
                    $i++;

                    continue;
                }

                $quote = null;
            }
        }

        $tail = trim($buffer);

        if ($tail !== '') {
            $statements[] = $tail;
        }

        return $statements;
    }
}
