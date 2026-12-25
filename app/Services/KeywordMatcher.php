<?php

namespace App\Services;

class KeywordMatcher
{
    /**
     * Match on word starts, so "fee" does not match "coffee". Keywords of up to
     * three letters must be whole words; longer ones may carry a suffix ("gajian").
     */
    public static function contains(string $message, string $keyword): bool
    {
        $keyword = trim($keyword);
        if ($keyword === '') {
            return false;
        }

        $end = mb_strlen($keyword) <= 3 ? '(?![\pL\d])' : '';

        return preg_match('/(?<![\pL\d])'.preg_quote($keyword, '/').$end.'/iu', $message) === 1;
    }

    /** @param array<int, string> $keywords */
    public static function containsAny(string $message, array $keywords): bool
    {
        foreach ($keywords as $keyword) {
            if (self::contains($message, $keyword)) {
                return true;
            }
        }

        return false;
    }
}
