# Validation: Migrar os layouts replicados num source próprio, depois dos mestres

> Referência: [spec.md](./spec.md) · [tasks.md](./tasks.md)

## Medições de referência (antes)

O spec não tem medição de volume: o banco legado é remoto e não é consultado nas tasks (ver MV1). O
"antes" é o comportamento do código, fixado pelos testes da T1.

## Execução

### T1 — 2026-12-15
- Testes (pela trava, `vendor/bin/phpunit -c phpunit.unit.xml.dist <ARQUIVO>`), sem mudança em `app/`:
  - `test/Cases/Unit/PullMode/Source/LayoutSourceTest.php` → OK: 14 testes, 14 asserções, 3 em skip (T2);
  - `test/Cases/Unit/Service/EntityMigratorTest.php` → OK: 12 testes, 28 asserções, 2 em skip (T3).
- Alvos executados com o skip retirado temporariamente; todos falham no código atual:

  | Teste | Vale a partir da | Falha hoje |
  |---|---|---|
  | `testCountSqlUsesSameFiltersAsSql` | T2 | o `countSql()` usa `JOIN layout_empresa` e não filtra os mestres |
  | `testFkMapResolvesOnlyContract` | T2 | o `fkMap()` ainda tem `'reference_layout' => 'layouts'` |
  | `testTransformRowDoesNotResolveReferenceLayout` | T2 | `LayoutSource::$idMappingService must not be accessed before initialization`: o `transformRow()` usa o serviço |
  | `testMigrateSeparatesMappingEntityFromProgressEntity` | T3 | `resolveMany` recebe `'replicated_layouts'` em vez de `'layouts'` |
  | `testMigrateSkipsRecordAlreadyMappedUnderMappingEntity` | T3 | `skipped = 0` em vez de 1: o id mapeado em `'layouts'` não é encontrado |

- Observações: A1 confirmada em teste (`testMigrateDropsForeignKeyAlreadyResolvedBeforeFkMap`): o
  `fkMap` procura o UUID como id legado, não acha, e o registro chega ao `insertBatch` sem
  `reference_layout`.

### T2 — 2026-12-15
- Testes (pela trava):
  - `test/Cases/Unit/PullMode/Source/LayoutSourceTest.php` → OK: 14 testes, 17 asserções, nenhum skip;
  - `test/Cases/Unit/Service/EntityMigratorTest.php` → OK: 12 testes, 28 asserções, 2 em skip (T3).
- Observações: o hash das colunas do `SELECT` e o `FROM … ORDER BY` do `sql()` são os mesmos da T1. O
  SQL só foi comparado como texto; a execução num Postgres local fica para a T5.

### T3 — 2026-12-15
- Testes (pela trava), nenhum skip:
  - `test/Cases/Unit/Service/EntityMigratorTest.php` → OK: 12 testes, 39 asserções;
  - `test/Cases/Unit/Service/MigrationOrchestratorTest.php` → OK: 4 testes, 4 asserções;
  - `test/Cases/Unit/PullMode/Source/LayoutSourceTest.php` → OK: 14 testes, 17 asserções.
- Observações: CA3 coberto. Com `entity() = 'replicated_layouts'` e `idMappingEntity() = 'layouts'`, o
  mapeamento usa `'layouts'` e o andamento usa `'replicated_layouts'`; com source comum, os dois usam
  `entity()`. O registro já mapeado em `'layouts'` é pulado (RF7).

### T4 — 2026-12-15
- Testes (pela trava), nenhum skip:
  - `test/Cases/Unit/PullMode/Source/ReplicatedLayoutSourceTest.php` → OK: 13 testes, 23 asserções;
  - `test/Cases/Unit/PullMode/Source/LayoutSourceTest.php` → OK: 14 testes, 17 asserções;
  - `test/Cases/Unit/Service/EntityMigratorTest.php` → OK: 13 testes, 44 asserções;
  - `test/Cases/Unit/Service/MigrationOrchestratorTest.php` → OK: 4 testes, 4 asserções.
