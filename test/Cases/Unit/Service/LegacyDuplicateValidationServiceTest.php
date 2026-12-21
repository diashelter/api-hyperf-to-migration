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

use App\PullMode\Source\CompanySource;
use App\PullMode\Source\LayoutSource;
use App\PullMode\Source\ReplicatedLayoutSource;
use App\Service\LegacyDuplicateValidationService;
use HyperfTest\UnitTestCase;
use Mockery;
use Mockery\MockInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use ReflectionClass;

use function Hyperf\Collection\collect;

/**
 * @internal
 */
#[CoversClass(LegacyDuplicateValidationService::class)]
final class LegacyDuplicateValidationServiceTest extends UnitTestCase
{
    public function testBuildSummaryPayloadWithViolations(): void
    {
        $service = new LegacyDuplicateValidationService();
        $rules = [
            ['entity' => 'users', 'rule' => 'duplicate_email'],
            ['entity' => 'users', 'rule' => 'missing_email'],
            ['entity' => 'companies', 'rule' => 'invalid_tax_regime'],
            ['entity' => 'companies', 'rule' => 'missing_plan_reference'],
        ];
        $violations = [
            ['rule' => 'duplicate_email'],
            ['rule' => 'invalid_tax_regime'],
        ];

        $payload = $service->buildSummaryPayload('cont_focons', $violations, $rules);

        $this->assertSame('cont_focons', $payload['legacy_db']);
        $this->assertTrue($payload['has_violations']);
        $this->assertSame(2, $payload['summary']['entities_checked']);
        $this->assertSame(4, $payload['summary']['rules_checked']);
        $this->assertSame(2, $payload['summary']['violations']);
        $this->assertSame($violations, $payload['violations']);
    }

