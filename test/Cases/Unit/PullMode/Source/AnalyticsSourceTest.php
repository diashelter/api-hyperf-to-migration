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

namespace HyperfTest\Cases\Unit\PullMode\Source;

use App\PullMode\Source\AnalyticsSource;
use App\PullMode\Source\CompanySource;
use App\PullMode\Source\LayoutSource;
use App\PullMode\Source\ReplicatedLayoutSource;
use App\PullMode\Source\UserSource;
use App\Service\EntityMetadataRegistry;
use App\Service\IdMappingService;
use HyperfTest\UnitTestCase;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use stdClass;

/**
 * @internal
 */
#[CoversClass(AnalyticsSource::class)]
final class AnalyticsSourceTest extends UnitTestCase
{
    private const CONTRACT_ID = 'cont_plustech';

    private const USER_UUID = '01981a00-0000-7000-8000-0000000000e1';

    private const COMPANY_UUID = '01981a00-0000-7000-8000-0000000000e2';

    private const LAYOUT_UUID = '01981a00-0000-7000-8000-0000000000e3';

    private const CONTRACT_NAME = 'PLUSTECH TECNOLOGIA';

    /**
     * Colunas do destino (schema D1 da spec irmã) mais as duas chaves que o
     * pipeline remove (`legacy_id` e `legacy_contract_id`).
     */
    private const EXPECTED_KEYS = [
        'company_id',
        'company_name',
        'contract_name',
        'created_at',
        'layout_id',
        'layout_name',
        'legacy_contract_id',
        'legacy_id',
        'records_count',
        'type',
        'updated_at',
        'user_id',
        'user_is_support',
        'user_name',
    ];

    // ---------------------------------------------------------------------
    // T2 — classe, SQL e contagem
    // ---------------------------------------------------------------------

    public function testSqlPaginatesByKeysetOnHistPk(): void
    {
        $sql = $this->normalizeWhitespace((new AnalyticsSource())->sql());

        $this->assertStringContainsString("h.pk > COALESCE(CAST(NULLIF(:last_id, '') AS INTEGER), 0)", $sql);
        $this->assertStringContainsString('ORDER BY h.pk', $sql);
        $this->assertStringEndsWith('LIMIT :limit', $sql);
        $this->assertSame(1, substr_count($sql, ':last_id'));
        $this->assertSame(1, substr_count($sql, ':limit'));
    }

    public function testSqlFiltersAndUppercasesType(): void
    {
        $sql = $this->normalizeWhitespace((new AnalyticsSource())->sql());

        $this->assertStringContainsString('UPPER(h.tipo) "type"', $sql);
        $this->assertStringContainsString("WHERE LOWER(h.tipo) IN ('imp', 'exp')", $sql);
    }

    public function testSqlSelectsDestinationColumnNames(): void
    {
        $sql = $this->normalizeWhitespace((new AnalyticsSource())->sql());

        foreach ([
            'h.pk AS legacy_id',
            'CURRENT_DATABASE() AS legacy_contract_id',
            'h.fk_empresa legacy_company_id',
            'h.fk_layout legacy_layout_id',
            'h.fk_usuario legacy_user_id',
            'NULL contract_name',
            'e.razaosocial company_name',
            'l.nome layout_name',
            'u.nome user_name',
            'false user_is_support',
            'h.lancamentos records_count',
            '"type"',
            'h.inclusao created_at',
            'h.alteracao updated_at',
            'FROM hist h',
            'LEFT JOIN empresas e ON e.pk = h.fk_empresa',
            'LEFT JOIN layout l ON l.pk = h.fk_layout',
            'LEFT JOIN usuarios u ON u.pk = h.fk_usuario',
        ] as $fragment) {
            $this->assertStringContainsString($fragment, $sql);
        }

        $this->assertStringNotContainsString('records_total', $sql);
        $this->assertStringNotContainsString('source_id', $sql);
    }

    public function testCountSqlUsesSameTypeFilter(): void
    {
        $this->assertSame(
            "SELECT COUNT(*) AS count FROM hist WHERE LOWER(tipo) IN ('imp', 'exp')",
            $this->normalizeWhitespace((string) (new AnalyticsSource())->countSql())
        );
    }

    public function testEntityMappingAndTargetAreAnalytics(): void
    {
        $source = new AnalyticsSource();

        $this->assertSame('analytics', $source->entity());
        $this->assertSame('analytics', $source->idMappingEntity());
        $this->assertSame('analytics', $source->targetTable());
    }

    public function testFkMapOnlyResolvesContract(): void
    {
        $this->assertSame(['legacy_contract_id' => 'contracts'], (new AnalyticsSource())->fkMap());
    }