- Injeção conferida no container de DI do Hyperf, sem acesso a banco: o `ReplicatedLayoutSource` recebe o
  `LookupCacheService` (herdado) e o `IdMappingService`.
- Observações: CA1, CA2, CA4 e CA6 cobertos. No pipeline completo, o replicado chega ao `insertBatch` com
  o UUID do mestre em `reference_layout`.

### T5 — 2026-12-15
- Testes (pela trava), nenhum skip: 44 testes, 88 asserções, todos verdes.
  - `ReplicatedLayoutSourceTest.php` → 13 testes, 23 asserções;
  - `LayoutSourceTest.php` → 14 testes, 17 asserções;
  - `EntityMigratorTest.php` → 13 testes, 44 asserções;
  - `MigrationOrchestratorTest.php` → 4 testes, 4 asserções.
- Análise (`composer analyse`, pela trava): 1 erro, em `config/autoload/async_queue.php:36`
  (`Class Hyperf\AsyncQueue\Handler\FailedHandler not found`). O arquivo não tem mudança em relação ao
  git e não é desta spec. Nenhum erro nos arquivos tocados.
- SQL executado no PostgreSQL 16.14 local, em banco temporário com dados sintéticos: ver "Medições
  finais". O banco `tmp_layouts_replicados` foi criado para isso e apagado no fim (conferido em
  `pg_database`).
- Não verificado: CA5, que depende do banco legado remoto (MV1 a MV4).

## Medições finais (depois)

Linhas devolvidas pelo `sql()` de cada source no banco temporário:

| Caso | Esperado | Obtido |
|---|---|---|
| mestre com duas empresas | `layouts`, uma vez | `layouts`, uma vez |
| mestre sem empresa, com dois filhos | `layouts`, uma vez | `layouts`, uma vez |
| mestre sem empresa e sem filho | nenhum | nenhum |
| replicado com duas empresas | `replicated_layouts`, uma vez | `replicated_layouts`, uma vez |
| replicado sem empresa | nenhum | nenhum |
| replicado invisível, com empresa | nenhum | nenhum |
| replicado `EXP`, com empresa | nenhum | nenhum |
| replicado com `fk_layout_mestre = 0`, com empresa | `replicated_layouts`, uma vez | `replicated_layouts`, uma vez |

| Requisito | Source | `countSql()` | Linhas do `sql()` | OK? |
|---|---|---|---|---|
| RNF2 | `LayoutSource` | 2 | 2 | sim |
| RNF1 | `ReplicatedLayoutSource` | 2 | 2 | sim |

Nenhum `legacy_id` aparece nos dois sources. O mestre `0` sai do SQL como `0` e vira `NULL` no
`transformRow()` (teste `testTransformRowClearsEmptyReferenceWithoutLookup`).

### T6 — 2026-12-15
- Testes, pela trava, um arquivo por vez: `LegacyDuplicateValidationServiceTest.php` → 8 testes, 69
  asserções, OK (antes da task: 6 testes, 2 com erro). `LayoutSourceTest.php` → 14 OK.
  `ReplicatedLayoutSourceTest.php` → 13 OK.
- `composer analyse`: só o erro já conhecido de `config/autoload/async_queue.php:36`.
- SQL das 11 regras de layout em Postgres local, no banco temporário `tmp_validacao_layouts` (apagado no
  fim): cada violação saiu na entidade esperada e contada uma vez, mesmo com o layout ligado a várias
  empresas. `missing_reference_layout` acusou mestre inexistente, mestre que também é replicado e mestre 0.
- Depois, o usuário simplificou `missing_reference_layout` para acusar só mestre inexistente. Refeito com a
  versão final: `LegacyDuplicateValidationServiceTest.php` → 8 testes, 65 asserções, OK. Em Postgres local
  ela acusou mestre inexistente (inclusive em layout invisível) e mestre 0, e não acusou mestre invisível
  nem mestre que também é replicado. As outras 10 regras não mudaram.
