<?php

namespace DreamFactory\Core\SchemaContracts\Enrichers;

use DreamFactory\Core\Contracts\DataModelEnricherInterface;
use DreamFactory\Core\SchemaContracts\Enforcement\ContractShape;
use DreamFactory\Core\SchemaContracts\Models\SchemaContractService;
use DreamFactory\Core\SchemaContracts\Models\SchemaContractSnapshot;
use DreamFactory\Core\Services\BaseRestService;

/**
 * Keeps the condensed data model (GET {service}/_spec?model=true, which MCP
 * get_data_model serves) consistent with runtime enforcement: when a service
 * shapes responses to its contracts, the model lists only the columns the
 * API will return, and its sample rows and enum values carry nothing else.
 * Without this the model described (and sampled) contract-hidden columns.
 */
class ContractModelEnricher implements DataModelEnricherInterface
{
    /**
     * Run before other enrichers (df-core sorts by priority(), lower first), so
     * an enricher that describes columns (df-semantic) only sees the columns
     * the contract exposes.
     */
    public function priority(): int
    {
        return -100;
    }

    public function enrich(array $model, BaseRestService $service): array
    {
        if (SchemaContractService::enforcementForName($service->getName()) === SchemaContractService::ENFORCE_OFF) {
            return $model;
        }
        // Contracts are stored by database table name; the model is keyed by API name.
        $apiName = [];
        foreach ($model['tables'] ?? [] as $name => $entry) {
            $apiName[(string) ($entry['table'] ?? $name)] = (string) $name;
        }
        if ($apiName === []) {
            return $model;
        }
        $snapshots = SchemaContractSnapshot::query()
            ->where('service_name', $service->getName())
            ->whereIn('table_name', array_map('strval', array_keys($apiName)))
            ->where('status', SchemaContractSnapshot::STATUS_ACTIVE)
            ->get(['table_name', 'contract_version', 'schema_json']);

        $allowedByTable = [];
        foreach ($snapshots as $s) {
            $canonical = json_decode((string) $s->schema_json, true);
            if (is_array($canonical) && isset($apiName[$s->table_name])) {
                $allowedByTable[$apiName[$s->table_name]] = ContractShape::allowedKeys($canonical);
            }
        }
        foreach ($allowedByTable as $table => $allowed) {
            $model['tables'][$table] = ContractShape::shapeModelTable($model['tables'][$table], $allowed);
        }
        if (isset($model['relationships']) && is_array($model['relationships'])) {
            foreach ($model['relationships'] as $table => $rels) {
                if (isset($allowedByTable[$table]) && is_array($rels)) {
                    $model['relationships'][$table] = array_values(array_filter(
                        $rels,
                        static fn ($r) => isset($allowedByTable[$table][(string) ($r['name'] ?? '')])
                    ));
                }
            }
        }
        if ($allowedByTable !== [] && isset($model['semantics']) && is_array($model['semantics'])) {
            $model['semantics'] = ContractShape::shapeSemantics($model['semantics'], $allowedByTable);
        }

        return $model;
    }
}
