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

use App\PullMode\Source\LayoutSource;
use App\PullMode\Source\ReplicatedLayoutSource;
use App\Service\EntityMetadataRegistry;
use App\Service\IdMappingService;
use App\Service\LookupCacheService;
use HyperfTest\UnitTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @internal
 */
#[CoversClass(ReplicatedLayoutSource::class)]
final class ReplicatedLayoutSourceTest extends UnitTestCase
{
    private const CONTRACT_ID = 'cont_acessus';

    private const MASTER_UUID = '01981a00-0000-7000-8000-0000000000a1';

    private const REPLICATED_FROM_CLAUSE = 'FROM public.layout'
        . ' JOIN layout_empresa ON layout.pk = layout_empresa.fk_layoutimp'
        . " WHERE layout.visivel = 1 AND layout.tipo = 'IMP'"
        . ' AND layout.fk_layout_mestre IS NOT NULL';

    public function testSqlReadsReplicatedLayoutsLinkedToCompany(): void
    {
        $sql = $this->normalizeWhitespace((new ReplicatedLayoutSource())->sql());

        $this->assertStringEndsWith(self::REPLICATED_FROM_CLAUSE . ' ORDER BY layout.pk', $sql);
        $this->assertStringNotContainsString('LEFT JOIN', $sql);
        $this->assertStringNotContainsString('layout_filho', $sql);
    }

    public function testSqlSelectsSameColumnsAsLayoutSource(): void
    {
        $this->assertSame(
            $this->selectedColumns(new LayoutSource()),
            $this->selectedColumns(new ReplicatedLayoutSource())
        );
    }

    public function testCountSqlUsesSameFiltersAsSql(): void
    {
        $countSql = $this->normalizeWhitespace((string) (new ReplicatedLayoutSource())->countSql());

        $this->assertSame('SELECT COUNT(DISTINCT layout.pk) AS count ' . self::REPLICATED_FROM_CLAUSE, $countSql);
    }

    public function testProgressIsSeparateAndMappingIsSharedWithLayouts(): void
    {
        $source = new ReplicatedLayoutSource();

        $this->assertSame('replicated_layouts', $source->entity());
        $this->assertSame('layouts', $source->idMappingEntity());
        $this->assertSame('layouts', $source->targetTable());
    }

    public function testRegistryRunsReplicatedLayoutsRightAfterLayouts(): void
    {
        $sources = EntityMetadataRegistry::sources();
        $layoutPosition = array_search(LayoutSource::class, $sources, true);

        $this->assertIsInt($layoutPosition);
        $this->assertSame(ReplicatedLayoutSource::class, $sources[$layoutPosition + 1]);
    }

    public function testRegistryEntityNamesAreUnique(): void
    {
        $entityNames = EntityMetadataRegistry::entityNames();

        $this->assertContains('replicated_layouts', $entityNames);
        $this->assertSame(array_values(array_unique($entityNames)), $entityNames);
    }

    public function testFkMapDoesNotResolveReferenceLayout(): void
    {
        $this->assertSame(['legacy_contract_id' => 'contracts'], (new ReplicatedLayoutSource())->fkMap());
    }

    public function testTransformRowReplacesLegacyMasterWithMigratedUuid(): void
    {
        $row = $this->sourceResolvingMaster(self::MASTER_UUID)
            ->transformRow(['reference_layout' => 10], self::CONTRACT_ID);

        $this->assertSame(['reference_layout' => self::MASTER_UUID], $row);
    }

    public function testTransformRowClearsReferenceWhenMasterWasNotMigrated(): void
    {
        $row = $this->sourceResolvingMaster(null)
            ->transformRow(['reference_layout' => 10], self::CONTRACT_ID);

        $this->assertSame(['reference_layout' => null], $row);
    }

    #[DataProvider('emptyMasters')]
    public function testTransformRowClearsEmptyReferenceWithoutLookup(int|string|null $master): void
    {
        $idMappingService = Mockery::mock(IdMappingService::class);
        $idMappingService->shouldNotReceive('resolve');

        $source = new ReplicatedLayoutSource();
        $this->injectProperty($source, 'idMappingService', $idMappingService);

        $row = $source->transformRow(['reference_layout' => $master], self::CONTRACT_ID);

        $this->assertSame(['reference_layout' => null], $row);
    }

    /**
     * @return array<string, array{null|int|string}>
     */
    public static function emptyMasters(): array
    {
        return [
            'null' => [null],
            'zero' => [0],
            'empty string' => [''],
        ];
    }

    public function testTransformRowKeepsLayoutSourceRules(): void
    {
        $lookupCacheService = Mockery::mock(LookupCacheService::class);
        $lookupCacheService->shouldReceive('resolve')
            ->once()
            ->with('layouts_admin', 999)
            ->andReturn('admin-layout-uuid');

        $source = $this->sourceResolvingMaster(self::MASTER_UUID);
        $this->injectProperty($source, 'lookupCacheService', $lookupCacheService);

        $row = $source->transformRow(
            ['code' => 999, 'reference_layout' => 10, 'day_to_add_when_import' => '1000'],
            self::CONTRACT_ID
        );

        $this->assertSame('admin-layout-uuid', $row['layouts_admin_id']);
        $this->assertSame(999, $row['day_to_add_when_import']);
        $this->assertSame(self::MASTER_UUID, $row['reference_layout']);
    }

    private function sourceResolvingMaster(?string $uuid): ReplicatedLayoutSource
    {
        $idMappingService = Mockery::mock(IdMappingService::class);
        $idMappingService->shouldReceive('resolve')
            ->once()
            ->with('layouts', '10', self::CONTRACT_ID)
            ->andReturn($uuid);

        $source = new ReplicatedLayoutSource();
        $this->injectProperty($source, 'idMappingService', $idMappingService);

        return $source;
    }

    private function selectedColumns(LayoutSource $source): string
    {
        $sql = $this->normalizeWhitespace($source->sql());

        $this->assertSame(1, preg_match('/^SELECT DISTINCT (.+?) FROM public\.layout /', $sql, $matches));

        return $matches[1];
    }

    private function normalizeWhitespace(string $sql): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $sql));
    }
}
