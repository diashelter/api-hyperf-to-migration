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
use App\Service\LookupCacheService;
use HyperfTest\UnitTestCase;
use Mockery;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * @internal
 */
#[CoversClass(LayoutSource::class)]
final class LayoutSourceTest extends UnitTestCase
{
    private const CONTRACT_ID = 'cont_acessus';

    private const MASTERS_FROM_CLAUSE = 'FROM public.layout'
        . ' LEFT JOIN layout_empresa ON layout.pk = layout_empresa.fk_layoutimp'
        . ' LEFT JOIN layout layout_filho ON layout.pk = layout_filho.fk_layout_mestre'
        . " WHERE layout.visivel = 1 AND layout.tipo = 'IMP'"
        . ' and layout.fk_layout_mestre is null'
        . ' AND (layout_empresa.pk is not null or layout_filho.pk is not null)';

    /** Muda só quando a lista de colunas do SELECT muda de propósito. */
    private const SELECT_COLUMNS_SHA1 = '5e569eecdac942217fef5826f173b15992315cb1';

    public function testSqlReadsMasterLayoutsWithCompanyOrReplicatedChild(): void
    {
        $sql = $this->normalizeWhitespace((new LayoutSource())->sql());

        $this->assertStringStartsWith('SELECT DISTINCT layout.pk AS code,', $sql);
        $this->assertStringEndsWith(self::MASTERS_FROM_CLAUSE . ' ORDER BY layout.pk', $sql);
    }

    public function testSqlKeepsSelectedColumnsUnchanged(): void
    {
        $sql = $this->normalizeWhitespace((new LayoutSource())->sql());

        $this->assertSame(1, preg_match('/^SELECT DISTINCT (.+?) FROM public\.layout /', $sql, $matches));
        $this->assertSame(self::SELECT_COLUMNS_SHA1, sha1($matches[1]));
    }

    public function testEntityAndTargetTableAreLayouts(): void
    {
        $source = new LayoutSource();

        $this->assertSame('layouts', $source->entity());
        $this->assertSame('layouts', $source->targetTable());
    }

    #[DataProvider('adminLayoutCodes')]
    public function testTransformRowResolvesAdminLayoutOutsideCustomCodeRange(int $code): void
    {
        $lookupCacheService = Mockery::mock(LookupCacheService::class);
        $lookupCacheService->shouldReceive('resolve')
            ->once()
            ->with('layouts_admin', $code)
            ->andReturn('admin-layout-uuid');

        $row = $this->sourceWithLookup($lookupCacheService)->transformRow(['code' => $code], self::CONTRACT_ID);

        $this->assertSame(['code' => $code, 'layouts_admin_id' => 'admin-layout-uuid'], $row);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function adminLayoutCodes(): array
    {
        return [
            'below the custom range' => [999],
            'above the custom range' => [5001],
        ];
    }

    #[DataProvider('customLayoutCodes')]
    public function testTransformRowDoesNotLookUpAdminLayoutInsideCustomCodeRange(int $code): void
    {
        $lookupCacheService = Mockery::mock(LookupCacheService::class);
        $lookupCacheService->shouldNotReceive('resolve');

        $row = $this->sourceWithLookup($lookupCacheService)->transformRow(['code' => $code], self::CONTRACT_ID);

        $this->assertSame(['code' => $code], $row);
    }

    /**
     * @return array<string, array{int}>
     */
    public static function customLayoutCodes(): array
    {
        return [
            'lower bound' => [1000],
            'inside the range' => [3000],
            'upper bound' => [5000],
        ];
    }

    #[DataProvider('daysToAddWhenImport')]
    public function testTransformRowLimitsDaysToAddWhenImport(int|string|null $days, int|string|null $expected): void
    {
        $row = (new LayoutSource())->transformRow(['day_to_add_when_import' => $days], self::CONTRACT_ID);

        $this->assertSame(['day_to_add_when_import' => $expected], $row);
    }

    /**
     * @return array<string, array{null|int|string, null|int|string}>
     */
    public static function daysToAddWhenImport(): array
    {
        return [
            'above the limit' => ['1000', 999],
            'at the limit' => ['999', '999'],
            'absent' => [null, null],
        ];
    }

    public function testCountSqlUsesSameFiltersAsSql(): void
    {
        $countSql = $this->normalizeWhitespace((string) (new LayoutSource())->countSql());

        $this->assertSame('SELECT COUNT(DISTINCT layout.pk) AS count ' . self::MASTERS_FROM_CLAUSE, $countSql);
    }

    public function testFkMapResolvesOnlyContract(): void
    {
        $this->assertSame(['legacy_contract_id' => 'contracts'], (new LayoutSource())->fkMap());
    }

    /**
     * O IdMappingService não é injetado de propósito: usá-lo aqui lança erro.
     */
    public function testTransformRowDoesNotResolveReferenceLayout(): void
    {
        $row = (new LayoutSource())->transformRow(['reference_layout' => 10], self::CONTRACT_ID);

        $this->assertSame(['reference_layout' => 10], $row);
    }

    private function sourceWithLookup(LookupCacheService $lookupCacheService): LayoutSource
    {
        $source = new LayoutSource();
        $this->injectProperty($source, 'lookupCacheService', $lookupCacheService);

        return $source;
    }

    private function normalizeWhitespace(string $sql): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $sql));
    }
}
