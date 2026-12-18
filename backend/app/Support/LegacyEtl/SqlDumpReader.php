<?php

declare(strict_types=1);

namespace App\Support\LegacyEtl;

use Generator;
use RuntimeException;

/**
 * Pure-PHP streaming reader for MariaDB / MySQL `.sql` dump files.
 *
 * Parses `CREATE TABLE` column definitions and streams `INSERT INTO` rows
 * without requiring a live MariaDB instance.
 */
final class SqlDumpReader
{
    /**
     * Scan a SQL dump file and return ordered column lists per table.
     *
     * @return array<string, list<string>>
     */
    public function listTables(string $filePath): array
    {
        $handle = $this->openFile($filePath);

        try {
            /** @var array<string, list<string>> $tables */
            $tables = [];
            $currentTable = null;

            while (($line = fgets($handle)) !== false) {
                if ($currentTable === null) {
                    if (preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`([^`]+)`\s*\((.*)$/i', $line, $match) === 1) {
                        $table = $match[1];
                        $tables[$table] = [];
                        $tail = (string) $match[2];

                        if (trim($tail) === '') {
                            $currentTable = $table;
                        } else {
                            $closed = $this->extractColumnsFromInlineCreate($tail, $tables[$table]);
                            $currentTable = $closed ? null : $table;
                        }
                    }

                    continue;
                }

                $trimmed = ltrim($line);
                if (str_starts_with($trimmed, ')')) {
                    $currentTable = null;

                    continue;
                }

                if (preg_match('/^`([^`]+)`\s+/i', $trimmed, $colMatch) === 1) {
                    $tables[$currentTable][] = $colMatch[1];
                }
            }

            return $tables;
        } finally {
            fclose($handle);
        }
    }

    /**
     * Stream associative rows for a single table from a SQL dump file.
     *
     * @return Generator<int, array<string, mixed>>
     */
    public function streamTable(string $filePath, string $tableName): Generator
    {
        $tables = $this->listTables($filePath);
        $defaultColumns = $tables[$tableName] ?? null;

        $handle = $this->openFile($filePath);

        try {
            $inTargetInsert = false;
            /** @var list<string>|null $insertColumns */
            $insertColumns = null;
            $buffer = '';

            while (($line = fgets($handle)) !== false) {
                if (! $inTargetInsert) {
                    if (preg_match(
                        '/^INSERT\s+(?:IGNORE\s+)?INTO\s+`'.preg_quote($tableName, '/').'`\s*(?:\(([^)]*)\)\s*)?VALUES\s*(.*)$/is',
                        $line,
                        $match
                    ) === 1) {
                        $colListRaw = trim((string) $match[1]);
                        if ($colListRaw !== '') {
                            $insertColumns = $this->parseColumnList($colListRaw);
                        } else {
                            $insertColumns = $defaultColumns;
                        }

                        if ($insertColumns === null || $insertColumns === []) {
                            throw new RuntimeException(sprintf('Unable to determine column list for table [%s].', $tableName));
                        }

                        $inTargetInsert = true;
                        $buffer = (string) $match[2];

                        foreach ($this->drainBuffer($buffer, $inTargetInsert, $insertColumns) as $row) {
                            yield $row;
                        }
                    }

                    continue;
                }

                $buffer .= $line;
                foreach ($this->drainBuffer($buffer, $inTargetInsert, $insertColumns ?? []) as $row) {
                    yield $row;
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Drain complete tuples from the buffered INSERT payload, mutating $buffer and $inTargetInsert.
     *
     * @param  list<string>  $columns
     * @return Generator<int, array<string, mixed>>
     */
    private function drainBuffer(string &$buffer, bool &$inTargetInsert, array $columns): Generator
    {
        $len = strlen($buffer);
        $pos = 0;

        while ($pos < $len) {
            while ($pos < $len && (ctype_space($buffer[$pos]) || $buffer[$pos] === ',')) {
                $pos++;
            }

            if ($pos >= $len) {
                break;
            }

            if ($buffer[$pos] === ';') {
                $inTargetInsert = false;
                $pos++;
                break;
            }

            if ($buffer[$pos] !== '(') {
                // Unexpected token or comment inside INSERT; advance safely to avoid infinite loop.
                $nextTuple = strpos($buffer, '(', $pos);
                $nextEnd = strpos($buffer, ';', $pos);
                if ($nextTuple === false && $nextEnd === false) {
                    $pos = $len;
                    break;
                }
                if ($nextEnd !== false && ($nextTuple === false || $nextEnd < $nextTuple)) {
                    $inTargetInsert = false;
                    $pos = $nextEnd + 1;
                    break;
                }
                $pos = (int) $nextTuple;
            }

            $tupleEnd = $this->findTupleEnd($buffer, $pos, $len);
            if ($tupleEnd === null) {
                // Incomplete tuple across lines; keep remaining buffer for next fgets().
                break;
            }

            $tupleBody = substr($buffer, $pos + 1, $tupleEnd - $pos - 1);
            $values = $this->parseTupleValues($tupleBody);

            $row = [];
            $colCount = count($columns);
            for ($i = 0; $i < $colCount; $i++) {
                $row[$columns[$i]] = $values[$i] ?? null;
            }

            yield $row;

            $pos = $tupleEnd + 1;
            while ($pos < $len && ctype_space($buffer[$pos])) {
                $pos++;
            }
            if ($pos < $len && $buffer[$pos] === ';') {
                $inTargetInsert = false;
                $pos++;
                break;
            }
        }

        $buffer = $pos > 0 ? substr($buffer, $pos) : $buffer;
        if (! $inTargetInsert) {
            $buffer = '';
        }
    }

    private function findTupleEnd(string $buffer, int $openParenPos, int $len): ?int
    {
        $depth = 0;
        $inQuote = false;
        $escape = false;

        for ($i = $openParenPos; $i < $len; $i++) {
            $ch = $buffer[$i];

            if ($inQuote) {
                if ($escape) {
                    $escape = false;

                    continue;
                }
                if ($ch === '\\') {
                    $escape = true;

                    continue;
                }
                if ($ch === "'") {
                    if ($i + 1 < $len && $buffer[$i + 1] === "'") {
                        $i++;

                        continue;
                    }
                    $inQuote = false;
                }

                continue;
            }

            if ($ch === "'") {
                $inQuote = true;

                continue;
            }

            if ($ch === '(') {
                $depth++;

                continue;
            }

            if ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }

        return null;
    }

    /**
     * @return list<mixed>
     */
    private function parseTupleValues(string $tupleBody): array
    {
        $values = [];
        $len = strlen($tupleBody);
        $i = 0;

        while ($i < $len) {
            while ($i < $len && ctype_space($tupleBody[$i])) {
                $i++;
            }

            if ($i >= $len) {
                break;
            }

            if ($tupleBody[$i] === "'") {
                $i++;
                $str = '';
                while ($i < $len) {
                    $ch = $tupleBody[$i];
                    if ($ch === '\\' && $i + 1 < $len) {
                        $next = $tupleBody[$i + 1];
                        $str .= match ($next) {
                            'n' => "\n",
                            'r' => "\r",
                            't' => "\t",
                            '0' => "\0",
                            'Z' => "\x1A",
                            default => $next,
                        };
                        $i += 2;

                        continue;
                    }

                    if ($ch === "'") {
                        if ($i + 1 < $len && $tupleBody[$i + 1] === "'") {
                            $str .= "'";
                            $i += 2;

                            continue;
                        }
                        $i++;
                        break;
                    }

                    $str .= $ch;
                    $i++;
                }

                $values[] = $str;

                while ($i < $len && $tupleBody[$i] !== ',') {
                    $i++;
                }
                if ($i < $len && $tupleBody[$i] === ',') {
                    $i++;
                }

                continue;
            }

            $start = $i;
            while ($i < $len && $tupleBody[$i] !== ',') {
                $i++;
            }
            $token = trim(substr($tupleBody, $start, $i - $start));

            if (strcasecmp($token, 'NULL') === 0 || $token === '') {
                $values[] = null;
            } elseif (preg_match('/^-?\d+$/', $token) === 1) {
                $values[] = (int) $token;
            } elseif (is_numeric($token)) {
                $values[] = (float) $token;
            } else {
                $values[] = $token;
            }

            if ($i < $len && $tupleBody[$i] === ',') {
                $i++;
                if ($i === $len) {
                    $values[] = null;
                }
            }
        }

        return $values;
    }

    /**
     * Extract inline column definitions from a CREATE TABLE tail; returns true when the closing paren was reached.
     *
     * @param  list<string>  $columns
     */
    private function extractColumnsFromInlineCreate(string $tail, array &$columns): bool
    {
        $depth = 1;
        $inQuote = false;
        $escape = false;
        $segment = '';
        $len = strlen($tail);

        for ($i = 0; $i < $len; $i++) {
            $ch = $tail[$i];

            if ($inQuote) {
                $segment .= $ch;
                if ($escape) {
                    $escape = false;
                } elseif ($ch === '\\') {
                    $escape = true;
                } elseif ($ch === "'") {
                    $inQuote = false;
                }

                continue;
            }

            if ($ch === "'") {
                $inQuote = true;
                $segment .= $ch;

                continue;
            }

            if ($ch === '(') {
                $depth++;
                $segment .= $ch;

                continue;
            }

            if ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    $this->appendInlineColumn($segment, $columns);

                    return true;
                }
                $segment .= $ch;

                continue;
            }

            if ($ch === ',' && $depth === 1) {
                $this->appendInlineColumn($segment, $columns);
                $segment = '';

                continue;
            }

            $segment .= $ch;
        }

        $this->appendInlineColumn($segment, $columns);

        return false;
    }

    /**
     * @param  list<string>  $columns
     */
    private function appendInlineColumn(string $segment, array &$columns): void
    {
        $trimmed = trim($segment);
        if ($trimmed !== '' && preg_match('/^`([^`]+)`\s+/i', $trimmed, $colMatch) === 1) {
            $columns[] = $colMatch[1];
        }
    }

    /**
     * @return list<string>
     */
    private function parseColumnList(string $raw): array
    {
        $cols = [];
        foreach (explode(',', $raw) as $part) {
            $cleaned = trim($part, " \t\n\r\0\x0B`");
            if ($cleaned !== '') {
                $cols[] = $cleaned;
            }
        }

        return $cols;
    }

    /**
     * @return resource
     */
    private function openFile(string $filePath)
    {
        if (! is_file($filePath) || ! is_readable($filePath)) {
            throw new RuntimeException(sprintf('SQL dump file [%s] does not exist or is unreadable.', $filePath));
        }

        $handle = fopen($filePath, 'rb');
        if ($handle === false) {
            throw new RuntimeException(sprintf('Failed to open SQL dump file [%s].', $filePath));
        }

        return $handle;
    }
}
