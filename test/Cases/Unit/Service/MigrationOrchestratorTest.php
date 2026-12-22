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
use App\PullMode\Source\ContractSource;
use App\Service\ContractModulesSyncService;
use App\Service\EntityMetadataRegistry;
use App\Service\EntityMigrator;
use App\Service\ExportLayoutSyncService;
use App\Service\LegacyConnectionFactory;
use App\Service\MigrationJobService;
use App\Service\MigrationOrchestrator;
use Hyperf\Logger\LoggerFactory;
use HyperfTest\UnitTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

/**
 * @internal
 */
#[CoversClass(MigrationOrchestrator::class)]
final class MigrationOrchestratorTest extends UnitTestCase
{
    public function testRunAbortsWhenContractsEntityFails(): void
    {
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('info')->byDefault();
        $logger->shouldReceive('warning')->byDefault();
        $logger->shouldReceive('error')->byDefault();

        $this->runContractsAbortScenario($logger);
        $this->addToAssertionCount(1);
    }

    /**
     * Caracterização: no abort por `contracts` só há um `error` (o de entidade crítica), sem log duplicado.
     */
    public function testRunLogsSingleErrorWhenContractsAbort(): void
    {
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('info')->byDefault();
        $logger->shouldReceive('warning')->byDefault();
        $logger->shouldReceive('error')
            ->once()
            ->with(Mockery::on(static fn (string $message): bool => str_contains($message, "Critical entity 'contracts' failed")));

        $this->runContractsAbortScenario($logger);
        $this->addToAssertionCount(1);
    }

    public function testRunSyncsContractModulesWhenAllEntitiesCompleteWithoutErrors(): void
    {
        [$loggerFactory, $container, $jobService, $legacyConnectionFactory, $exportLayoutSyncService, $entityMigrator]
            = $this->createSuccessfulRunDependencies();

        $modulesSyncService = Mockery::mock(ContractModulesSyncService::class);
        $modulesSyncService->shouldReceive('sync')->once()->with('cont_arenasolucoes');

        $jobService->shouldReceive('markCompleted')->once()->with('job-1', null);

        $orchestrator = new MigrationOrchestrator($loggerFactory, $container);
        $this->injectProperty($orchestrator, 'jobService', $jobService);
        $this->injectProperty($orchestrator, 'legacyConnectionFactory', $legacyConnectionFactory);
        $this->injectProperty($orchestrator, 'exportLayoutSyncService', $exportLayoutSyncService);
        $this->injectProperty($orchestrator, 'entityMigrator', $entityMigrator);
        $this->injectProperty($orchestrator, 'contractModulesSyncService', $modulesSyncService);

        $orchestrator->run('job-1');
        $this->addToAssertionCount(1);
    }

    public function testRunSyncsContractModulesEvenWhenAnEntityCompletesWithErrors(): void
    {
        [$loggerFactory, $container, $jobService, $legacyConnectionFactory, $exportLayoutSyncService, $entityMigrator]
            = $this->createSuccessfulRunDependencies([
                'users' => [
                    'status' => 'completed_with_errors',
                    'inserted' => 1,
                    'failed' => 1,
                    'skipped' => 0,
                    'error_message' => 'one user failed',
                ],
            ]);

        $modulesSyncService = Mockery::mock(ContractModulesSyncService::class);
        $modulesSyncService->shouldReceive('sync')->once()->with('cont_arenasolucoes');

        $jobService->shouldReceive('markFailed')->never();
        $jobService->shouldReceive('markCompleted')
            ->once()
            ->with('job-1', ['users' => 'one user failed']);

        $orchestrator = new MigrationOrchestrator($loggerFactory, $container);
        $this->injectProperty($orchestrator, 'jobService', $jobService);
        $this->injectProperty($orchestrator, 'legacyConnectionFactory', $legacyConnectionFactory);
        $this->injectProperty($orchestrator, 'exportLayoutSyncService', $exportLayoutSyncService);
        $this->injectProperty($orchestrator, 'entityMigrator', $entityMigrator);
        $this->injectProperty($orchestrator, 'contractModulesSyncService', $modulesSyncService);

        $orchestrator->run('job-1');
        $this->addToAssertionCount(1);
    }

