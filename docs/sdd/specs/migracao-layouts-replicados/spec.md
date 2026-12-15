# Spec: Migrar os layouts replicados num source próprio, depois dos mestres (`api-hyperf-to-migration`)

> Status: implementado (2026-12-15) — questões 1 e 2 respondidas em 2026-12-14; D5 incluído em
> 2026-12-15 a pedido do usuário
> Spec irmã: `conciliadorweb:docs/sdd/specs/migracao-banco-entidade-layouts-replicados` (rótulo e
> ordem de `replicated_layouts` na tela de migração)
> Slug: `migracao-layouts-replicados`
> Data da investigação: 2026-12-14
> Repositório: **`api-hyperf-to-migration`** (Hyperf 3.1 / Swoole). Os caminhos `app/...` são deste
> repositório; os prefixados com `conciliadorweb:` são de `/var/www/conciliadorweb`.

## Contexto

O pull-mode percorre as classes de `EntityMetadataRegistry::sources()` em ordem
(`app/Service/EntityMetadataRegistry.php:57-91`). Os layouts de importação do legado (`public.layout`,
`tipo = 'IMP'`) chegam a `conciliador_web.layouts` pelo `LayoutSource`
(`app/PullMode/Source/LayoutSource.php`). Um layout **replicado** é um layout filho
(`layout.fk_layout_mestre` preenchido), gravado com `reference_layout` apontando para o mestre
(`LayoutSource.php:118`, resolvido em `:58-59`).

No `main` (`23ea971`), o `LayoutSource` lia mestres e replicados juntos (`JOIN layout_empresa`, sem
filtro de mestre). Na cópia de trabalho, ainda sem commit, ele passou a ler **só os mestres**:
os que têm empresa vinculada ou têm filho (`LayoutSource.php:180-187`):

```sql
FROM public.layout
LEFT JOIN layout_empresa ON layout.pk = layout_empresa.fk_layoutimp
LEFT JOIN layout layout_filho ON layout.pk = layout_filho.fk_layout_mestre
WHERE layout.visivel = 1
  AND layout.tipo = 'IMP'
  and layout.fk_layout_mestre is null
  AND (layout_empresa.pk is not null or layout_filho.pk is not null)
```

Com isso, os replicados não são mais migrados. Pedido do usuário: criar o
**`ReplicatedLayoutSource`**, executado **logo depois do `LayoutSource`**, com a mesma query, mas:

- `WHERE layout.fk_layout_mestre IS NOT NULL` (no lugar de `IS NULL`);
- sem o `LEFT JOIN layout layout_filho`;
- `JOIN layout_empresa` no lugar de `LEFT JOIN layout_empresa`;
- sem o filtro `AND (layout_empresa.pk is not null or layout_filho.pk is not null)`.

Escopo: o novo source, o registro dele na ordem e o que o migrator precisa para que os replicados
sejam tratados como `layouts` pelos sources dependentes. As colunas e o `transformRow` do
`LayoutSource` não mudam.

## Investigação

Leitura do código do migrator (`main`, `23ea971`, mais as mudanças sem commit em
`LayoutSource.php`) e do conciliadorweb (`releases-50-12-g`). **Não houve medição de volume**: a
contagem de mestres × replicados no banco legado (servidor remoto) não foi feita nesta etapa e fica
para o baseline (T1 das tasks). Nenhum código foi alterado e nenhum dado foi gravado.

### Evidências

