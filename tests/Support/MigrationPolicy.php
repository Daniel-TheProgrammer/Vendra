<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Reads a migration's up() and lists what would lock or break the release
 * that is still serving while it runs (ADR 0014). Textual on purpose: it
 * catches the usual mistakes in review-sized code, not every possible one.
 */
final class MigrationPolicy
{
    /** Migrations from this one on ran, or will run, against live data. */
    public const BASELINE = '2026_11_30_000000';

    /** Marks a deliberate, reviewed contract step; the reason follows it. */
    public const CONTRACT_MARKER = 'zero-downtime: contract';

    private const DESTRUCTIVE = [
        '/->\s*dropColumn\s*\(/' => 'drops a column',
        '/->\s*renameColumn\s*\(/' => 'renames a column',
        '/->\s*change\s*\(\s*\)/' => 'changes a column\'s type in place',
        '/Schema::\s*(drop|dropIfExists|rename)\s*\(/' => 'drops or renames a table',
        '/\bDROP\s+(TABLE|COLUMN)\b/i' => 'drops a table or column',
        '/\bRENAME\s+(TO|COLUMN)\b/i' => 'renames a table or column',
        '/\bALTER\s+COLUMN\s+\S+\s+(SET\s+DATA\s+)?TYPE\b/i' => 'changes a column\'s type in place',
    ];

    public static function applies(string $path): bool
    {
        return strcmp(substr(basename($path), 0, strlen(self::BASELINE)), self::BASELINE) >= 0;
    }

    /**
     * @return list<string> what is wrong; empty when the migration is safe
     */
    public static function violations(string $source): array
    {
        $up = self::body($source, 'up');

        if ($up === null) {
            return [];
        }

        $violations = [];
        $isContract = str_contains($source, self::CONTRACT_MARKER);

        if (! $isContract) {
            foreach (self::DESTRUCTIVE as $pattern => $what) {
                if (preg_match($pattern, $up) === 1) {
                    $violations[] = sprintf('It %s: that is a contract step, a release after the code stopped using it. Mark it "// %s: <why it is safe now>".', $what, self::CONTRACT_MARKER);
                }
            }
        }

        $created = self::createdTables($up);

        foreach (self::alteredTables($up) as [$table, $closure]) {
            if (in_array($table, $created, true)) {
                continue;
            }

            if (preg_match('/->\s*(index|unique|spatialIndex|fullText)\s*\(/', $closure) === 1) {
                $violations[] = sprintf('It indexes "%s" with the schema builder, which blocks writes while the index builds. Use CREATE INDEX CONCURRENTLY.', $table);
            }

            foreach (self::addedColumns($closure) as $column) {
                if (preg_match('/->\s*(nullable|default|useCurrent|storedAs|virtualAs)\s*\(/', $column) !== 1) {
                    $violations[] = sprintf('It adds a column to "%s" without a default or nullable(): the release still serving does not write it. (%s)', $table, trim($column));
                }
            }
        }

        if (preg_match_all('/CREATE\s+(UNIQUE\s+)?INDEX\s+(?!CONCURRENTLY)(?:IF\s+NOT\s+EXISTS\s+)?\S+\s+ON\s+"?(\w+)"?/i', $up, $matches, PREG_SET_ORDER) > 0) {
            foreach ($matches as $match) {
                if (! in_array($match[2], $created, true)) {
                    $violations[] = sprintf('It creates an index on "%s" without CONCURRENTLY.', $match[2]);
                }
            }
        }

        if (preg_match('/CREATE\s+(UNIQUE\s+)?INDEX\s+CONCURRENTLY/i', $up) === 1
            && preg_match('/\$withinTransaction\s*=\s*false/', $source) !== 1) {
            $violations[] = 'It builds an index CONCURRENTLY inside a transaction, which PostgreSQL refuses: set public $withinTransaction = false.';
        }

        return $violations;
    }

    private static function body(string $source, string $method): ?string
    {
        if (preg_match('/function\s+'.$method.'\s*\([^)]*\)[^{]*\{/', $source, $match, PREG_OFFSET_CAPTURE) !== 1) {
            return null;
        }

        return self::block($source, $match[0][1] + strlen($match[0][0]) - 1);
    }

    /**
     * The text of the brace-delimited block that opens at $open.
     */
    private static function block(string $source, int $open): string
    {
        $depth = 0;
        $length = strlen($source);

        for ($i = $open; $i < $length; $i++) {
            if ($source[$i] === '{') {
                $depth++;
            } elseif ($source[$i] === '}' && --$depth === 0) {
                return substr($source, $open + 1, $i - $open - 1);
            }
        }

        return substr($source, $open + 1);
    }

    /**
     * @return list<string>
     */
    private static function createdTables(string $up): array
    {
        preg_match_all('/Schema::\s*create\s*\(\s*[\'"](\w+)[\'"]/', $up, $schema);
        preg_match_all('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?"?(\w+)"?/i', $up, $raw);

        return [...$schema[1], ...$raw[1]];
    }

    /**
     * @return list<array{string, string}> each Schema::table() call: the table and its closure
     */
    private static function alteredTables(string $up): array
    {
        $tables = [];
        $offset = 0;

        while (preg_match('/Schema::\s*table\s*\(\s*[\'"](\w+)[\'"][^{]*\{/', $up, $match, PREG_OFFSET_CAPTURE, $offset) === 1) {
            $open = $match[0][1] + strlen($match[0][0]) - 1;
            $closure = self::block($up, $open);
            $tables[] = [$match[1][0], $closure];
            $offset = $open + strlen($closure) + 1;
        }

        return $tables;
    }

    /**
     * Statements in a Blueprint closure that add a column.
     *
     * @return list<string>
     */
    private static function addedColumns(string $closure): array
    {
        $columns = [];

        foreach (explode(';', $closure) as $statement) {
            if (preg_match('/\$table\s*->\s*(?!index|unique|primary|foreign|drop|rename|spatialIndex|fullText|comment)(\w+)\s*\(\s*[\'"]/', $statement) === 1
                && preg_match('/->\s*(foreign|index|unique|primary)\s*\(/', $statement) !== 1) {
                $columns[] = $statement;
            }
        }

        return $columns;
    }
}