- Não verificado no banco legado remoto.

## manual-validation

Validações manuais do usuário. O roteiro abaixo foi montado a partir dos RFs e CAs do spec. Quem
preenche **Status**, **Data** e **Observações** é o usuário; o agente não marca nenhum item como
`ok`. Status possíveis: `pendente`, `ok`, `falhou` (descreva o que viu) ou `n/a` (com o motivo).

Antes do MV2, reiniciar `migrator` e `migrator-worker` no ambiente de dev: o Swoole mantém o código antigo
em memória.

### MV1. Volumes no banco legado (RNF1, RNF2)
- **Passos:** num banco legado, executar as duas contagens:

  ```sql
  -- layouts (mestres)
  SELECT COUNT(DISTINCT layout.pk) AS count
  FROM public.layout
  LEFT JOIN layout_empresa ON layout.pk = layout_empresa.fk_layoutimp
  LEFT JOIN layout layout_filho ON layout.pk = layout_filho.fk_layout_mestre
  WHERE layout.visivel = 1
    AND layout.tipo = 'IMP'
    AND layout.fk_layout_mestre IS NULL
    AND (layout_empresa.pk IS NOT NULL OR layout_filho.pk IS NOT NULL);

  -- replicated_layouts
  SELECT COUNT(DISTINCT layout.pk) AS count
  FROM public.layout
  JOIN layout_empresa ON layout.pk = layout_empresa.fk_layoutimp
  WHERE layout.visivel = 1
    AND layout.tipo = 'IMP'
    AND layout.fk_layout_mestre IS NOT NULL;
  ```
- **Esperado:** os números são iguais ao `target` de `layouts` e de `replicated_layouts` na migração
  desse banco (MV2).
- **Status:** pendente
- **Data:** —
- **Observações:** —

### MV2. Migração num escopo de dev ainda não migrado (RF1–RF5, CA5)
- **Passos:** disparar a migração (`docs/ai/workflows.md`, "Pull-mode") e consultar o job. Depois,
  conferir no `conciliador_web` os layouts replicados e o `company_layout` deles.
- **Esperado:** `replicated_layouts` aparece logo depois de `layouts`. As duas entidades terminam com
  `target = inserted + skipped + failed`. Os replicados têm `reference_layout` preenchido com o id do
  mestre (exceto os de mestre não migrado ou com `fk_layout_mestre = 0`), e o `company_layout` deles tem
  layout.
- **Status:** pendente
- **Data:** —
- **Observações:** —

### MV3. Segunda execução no mesmo escopo (RF7, CA5)
- **Passos:** disparar um novo job para o mesmo banco do MV2.
- **Esperado:** `replicated_layouts` termina com `inserted = 0`, e a quantidade de layouts no destino
  não muda.
- **Status:** pendente
- **Data:** —
- **Observações:** —

### MV4. Depois do deploy
- **Passos:** reiniciar `migrator` e `migrator-worker` (o código fica em memória no Swoole) e
  acompanhar a primeira migração.
- **Esperado:** o andamento mostra a entidade `replicated_layouts`, sem erro. Num escopo já migrado pela
  versão antiga, os replicados existentes são pulados e continuam com `reference_layout` nulo: esta
  mudança não corrige registros antigos.
- **Status:** pendente
- **Data:** —
- **Observações:** —

### MV5. Verificação de duplicidades com layouts (RF9, CA7)
- **Passos:** reiniciar o `migrator`. No Admin do conciliadorweb, em criar migração, informar um banco
  legado e acionar a verificação de duplicidades.
- **Esperado:** violações de mestres na entidade `layouts` e de replicados em `replicated_layouts`. Um
  layout ligado a várias empresas conta uma vez.
- **Status:** pendente
- **Data:** —
- **Observações:** —