    // ---------------------------------------------------------------------
    // T3 — transformRow
    // ---------------------------------------------------------------------

    public function testTransformRowResolvesMappedLinksAndKeepsLegacyNames(): void
    {
        $calls = [];
        $row = $this->sourceWithMappings($this->allMapped(), $calls)
            ->transformRow($this->histRow(), self::CONTRACT_ID);

        $this->assertSame(self::USER_UUID, $row['user_id']);
        $this->assertSame(self::COMPANY_UUID, $row['company_id']);
        $this->assertSame(self::LAYOUT_UUID, $row['layout_id']);
        $this->assertSame('Joao da Silva', $row['user_name']);
        $this->assertSame('Plustech Comercio Ltda', $row['company_name']);
        $this->assertSame('Extrato Banco do Brasil', $row['layout_name']);
        $this->assertSame([
            ['users', '3', self::CONTRACT_ID],
            ['companies', '280', self::CONTRACT_ID],
            ['layouts', '20', self::CONTRACT_ID],
        ], $calls);
    }

    public function testTransformRowKeepsLegacyNameWhenLinkWasNotMigrated(): void
    {
        $row = $this->sourceWithMappings([])
            ->transformRow($this->histRow(), self::CONTRACT_ID);

        $this->assertNull($row['user_id']);
        $this->assertNull($row['company_id']);
        $this->assertNull($row['layout_id']);
        $this->assertSame('Joao da Silva', $row['user_name']);
        $this->assertSame('Plustech Comercio Ltda', $row['company_name']);
        $this->assertSame('Extrato Banco do Brasil', $row['layout_name']);
    }

    #[DataProvider('links')]
    public function testTransformRowWritesDesconhecidoWhenLegacyHasNoRecord(
        string $legacyField,
        string $mappingEntity,
        string $idField,
        string $nameField
    ): void {
        $mappings = $this->allMapped();
        unset($mappings[$mappingEntity]);

        $row = $this->sourceWithMappings($mappings)
            ->transformRow($this->histRow([$nameField => null]), self::CONTRACT_ID);

        $this->assertNull($row[$idField]);
        $this->assertSame('DESCONHECIDO', $row[$nameField]);
        $this->assertSame('DESCONHECIDO', AnalyticsSource::UNKNOWN_NAME);
        $this->assertArrayNotHasKey($legacyField, $row);
    }

    /**
     * @return array<string, array{string, string, string, string}>
     */
    public static function links(): array
    {
        return [
            'usuario' => ['legacy_user_id', 'users', 'user_id', 'user_name'],
            'empresa' => ['legacy_company_id', 'companies', 'company_id', 'company_name'],
            'layout' => ['legacy_layout_id', 'layouts', 'layout_id', 'layout_name'],
        ];
    }

    #[DataProvider('emptyLegacyFks')]
    public function testTransformRowClearsLinkAndNameWhenLegacyFkIsEmpty(
        string $legacyField,
        string $mappingEntity,
        string $idField,
        string $nameField,
        int|string|null $emptyValue
    ): void {
        $calls = [];
        $row = $this->sourceWithMappings($this->allMapped(), $calls)
            ->transformRow($this->histRow([$legacyField => $emptyValue]), self::CONTRACT_ID);

        // O join traz nome mesmo para fk = 0 (ex.: empresas.pk = 0), e ele é descartado.
        $this->assertNull($row[$idField]);
        $this->assertNull($row[$nameField]);
        $this->assertArrayNotHasKey($legacyField, $row);
        $this->assertNotContains($mappingEntity, array_column($calls, 0));
        $this->assertCount(2, $calls);
    }

    /**
     * @return array<string, array{string, string, string, string, null|int|string}>
     */
    public static function emptyLegacyFks(): array
    {
        $cases = [];
        foreach (self::links() as $label => $link) {
            foreach (['null' => null, 'zero' => 0, 'zero texto' => '0'] as $valueLabel => $value) {
                $cases[$label . ' ' . $valueLabel] = [...$link, $value];
            }
        }

        return $cases;
    }

    public function testTransformRowResolvesExportLayoutByImportLayoutMapping(): void
    {
        $calls = [];
        $row = $this->sourceWithMappings($this->allMapped(), $calls)
            ->transformRow($this->histRow(['type' => 'EXP']), self::CONTRACT_ID);

        $this->assertSame('EXP', $row['type']);
        $this->assertSame(self::LAYOUT_UUID, $row['layout_id']);
        $this->assertContains(['layouts', '20', self::CONTRACT_ID], $calls);
    }

