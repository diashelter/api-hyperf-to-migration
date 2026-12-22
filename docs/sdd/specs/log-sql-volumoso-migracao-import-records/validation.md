# Validation: Log SQL só com `FULL_LOG_APPLICATION` e erro por entidade no log da migração

> Referência: [spec.md](./spec.md) · [tasks.md](./tasks.md)

## Medições de referência (antes)

Do spec (investigação de 2026-11-28), job B — `cont_fisconsult`, retomada `01a1efb1-62f8-…-7906125e0006`
(2026-11-18 17:25 → 17:47, 574.966 `import_records` inseridos):

| Tipo de statement | Bytes | % | Entradas | Por `import_record` |
|---|---|---|---|---|
| `INSERT INTO "import_records"` | 306,1 MB | 46,8% | 460 (~1.250 linhas cada) | 532 B |
| `insert into "migration_id_mappings"` (`storeBatch`) | 127,8 MB | 19,5% | 575 | 222 B |
| `select * … "entity" = 'rules' … limit 1` | 121,3 MB | 18,5% | 574.937 | 211 B, 1 linha |
| `select … from "migration_id_mappings" … in (…)` (dedup) | 59,2 MB | 9,1% | 367 | 103 B |
| `select … from "import_records" … in (…)` | 34,4 MB | 5,3% | 172 | 60 B |
| **Total** | **654,0 MB** | | **578.011** | **~1,14 KB** |

| Medida | Valor |
|---|---|
| Fase `import_records` do job B (`starting entity` → `done`) | 1.307 s (21 min 47 s) |

## Execução

### T1 — 2026-12-21
- Testes: `container.sh vendor/bin/phpunit -c phpunit.unit.xml.dist test/Cases/Unit/Listener/DbQueryExecutedListenerTest.php test/Cases/Unit/Service/MigrationOrchestratorTest.php`
  → 17 testes, 29 asserções: **12 passam, 3 falhas, 2 erros** — todos os 5 não verdes são testes-alvo.
- `DbQueryExecutedListenerTest` (9): os 5 existentes passam com `FULL_LOG_APPLICATION=true` no `setUp()`.
  - Alvo T2, **falham hoje** pela asserção `never()` (`info(...) was not expected to be called`, `DbQueryExecutedListener.php:75`):
    `testProcessDoesNotLogWhenFullLogApplicationIsNotSet`, `…IsFalse`, `…IsInvalid`.
  - Alvo T2, `testProcessLogsWhenFullLogApplicationIsOne` **passa hoje** (o listener loga sempre); continua como
    garantia de que `'1'` liga o log depois de T2.
- `MigrationOrchestratorTest` (8): os 4 existentes passam (o existente `testRunAbortsWhenContractsEntityFails`
  passou a usar o helper `runContractsAbortScenario()`, mesmo arranjo e mesmas expectativas).
  - Caracterização, **passam hoje**: `testRunLogsSingleErrorWhenContractsAbort`, `testRunDoesNotLogErrorWhenAllEntitiesComplete`.
  - Alvo T3, **erro hoje** só pela contagem (`Mockery\Exception\InvalidCountException: Method error(<Closure===true>) … should be
    called exactly 1 times but called 0 times`): `testRunLogsErrorWhenNonCriticalEntityCompletesWithErrors`,
    `testRunLogsDefaultErrorMessageWhenEntityFailsWithoutMessage`. Nenhuma falha de montagem.
- Observações: os containers `conciliador-migrator`, `-postgres` e `-redis` estavam parados (Exited 255) e foram
  iniciados com `docker start` para rodar os testes; o `conciliador-migrator-worker` **não** foi iniciado.

### T2 — 2026-12-21
- Testes: `container.sh vendor/bin/phpunit -c phpunit.unit.xml.dist test/Cases/Unit/Listener/DbQueryExecutedListenerTest.php test/Cases/Unit/Crontab/SeedLayoutsAdminLookupTaskTest.php test/Cases/Unit/Config/LoggerConfigTest.php`
  → **OK (18 testes, 40 asserções)**. Os 3 alvos de T1 (`…IsNotSet`, `…IsFalse`, `…IsInvalid`) passaram a verdes;
  os 5 existentes (modo ligado) e `…IsOne` continuam verdes (CA3, CA5). `SeedLayoutsAdminLookupTaskTest` verde sem alteração.
- Análise: `container.sh vendor/bin/phpstan analyse --memory-limit 300M app/Listener/DbQueryExecutedListener.php` → `[OK] No errors`.

