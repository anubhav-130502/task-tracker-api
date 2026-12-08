<?php

declare(strict_types=1);

namespace App\Helpers;

/**
 * The comment editor stores a mention as @[Full Name|42] (42 = user id), or
 * @[Full Name] in comments written before ids were added. Anywhere a comment
 * is shown as plain text - email excerpts, notification text, search
 * snippets - it should read "@Full Name", not show that markup.
 */
final class MentionText
{
    /** Group 1: the name; group 2: the user id, when present. */
    public const PATTERN = '/@\[([^\]|]{1,100})(?:\|(\d+))?\]/u';

    public static function readable(string $body): string
    {
        return (string) preg_replace(self::PATTERN, '@$1', $body);
    }
}
