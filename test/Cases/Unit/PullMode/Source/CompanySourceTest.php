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

use App\PullMode\Source\CompanySource;
use HyperfTest\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(CompanySource::class)]
final class CompanySourceTest extends UnitTestCase
{
    public function testEntityAndTargetTableAreCompanies(): void
    {
        $source = new CompanySource();

        $this->assertSame('companies', $source->entity());
        $this->assertSame('companies', $source->targetTable());
    }

    public function testSelectKeepsTheCurrentAliasesInOrder(): void
    {
        preg_match_all('/\sAS\s+"?(\w+)"?,?\s*$/m', (new CompanySource())->sql(), $matches);

        $this->assertSame([
            'legacy_id',
            'code',
            'external_code',
            'corporate_name',
            'cpf_cnpj',
            'phone',
            'street',
            'number',
            'complement',
            'city',
            'zipcode',
            'state',
            'activity_branch',
            'phone_cell',
            'email',
            'legacy_contract_id',
            'legacy_plan_id',
            'legacy_rules_sharing_id',
            'tax_regime',
            'use_participant',
            'use_cost_center',
            'use_auto_register_of_people',
            'use_auto_register_of_people_in_rules_accounting',
        ], $matches[1]);
    }

    public function testCnpjKeepsOnlyDigitsLimitedToFourteen(): void
    {
        $this->assertStringContainsString(
            "LEFT(REGEXP_REPLACE(cnpj, '[^0-9]', '', 'g'), 14) AS cpf_cnpj,",
            $this->normalizedSql()
        );
    }

    public function testQueriesSkipCompanyZero(): void
    {
        $source = new CompanySource();

        $this->assertStringContainsString('WHERE pk <> 0', $this->normalizedSql());
        $this->assertStringContainsString('WHERE pk <> 0', (string) $source->countSql());
    }

    public function testPhoneKeepsOnlyDigits(): void
    {
        $this->assertStringContainsString(
            "REGEXP_REPLACE(telefone, '[^0-9]', '', 'g') AS phone,",
            $this->normalizedSql()
        );
    }

    public function testPhoneCellKeepsOnlyDigits(): void
    {
        $this->assertStringContainsString(
            "REGEXP_REPLACE(celular, '[^0-9]', '', 'g') AS phone_cell,",
            $this->normalizedSql()
        );
    }

    public function testPhonesAreNotTruncated(): void
    {
        foreach (['phone', 'phone_cell'] as $alias) {
            $expression = $this->selectExpression($alias);

            $this->assertStringContainsString('REGEXP_REPLACE(', $expression, $alias);
            $this->assertStringNotContainsString('LEFT(', $expression, $alias);
        }
    }

    private function normalizedSql(): string
    {
        return (string) preg_replace('/\s+/', ' ', (new CompanySource())->sql());
    }

    /**
     * Expressão da coluna do SELECT com o alias informado (cada coluna fica numa linha).
     */
    private function selectExpression(string $alias): string
    {
        preg_match('/^\s*(.+?)\s+AS\s+' . preg_quote($alias, '/') . ',\s*$/m', (new CompanySource())->sql(), $matches);

        return $matches[1] ?? '';
    }
}