### T3 — 2026-12-21
- Testes: `container.sh vendor/bin/phpunit -c phpunit.unit.xml.dist test/Cases/Unit/Service/MigrationOrchestratorTest.php`
  → **OK (8 testes, 8 asserções)**. Os 2 alvos de T1 (`testRunLogsErrorWhenNonCriticalEntityCompletesWithErrors`,
  `testRunLogsDefaultErrorMessageWhenEntityFailsWithoutMessage`) passaram a verdes; `testRunLogsSingleErrorWhenContractsAbort`
  (um `error` só no abort) e `testRunDoesNotLogErrorWhenAllEntitiesComplete` continuam verdes; os 4 existentes
  também (CA7, CA8).
- Análise: `container.sh vendor/bin/phpstan analyse --memory-limit 300M app/Service/MigrationOrchestrator.php` → `[OK] No errors`.

### T4 — 2026-12-21
- Sem testes (só documentação).
- `grep -rn "FULL_LOG_APPLICATION" docs/ai .env.example` → 4 menções: `docs/ai/workflows.md:24`, `docs/ai/overview.md:69`,
  `docs/ai/architecture.md:478`, `.env.example:76`.
- `grep -rn "continuam logando SQL\|inclusive o SQL" docs/ai` → vazio (exit 1).

### T5 — 2026-12-21 (passos 1 a 4; passo 5/CA6 aguardando decisão)
- Passo 1 — testes: `container.sh vendor/bin/phpunit -c phpunit.unit.xml.dist test/Cases/Unit/Listener/DbQueryExecutedListenerTest.php test/Cases/Unit/Service/MigrationOrchestratorTest.php test/Cases/Unit/Crontab/SeedLayoutsAdminLookupTaskTest.php test/Cases/Unit/Config/LoggerConfigTest.php`
  → **OK (26 testes, 48 asserções)**. phpstan em `app/Listener/DbQueryExecutedListener.php` e
  `app/Service/MigrationOrchestrator.php` → `[OK] No errors`.
- Passo 2 — `docker restart conciliador-migrator` (só ele; por decisão do orquestrador o
  `conciliador-migrator-worker` ficou parado — o CA9 é só HTTP na porta 9501). `.env` de dev sem
  `FULL_LOG_APPLICATION` (`grep -c` = 0). `GET /health` → 200.
- Passo 3 — CA9, flag ausente: `runtime/logs/hyperf-2026-12-21.log` 409 B / 0 linhas ` sql.` antes;
  `GET /api/v1/migration/jobs` → HTTP 200; depois 409 B / **0 linhas ` sql.`** (nenhum byte novo).
- Passo 4 — CA9, flag ligada: `FULL_LOG_APPLICATION=true` acrescentada ao `.env`, restart, health 200;
  mesma chamada → HTTP 200; log 409 → 522 B, **1 linha `sql.INFO` nova**
  (`sql.INFO: [68.86] select * from "migration_jobs" order by "created_at" desc limit 50`). Linha removida,
  restart, health 200; `grep -c FULL_LOG_APPLICATION .env` = **0**, hash do `.env` igual ao do início;
  nova chamada → HTTP 200 sem linha ` sql.` nova (1 → 1).
- Passo 5 (CA6) — decisão do usuário (2026-12-21): opção B, re-rodar `cont_fisconsult`, com o worker liberado.
  - **Worker ligado** (`docker start conciliador-migrator-worker`): **não pegou nenhum job antigo**. Fila Redis
    (db 5) antes e 25 s depois: `waiting`/`reserved`/`delayed`/`failed` = 0; `{conciliador-migrator-queue}:timeout`
    = 6 mensagens antigas (jobs `01a1eb40…`, `01a23db1…`, `01a241d0…`, `01a241f4…`, `01a241f6…`, `01a27b70…`), que
    ficam paradas porque o `ReloadChannelListener` do async-queue não está registrado; hash de `migration_jobs`
    (id/status/current_entity/updated_at dos 19 registros) igual antes e depois; log sem linha nova. Os 5 jobs
    antigos em `processing` (4 de `cont_fisconsult`, 1 de `cont_frcontabilidade`, de 03 a 15/12) continuam como estavam.
  - Job **`01a299a3-cf6d-72a1-9726-96f079422527`** (`POST /api/v1/migration/database` `{"legacy_db":"cont_fisconsult"}` → 202),
    17:26:19 → 17:43:40 (horário do log), status final **`completed`**, `error_summary` nulo.
  - **Não foi um re-run sem inserções:** o banco destino de dev (`DB_WEB_HOST=postgres`) não tinha o
    `cont_fisconsult`, e o job inseriu de verdade — `import_records` 495.826 inseridos / 0 pulados, `rules` 38.051,
    `company_layout` 199, `companies` 69, `imports` e `import_sessions` 54 cada, entre outros; `plan_items` 23.284 pulados.
    Por isso a ressalva prevista ("re-run não insere, tempo não comparável") **não se aplica**: a fase
    `import_records` inseriu 495.826 linhas e dá para comparar proporcionalmente com a referência. Continua valendo
    que o ambiente (máquina, carga, volume de 495.826 contra 574.966) não é idêntico ao do job B, nos dois casos com
    bulk insert (sem a extensão `pgsql`, `COPY nativo indisponivel`).
  - Log `runtime/logs/hyperf-2026-12-21.log` do offset 1.202 B ao fim do job: **+9.924 B (~9,7 KB)**, 62 linhas,
    **0 linhas ` sql.`**, 25 `starting entity` e 25 `entity … done`, 12 `WARNING` (avisos de keyset e de COPY
    indisponível), 0 `ERROR`.
  - Fase `import_records`: `starting` 17:26:43 → `done` 17:43:38 = **1.015 s** para 495.826 inseridos
    (referência: 1.307 s para 574.966 → proporcional 1.127 s).
  - Efeito colateral: ao final, o orquestrador chamou o sync de módulos do Manager (`MANAGER_API_URL`) para o
    contrato, como em toda migração; sem erro no log.
