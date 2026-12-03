<?php

namespace App\Database\Migrations;

/**
 * Splits an SQL file into statements. Understands quotes ('..', "..", `..`), -- and # line comments and
 * block comments, so a semicolon inside a string or a comment never ends a statement. Comments are dropped
 * (except MySQL's executable comments that start with an exclamation mark); statements made only of comments are skipped.
 * DELIMITER is not supported: migrations must not use stored routines.
 */
final class SqlScript
{
    /** @return list<string> */
    public static function split(string $sql): array
    {
        $statements = [];
        $current = '';
        $length = strlen($sql);

        for ($i = 0; $i < $length; $i++) {
            $c = $sql[$i];
            $next = $i + 1 < $length ? $sql[$i + 1] : '';

            if ($c === "'" || $c === '"' || $c === '`') {
                $end = self::closingQuote($sql, $i, $c, $length);
                $current .= substr($sql, $i, $end - $i + 1);
                $i = $end;
            } elseif ($c === '#' || ($c === '-' && $next === '-' && ($i + 2 >= $length || ctype_space($sql[$i + 2])))) {
                $newline = strpos($sql, "\n", $i);
                $i = $newline === false ? $length : $newline;
                $current .= "\n";
            } elseif ($c === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i + 2);
                $end = $end === false ? $length - 1 : $end + 1;

                if (($sql[$i + 2] ?? '') === '!') {
                    $current .= substr($sql, $i, $end - $i + 1);
                } else {
                    $current .= ' ';
                }

                $i = $end;
            } elseif ($c === ';') {
                self::push($statements, $current);
                $current = '';
            } else {
                $current .= $c;
            }
        }

        self::push($statements, $current);

        return $statements;
    }

    /** First comment line of the file: the one-line description every migration starts with. */
    public static function firstComment(string $sql): string
    {
        foreach (preg_split('/\R/', $sql, 20) ?: [] as $line) {
            $line = trim($line);

            if ($line === '') {
                continue;
            }

            return str_starts_with($line, '--') ? trim(substr($line, 2)) : '';
        }

        return '';
    }

    private static function closingQuote(string $sql, int $start, string $quote, int $length): int
    {
        for ($i = $start + 1; $i < $length; $i++) {
            if ($sql[$i] === '\\' && $quote !== '`') {
                $i++;
            } elseif ($sql[$i] === $quote) {
                if (($sql[$i + 1] ?? '') === $quote) {
                    $i++;   // a doubled quote is a quote inside the string
                } else {
                    return $i;
                }
            }
        }

        return $length - 1;
    }

    /** @param list<string> $statements */
    private static function push(array &$statements, string $statement): void
    {
        $statement = trim($statement);

        if ($statement !== '') {
            $statements[] = $statement;
        }
    }
}
