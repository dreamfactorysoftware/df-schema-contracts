<?php

namespace DreamFactory\Core\SchemaContracts\Enforcement;

/**
 * Pure rules for shaping data to a table's active contract, shared by the
 * response filter (EnforcementEventHandler) and the data model enricher.
 */
final class ContractShape
{
    /** Aggregates DreamFactory computes from ?fields=SUM(col) etc. */
    private const AGGREGATES = ['SUM', 'COUNT', 'AVG', 'MIN', 'MAX'];

    /**
     * Allowed response keys for a table's canonical contract: field names and
     * aliases (DreamFactory keys records by alias when one is set) plus
     * relationship names and aliases (so ?related= results are not stripped).
     *
     * @param array<string, mixed> $canonical
     * @return array<string, bool>
     */
    public static function allowedKeys(array $canonical): array
    {
        $keys = [];
        foreach (array_merge($canonical['fields'] ?? [], $canonical['relationships'] ?? []) as $item) {
            foreach ([$item['alias'] ?? null, $item['name'] ?? null] as $k) {
                if (is_string($k) && $k !== '') {
                    $keys[$k] = true;
                }
            }
        }

        return $keys;
    }

    /**
     * Allowed keys for one request: $allowed, adjusted for the aggregates its
     * `fields` option asks for (SUM(col), COUNT(*), ...). DreamFactory returns
     * those as {FUNC}_{column}, or COUNT_ALL, which are not contract fields but
     * carry only a value derived from them. The key is added when the column is
     * in the contract and dropped when anything requested outside the contract
     * would be returned under the same key. Databases that fold unquoted names
     * return the key in lower or upper case, so it is added in those forms too.
     *
     * @param array<string, bool> $allowed
     * @param mixed               $fields  the `fields` option, comma separated or a list
     * @return array<string, bool>
     */
    public static function withRequestedAggregates(array $allowed, mixed $fields): array
    {
        if (is_string($fields)) {
            $fields = explode(',', trim($fields, ','));
        }
        if (!is_array($fields)) {
            return $allowed;
        }
        $inContract = array_change_key_case($allowed, CASE_LOWER);
        $grant = [];
        $refuse = [];
        foreach ($fields as $field) {
            if (!is_string($field) || ($field = trim($field)) === '') {
                continue;
            }
            // Same expression and key as df-sqldb Table::parseAggregateExpression().
            if (!preg_match('/^(' . implode('|', self::AGGREGATES) . ')\s*\(\s*(.+?)\s*\)$/i', $field, $m)) {
                if (!isset($inContract[strtolower($field)])) {
                    $refuse[strtolower($field)] = true;
                }
                continue;
            }
            $func = strtoupper($m[1]);
            if ($func === 'COUNT' && $m[2] === '*') {
                $grant['COUNT_ALL'] = true;
                continue;
            }
            $key = $func . '_' . preg_replace('/[^a-zA-Z0-9_]/', '_', $m[2]);
            if (isset($inContract[strtolower($m[2])])) {
                $grant[$key] = true;
            } else {
                $refuse[strtolower($key)] = true;
            }
        }
        foreach (array_keys($grant) as $key) {
            // The key carries the column's own spelling, which the request may not match.
            foreach (array_keys($allowed) as $name) {
                $named = strstr($key, '_', true) . '_' . preg_replace('/[^a-zA-Z0-9_]/', '_', (string) $name);
                if (strcasecmp($named, $key) === 0) {
                    $allowed[$named] = true;
                }
            }
            $allowed[$key] = $allowed[strtolower($key)] = $allowed[strtoupper($key)] = true;
        }

        return array_filter($allowed, static fn ($key) => !isset($refuse[strtolower((string) $key)]), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Shape one table entry of the condensed data model (_spec?model=true) to
     * the contract: columns, sample rows, enum values, value meanings and
     * relationships that the contract does not expose are removed, so an
     * agent is never told about data the API will not return.
     *
     * @param array<string, mixed> $entry
     * @param array<string, bool>  $allowed
     * @return array<string, mixed>
     */
    public static function shapeModelTable(array $entry, array $allowed): array
    {
        // The model names columns as the API returns them, so the rule is the one
        // applied to records: an alias set after the contract was locked is not in it.
        if (isset($entry['columns']) && is_array($entry['columns'])) {
            $entry['columns'] = array_values(array_filter(
                $entry['columns'],
                static fn ($c) => isset($allowed[(string) ($c['name'] ?? '')])
            ));
        }
        if (isset($entry['sample_data']) && is_array($entry['sample_data'])) {
            $entry['sample_data'] = array_map(
                static fn ($row) => is_array($row) ? array_intersect_key($row, $allowed) : $row,
                $entry['sample_data']
            );
        }
        if (isset($entry['enum_values']) && is_array($entry['enum_values'])) {
            $entry['enum_values'] = array_intersect_key($entry['enum_values'], $allowed);
            if ($entry['enum_values'] === []) {
                unset($entry['enum_values']);
            }
        }

        return $entry;
    }

    /**
     * Drop entries of a `semantics` block (df-semantic) that name a column the
     * contract hides. The contract enricher runs first (priority -100), so the
     * block is normally built from the shaped model already; this only guards
     * against an enricher order that put the block in first. Notes are plain
     * sentences and are left as they are.
     *
     * @param array<string, mixed>               $semantics
     * @param array<string, array<string, bool>> $allowedByTable table => allowed keys
     * @return array<string, mixed>
     */
    public static function shapeSemantics(array $semantics, array $allowedByTable): array
    {
        $hides = static function (?string $table, array $fields) use ($allowedByTable): bool {
            if ($table === null || !isset($allowedByTable[$table])) {
                return false;
            }
            foreach ($fields as $f) {
                if (is_string($f) && $f !== '' && $f !== '*' && !isset($allowedByTable[$table][$f])) {
                    return true;
                }
            }

            return false;
        };
        $dropped = 0;
        $keep = static function (string $key, callable $hidden) use (&$semantics, &$dropped): void {
            if (!isset($semantics[$key]) || !is_array($semantics[$key])) {
                return;
            }
            $before = count($semantics[$key]);
            $semantics[$key] = array_values(array_filter($semantics[$key], static fn ($e) => !is_array($e) || !$hidden($e)));
            $dropped += $before - count($semantics[$key]);
            if ($semantics[$key] === []) {
                unset($semantics[$key]);
            }
        };
        $keep('glossary', static fn (array $g) => $hides($g['table'] ?? null, [$g['field'] ?? null]));
        $keep('metrics', static function (array $m) use ($hides) {
            $args = $m['run_with']['arguments'] ?? [];
            $fields = array_map(static fn ($a) => is_array($a) ? ($a['field'] ?? null) : null, (array) ($args['aggregates'] ?? []));

            return $hides($args['table_name'] ?? null, array_merge($fields, (array) ($args['group_by'] ?? [])));
        });
        $keep('verified_queries', static function (array $q) use ($hides) {
            $args = $q['run_with']['arguments'] ?? [];

            return $hides($args['table_name'] ?? null, (array) ($args['fields'] ?? []));
        });
        if ($dropped > 0) {
            $semantics['omitted'] = (int) ($semantics['omitted'] ?? 0) + $dropped;
        }

        return $semantics;
    }
}