- Passo 6 — limpeza: fica o registro `01a299a3-cf6d-72a1-9726-96f079422527` em `migration_jobs` e os dados do
  `cont_fisconsult` migrados para o banco destino de dev (migração real, idempotente; não removidos). `.env` de dev
  igual ao início (`grep -c FULL_LOG_APPLICATION .env` = 0, hash igual). Worker deixado **ligado**, por decisão do usuário.

## Medições finais (depois)

| Cenário | Métrica | Antes | Depois | Meta | OK? |
|---|---|---|---|---|---|
| Migração `cont_fisconsult`, flag ausente (CA6) | Crescimento do log no job | 654,0 MB (job B) | 9,7 KB (9.924 B) | ≤ 100 KB | sim |
| Idem (CA6) | Linhas `sql.` no trecho do job | 578.011 | 0 | 0 | sim |
| Idem (CA6) | Fase `import_records` | 1.307 s / 574.966 inseridos | 1.015 s / 495.826 inseridos | ≤ 1.127 s (proporcional) | sim |
| Idem (CA6) | Linhas `starting`/`done` por entidade | — | 25 / 25 | todas | sim |
| Smoke `GET /api/v1/migration/jobs` (CA9) | Linhas `sql.INFO` com flag `true` / ausente | sempre loga | 1 / 0 | > 0 / 0 | sim |

## manual-validation

Validações manuais do usuário. O roteiro abaixo foi montado a partir dos RFs e CAs do spec. Quem
preenche **Status**, **Data** e **Observações** é o usuário; o agente não marca nenhum item como
`ok`. Status possíveis: `pendente`, `ok`, `falhou` (descreva o que viu) ou `n/a` (com o motivo).

### MV1. Log enxuto numa migração grande (RNF2, RNF3, CA6)
- **Passos:** com o `.env` sem `FULL_LOG_APPLICATION` (ou `=false`) e o `conciliador-migrator` e o
  `conciliador-migrator-worker` reiniciados, disparar a migração de um contrato com muitos `import_records`
  (`POST /api/v1/migration/database`) e acompanhar o `runtime/logs/hyperf-AAAA-MM-DD.log` até o job terminar.
- **Esperado:** o log cresce poucos KB; só aparecem `starting entity X` / `entity X done: status=… inserted=…
  failed=… skipped=…`, warnings e erros; nenhuma linha `sql.`.
- **Status:** pendente
- **Data:** —
- **Observações:** —

### MV2. Log SQL de diagnóstico ligado (RF4, RF6, CA9)
- **Passos:** acrescentar `FULL_LOG_APPLICATION=true` ao `.env`, reiniciar `conciliador-migrator` e
  `conciliador-migrator-worker`, chamar `GET /api/v1/migration/jobs`; depois remover a linha e reiniciar de novo.
- **Esperado:** com a flag ligada aparecem linhas `sql.INFO` com o SQL e os valores; depois de remover e
  reiniciar, elas param.
- **Status:** pendente
- **Data:** —
- **Observações:** —

### MV3. Erro por entidade que termina com falhas (RF5, CA7)
- **Passos:** numa migração em que alguma entidade além de `contracts` termine com registros falhos
  (`failed > 0`), procurar no log a linha `entity <entidade> finished with errors`.
- **Esperado:** uma linha `ERROR` com o job, a entidade e o motivo; o job segue para as próximas entidades
  e termina `completed` com o resumo de erros.
- **Status:** pendente
- **Data:** —
- **Observações:** —

### MV4. Depois do deploy (RF6)
- **Passos:** após o deploy em staging/produção, confirmar que o `.env` do ambiente não tem
  `FULL_LOG_APPLICATION=true` e acompanhar o tamanho do log diário na primeira migração grande.
- **Esperado:** log diário pequeno (sem SQL); para diagnosticar, ligar a flag e reiniciar os dois serviços.
- **Status:** pendente
- **Data:** —
- **Observações:** —
