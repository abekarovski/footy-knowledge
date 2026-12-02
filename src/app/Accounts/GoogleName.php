<?php

namespace App\Accounts;

use App\Http\Requests\Account\AccountRules;
use Illuminate\Support\Str;

/**
 * The account name for a new Google account: never empty, and it always passes AccountRules::name(), whose max of
 * AccountRules::NAME_MAX (30) counts code points (mb_strlen). The cut keeps whole graphemes (ext-intl,
 * php.dockerfile), so an emoji sequence or a letter with a combining mark is kept or dropped as a whole, never split.
 */
final class GoogleName
{
    public const int MAX = AccountRules::NAME_MAX;

    /** The Google name trimmed and cut to 30; when nothing of it fits, the email local part cut to 30. */
    public static function from(?string $name, string $email): string
    {
        $cut = Str::rtrim(self::cut(Str::trim($name ?? '')));
        if ($cut !== '') {
            return $cut;
        }

        $local = Str::before($email, '@');
        $cut = self::cut($local);

        // A local part whose first grapheme alone is over 30 code points: cut by code points, never empty.
        return $cut !== '' ? $cut : Str::substr($local, 0, self::MAX);
    }

    /** The longest run of whole graphemes from the start that is at most MAX code points. */
    private static function cut(string $text): string
    {
        $graphemes = grapheme_str_split(mb_scrub($text, 'UTF-8'));
        if ($graphemes === false) {
            return Str::substr($text, 0, self::MAX);
        }

        $cut = '';
        foreach ($graphemes as $grapheme) {
            if (mb_strlen($cut.$grapheme) > self::MAX) {
                break;
            }
            $cut .= $grapheme;
        }

        return $cut;
    }
}
