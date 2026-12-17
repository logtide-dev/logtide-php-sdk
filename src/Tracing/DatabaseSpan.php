<?php

declare(strict_types=1);

namespace LogTide\Tracing;

use LogTide\Enum\SpanKind;
use LogTide\State\HubInterface;

/**
 * Turns a database query whose duration is already known into a CLIENT span of the active span.
 *
 * Only the query text is recorded, never bindings. Nothing is created when there is no active
 * sampled span, so queries outside a traced unit cost nothing.
 */
final class DatabaseSpan
{
    private const MAX_TEXT = 4096;

    private const OPERATIONS = [
        'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'REPLACE', 'CREATE', 'ALTER', 'DROP', 'TRUNCATE',
        'WITH', 'SHOW', 'BEGIN', 'COMMIT', 'ROLLBACK', 'SAVEPOINT', 'CALL', 'EXPLAIN', 'SET',
    ];

    private function __construct()
    {
    }

    /**
     * @param float $startTime unix seconds when the query started
     * @param float $endTime unix seconds when it ended
     * @param bool $stripLiterals replace quoted strings and numbers with `?` (for SQL that has values inlined)
     */
    public static function record(
        HubInterface $hub,
        string $system,
        string $sql,
        float $startTime,
        float $endTime,
        ?string $database = null,
        bool $stripLiterals = false,
    ): ?Span {
        try {
            $active = $hub->getScope()->getSpan();
            if ($active === null || !$active->isSampled() || $active->isFinished()) {
                return null;
            }

            $text = trim((string) preg_replace('/\s+/', ' ', $sql));
            if ($stripLiterals) {
                $text = self::stripLiterals($text);
            }
            if (strlen($text) > self::MAX_TEXT) {
                $text = substr($text, 0, self::MAX_TEXT) . '...';
            }

            if ($text === '') {
                return null;
            }

            $operation = self::operation($text);
            $attributes = ['db.system' => $system, 'db.query.text' => $text];
            if ($operation !== null) {
                $attributes['db.operation.name'] = $operation;
            }
            if ($database !== null && $database !== '') {
                // file based databases report a path, which is neither short nor low cardinality
                $attributes['db.namespace'] = str_contains($database, '/') || str_contains($database, '\\')
                    ? basename(str_replace('\\', '/', $database))
                    : $database;
            }

            $span = $hub->startSpan(
                $operation ?? 'db.query',
                [
                    'kind' => SpanKind::CLIENT,
                    'start_time' => $startTime,
                    'attributes' => $attributes,
                ],
            );
            if ($span === null) {
                return null;
            }

            $span->finish(null, null, max($startTime, $endTime));
            $hub->finishSpan($span);

            return $span;
        } catch (\Throwable) {
            return null;
        }
    }

    /** `db.system` value for a Laravel/PDO driver name. */
    public static function systemFromDriver(string $driver): string
    {
        return match (strtolower($driver)) {
            'pgsql', 'postgres', 'postgresql' => 'postgresql',
            'sqlsrv', 'mssql' => 'microsoft.sql_server',
            'mysql' => 'mysql',
            'mariadb' => 'mariadb',
            'sqlite' => 'sqlite',
            default => strtolower($driver),
        };
    }

    public static function operation(string $sql): ?string
    {
        if (!preg_match('/^\s*\(?\s*([A-Za-z]+)/', $sql, $m)) {
            return null;
        }
        $verb = strtoupper($m[1]);

        return in_array($verb, self::OPERATIONS, true) ? $verb : null;
    }

    /** Replaces string and numeric literals with `?` so inlined values never leave the application. */
    public static function stripLiterals(string $sql): string
    {
        $sql = (string) preg_replace("/'(?:[^'\\\\]|\\\\.|'')*'/s", '?', $sql);
        $sql = (string) preg_replace('/"(?:[^"\\\\]|\\\\.|"")*"/s', '?', $sql);

        return (string) preg_replace('/(?<![\w`.])-?\d+(?:\.\d+)?(?![\w`])/', '?', $sql);
    }
}