| O quê | Onde | Achado |
|---|---|---|
| Ordem dos sources | `EntityMetadataRegistry.php:57-91` | `LayoutSource` vem antes de `CompanyLayoutSource`, `ImportSessionSource`, `RuleSource` e `IgnoredConciliationTermSource`, que dependem de `layouts`. |
| Andamento por entidade | `MigrationOrchestrator.php:87-95`, `MigrationJobService.php:65-80` | O orquestrador lê `entity_progress[$source->entity()]` e **pula** a entidade com `status = completed`. O andamento (`last_id`, `inserted`, `target`) é gravado por esse mesmo nome (`EntityMigrator.php:67`, `:86`, `:293`, `:324`). |
| Mapeamento de ids | `EntityMigrator.php:219-224`, `:242`, `:286`; `RecordPreparation.php:45`; `IdMappingService.php:56-68` | A deduplicação (`resolveMany($entity, ...)`) e a gravação (`storeBatch($entity, ...)`) do `migration_id_mappings` usam o mesmo `$entity` do andamento. |
| Quem resolve `layouts` | `CompanyLayoutSource.php:43`, `RuleSource.php:53` e `:118`, `ImportSessionSource.php:41`, `IgnoredConciliationTermSource.php:30`, `LayoutSource.php:47` e `:59` | Todos resolvem por `'layouts'`. Um replicado mapeado com outro nome não seria encontrado por eles, e o `company_layout` dele ficaria sem layout. |
| Unicidade dos nomes | `grep "function entity" app/PullMode/Source/*` | Hoje cada source tem um `entity()` próprio; não há precedente de dois sources para o mesmo destino. |
| Ordenação do andamento na API | `MigrationJobService.php:217-229` | Ordena por `EntityMetadataRegistry::entityNames()`; uma entidade nova entra na posição dela no registro. |
| Limpeza de escopos contaminados | `CleanupContaminatedMigrationScopesCommand.php:30-47` | Apaga por `entity = 'layouts'` no `migration_id_mappings` e na tabela `layouts`. Se os replicados forem mapeados como `'layouts'`, a limpeza já os cobre. |
| Validação do legado | `LegacyDuplicateValidationService.php:281-380` | As regras de `layouts` usam `JOIN layout_empresa` sem filtro de mestre: já cobrem os replicados, inclusive `missing_reference_layout` (`:362`). |
| Entidade crítica | `MigrationOrchestrator.php:156-163` | Só `contracts` aborta a migração; falha em `replicated_layouts` não aborta. |
| Exibição no conciliadorweb | `conciliadorweb:app/Filament/Admin/Resources/DatabaseMigrationResource/Schemas/DatabaseMigrationInfolist.php:22-45`, `:305-333`; `conciliadorweb:app/Enums/DatabaseMigration/DatabaseMigrationEntityEnum.php` | Entidade desconhecida vai para o fim da lista e recebe o rótulo automático (`Replicated Layouts` / `Replicated layouts`), sem tradução. |

### Causa raiz

**C1. Os layouts replicados deixaram de ser migrados.** O `LayoutSource` da cópia de trabalho filtra
`layout.fk_layout_mestre is null` (`LayoutSource.php:185`) e nenhum outro source lê os layouts com
mestre. Consequência: os replicados não chegam a `layouts`, e o `company_layout`, as regras, as
sessões de importação e os termos ignorados que apontam para eles ficam sem layout resolvido.

**C2. O nome da entidade acumula duas funções.** `entity()` é a chave do andamento e também a do
mapeamento de ids (Evidências: "Andamento por entidade" e "Mapeamento de ids"). Um segundo source com
`entity() = 'layouts'` seria pulado como `completed` depois do `LayoutSource`, ou herdaria o
`last_id` dele. Com outro nome, os replicados ficariam invisíveis para os sources que resolvem
`'layouts'`.

### Agravantes

**A1. O `reference_layout` provavelmente é apagado na gravação (suspeita por leitura de código, a
confirmar no T1).** O `transformRow` já troca o pk legado do mestre pelo UUID
(`LayoutSource.php:58-59`, chamado em `EntityMigrator.php:150`). Depois, o `fkMap`
(`'reference_layout' => 'layouts'`, `LayoutSource.php:47`) é aplicado de novo
(`EntityMigrator.php:95-100` → `RecordPreparation.php:125-139`): procura o **UUID** como `legacy_id`,
não acha e faz `unset($record['reference_layout'])`, porque o campo de destino é o mesmo
(`RecordPreparation.php:281-288`). Se confirmado, nenhum layout replicado gravaria o vínculo com o
mestre, o que tira o sentido do novo source.

**A2. O `countSql` do `LayoutSource` não acompanha o `sql()` da cópia de trabalho.** Ele ainda conta
todos os layouts `IMP` visíveis com empresa, inclusive os replicados (`LayoutSource.php:191-199`).
O `target` do andamento de `layouts` sai maior que o inserido e não conta os mestres sem empresa que
têm filho.

