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
use Hyperf\Di\Annotation\Inject;

/**
 * Source legada → `layouts`. Lê só os layouts replicados (com `fk_layout_mestre`)
 * vinculados a alguma empresa.
 *
 * Roda depois do `LayoutSource`, porque o `reference_layout` aponta para o mestre
 * já migrado. Tem andamento próprio, mas os ids são mapeados como `layouts`, o nome
 * que os sources dependentes usam para resolver o layout.
 */
class ReplicatedLayoutSource extends LayoutSource
{
    #[Inject]
    protected IdMappingService $idMappingService;

    public function entity(): string
    {
        return 'replicated_layouts';
    }

    public function idMappingEntity(): string
    {
        return 'layouts';
    }

    /**
     * Resolve o mestre aqui, e não no `fkMap()`: o campo de origem e o de destino têm
     * o mesmo nome. Sem mestre mapeado, grava null, porque o id legado não cabe na
     * coluna uuid.
     */
    public function transformRow(array $row, string $_contractId): array
    {
        $row = parent::transformRow($row, $_contractId);

        $row['reference_layout'] = empty($row['reference_layout'])
            ? null
            : $this->idMappingService->resolve('layouts', (string) $row['reference_layout'], $_contractId);

        return $row;
    }

    protected function fromClause(): string
    {
        return <<<'SQL'
            FROM public.layout
            JOIN layout_empresa ON layout.pk = layout_empresa.fk_layoutimp
            WHERE layout.visivel = 1
              AND layout.tipo = 'IMP'
              AND layout.fk_layout_mestre IS NOT NULL
        SQL;
    }
}