    public function testTransformRowLeavesOnlyDestinationColumnsAndPipelineKeys(): void
    {
        $row = $this->sourceWithMappings($this->allMapped())
            ->transformRow($this->histRow(), self::CONTRACT_ID);

        $keys = array_keys($row);
        sort($keys);

        $this->assertSame(self::EXPECTED_KEYS, $keys);
        $this->assertSame(51, $row['legacy_id']);
        $this->assertSame(self::CONTRACT_ID, $row['legacy_contract_id']);
        $this->assertSame(765, $row['records_count']);
        $this->assertSame('IMP', $row['type']);
        $this->assertFalse($row['user_is_support']);
        $this->assertSame('2024-12-17 16:38:50.590', $row['created_at']);
        $this->assertSame('2024-12-17 16:39:05.286', $row['updated_at']);
    }

    public function testTransformRowWithSampleRows(): void
    {
        $source = $this->sourceWithMappings($this->allMapped());

        $row51 = $source->transformRow($this->histRow(), self::CONTRACT_ID);
        $row52 = $source->transformRow($this->histRow([
            'legacy_id' => 52,
            'legacy_layout_id' => 1023,
            'layout_name' => 'Extrato Itau',
            'records_count' => 768,
            'created_at' => '2024-12-17 17:32:00.763',
            'updated_at' => '2024-12-17 17:32:20.784',
        ]), self::CONTRACT_ID);
        $row57 = $source->transformRow($this->histRow([
            'legacy_id' => 57,
            'legacy_layout_id' => 1025,
            'layout_name' => null,
            'records_count' => 8,
            'created_at' => '2024-12-17 18:07:45.435',
            'updated_at' => '2024-12-17 18:07:47.954',
        ]), self::CONTRACT_ID);

        $this->assertSame(
            [self::USER_UUID, self::COMPANY_UUID, self::LAYOUT_UUID, 'Extrato Banco do Brasil', 765],
            [$row51['user_id'], $row51['company_id'], $row51['layout_id'], $row51['layout_name'], $row51['records_count']]
        );
        $this->assertSame(
            [self::USER_UUID, self::COMPANY_UUID, null, 'Extrato Itau', 768],
            [$row52['user_id'], $row52['company_id'], $row52['layout_id'], $row52['layout_name'], $row52['records_count']]
        );
        $this->assertSame(
            [self::USER_UUID, self::COMPANY_UUID, null, 'DESCONHECIDO', 8],
            [$row57['user_id'], $row57['company_id'], $row57['layout_id'], $row57['layout_name'], $row57['records_count']]
        );
    }