**Observação lateral (fora do escopo).** As regras de validação de `layouts`
(`LegacyDuplicateValidationService.php:281-380`) usam `JOIN layout_empresa` e não cobrem os mestres
sem empresa que agora são migrados por terem filho.

## Objetivo

Migrar os layouts replicados depois dos mestres, com `reference_layout` apontando para o mestre já
migrado. Os sources dependentes devem encontrá-los como `layouts`, sem mudar o comportamento dos
outros sources.

## Requisitos

### Funcionais

- **RF1.** Um `ReplicatedLayoutSource` lê os layouts `IMP` visíveis com `fk_layout_mestre IS NOT NULL`
  e vínculo em `layout_empresa`, com as mesmas colunas e o mesmo `transformRow` do `LayoutSource`.
  Cada layout sai uma vez só, mesmo vinculado a várias empresas (`SELECT DISTINCT`).
- **RF2.** O novo source roda imediatamente depois do `LayoutSource` em `EntityMetadataRegistry::sources()`.
- **RF3.** O andamento do novo source fica em `entity_progress['replicated_layouts']`, separado do de
  `layouts`. A retomada de um job continua de onde cada um parou.
- **RF4.** Os ids dos replicados ficam no `migration_id_mappings` com `entity = 'layouts'`. O
  `CompanyLayoutSource`, o `RuleSource`, o `ImportSessionSource` e o `IgnoredConciliationTermSource`
  os resolvem sem alteração.
- **RF5.** O `reference_layout` do replicado é gravado com o UUID do mestre migrado, resolvido só no
  `transformRow` do `ReplicatedLayoutSource` (D3).
- **RF6.** Para os sources que não sobrescrevem o novo método, o andamento e o mapeamento continuam
  usando `entity()`, como hoje.
- **RF7.** Uma segunda execução sobre o mesmo escopo não duplica layouts replicados (a deduplicação
  consulta `'layouts'`).
- **RF8.** O `LayoutSource` não resolve mais `reference_layout`: nem no `transformRow`, nem no
  `fkMap`. O restante do `transformRow` dele (`layouts_admin_id`, `day_to_add_when_import`) não muda.

- **RF9.** As regras comuns de layout de importação verificam exatamente os layouts que cada source
  migra, e cada violação sai com a entidade do source (`layouts` ou `replicated_layouts`), contada uma
  vez por layout.

### Não-funcionais

- **RNF1.** O `target` do andamento de `replicated_layouts` é igual ao número de linhas distintas do
  `sql()` dele no mesmo banco legado.
- **RNF2.** O `target` de `layouts` é igual ao número de linhas distintas do `sql()` do
  `LayoutSource` (resolve A2).

## Design (direção)

### D1. `ReplicatedLayoutSource` herdando do `LayoutSource` (resolve C1; RF1, RF2)

Classe nova `app/PullMode/Source/ReplicatedLayoutSource.php`, estendendo `LayoutSource`. Para não
duplicar as ~110 colunas, o `LayoutSource` separa o `SELECT` do trecho `FROM … ORDER BY` (por
exemplo, `protected function fromClause(): string`), e o filho sobrescreve só esse trecho:

```sql
FROM public.layout
JOIN layout_empresa ON layout.pk = layout_empresa.fk_layoutimp
WHERE layout.visivel = 1
  AND layout.tipo = 'IMP'
  AND layout.fk_layout_mestre IS NOT NULL
ORDER BY layout.pk
```

O filho também sobrescreve o `countSql()`, com `COUNT(DISTINCT layout.pk)` e o mesmo filtro. Entra
no registro logo após `LayoutSource::class`. O design detalhado decide entre o método de trecho e
um `sql()` completo no filho; a direção é não copiar a lista de colunas.

### D2. Separar a chave do andamento da chave do mapeamento (resolve C2; RF3, RF4, RF6, RF7)