    public function testBuildSummaryPayloadWithoutViolations(): void
    {
        $service = new LegacyDuplicateValidationService();
        $rules = [
            ['entity' => 'users'],
            ['entity' => 'companies'],
        ];

        $payload = $service->buildSummaryPayload('cont_krypton', [], $rules);

        $this->assertSame('cont_krypton', $payload['legacy_db']);
        $this->assertFalse($payload['has_violations']);
        $this->assertSame(2, $payload['summary']['entities_checked']);
        $this->assertSame(2, $payload['summary']['rules_checked']);
        $this->assertSame(0, $payload['summary']['violations']);
        $this->assertSame([], $payload['violations']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testValidateExecutesRulesAndBuildsCompatibleViolationPayload(): void
    {
        $db = $this->mockDbWithLayoutsAdmin();
        $service = new LegacyDuplicateValidationService();
        $ruleCount = count($this->serviceRules($service));

        $connection = Mockery::mock();
        $selectCalls = 0;

        $db->shouldReceive('connection')
            ->times($ruleCount + 1)
            ->with('legacy_database_cont_focons')
            ->andReturn($connection);

        $connection->shouldReceive('select')
            ->times($ruleCount)
            ->with(Mockery::type('string'))
            ->andReturnUsing(static function () use (&$selectCalls): array {
                $selectCalls++;

                if ($selectCalls === 1) {
                    return [
                        (object) [
                            'value' => 'user@example.com',
                            'duplicate_count' => 3,
                            'legacy_ids' => '1,2,3',
                        ],
                    ];
                }

                return [];
            });

        $connection->shouldReceive('selectOne')
            ->once()
            ->with(Mockery::type('string'))
            ->andReturn((object) [
                'total_groups' => 1,
                'total_records' => 3,
            ]);

        $payload = $service->validate('cont_focons', 'legacy_database_cont_focons');

        $this->assertSame('cont_focons', $payload['legacy_db']);
        $this->assertTrue($payload['has_violations']);
        $this->assertSame($ruleCount, $payload['summary']['rules_checked']);
        $this->assertSame(1, $payload['summary']['violations']);
        $this->assertSame('users', $payload['violations'][0]['entity']);
        $this->assertSame('missing_email', $payload['violations'][0]['rule']);
        $this->assertSame(1, $payload['violations'][0]['total_groups']);
        $this->assertSame(3, $payload['violations'][0]['total_records']);
        $this->assertSame('user@example.com', $payload['violations'][0]['samples'][0]['value']);
        $this->assertSame(3, $payload['violations'][0]['samples'][0]['count']);
        $this->assertSame(['1', '2', '3'], $payload['violations'][0]['samples'][0]['legacy_ids']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testValidateIgnoresRulesWithoutSamples(): void
    {
        $db = $this->mockDbWithLayoutsAdmin();
        $service = new LegacyDuplicateValidationService();
        $ruleCount = count($this->serviceRules($service));

        $connection = Mockery::mock();

        $db->shouldReceive('connection')
            ->times($ruleCount)
            ->with('legacy_database_cont_krypton')
            ->andReturn($connection);

        $connection->shouldReceive('select')
            ->times($ruleCount)
            ->with(Mockery::type('string'))
            ->andReturn([]);
        $connection->shouldReceive('selectOne')->never();

        $payload = $service->validate('cont_krypton', 'legacy_database_cont_krypton');

        $this->assertFalse($payload['has_violations']);
        $this->assertSame($ruleCount, $payload['summary']['rules_checked']);
        $this->assertSame(0, $payload['summary']['violations']);
        $this->assertSame([], $payload['violations']);
    }

    public function testExplodeLegacyIdsTrimsAndDropsEmptyItems(): void
    {
        $service = new LegacyDuplicateValidationService();
        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('explodeLegacyIds');
        $method->setAccessible(true);

        $this->assertSame(['1', '2', 'abc'], $method->invoke($service, ' 1, 2,, abc ,'));
        $this->assertSame([], $method->invoke($service, ''));
    }

    public function testPeopleRulesTreatCpfcnpjEmptyAndNullAsNoCpf(): void
    {
        $service = new LegacyDuplicateValidationService();
        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('peopleRules');
        $method->setAccessible(true);

        $rules = $method->invoke($service);

        $this->assertStringContainsString(
            "NULLIF(REGEXP_REPLACE(COALESCE(cpfcnpj, ''), '[^0-9]', '', 'g'), '') IS NOT NULL",
            $rules[1]['samples_sql']
        );
        $this->assertStringContainsString(
            "NULLIF(REGEXP_REPLACE(COALESCE(cpfcnpj, ''), '[^0-9]', '', 'g'), '') IS NULL",
            $rules[2]['samples_sql']
        );
    }

    public function testCompanyRulesKeepTheRulesInOrder(): void
    {
        $this->assertSame(
            [
                'invalid_cpf_cnpj',
                'invalid_tax_regime',
                'phone_too_long',
                'phone_too_long',
                'duplicate_code',
                'missing_plan_reference',
                'missing_rules_sharing_reference',
            ],
            array_column($this->companyRules(), 'rule')
        );
    }

    public function testCompanyRulesFlagPhoneAndPhoneCellAboveTheLimit(): void
    {
        $phoneRules = array_values(array_filter(
            $this->companyRules(),
            static fn (array $rule): bool => $rule['rule'] === 'phone_too_long'
        ));

        $this->assertSame(['phone', 'phone_cell'], array_column($phoneRules, 'field'));

        $legacyColumns = ['phone' => 'telefone', 'phone_cell' => 'celular'];
        foreach ($phoneRules as $rule) {
            $this->assertSame('companies', $rule['entity'], $rule['field']);
            $this->assertSame('empresas', $rule['table'], $rule['field']);

            foreach (['samples_sql', 'totals_sql'] as $key) {
                $sql = $this->normalizeSql((string) $rule[$key]);

                $this->assertStringContainsString('pk <> 0', $sql, $rule['field']);
                $this->assertStringContainsString(') > 15', $sql, $rule['field']);
                $this->assertStringContainsString("SELECT {$legacyColumns[$rule['field']]} AS value", $sql, $rule['field']);
            }
        }
    }

    public function testCompanyPhoneRulesUseTheSameCleanupAsTheSource(): void
    {
        $rulesByField = [];
        foreach ($this->companyRules() as $rule) {
            if ($rule['rule'] === 'phone_too_long') {
                $rulesByField[$rule['field']] = $rule;
            }
        }

        $sourceSql = (new CompanySource())->sql();
        foreach (['phone', 'phone_cell'] as $field) {
            preg_match('/^\s*(.+?)\s+AS\s+' . $field . ',\s*$/m', $sourceSql, $matches);
            $expression = $this->normalizeSql($matches[1] ?? '');

            $this->assertStringContainsString('REGEXP_REPLACE(', $expression, $field);
            $this->assertArrayHasKey($field, $rulesByField);
            foreach (['samples_sql', 'totals_sql'] as $key) {
                $this->assertStringContainsString(
                    "LENGTH({$expression}) > 15",
                    $this->normalizeSql((string) $rulesByField[$field][$key]),
                    "{$field} {$key}"
                );
            }
        }
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testLayoutRulesCoverMastersAndReplicatedSeparately(): void
    {
        $rulesByEntity = [];
        foreach ($this->layoutRules() as $rule) {
            $rulesByEntity[$rule['entity']][] = $rule['rule'];
        }

        $this->assertSame([
            'layouts' => [
                'missing_layouts_imp_in_ccweb',
                'missing_name',
                'invalid_movement_type',
                'invalid_sector',
                'missing_layouts_exp_in_ccweb',
                'duplicate_code',
            ],
            'replicated_layouts' => [
                'missing_layouts_imp_in_ccweb',
                'missing_name',
                'invalid_movement_type',
                'invalid_sector',
                'missing_reference_layout',
            ],
        ], $rulesByEntity);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testImportLayoutRulesUseTheSameRowsAsTheSources(): void
    {
        $fromByEntity = [
            'layouts' => (new LayoutSource())->fromClause(),
            'replicated_layouts' => (new ReplicatedLayoutSource())->fromClause(),
        ];
        $checked = 0;

        foreach ($this->layoutRules() as $rule) {
            // Regras com query própria, que não seguem as linhas de um source.
            if (in_array($rule['rule'], ['missing_layouts_exp_in_ccweb', 'duplicate_code', 'missing_reference_layout'], true)) {
                continue;
            }

            foreach (['samples_sql', 'totals_sql'] as $key) {
                $this->assertStringContainsString($fromByEntity[$rule['entity']], $rule[$key], $rule['rule']);
                // Sem DISTINCT, os JOINs contariam o mesmo layout uma vez por empresa.
                $this->assertStringContainsString('SELECT DISTINCT', $rule[$key], $rule['rule']);
            }
            ++$checked;
        }

        $this->assertSame(8, $checked);
    }

    public function testAnalyticsRulesCheckHistRowsTheSourceCannotMigrate(): void
    {
        $service = new LegacyDuplicateValidationService();
        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('analyticsRules');
        $method->setAccessible(true);

        $rules = $method->invoke($service);

        $this->assertSame(
            ['invalid_type', 'invalid_records_total', 'missing_created_at'],
            array_column($rules, 'rule')
        );
        foreach ($rules as $rule) {
            $this->assertSame('analytics', $rule['entity'], $rule['rule']);
            $this->assertSame('hist', $rule['table'], $rule['rule']);
        }
        $this->assertStringContainsString('tipo IS NULL', $rules[0]['samples_sql']);
        $this->assertStringContainsString("LOWER(tipo) NOT IN ('imp', 'exp')", $rules[0]['samples_sql']);
        $this->assertStringContainsString('lancamentos IS NULL', $rules[1]['samples_sql']);
        $this->assertStringContainsString('lancamentos < 0', $rules[1]['samples_sql']);
        $this->assertStringContainsString('inclusao IS NULL', $rules[2]['samples_sql']);
    }

    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testRulesIncludeAnalyticsRules(): void
    {
        $this->mockDbWithLayoutsAdmin();

        $analyticsRules = array_values(array_filter(
            $this->serviceRules(new LegacyDuplicateValidationService()),
            static fn (array $rule): bool => $rule['entity'] === 'analytics'
        ));

        $this->assertSame(
            ['invalid_type', 'invalid_records_total', 'missing_created_at'],
            array_column($analyticsRules, 'rule')
        );
    }

    /**
     * @return array<int, array<string, string|null>>
     */
    private function companyRules(): array
    {
        $service = new LegacyDuplicateValidationService();
        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('companyRules');
        $method->setAccessible(true);

        return $method->invoke($service);
    }

    private function normalizeSql(string $sql): string
    {
        return trim((string) preg_replace('/\s+/', ' ', $sql));
    }

    /**
     * @return array<int, array<string, string|null>>
     */
    private function serviceRules(LegacyDuplicateValidationService $service): array
    {
        $reflection = new ReflectionClass($service);
        $method = $reflection->getMethod('rules');
        $method->setAccessible(true);

        return $method->invoke($service);
    }

    /**
     * @return array<int, array<string, string|null>>
     */
    private function layoutRules(): array
    {
        $this->mockDbWithLayoutsAdmin();

        return array_values(array_filter(
            $this->serviceRules(new LegacyDuplicateValidationService()),
            static fn (array $rule): bool => $rule['table'] === 'layout'
        ));
    }

    /**
     * As regras de layout consultam `layouts_admin` no destino ao serem montadas.
     */
    private function mockDbWithLayoutsAdmin(): MockInterface
    {
        $builder = Mockery::mock();
        $builder->shouldReceive('where')->andReturnSelf();
        $builder->shouldReceive('get')->andReturn(collect([(object) ['code' => 10, 'id' => 'uuid-10']]));

        $destination = Mockery::mock();
        $destination->shouldReceive('table')->with('layouts_admin')->andReturn($builder);

        $db = Mockery::mock('alias:Hyperf\DbConnection\Db');
        $db->shouldReceive('connection')->with('conciliador_web')->andReturn($destination);

        return $db;
    }
}