    public function testRunMarksCompletedWithErrorsWhenContractModulesSyncFails(): void
    {
        [$loggerFactory, $container, $jobService, $legacyConnectionFactory, $exportLayoutSyncService, $entityMigrator]
            = $this->createSuccessfulRunDependencies();

        $modulesSyncService = Mockery::mock(ContractModulesSyncService::class);
        $modulesSyncService->shouldReceive('sync')
            ->once()
            ->with('cont_arenasolucoes')
            ->andThrow(new RuntimeException('Manager API did not return the client.'));

        $jobService->shouldReceive('markFailed')->never();
        $jobService->shouldReceive('markCompleted')
            ->once()
            ->with('job-1', ['manager_integration' => 'Manager API did not return the client.']);

        $orchestrator = new MigrationOrchestrator($loggerFactory, $container);
        $this->injectProperty($orchestrator, 'jobService', $jobService);
        $this->injectProperty($orchestrator, 'legacyConnectionFactory', $legacyConnectionFactory);
        $this->injectProperty($orchestrator, 'exportLayoutSyncService', $exportLayoutSyncService);
        $this->injectProperty($orchestrator, 'entityMigrator', $entityMigrator);
        $this->injectProperty($orchestrator, 'contractModulesSyncService', $modulesSyncService);

        $orchestrator->run('job-1');
        $this->addToAssertionCount(1);
    }

    /**
     * Alvo: T3 — entidade não crítica com falhas (sem abortar) gera um `error` com o motivo.
     */
    public function testRunLogsErrorWhenNonCriticalEntityCompletesWithErrors(): void
    {
        [$loggerFactory, $container, $jobService, $legacyConnectionFactory, $exportLayoutSyncService, $entityMigrator, $logger]
            = $this->createSuccessfulRunDependencies([
                'users' => [
                    'status' => 'completed_with_errors',
                    'inserted' => 1,
                    'failed' => 3,
                    'skipped' => 0,
                    'error_message' => 'x',
                ],
            ]);

        $logger->shouldReceive('error')
            ->once()
            ->with(Mockery::on(static fn (string $message): bool => str_contains($message, 'job-1')
                && str_contains($message, 'users')
                && str_contains($message, 'x')));

        $modulesSyncService = Mockery::mock(ContractModulesSyncService::class);
        $modulesSyncService->shouldReceive('sync')->once()->with('cont_arenasolucoes');

        $jobService->shouldReceive('markFailed')->never();
        $jobService->shouldReceive('markCompleted')->once()->with('job-1', ['users' => 'x']);

        $orchestrator = new MigrationOrchestrator($loggerFactory, $container);
        $this->injectProperty($orchestrator, 'jobService', $jobService);
        $this->injectProperty($orchestrator, 'legacyConnectionFactory', $legacyConnectionFactory);
        $this->injectProperty($orchestrator, 'exportLayoutSyncService', $exportLayoutSyncService);
        $this->injectProperty($orchestrator, 'entityMigrator', $entityMigrator);
        $this->injectProperty($orchestrator, 'contractModulesSyncService', $modulesSyncService);

        $orchestrator->run('job-1');
        $this->addToAssertionCount(1);
    }

    /**
     * Alvo: T3 — sem `error_message`, o `error` usa a mensagem padrão do resumo de erros.
     */
    public function testRunLogsDefaultErrorMessageWhenEntityFailsWithoutMessage(): void
    {
        [$loggerFactory, $container, $jobService, $legacyConnectionFactory, $exportLayoutSyncService, $entityMigrator, $logger]
            = $this->createSuccessfulRunDependencies([
                'users' => [
                    'status' => 'completed',
                    'inserted' => 1,
                    'failed' => 2,
                    'skipped' => 0,
                ],
            ]);

        $logger->shouldReceive('error')
            ->once()
            ->with(Mockery::on(static fn (string $message): bool => str_contains($message, 'Entity finished with status=completed failed=2')));

        $modulesSyncService = Mockery::mock(ContractModulesSyncService::class);
        $modulesSyncService->shouldReceive('sync')->once()->with('cont_arenasolucoes');

        $jobService->shouldReceive('markFailed')->never();
        $jobService->shouldReceive('markCompleted')
            ->once()
            ->with('job-1', ['users' => 'Entity finished with status=completed failed=2']);

        $orchestrator = new MigrationOrchestrator($loggerFactory, $container);
        $this->injectProperty($orchestrator, 'jobService', $jobService);
        $this->injectProperty($orchestrator, 'legacyConnectionFactory', $legacyConnectionFactory);
        $this->injectProperty($orchestrator, 'exportLayoutSyncService', $exportLayoutSyncService);
        $this->injectProperty($orchestrator, 'entityMigrator', $entityMigrator);
        $this->injectProperty($orchestrator, 'contractModulesSyncService', $modulesSyncService);

        $orchestrator->run('job-1');
        $this->addToAssertionCount(1);
    }