Novo método `public function idMappingEntity(): string` no `AbstractLegacySource`, que devolve
`$this->entity()` por padrão. O `ReplicatedLayoutSource` devolve `entity() = 'replicated_layouts'`
e `idMappingEntity() = 'layouts'`. O `EntityMigrator::migrate()` usa `idMappingEntity()` na
deduplicação (`:219-224`) e nas duas chamadas de `storeBatch` (`:242`, `:286`). O andamento,
`setCurrentEntity` e os logs continuam com `entity()`. Os handlers especiais (`:655` em diante) não
mudam, porque nenhum deles é usado pelos layouts.

### D3. Resolver o `reference_layout` só no `transformRow` do `ReplicatedLayoutSource` (resolve A1; RF5, RF8)

Decidido na questão 1. No `LayoutSource`, sair o bloco que resolve `reference_layout` no
`transformRow` (`LayoutSource.php:58-60`) e a entrada `'reference_layout' => 'layouts'` do `fkMap`
(`:47`). O `fkMap` fica só com `legacy_contract_id`, e o `ReplicatedLayoutSource` o herda sem
`reference_layout`. A coluna `fk_layout_mestre AS reference_layout` continua no `SELECT`: nos
mestres ela vem sempre `NULL`.

O `ReplicatedLayoutSource::transformRow()` chama `parent::transformRow()` (código admin e
`day_to_add_when_import`) e depois resolve `reference_layout` com
`IdMappingService::resolve('layouts', <pk do mestre>, $contractId)`. Como o `fkMap` não tem mais
o campo, o UUID não é resolvido de novo e chega ao insert. Mestre não mapeado: `reference_layout`
fica `NULL`, sem erro.

### D4. Alinhar o `countSql` do `LayoutSource` ao `sql()` (resolve A2; RNF2)

`COUNT(DISTINCT layout.pk)` com os mesmos `FROM`/`JOIN`/`WHERE` do `sql()` atual, de preferência
reaproveitando o trecho de D1.

### D5. Validação do legado sobre as mesmas linhas dos sources (RF9)

Incluído em 2026-12-15 a pedido do usuário; antes era não-objetivo. Em `LegacyDuplicateValidationService`,
as regras de layout de importação (`missing_layouts_imp_in_ccweb`, `missing_name`,
`invalid_movement_type`, `invalid_sector`) são montadas uma vez para cada source, com o `fromClause()`
dele (agora público) e o `entity()` dele. `missing_reference_layout` passa para `replicated_layouts` e
acusa só o mestre que não existe em `layout`, com query própria (ajuste do usuário em 2026-12-15): olha
todos os layouts com mestre, sem filtrar `visivel`, `tipo` ou empresa, e não acusa mestre que existe mas
não é migrado.
`missing_layouts_exp_in_ccweb` e `duplicate_code` ficam em `layouts`, sem mudança: a primeira é de
exportação, e o código é único por contrato no destino, para mestres e replicados juntos.

## Não-objetivos

- Mudar colunas, `transformRow` ou validações do `LayoutSource` além de D3/D4.
- Migrar layouts de exportação (`MigrationOrchestrator.php:78-83` continua comentado).
- Alterar o conciliadorweb nesta spec (ver questão 2).

## Critérios de aceite

1. **CA1** (RF1). Teste unitário: o `sql()` do `ReplicatedLayoutSource` contém
   `JOIN layout_empresa` (sem `LEFT`) e `fk_layout_mestre IS NOT NULL`, e não contém `layout_filho`.
   As colunas selecionadas são as mesmas do `LayoutSource`.
2. **CA2** (RF2). Teste unitário: em `EntityMetadataRegistry::sources()`, `ReplicatedLayoutSource`
   está na posição imediatamente seguinte a `LayoutSource`, e `entityNames()` contém
   `replicated_layouts` uma vez.
3. **CA3** (RF3, RF4, RF6). Teste unitário do `EntityMigrator`: com um source cujo
   `idMappingEntity()` difere de `entity()`, `resolveMany`/`storeBatch` recebem `idMappingEntity()`
   e `updateEntityProgress` recebe `entity()`. Com um source comum, todos recebem `entity()`.
