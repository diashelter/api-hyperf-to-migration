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

namespace HyperfTest\Cases\Unit\Service;

use App\PullMode\Source\AbstractLegacySource;
use App\PullMode\Source\AnalyticsSource;
use App\PullMode\Source\ReplicatedLayoutSource;
use App\Service\EntityMigrator;
use App\Service\IdMappingService;
use App\Service\MigrationJobService;
use App\Service\ParallelInsertService;
use App\Trait\RecordPreparation;
use Hyperf\Collection\Collection;
use HyperfTest\UnitTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use ReflectionMethod;
use RuntimeException;

use function Swoole\Coroutine\run;

/**
 * @internal
 */
#[CoversClass(EntityMigrator::class)]
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EntityMigratorTest extends UnitTestCase
{
    private const JOB_ID = '01981a00-0000-7000-8000-000000000001';

    private const CONTRACT_SCOPE = 'cont_acessus';

    private const CONTRACT_UUID = '01981a00-0000-7000-8000-0000000000c1';

    private const MASTER_UUID = '01981a00-0000-7000-8000-0000000000a1';

    private const REPLICATED_UUID = '01981a00-0000-7000-8000-0000000000b1';

    private const ANALYTICS_UUID = '01981a00-0000-7000-8000-0000000000d1';

    private const USER_UUID = '01981a00-0000-7000-8000-0000000000e1';

    private const COMPANY_UUID = '01981a00-0000-7000-8000-0000000000e2';

    private const LAYOUT_UUID = '01981a00-0000-7000-8000-0000000000e3';

    public function testFilterExistingContractUserRecordsSkipsExistingAndRepeatedPairs(): void
    {
        $db = Mockery::mock('alias:Hyperf\DbConnection\Db');
        $connection = Mockery::mock();
        $builder = Mockery::mock();

        $db->shouldReceive('connection')
            ->once()
            ->with('conciliador_web')
            ->andReturn($connection);

        $connection->shouldReceive('table')
            ->once()
            ->with('contract_user')
            ->andReturn($builder);

        $builder->shouldReceive('select')
            ->once()
            ->with(['user_id', 'contract_id'])
            ->andReturnSelf();

        $builder->shouldReceive('whereIn')
            ->once()
            ->with('user_id', ['user-1', 'user-2', 'user-3'])
            ->andReturnSelf();

        $builder->shouldReceive('whereIn')
            ->once()
            ->with('contract_id', ['contract-1', 'contract-2'])
            ->andReturnSelf();

        $builder->shouldReceive('get')
            ->once()
            ->andReturn([
                (object) ['user_id' => 'user-2', 'contract_id' => 'contract-1'],
            ]);

        $records = [
            ['user_id' => 'user-1', 'contract_id' => 'contract-1', 'role_id' => 'role-user', 'contract_admin' => false],
            ['user_id' => 'user-1', 'contract_id' => 'contract-1', 'role_id' => 'role-user', 'contract_admin' => false],
            ['user_id' => 'user-2', 'contract_id' => 'contract-1', 'role_id' => 'role-owner', 'contract_admin' => true],
            ['user_id' => 'user-3', 'contract_id' => 'contract-2', 'role_id' => 'role-user', 'contract_admin' => false],
        ];

        [$toInsert, $skipped] = $this->invokeFilterExistingContractUserRecords($records);

        $this->assertSame(2, $skipped);
        $this->assertSame(
            [
                ['user_id' => 'user-1', 'contract_id' => 'contract-1', 'role_id' => 'role-user', 'contract_admin' => false],
                ['user_id' => 'user-3', 'contract_id' => 'contract-2', 'role_id' => 'role-user', 'contract_admin' => false],
            ],
            $toInsert
        );
    }

    public function testFilterExistingUserCompanyRestrictionRecordsSkipsExistingAndRepeatedTriples(): void
    {
        $db = Mockery::mock('alias:Hyperf\DbConnection\Db');
        $connection = Mockery::mock();
        $builder = Mockery::mock();

        $db->shouldReceive('connection')
            ->once()
            ->with('conciliador_web')
            ->andReturn($connection);

        $connection->shouldReceive('table')
            ->once()
            ->with('user_company_restrictions')
            ->andReturn($builder);

        $builder->shouldReceive('select')
            ->once()
            ->with(['contract_id', 'user_id', 'company_id'])
            ->andReturnSelf();

        $builder->shouldReceive('whereIn')
            ->once()
            ->with('contract_id', ['contract-1'])
            ->andReturnSelf();

        $builder->shouldReceive('whereIn')
            ->once()
            ->with('user_id', ['user-1', 'user-2', 'user-3'])
            ->andReturnSelf();

        $builder->shouldReceive('whereIn')
            ->once()
            ->with('company_id', ['company-1', 'company-2'])
            ->andReturnSelf();

        $builder->shouldReceive('get')
            ->once()
            ->andReturn([
                (object) ['contract_id' => 'contract-1', 'user_id' => 'user-2', 'company_id' => 'company-1'],
            ]);

        $records = [
            ['contract_id' => 'contract-1', 'user_id' => 'user-1', 'company_id' => 'company-1'],
            ['contract_id' => 'contract-1', 'user_id' => 'user-1', 'company_id' => 'company-1'],
            ['contract_id' => 'contract-1', 'user_id' => 'user-2', 'company_id' => 'company-1'],
            ['contract_id' => 'contract-1', 'user_id' => 'user-3', 'company_id' => 'company-2'],
        ];

        [$toInsert, $skipped] = $this->invokeFilterExistingUserCompanyRestrictionRecords($records);

        $this->assertSame(2, $skipped);
        $this->assertSame(
            [
                ['contract_id' => 'contract-1', 'user_id' => 'user-1', 'company_id' => 'company-1'],
                ['contract_id' => 'contract-1', 'user_id' => 'user-3', 'company_id' => 'company-2'],
            ],
            $toInsert
        );
    }

    public function testResolveContractIdThrowsWhenRequiredContractMappingIsMissing(): void
    {
        $idMappingService = Mockery::mock(IdMappingService::class);
        $idMappingService->shouldReceive('resolve')
            ->once()
            ->with('contracts', 'cont_acessus', 'cont_acessus')
            ->andReturn(null);

        $preparation = new class {
            use RecordPreparation;

            /**
             * @param array<string, mixed> $record
             * @return array<string, mixed>
             */
            public function resolveContract(IdMappingService $service, array $record, string $contractId): array
            {
                return $this->recordPrepResolveContractIdFK($service, $record, $contractId);
            }
        };

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage("Contract mapping not found for migration scope 'cont_acessus'.");

        $preparation->resolveContract($idMappingService, ['name' => 'ACME'], 'cont_acessus');
    }

    public function testTransientDatabaseRetryRetriesConnectionFailures(): void
    {
        $this->setEnvValue('MIGRATION_TRANSIENT_DB_RETRY_ATTEMPTS', '3');
        $this->setEnvValue('MIGRATION_TRANSIENT_DB_RETRY_DELAY_MS', '0');

        $attempts = 0;
        $method = new ReflectionMethod(EntityMigrator::class, 'withTransientDatabaseRetry');

        $result = $method->invoke(new EntityMigrator(), function () use (&$attempts): string {
            ++$attempts;

            if ($attempts < 3) {
                throw new RuntimeException('SQLSTATE[08006] [7] could not send SSL negotiation packet: Resource temporarily unavailable');
            }

            return 'ok';
        });

        $this->assertSame('ok', $result);
        $this->assertSame(3, $attempts);
    }

    public function testTransientDatabaseRetryDoesNotRetryPermanentFailures(): void
    {
        $this->setEnvValue('MIGRATION_TRANSIENT_DB_RETRY_ATTEMPTS', '3');
        $this->setEnvValue('MIGRATION_TRANSIENT_DB_RETRY_DELAY_MS', '0');

        $attempts = 0;
        $method = new ReflectionMethod(EntityMigrator::class, 'withTransientDatabaseRetry');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SQLSTATE[23505]');

        try {
            $method->invoke(new EntityMigrator(), function () use (&$attempts): string {
                ++$attempts;

                throw new RuntimeException('SQLSTATE[23505]: Unique violation');
            });
        } finally {
            $this->assertSame(1, $attempts);
        }
    }

    public function testEntityPipelineStallRequiresConfiguredTimeWithoutProgress(): void
    {
        $method = new ReflectionMethod(EntityMigrator::class, 'entityPipelineHasStalled');
        $migrator = new EntityMigrator();

        $this->assertFalse($method->invoke($migrator, 100.0, 900, 999.99));
        $this->assertTrue($method->invoke($migrator, 100.0, 900, 1000.0));
        $this->assertFalse($method->invoke($migrator, 100.0, 0, 1000.0));
    }

    public function testMappingsForSuccessfulInsertsKeepsOnlyRecordsFromSuccessfulChunks(): void
    {
        $method = new ReflectionMethod(EntityMigrator::class, 'mappingsForSuccessfulInserts');
        $migrator = new EntityMigrator();

        $mappings = [
            'legacy-1' => 'new-1',
            'legacy-2' => 'new-2',
            'legacy-3' => 'new-3',
        ];
        $insertResult = [
            'inserted' => 2,
            'failed' => 1,
            'successful_record_ids' => ['new-1', 'new-3'],
        ];

        $this->assertSame(
            [
                'legacy-1' => 'new-1',
                'legacy-3' => 'new-3',
            ],
            $method->invoke($migrator, $mappings, $insertResult)
        );
    }

    public function testMappingsForSuccessfulInsertsKeepsAllMappingsWhenBatchFullyInserted(): void
    {
        $method = new ReflectionMethod(EntityMigrator::class, 'mappingsForSuccessfulInserts');
        $migrator = new EntityMigrator();

        $mappings = [
            'legacy-1' => 'new-1',
            'legacy-2' => 'new-2',
        ];

        $this->assertSame(
            $mappings,
            $method->invoke($migrator, $mappings, ['inserted' => 2, 'failed' => 0])
        );
    }

    public function testMigrateUsesEntityForProgressAndMappingOfCommonSource(): void
    {
        $source = $this->createSource('layouts', [['legacy_id' => 10, 'name' => 'Mestre']]);

        [$totals, $calls] = $this->runMigrate($source);

        $this->assertSame('completed', $totals['status'], $totals['error_message'] ?? '');
        $this->assertSame(1, $totals['inserted']);
        $this->assertSame(['layouts'], $calls['resolveMany']);
        $this->assertSame(['layouts'], $calls['storeBatch']);
        $this->assertSame(['layouts'], $calls['getEntityProgress']);
        $this->assertSame(['layouts'], array_values(array_unique($calls['updateEntityProgress'])));
    }

    /**
     * O fkMap espera o id legado. Se o transformRow já trocou o valor pelo UUID,
     * o mapeamento não é encontrado e o campo sai do registro.
     */
    public function testMigrateDropsForeignKeyAlreadyResolvedBeforeFkMap(): void
    {
        $source = $this->createSource(
            'layouts',
            [['legacy_id' => 20, 'name' => 'Replicado', 'reference_layout' => self::MASTER_UUID]],
            ['legacy_contract_id' => 'contracts', 'reference_layout' => 'layouts'],
        );

        [$totals, $calls] = $this->runMigrate($source, ['layouts' => ['10' => self::MASTER_UUID]]);

        $this->assertSame('completed', $totals['status'], $totals['error_message'] ?? '');
        $this->assertContains(['layouts', mb_strtoupper(self::MASTER_UUID)], $calls['resolve']);
        $this->assertCount(1, $calls['insertBatch']);
        $this->assertSame('REPLICADO', $calls['insertBatch'][0]['name']);
        $this->assertSame(self::CONTRACT_UUID, $calls['insertBatch'][0]['contract_id']);
        $this->assertArrayNotHasKey('reference_layout', $calls['insertBatch'][0]);
    }

    public function testMigrateSeparatesMappingEntityFromProgressEntity(): void
    {
        $source = $this->createSource(
            'replicated_layouts',
            [['legacy_id' => 20, 'name' => 'Replicado']],
            mappingEntity: 'layouts',
        );

        [$totals, $calls] = $this->runMigrate($source);

        $this->assertSame('completed', $totals['status'], $totals['error_message'] ?? '');
        $this->assertSame(1, $totals['inserted']);
        $this->assertSame(['layouts'], $calls['resolveMany']);
        $this->assertSame(['layouts'], $calls['storeBatch']);
        $this->assertSame(['replicated_layouts'], $calls['getEntityProgress']);
        $this->assertSame(['replicated_layouts'], array_values(array_unique($calls['updateEntityProgress'])));
    }

    public function testMigrateSkipsRecordAlreadyMappedUnderMappingEntity(): void
    {
        $db = Mockery::mock('alias:Hyperf\DbConnection\Db');
        $builder = Mockery::mock();

        $db->shouldReceive('connection')->once()->with('conciliador_web')->andReturn($builder);
        $builder->shouldReceive('table')->once()->with('layouts')->andReturnSelf();
        $builder->shouldReceive('whereIn')->once()->with('id', [self::REPLICATED_UUID])->andReturnSelf();
        $builder->shouldReceive('pluck')->once()->with('id')->andReturn(new Collection([self::REPLICATED_UUID]));

        $source = $this->createSource(
            'replicated_layouts',
            [['legacy_id' => 20, 'name' => 'Replicado']],
            mappingEntity: 'layouts',
        );

        [$totals, $calls] = $this->runMigrate($source, ['layouts' => ['20' => self::REPLICATED_UUID]]);

        $this->assertSame('completed', $totals['status'], $totals['error_message'] ?? '');
        $this->assertSame(1, $totals['skipped']);
        $this->assertSame(0, $totals['inserted']);
        $this->assertSame([], $calls['insertBatch']);
        $this->assertSame([], $calls['storeBatch']);
    }

    public function testMigrateKeepsMasterReferenceOfReplicatedLayout(): void
    {
        $source = new class extends ReplicatedLayoutSource {
            public function count(string $connection): ?int
            {
                return 1;
            }

            public function paginate(string $connection, ?string $lastId, int $limit): array
            {
                return $lastId === null
                    ? [['code' => 2000, 'legacy_id' => 20, 'name' => 'Replicado', 'reference_layout' => 10]]
                    : [];
            }
        };

        [$totals, $calls] = $this->runMigrate($source, ['layouts' => ['10' => self::MASTER_UUID]]);

        $this->assertSame('completed', $totals['status'], $totals['error_message'] ?? '');
        $this->assertCount(1, $calls['insertBatch']);
        $this->assertEqualsIgnoringCase(self::MASTER_UUID, $calls['insertBatch'][0]['reference_layout']);
        $this->assertSame(['layouts'], $calls['storeBatch']);
        $this->assertSame(['replicated_layouts'], array_values(array_unique($calls['updateEntityProgress'])));
    }

    public function testMigrateInsertsAnalyticsRowWithDestinationColumnsOnly(): void
    {
        [$totals, $calls] = $this->runMigrate($this->createAnalyticsSource(), [
            'users' => ['3' => self::USER_UUID],
            'companies' => ['280' => self::COMPANY_UUID],
            'layouts' => ['20' => self::LAYOUT_UUID],
        ]);

        $this->assertSame('completed', $totals['status'], $totals['error_message'] ?? '');
        $this->assertSame(1, $totals['inserted']);
        $this->assertCount(1, $calls['insertBatch']);

        $record = $calls['insertBatch'][0];
        $this->assertSame(self::CONTRACT_UUID, $record['contract_id']);
        $this->assertSame(765, $record['records_count']);
        $this->assertSame('IMP', $record['type']);
        $this->assertSame(self::USER_UUID, $record['user_id']);
        $this->assertSame(self::COMPANY_UUID, $record['company_id']);
        $this->assertSame(self::LAYOUT_UUID, $record['layout_id']);
        $this->assertSame('JOAO DA SILVA', $record['user_name']);
        $this->assertSame('PLUSTECH COMERCIO LTDA', $record['company_name']);
        $this->assertSame('EXTRATO BANCO DO BRASIL', $record['layout_name']);
        $this->assertSame('PLUSTECH TECNOLOGIA', $record['contract_name']);
        $this->assertFalse($record['user_is_support']);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $record['id']
        );
        $this->assertSame([], array_filter(
            array_keys($record),
            static fn (string $key): bool => str_starts_with($key, 'legacy_')
        ));
        $this->assertSame(['analytics'], $calls['storeBatch']);
    }

    public function testMigrateSkipsAnalyticsRowAlreadyMapped(): void
    {
        $db = Mockery::mock('alias:Hyperf\DbConnection\Db');
        $builder = Mockery::mock();

        $db->shouldReceive('connection')->once()->with('conciliador_web')->andReturn($builder);
        $builder->shouldReceive('table')->once()->with('analytics')->andReturnSelf();
        $builder->shouldReceive('whereIn')->once()->with('id', [self::ANALYTICS_UUID])->andReturnSelf();
        $builder->shouldReceive('pluck')->once()->with('id')->andReturn(new Collection([self::ANALYTICS_UUID]));

        [$totals, $calls] = $this->runMigrate(
            $this->createAnalyticsSource(),
            ['analytics' => ['51' => self::ANALYTICS_UUID]]
        );

        $this->assertSame('completed', $totals['status'], $totals['error_message'] ?? '');
        $this->assertSame(1, $totals['skipped']);
        $this->assertSame(0, $totals['inserted']);
        $this->assertSame([], $calls['insertBatch']);
        $this->assertSame([], $calls['storeBatch']);
    }

    /**
     * `AnalyticsSource` com a linha 51 da amostra de `hist` já no formato do
     * `paginate` (com `contract_name` preenchido), sem acesso ao banco legado.
     */
    private function createAnalyticsSource(): AnalyticsSource
    {
        return new class extends AnalyticsSource {
            public function count(string $connection): ?int
            {
                return 1;
            }

            public function paginate(string $connection, ?string $lastId, int $limit): array
            {
                return $lastId === null
                    ? [[
                        'legacy_id' => 51,
                        'legacy_contract_id' => 'cont_acessus',
                        'legacy_company_id' => 280,
                        'legacy_layout_id' => 20,
                        'legacy_user_id' => 3,
                        'contract_name' => 'Plustech Tecnologia',
                        'company_name' => 'Plustech Comercio Ltda',
                        'layout_name' => 'Extrato Banco do Brasil',
                        'user_name' => 'Joao da Silva',
                        'user_is_support' => false,
                        'records_count' => 765,
                        'type' => 'IMP',
                        'created_at' => '2024-12-17 16:38:50.590',
                        'updated_at' => '2024-12-17 16:39:05.286',
                    ]]
                    : [];
            }
        };
    }

    /**
     * Source com linhas fixas, gravando em `layouts`, sem acesso ao banco legado.
     *
     * @param array<int, array<string, mixed>> $rows
     * @param array<string, string> $fkMap
     */
    private function createSource(
        string $entity,
        array $rows,
        array $fkMap = ['legacy_contract_id' => 'contracts'],
        ?string $mappingEntity = null
    ): AbstractLegacySource {
        return new class($entity, $rows, $fkMap, $mappingEntity) extends AbstractLegacySource {
            /**
             * @param array<int, array<string, mixed>> $rows
             * @param array<string, string> $fkMap
             */
            public function __construct(
                private string $entity,
                private array $rows,
                private array $fkMap,
                private ?string $mappingEntity
            ) {
            }

            public function entity(): string
            {
                return $this->entity;
            }

            public function idMappingEntity(): string
            {
                return $this->mappingEntity ?? parent::idMappingEntity();
            }

            public function targetTable(): string
            {
                return 'layouts';
            }

            public function sql(): string
            {
                return '';
            }

            public function fkMap(): array
            {
                return $this->fkMap;
            }

            public function count(string $connection): ?int
            {
                return count($this->rows);
            }

            public function paginate(string $connection, ?string $lastId, int $limit): array
            {
                return $lastId === null ? $this->rows : [];
            }
        };
    }

    /**
     * Executa o pipeline com os serviços em mock. As chamadas ficam registradas
     * para serem verificadas fora da corrotina.
     *
     * @param array<string, array<string, string>> $mappings entity => [legacy_id => new_id]
     * @return array{0: array<string, mixed>, 1: array<string, array<int, mixed>>}
     */
    private function runMigrate(AbstractLegacySource $source, array $mappings = []): array
    {
        $mappings['contracts'] = [self::CONTRACT_SCOPE => self::CONTRACT_UUID];
        $calls = [
            'resolve' => [],
            'resolveMany' => [],
            'storeBatch' => [],
            'getEntityProgress' => [],
            'updateEntityProgress' => [],
            'insertBatch' => [],
        ];

        $idMappingService = Mockery::mock(IdMappingService::class);
        $idMappingService->shouldReceive('prewarm', 'prewarmMulti')->andReturnNull();
        $idMappingService->shouldReceive('resolve')->andReturnUsing(
            static function (string $entity, int|string $legacyId) use (&$calls, $mappings): ?string {
                $calls['resolve'][] = [$entity, (string) $legacyId];
                return $mappings[$entity][(string) $legacyId] ?? null;
            }
        );
        $idMappingService->shouldReceive('resolveMany')->andReturnUsing(
            static function (string $entity, array $legacyIds) use (&$calls, $mappings): array {
                $calls['resolveMany'][] = $entity;
                return array_intersect_key($mappings[$entity] ?? [], array_flip($legacyIds));
            }
        );
        $idMappingService->shouldReceive('storeBatch')->andReturnUsing(
            static function (string $entity) use (&$calls): void {
                $calls['storeBatch'][] = $entity;
            }
        );

        $jobService = Mockery::mock(MigrationJobService::class);
        $jobService->shouldReceive('incrementTotals')->andReturnNull();
        $jobService->shouldReceive('getEntityProgress')->andReturnUsing(
            static function (string $jobId, string $entity) use (&$calls): array {
                $calls['getEntityProgress'][] = $entity;
                return [];
            }
        );
        $jobService->shouldReceive('updateEntityProgress')->andReturnUsing(
            static function (string $jobId, string $entity) use (&$calls): void {
                $calls['updateEntityProgress'][] = $entity;
            }
        );

        $insertService = Mockery::mock(ParallelInsertService::class);
        $insertService->shouldReceive('insertBatch')->andReturnUsing(
            static function (string $table, array $records) use (&$calls): array {
                array_push($calls['insertBatch'], ...$records);
                return ['inserted' => count($records), 'failed' => 0, 'errors' => []];
            }
        );

        $migrator = new EntityMigrator();
        $this->injectProperty($migrator, 'idMappingService', $idMappingService);
        $this->injectProperty($migrator, 'jobService', $jobService);
        $this->injectProperty($migrator, 'insertService', $insertService);

        if ($source instanceof ReplicatedLayoutSource || $source instanceof AnalyticsSource) {
            $this->injectProperty($source, 'idMappingService', $idMappingService);
        }

        $totals = [];
        run(static function () use (&$totals, $migrator, $source): void {
            $totals = $migrator->migrate(self::JOB_ID, $source, 'legacy', self::CONTRACT_SCOPE);
        });

        return [$totals, $calls];
    }

    /**
     * @param array<int, array<string, mixed>> $records
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    private function invokeFilterExistingContractUserRecords(array $records): array
    {
        $method = new ReflectionMethod(EntityMigrator::class, 'filterExistingContractUserRecords');

        return $method->invoke(new EntityMigrator(), $records);
    }

    /**
     * @param array<int, array<string, mixed>> $records
     * @return array{0: array<int, array<string, mixed>>, 1: int}
     */
    private function invokeFilterExistingUserCompanyRestrictionRecords(array $records): array
    {
        $method = new ReflectionMethod(EntityMigrator::class, 'filterExistingUserCompanyRestrictionRecords');

        return $method->invoke(new EntityMigrator(), $records);
    }
}