    /**
     * Caracterização: job sem falhas não loga `error`.
     */
    public function testRunDoesNotLogErrorWhenAllEntitiesComplete(): void
    {
        [$loggerFactory, $container, $jobService, $legacyConnectionFactory, $exportLayoutSyncService, $entityMigrator, $logger]
            = $this->createSuccessfulRunDependencies();

        $logger->shouldReceive('error')->never();

        $modulesSyncService = Mockery::mock(ContractModulesSyncService::class);
        $modulesSyncService->shouldReceive('sync')->once()->with('cont_arenasolucoes');

        $jobService->shouldReceive('markCompleted')->once()->with('job-1', null);

        $orchestrator = new MigrationOrchestrator($loggerFactory, $container);
        $this->injectProperty($orchestrator, 'jobService', $jobService);
        $this->injectProperty($orchestrator, 'legacyConnectionFactory', $legacyConnectionFactory);
        $this->injectProperty($orchestrator, 'exportLayoutSyncService', $exportLayoutSyncService);
        $this->injectProperty($orchestrator, 'entityMigrator', $entityMigrator);
        $this->injectProperty($orchestrator, 'contractModulesSyncService', $modulesSyncService);

        $orchestrator->run('job-1');
        $this->addToAssertionCount(1);
    }

    private function runContractsAbortScenario(LoggerInterface $logger): void
    {
        $loggerFactory = Mockery::mock(LoggerFactory::class);
        $loggerFactory->shouldReceive('get')
            ->once()
            ->with('migration-orchestrator')
            ->andReturn($logger);

        $contractSource = new ContractSource();

        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('get')
            ->once()
            ->with(ContractSource::class)
            ->andReturn($contractSource);

        $jobService = Mockery::mock(MigrationJobService::class);
        $jobService->shouldReceive('getStatus')
            ->once()
            ->with('job-1')
            ->andReturn([
                'legacy_db' => 'cont_arenasolucoes',
                'contract_id' => 'cont_arenasolucoes',
            ]);
        $jobService->shouldReceive('markProcessing')->once()->with('job-1');
        $jobService->shouldReceive('getEntityProgress')->once()->with('job-1', 'contracts')->andReturn([]);
        $jobService->shouldReceive('setCurrentEntity')->once()->with('job-1', 'contracts');
        $jobService->shouldReceive('markFailed')
            ->once()
            ->with('job-1', Mockery::on(static function (string $message): bool {
                return str_contains($message, "Critical entity 'contracts' failed")
                    && str_contains($message, 'Resource temporarily unavailable');
            }));
        $jobService->shouldNotReceive('markCompleted');

        $legacyConnectionFactory = Mockery::mock(LegacyConnectionFactory::class);
        $legacyConnectionFactory->shouldReceive('connect')
            ->once()
            ->with('cont_arenasolucoes')
            ->andReturn('legacy_connection');

        // O sync de layouts de exportação está desligado no orquestrador (validados manualmente antes da migração).
        $exportLayoutSyncService = Mockery::mock(ExportLayoutSyncService::class);
        $exportLayoutSyncService->shouldNotReceive('sync');

        $entityMigrator = Mockery::mock(EntityMigrator::class);
        $entityMigrator->shouldReceive('migrate')
            ->once()
            ->with('job-1', $contractSource, 'legacy_connection', 'cont_arenasolucoes')
            ->andReturn([
                'status' => 'failed',
                'inserted' => 0,
                'failed' => 0,
                'skipped' => 0,
                'error_message' => 'SQLSTATE[08006] [7] could not send SSL negotiation packet: Resource temporarily unavailable',
            ]);

        $modulesSyncService = Mockery::mock(ContractModulesSyncService::class);
        $modulesSyncService->shouldNotReceive('sync');

        $orchestrator = new MigrationOrchestrator($loggerFactory, $container);
        $this->injectProperty($orchestrator, 'jobService', $jobService);
        $this->injectProperty($orchestrator, 'legacyConnectionFactory', $legacyConnectionFactory);
        $this->injectProperty($orchestrator, 'exportLayoutSyncService', $exportLayoutSyncService);
        $this->injectProperty($orchestrator, 'entityMigrator', $entityMigrator);
        $this->injectProperty($orchestrator, 'contractModulesSyncService', $modulesSyncService);

        $orchestrator->run('job-1');
    }


