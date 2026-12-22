<?php

declare(strict_types=1);
/**
 * This file is part of Hyperf.
 *
 * @link     https://www.hyperf.io
 * @document https://hyperf.wiki
 * @contact  group@hyperf.io
 * @license  https://github.com/hyperf/hyperf/blob/master/LICENSE
 */

namespace App\PullMode\Source;

use App\Service\IdMappingService;
use Hyperf\DbConnection\Db;
use Hyperf\Di\Annotation\Inject;

/**
 * Source legada `hist` → `analytics` (histórico de importações e exportações).
 *
 * Só migra `tipo` `imp`/`exp`, gravado em maiúsculas. Usuário, empresa e
 * layout não passam pelo `fkMap()`: são resolvidos no `transformRow()` e,
 * quando não existem no destino, a FK fica nula e a linha guarda o nome do
 * legado (ou `DESCONHECIDO`, se nem o legado tiver o registro). O
 * `contract_name` é lido uma vez por conexão no `paginate()` e injetado em
 * cada linha. `contract_id` segue o fluxo padrão via `legacy_contract_id`.
 */
class AnalyticsSource extends AbstractLegacySource
{
    /**
     * Nome gravado quando o vínculo não foi migrado e nem o legado tem o registro.
     */
    public const UNKNOWN_NAME = 'DESCONHECIDO';

    /**
     * Campo legado => [mapeamento, coluna FK, coluna nome]. O layout das linhas
     * `EXP` também é o de importação, então resolve pelo mapeamento `layouts`.
     */
    private const LINKS = [
        'legacy_user_id' => ['users', 'user_id', 'user_name'],
        'legacy_company_id' => ['companies', 'company_id', 'company_name'],
        'legacy_layout_id' => ['layouts', 'layout_id', 'layout_name'],
    ];

    /**
     * Mesma expressão com que o `ContractSource` grava `contracts.name`.
     */
    private const CONTRACT_NAME_SQL = <<<'SQL'
        SELECT COALESCE(NULLIF(fantasia, ''), razaosocial) AS name
        FROM contrato
        WHERE pk <> 0
        ORDER BY pk
        LIMIT 1
    SQL;

    #[Inject]
    protected IdMappingService $idMappingService;

    /**
     * Nome do contrato por conexão legada (inclusive null, quando não há contrato).
     *
     * @var array<string, null|string>
     */
    private array $contractNames = [];

    public function entity(): string
    {
        return 'analytics';
    }

    public function targetTable(): string
    {
        return 'analytics';
    }

    public function sql(): string
    {
        return <<<'SQL'
            SELECT
                h.pk AS legacy_id,
                CURRENT_DATABASE() AS legacy_contract_id,
                h.fk_empresa legacy_company_id,
                h.fk_layout legacy_layout_id,
                h.fk_usuario legacy_user_id,

                NULL contract_name,
                e.razaosocial company_name,
                l.nome layout_name,
                u.nome user_name,
                false user_is_support,
                h.lancamentos records_count,
                UPPER(h.tipo) "type",
                h.inclusao created_at,
                h.alteracao updated_at
            FROM hist h
            LEFT JOIN empresas e ON e.pk = h.fk_empresa
            LEFT JOIN layout l ON l.pk = h.fk_layout
            LEFT JOIN usuarios u ON u.pk = h.fk_usuario
            WHERE LOWER(h.tipo) IN ('imp', 'exp')
              AND h.pk > COALESCE(CAST(NULLIF(:last_id, '') AS INTEGER), 0)
            ORDER BY h.pk
            LIMIT :limit
        SQL;
    }

    public function countSql(): ?string
    {
        return <<<'SQL'
            SELECT COUNT(*) AS count
            FROM hist
            WHERE LOWER(tipo) IN ('imp', 'exp')
        SQL;
    }

    /**
     * Injeta o `contract_name` em cada linha. O nome é lido uma vez por conexão:
     * a instância vem do container e atende vários jobs do worker, e o nome da
     * conexão é único por banco legado. Repetições do `paginate` (retry
     * transitório, retomada) usam o valor guardado.
     *
     * @return array<int, array<string, mixed>>
     */
    public function paginate(string $connection, ?string $lastId, int $limit): array
    {
        $rows = parent::paginate($connection, $lastId, $limit);

        if ($rows === []) {
            return [];
        }

        $contractName = $this->contractName($connection);
        foreach ($rows as &$row) {
            $row['contract_name'] = $contractName;
        }
        unset($row);

        return $rows;
    }

    /**
     * Resolve usuário, empresa e layout aqui, e não no `fkMap()`: quando o
     * vínculo não existe no destino, a FK fica nula e o nome do legado é
     * mantido no lugar dele. `legacy_id` e `legacy_contract_id` ficam para o
     * pipeline.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public function transformRow(array $row, string $contractId): array
    {
        foreach (self::LINKS as $legacyField => [$mappingEntity, $idField, $nameField]) {
            $row = $this->resolveLink($row, $legacyField, $mappingEntity, $idField, $nameField, $contractId);
        }

        return $row;
    }

    private function contractName(string $connection): ?string
    {
        if (! array_key_exists($connection, $this->contractNames)) {
            $result = Db::connection($connection)->selectOne(self::CONTRACT_NAME_SQL);
            $this->contractNames[$connection] = $result->name ?? null;
        }

        return $this->contractNames[$connection];
    }

    /**
     * `fk_*` nulo ou 0 não é vínculo: FK e nome nulos, mesmo que o join tenha
     * trazido um nome (`empresas.pk = 0`). Senão, grava o uuid (ou null) e o
     * nome do join, ou `DESCONHECIDO` quando o legado também não tem o registro.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function resolveLink(
        array $row,
        string $legacyField,
        string $mappingEntity,
        string $idField,
        string $nameField,
        string $contractId
    ): array {
        if (empty($row[$legacyField])) {
            $row[$idField] = null;
            $row[$nameField] = null;
        } else {
            $row[$idField] = $this->idMappingService->resolve($mappingEntity, (string) $row[$legacyField], $contractId);

            $legacyName = $row[$nameField] ?? null;
            $row[$nameField] = $legacyName !== null && trim((string) $legacyName) !== ''
                ? $legacyName
                : self::UNKNOWN_NAME;
        }

        unset($row[$legacyField]);

        return $row;
    }
}