4. **CA4** (RF5, RF8). Testes unitários: (a) o `transformRow` do `ReplicatedLayoutSource`, com o
   mestre mapeado, devolve `reference_layout` igual ao UUID do mestre, e o registro passa pela
   resolução do `fkMap` sem perdê-lo; (b) mestre não mapeado → `reference_layout` `NULL`, sem
   exceção; (c) o `fkMap` dos dois sources não contém `reference_layout`, e o `transformRow` do
   `LayoutSource` não chama `IdMappingService`.
5. **CA5** (RF4, RF7, RNF1, RNF2). Validação manual num escopo de dev: depois da migração, os
   replicados estão em `layouts` com `reference_layout` preenchido. O `company_layout` deles está
   resolvido, `entity_progress` mostra `layouts` e `replicated_layouts` com `target = inserted +
   skipped + failed`, e uma segunda execução não insere nada novo.
6. **CA6** (RF6). Os testes existentes de `MigrationOrchestratorTest` e do `EntityMigrator`
   continuam verdes.

7. **CA7** (RF9). Testes unitários: as regras comuns de `layouts` e de `replicated_layouts` usam o `FROM`
   do source correspondente, com `DISTINCT`, e `missing_reference_layout` só existe em
   `replicated_layouts`. Em Postgres local, cada violação sai na entidade certa, uma vez por layout.

## Riscos

- **Jobs em andamento durante o deploy.** Um job retomado depois do deploy terá `layouts` como
  `completed` e rodará `replicated_layouts` do zero. Os replicados já migrados pela versão antiga
  (`main`) são pulados pela deduplicação em `'layouts'` (RF7).
- **Replicado cujo mestre não foi migrado** (mestre invisível, de outro tipo ou inexistente): o
  `reference_layout` fica `NULL`, como hoje. A regra `missing_reference_layout` já aponta esses casos.
- **Mudanças sem commit no `LayoutSource.php`.** A spec parte da cópia de trabalho. Se ela mudar antes
  da execução, as tasks precisam ser revistas.

## Questões em aberto

1. **A1/D3:** se o T1 confirmar que o `reference_layout` é apagado, onde fica a resolução: no
   `transformRow` (tirar do `fkMap`) ou no `fkMap` (tirar do `transformRow`)?

   **Resposta (2026-12-14):** tirar a resolução do `reference_layout` do `LayoutSource` (do
   `transformRow` e do `fkMap`) e fazê-la só no `transformRow` do `ReplicatedLayoutSource`. Os
   mestres não têm mestre, então o `LayoutSource` não precisa resolver nada. A mudança vale
   independentemente da confirmação de A1 no T1.
2. **conciliadorweb:** incluir `replicated_layouts` em `ENTITY_PROGRESS_ORDER` e no rótulo do
   `DatabaseMigrationInfolist`, e um caso `REPLICATED_LAYOUTS` com o rótulo "Layouts Replicados" no
   `DatabaseMigrationEntityEnum`, numa spec do conciliadorweb? Sem isso, a tela mostra
   "Replicated Layouts" no fim da lista.

   **Resposta (2026-12-14):** sim, em spec própria no conciliadorweb:
   `conciliadorweb:docs/sdd/specs/migracao-banco-entidade-layouts-replicados/`.

## Arquivos envolvidos

- `app/PullMode/Source/ReplicatedLayoutSource.php` (novo)
- `app/PullMode/Source/LayoutSource.php` (trecho `FROM` reaproveitável, `countSql`; D3: sai a
  resolução de `reference_layout` em `:47` e `:58-60`)
- `app/PullMode/Source/AbstractLegacySource.php` (`idMappingEntity()`)
- `app/Service/EntityMigrator.php` (`:219-224`, `:242`, `:286`)
- `app/Service/LegacyDuplicateValidationService.php` (D5)
- `app/Service/EntityMetadataRegistry.php` (registro e `use`; arquivo com CRLF)
- `test/Cases/Unit/...` (testes novos de CA1–CA4; `MigrationOrchestratorTest.php` mantido verde)
- Fora deste repo (questão 2): `conciliadorweb:app/Filament/Admin/Resources/DatabaseMigrationResource/Schemas/DatabaseMigrationInfolist.php`,
  `conciliadorweb:app/Enums/DatabaseMigration/DatabaseMigrationEntityEnum.php`