    /**
     * @param array<string, array<string, mixed>> $resultsByEntity
     * @return array{0: LoggerFactory, 1: ContainerInterface, 2: MigrationJobService, 3: LegacyConnectionFactory, 4: ExportLayoutSyncService, 5: EntityMigrator, 6: LoggerInterface&Mockery\MockInterface}
     */
    private function createSuccessfulRunDependencies(array $resultsByEntity = []): array
    {
        $logger = Mockery::mock(LoggerInterface::class);
        $logger->shouldReceive('info')->byDefault();
        $logger->shouldReceive('warning')->byDefault();
        $logger->shouldReceive('error')->byDefault();

        $loggerFactory = Mockery::mock(LoggerFactory::class);
        $loggerFactory->shouldReceive('get')
            ->once()
            ->with('migration-orchestrator')
            ->andReturn($logger);

        $sourcesByClass = [];
        foreach (EntityMetadataRegistry::sources() as $sourceClass) {
            $entity = (new $sourceClass())->entity();
            $source = Mockery::mock(AbstractLegacySource::class);
            $source->shouldReceive('entity')->andReturn($entity);
            $sourcesByClass[$sourceClass] = $source;
        }

        $container = Mockery::mock(ContainerInterface::class);
        $container->shouldReceive('get')
            ->times(count($sourcesByClass))
            ->andReturnUsing(static fn (string $sourceClass): AbstractLegacySource => $sourcesByClass[$sourceClass]);

        $jobService = Mockery::mock(MigrationJobService::class);
        $jobService->shouldReceive('getStatus')
            ->once()
            ->with('job-1')
            ->andReturn([
                'legacy_db' => 'cont_arenasolucoes',
                'contract_id' => 'cont_arenasolucoes',
            ]);
        $jobService->shouldReceive('markProcessing')->once()->with('job-1');
        $jobService->shouldReceive('getEntityProgress')->andReturn([]);
        $jobService->shouldReceive('setCurrentEntity');

        $legacyConnectionFactory = Mockery::mock(LegacyConnectionFactory::class);
        $legacyConnectionFactory->shouldReceive('connect')
            ->once()
            ->with('cont_arenasolucoes')
            ->andReturn('legacy_connection');

        // O sync de layouts de exportação está desligado no orquestrador (validados manualmente antes da migração).
        $exportLayoutSyncService = Mockery::mock(ExportLayoutSyncService::class);
        $exportLayoutSyncService->shouldNotReceive('sync');

        $entityMigrator = Mockery::mock(EntityMigrator::class);
        foreach ($sourcesByClass as $source) {
            $entity = $source->entity();
            $entityMigrator->shouldReceive('migrate')
                ->once()
                ->with('job-1', $source, 'legacy_connection', 'cont_arenasolucoes')
                ->andReturn($resultsByEntity[$entity] ?? [
                    'status' => 'completed',
                    'inserted' => 1,
                    'failed' => 0,
                    'skipped' => 0,
                ]);
        }

        return [$loggerFactory, $container, $jobService, $legacyConnectionFactory, $exportLayoutSyncService, $entityMigrator, $logger];
    }
}
