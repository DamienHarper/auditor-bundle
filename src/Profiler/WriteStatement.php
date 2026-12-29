<?php

declare(strict_types=1);

namespace DH\AuditorBundle\Profiler;

/**
 * Reads the table an INSERT, UPDATE or DELETE statement writes to from its first words.
 *
 * @internal
 */
final class WriteStatement
{
    private const string NAME = '(?:`[^`]++`|"[^"]++"|\[[^]]++]|[\w$]++)';

    private const string PATTERN = '~^\s*+(?:/\*.*?\*/\s*+)*+(?:'
        .'(?:INSERT|REPLACE)\s++(?:(?:LOW_PRIORITY|DELAYED|HIGH_PRIORITY|IGNORE|OR\s++[a-z]++)\s++)*+INTO'
        .'|UPDATE(?:\s++(?:LOW_PRIORITY|IGNORE|ONLY|OR\s++[a-z]++)(?=\s))*+'
        .'|DELETE\s++(?:(?:LOW_PRIORITY|QUICK|IGNORE)\s++)*+FROM(?:\s++ONLY(?=\s))?+'
        .')\s*+(?<table>(?:'.self::NAME.'\.)*+'.self::NAME.')~is';

    /**
     * The table, normalized; null when the statement is not a write, or not one that starts like that.
     */
    public static function table(string $sql): ?string
    {
        return 1 === preg_match(self::PATTERN, $sql, $matches) ? self::normalize($matches['table']) : null;
    }

    /**
     * Whether the statement is an INSERT (or a REPLACE), which direct_queries does not audit.
     */
    public static function isInsert(string $sql): bool
    {
        return 1 === preg_match('~^\s*+(?:/\*.*?\*/\s*+)*+(?:INSERT|REPLACE)\b~is', $sql);
    }

    /**
     * Lowercase, without quotes, with its schema when it has one.
     */
    public static function normalize(string $table): string
    {
        return mb_strtolower(str_replace(['`', '"', '[', ']'], '', $table));
    }
}