    // ---------------------------------------------------------------------
    // T4 — paginate com contract_name
    // ---------------------------------------------------------------------

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPaginateReadsContractNameOnceAndInjectsItInEveryRow(): void
    {
        $connection = $this->mockLegacyConnections(['legacy_plustech'])['legacy_plustech'];
        $connection->shouldReceive('select')
            ->once()
            ->with(Mockery::type('string'), ['last_id' => '', 'limit' => 2])
            ->andReturn([$this->legacyRow(51), $this->legacyRow(52)]);
        $connection->shouldReceive('select')
            ->once()
            ->with(Mockery::type('string'), ['last_id' => '52', 'limit' => 2])
            ->andReturn([$this->legacyRow(53)]);
        $connection->shouldReceive('selectOne')
            ->once()
            ->with(Mockery::on(static fn (string $sql): bool => str_contains($sql, 'FROM contrato')))
            ->andReturn((object) ['name' => self::CONTRACT_NAME]);

        $source = new AnalyticsSource();
        $firstPage = $source->paginate('legacy_plustech', null, 2);
        $secondPage = $source->paginate('legacy_plustech', '52', 2);

        $this->assertSame([51, 52], array_column($firstPage, 'legacy_id'));
        $this->assertSame([53], array_column($secondPage, 'legacy_id'));
        $this->assertSame(
            [self::CONTRACT_NAME, self::CONTRACT_NAME, self::CONTRACT_NAME],
            array_column([...$firstPage, ...$secondPage], 'contract_name')
        );
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPaginateCachesContractNamePerConnection(): void
    {
        $connections = $this->mockLegacyConnections(['legacy_plustech', 'legacy_acessus']);
        foreach (['legacy_plustech' => self::CONTRACT_NAME, 'legacy_acessus' => 'ACESSUS CONTABIL'] as $name => $contractName) {
            $connections[$name]->shouldReceive('select')->twice()->andReturn([$this->legacyRow(51)]);
            $connections[$name]->shouldReceive('selectOne')->once()->andReturn((object) ['name' => $contractName]);
        }

        $source = new AnalyticsSource();
        $plustech = [$source->paginate('legacy_plustech', null, 1), $source->paginate('legacy_plustech', '51', 1)];
        $acessus = [$source->paginate('legacy_acessus', null, 1), $source->paginate('legacy_acessus', '51', 1)];

        $this->assertSame([self::CONTRACT_NAME, self::CONTRACT_NAME], array_column(array_merge(...$plustech), 'contract_name'));
        $this->assertSame(['ACESSUS CONTABIL', 'ACESSUS CONTABIL'], array_column(array_merge(...$acessus), 'contract_name'));
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testPaginateKeepsContractNameNullWhenContractIsMissing(): void
    {
        $connection = $this->mockLegacyConnections(['legacy_plustech'])['legacy_plustech'];
        $connection->shouldReceive('select')->twice()->andReturn([$this->legacyRow(51)]);
        $connection->shouldReceive('selectOne')->once()->andReturnNull();

        $source = new AnalyticsSource();
        $rows = [...$source->paginate('legacy_plustech', null, 1), ...$source->paginate('legacy_plustech', '51', 1)];

        $this->assertCount(2, $rows);
        $this->assertSame([null, null], array_column($rows, 'contract_name'));
        foreach ($rows as $row) {
            $this->assertArrayHasKey('contract_name', $row);
        }
    }

    // ---------------------------------------------------------------------
    // T5 — registro
    // ---------------------------------------------------------------------

    public function testRegistryRunsAnalyticsLastAfterItsDependencies(): void
    {
        $sources = EntityMetadataRegistry::sources();
        $analyticsPosition = array_search(AnalyticsSource::class, $sources, true);

        $this->assertIsInt($analyticsPosition);
        $this->assertSame(count($sources) - 1, $analyticsPosition);
        foreach ([UserSource::class, LayoutSource::class, ReplicatedLayoutSource::class, CompanySource::class] as $dependency) {
            $dependencyPosition = array_search($dependency, $sources, true);
            $this->assertIsInt($dependencyPosition, $dependency);
            $this->assertLessThan($analyticsPosition, $dependencyPosition, $dependency);
        }
        $this->assertContains('analytics', EntityMetadataRegistry::entityNames());
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * Linha 51 da amostra de `hist`, no formato que o `paginate` devolve
     * (aliases do SQL do D1). Nomes fictícios.
     *
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function histRow(array $overrides = []): array
    {
        return array_replace([
            'legacy_id' => 51,
            'legacy_contract_id' => self::CONTRACT_ID,
            'legacy_company_id' => 280,
            'legacy_layout_id' => 20,
            'legacy_user_id' => 3,
            'contract_name' => null,
            'company_name' => 'Plustech Comercio Ltda',
            'layout_name' => 'Extrato Banco do Brasil',
            'user_name' => 'Joao da Silva',
            'user_is_support' => false,
            'records_count' => 765,
            'type' => 'IMP',
            'created_at' => '2024-12-17 16:38:50.590',
            'updated_at' => '2024-12-17 16:39:05.286',
        ], $overrides);
    }

    private function legacyRow(int $legacyId): stdClass
    {
        return (object) $this->histRow(['legacy_id' => $legacyId]);
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function allMapped(): array
    {
        return [
            'users' => ['3' => self::USER_UUID],
            'companies' => ['280' => self::COMPANY_UUID],
            'layouts' => ['20' => self::LAYOUT_UUID],
        ];
    }

    /**
     * Source com `IdMappingService` em mock. As chamadas de `resolve` ficam
     * em `$calls` como `[entidade, id legado, escopo]`.
     *
     * @param array<string, array<string, string>> $mappings entidade => [id legado => uuid]
     * @param array<int, array{0: string, 1: int|string, 2: string}> $calls
     */
    private function sourceWithMappings(array $mappings, array &$calls = []): AnalyticsSource
    {
        $idMappingService = Mockery::mock(IdMappingService::class);
        $idMappingService->shouldReceive('resolve')->andReturnUsing(
            static function (string $entity, int|string $legacyId, string $scope) use (&$calls, $mappings): ?string {
                $calls[] = [$entity, $legacyId, $scope];
                return $mappings[$entity][(string) $legacyId] ?? null;
            }
        );

        $source = new AnalyticsSource();
        $this->injectProperty($source, 'idMappingService', $idMappingService);

        return $source;
    }

    /**
     * Alias mock de `Db` devolvendo uma conexão em mock por nome.
     *
     * @param array<int, string> $names
     * @return array<string, MockInterface>
     */
    private function mockLegacyConnections(array $names): array
    {
        $db = Mockery::mock('alias:Hyperf\DbConnection\Db');
        $connections = [];
        foreach ($names as $name) {
            $connections[$name] = Mockery::mock();
            $db->shouldReceive('connection')->with($name)->andReturn($connections[$name]);
        }

        return $connections;
    }

    private function normalizeWhitespace(string $sql): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $sql));
    }
}
