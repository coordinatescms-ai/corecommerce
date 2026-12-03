<?php

namespace App\Search;

/**
 * Splits a text into pieces and marks the pieces that match the searched words. The template prints every piece
 * through Twig's escaping, so no HTML ever comes from the visitor's query or the product name.
 */
final class Highlighter
{
    /**
     * @param string[] $terms
     * @return array<int,array{text: string, match: bool}>
     */
    public static function parts(string $text, array $terms): array
    {
        $terms = array_values(array_filter(array_unique(array_map('strval', $terms)), fn (string $t) => $t !== ''));

        if ($text === '' || $terms === []) {
            return [['text' => $text, 'match' => false]];
        }

        usort($terms, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));
        $pattern = '/(' . implode('|', array_map(fn (string $t) => preg_quote($t, '/'), $terms)) . ')/iu';
        // One capture group and no NO_EMPTY flag: the odd positions of the result are exactly the matches.
        $pieces = preg_split($pattern, $text, -1, PREG_SPLIT_DELIM_CAPTURE);

        if ($pieces === false) {
            return [['text' => $text, 'match' => false]];
        }

        $parts = [];

        foreach ($pieces as $i => $piece) {
            if ($piece !== '') {
                $parts[] = ['text' => $piece, 'match' => $i % 2 === 1];
            }
        }

        return $parts;
    }
}
