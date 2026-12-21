# Spec: Reduzir o log gerado na migração de `import_records` — log SQL só com `FULL_LOG_APPLICATION` (`api-hyperf-to-migration`)

> Status: proposto — questões respondidas em 2026-11-28 (só reduzir o log; log SQL atrás de `FULL_LOG_APPLICATION`, padrão false; D1, D3 descartados)
> Slug: `log-sql-volumoso-migracao-import-records`
> Data da investigação: 2026-11-28
> Repositório: **`api-hyperf-to-migration`** (Hyperf 3.1 / Swoole), branch `feat/agendamento-seed-e-rotacao-log`, commit `e8007a0`
> Spec irmã: `agendamento-seed-lookup-layouts-admin` (criou o `SKIP_LOG_CONTEXT_KEY` em
> `DbQueryExecutedListener` para não logar o seed a cada minuto; o commit `e8007a0` rotaciona o log
> por dia, mas não reduz o volume)

## Contexto

Pedido: "o log está ficando gigante em importações de muitos `import_records` (cerca de 1,5 milhão de
registros). Imagino que esteja gerando uma linha de log para cada registro, verificar."

O log da aplicação é `runtime/logs/hyperf-AAAA-MM-DD.log` (`config/autoload/logger.php`, um arquivo
por dia, 7 dias). Quase todo o conteúdo vem do canal `sql`, escrito por
`app/Listener/DbQueryExecutedListener.php`: **toda** query executada pelo Query Builder vira uma linha,
com os bindings interpolados no texto do SQL (`DbQueryExecutedListener.php:61-75`).

A migração de `import_records` roda em `EntityMigrator::migrate()` (`app/Service/EntityMigrator.php:51`),
consumer por lote em `EntityMigrator.php:212-298`: filtro de duplicados → prefetch de FKs
(`EntityMigrator.php:246`) → preparo por registro com `resolveFn` (`EntityMigrator.php:94-99`) →
`copyBatch`/`insertBatch` (`:263`) → `storeBatch` dos mappings (`:286`).

Escopo: o volume do log SQL no pull-mode (com foco em `import_records`, mas o mecanismo é o mesmo para
`rules` e `confrontation_records`) e a consulta por registro que gera parte dele. Não muda o que é
migrado nem a ordem das entidades.

## Investigação

Fonte: o `runtime/logs/hyperf.log` anterior à rotação (1.742.633.844 bytes, 1.590.545 linhas,
2026-11-17 18:25 → 2026-11-23 15:31), que contém duas execuções do `cont_fisconsult` — o contrato de
~1,5 milhão de `import_records`. Análise por script (agregação de bytes por tipo de statement e por
janela do job) e benchmark do laço de interpolação do listener no container `conciliador-migrator`.
Nenhum código foi alterado para medir e nenhum dado foi gravado; o arquivo do benchmark foi removido
do container.

| Job (`migration_jobs.id`) | Contrato | Janela | `import_records` inseridos |
|---|---|---|---|
| `01a1eb40-cb94-…-937e63535d2b` | `cont_fisconsult` | 2026-11-17 20:44 → ~22:00 | 880.274 |
| `01a1efb1-62f8-…-7906125e0006` | `cont_fisconsult` (retomada, `skipped=860000`) | 2026-11-18 17:25 → 17:47 | 574.966 |

Ambiente: dev, `MIGRATION_USE_COPY=true`, `MIGRATION_COPY_DRIVER=native`, mas a extensão `pgsql` não
carrega no container (`Error relocating /usr/lib/php84/modules/pgsql.so: smart_str_ferealloc`), então o
`copyBatch` cai no bulk insert (`ParallelInsertService.php:145-151`, log
`migration-copy.WARNING: COPY nativo indisponivel … missing_pgsql_extension` em todas as execuções).

### Medições

**Cenário A: log do arquivo inteiro (6 dias, 5 contratos).**

| Tipo de statement | Bytes | % | Entradas |
|---|---|---|---|
| `INSERT INTO "import_records"` (valores interpolados) | 792,5 MB | 45,5% | 1.185 (1.476.818 linhas inseridas, ~537 B/linha) |
| `select * from "migration_id_mappings" … limit 1` | 424,1 MB | 24,3% | **1.520.898** |
| `insert into "migration_id_mappings"` | 369,2 MB | 21,2% | 1.742 (1.665.567 linhas, ~222 B/linha) |
| `insert into "rules"` | 85,3 MB | 4,9% | 72 |
| demais | 71,5 MB | 4,1% | ~7.300 |

Das 1.520.898 consultas `… limit 1`, **1.437.691 são `entity = 'rules'` do `cont_fisconsult`**, para
apenas **6.043 `legacy_id` distintos** (a regra mais repetida foi consultada 112.419 vezes).

**Cenário B: job de retomada do `cont_fisconsult` (2026-11-18 17:25 → 17:50, 574.966 `import_records`).**

| Tipo de statement | Bytes | % | Entradas | Por `import_record` |
|---|---|---|---|---|
| `INSERT INTO "import_records"` | 306,1 MB | 46,8% | 460 (~1.250 linhas cada) | 532 B |
| `insert into "migration_id_mappings"` (`storeBatch`) | 127,8 MB | 19,5% | 575 | 222 B |
| `select * … "entity" = 'rules' … limit 1` | 121,3 MB | 18,5% | **574.937** | 211 B, 1 linha |
| `select … from "migration_id_mappings" … in (…)` (dedup) | 59,2 MB | 9,1% | 367 | 103 B |
| `select … from "import_records" … in (…)` | 34,4 MB | 5,3% | 172 | 60 B |
| **Total** | **654,0 MB** | | **578.011** | **~1,14 KB** |

Leitura: há sim **uma linha por registro** — a consulta de FK `rules` — e ela é 99,5% das linhas do
log; mas em **bytes** ela é 18,5%. O grosso (66%) são os INSERTs em lote logados com todos os valores.
Extrapolando o cenário B: **1,5 milhão de `import_records` ≈ 1,7 GB de log** (as duas execuções do
`cont_fisconsult` somaram 1,65 GB).

**Cenário C: custo de tempo.**

| Medida | Valor |
|---|---|
| Fase `import_records` do job B (`starting entity` → `done`) | 1.307 s (21 min 47 s) |
| Soma do tempo SQL das 574.937 consultas `rules … limit 1` | **287,6 s** (0,50 ms cada) — 22% da fase |
| Laço de interpolação do listener, 1 INSERT de 1.250 linhas × 42 colunas (52.500 bindings, 972 KB) | **~670 ms** (3 execuções: 689 / 669 / 671 ms) |
| Mesmo laço, 500 linhas / 100 linhas | 122 ms / 5,4 ms (crescimento quadrático) |
| Mesmo laço, `storeBatch` 1.000 × 7 colunas | 12 ms |
| Estimativa para os 460 INSERTs do job B | **~5 min de CPU** só para montar a linha de log |

Leitura: além do disco, o log custa tempo de migração — ~4,8 min de round-trips de `rules` e ~5 min
de CPU interpolando bindings (CPU no worker Swoole bloqueia todas as corrotinas do processo).

### Causa raiz

**C1. A FK `legacy_id_rule` de `import_records` é resolvida com uma query por registro.**
`ImportRecordSource::fkMap()` (`app/PullMode/Source/ImportRecordSource.php:72`) mapeia
`legacy_id_rule => rules`. O prefetch do lote (`EntityMigrator.php:246` →
`RecordPreparation::recordPrepPrefetchForeignKeys`, `app/Trait/RecordPreparation.php:74`) chama
`IdMappingService::prewarmMulti()`, que **pula** as entidades de `MIGRATION_ID_MAPPING_CACHE_SKIP`
(`app/Service/IdMappingService.php:219`; `.env`: `rules,import_records,confrontation_records`). Depois,
`recordPrepResolveForeignKeysFromMap` (`RecordPreparation.php:132`) chama `resolve('rules', …)` para
cada registro; com o cache desligado para `rules`, `resolve()` vai ao banco toda vez
(`IdMappingService.php:126-140`, `->first()`). Resultado medido: 574.937 queries (1 por registro, para
milhares de ids repetidos), 121 MB de log e 287,6 s de SQL no job B. O skip entrou em `5569e67` sem
motivo registrado; o provável é não inflar o cache de corrotina com centenas de milhares de mappings.
O efeito colateral é o N+1.

**C2. O log SQL grava o statement inteiro, com todos os valores, de todo INSERT em lote.**
`DbQueryExecutedListener::process()` (`app/Listener/DbQueryExecutedListener.php:61-75`) interpola cada
binding e loga o SQL sem limite de tamanho. Um INSERT de 1.250 `import_records` vira uma linha de
~670 KB (até 0,9 MB); um `storeBatch` de 1.000 mappings, ~212 KB. São 66% dos bytes do job B. Isso
também contraria `docs/ai/security.md:51` ("nunca adicione record-level logging para `import_records`,
`confrontation_records` ou `rules`") — na prática cada registro é logado, com seus valores.

**C3. A interpolação de bindings é quadrática.** Cada `substr_replace` (`DbQueryExecutedListener.php:70`)
copia a string inteira; com 52.500 bindings numa string que cresce até ~1 MB, são ~670 ms de CPU por
INSERT (500 linhas: 122 ms; 100 linhas: 5 ms). No job B, ~5 min de CPU estimados.

### Agravantes

**A1. COPY nativo indisponível em dev.** Com a extensão `pgsql` carregando, `copyChunkNative`
(`ParallelInsertService.php:183`) usa `pg_*` direto e não dispara `QueryExecuted`: os INSERTs de
`import_records`/`rules`/`confrontation_records` sumiriam do log (46,8% do job B) e C3 não se aplicaria
a eles. Em dev a extensão falha ao carregar; em produção o `Dockerfile:12` instala `php84-pgsql`, mas
não foi possível confirmar se carrega. Mesmo com COPY, sobram `storeBatch` (222 B/registro) e o N+1 de
C1 (211 B/registro): **~0,6 KB por `import_record`, ~0,9 GB para 1,5 milhão**.

**A2. Dados de clientes em texto no log.** Os INSERTs logados trazem `cpf_cnpj`, `client_supplier`,
`history` etc. de `import_records`. Com 7 dias de retenção, é um volume grande de dado pessoal fora do
banco.

**A3. Consultas de dedup com listas `IN (…)` do lote inteiro** (`select … from "migration_id_mappings"
… in (…)`, 9,1%; `select … from "import_records" … in (…)`, 5,3%). Uma por lote, mas cada uma com
~1.000 ids interpolados (~160–200 KB).

Observação fora do escopo: `migration-source.WARNING: Source sem placeholders keyset` aparece para
`plans`, `layouts`, `companies`, `peoples` a cada job — inofensivo para o volume.


**Medição complementar (2026-11-28, após a decisão do usuário).** No job B, tudo o que **não** é canal
`sql` somou **9.406 bytes**: 48 `migration-orchestrator.INFO` (`starting entity X` e
`entity X done: status=… inserted=… failed=… skipped=…`, `app/Service/MigrationOrchestrator.php:98,111-119`),
1 `migration-orchestrator.ERROR`, 9 `migration-source.WARNING`, 1 `migration-copy.WARNING`. Ou seja, o
resumo por entidade e os erros que o usuário quer manter já existem e custam ~10 KB por job.

Lacuna encontrada: quando a entidade termina com `failed > 0` ou `status=completed_with_errors` **sem**
abortar o job, a mensagem do erro só vai para `errorSummary` → `migration_jobs`
(`MigrationOrchestrator.php:106-109, 153`); no log aparece apenas a linha `info` com `failed=N`, sem o
motivo. O `error` só é logado quando o job aborta (`:124`, `:138`) ou a entidade lança exceção (`:133`).


## Objetivo

**O único objetivo é reduzir o tamanho do log** (decisão do usuário, 2026-11-28). Por padrão o log passa
a ter só erros e o resultado de cada entidade (`inserted`, `failed`, `skipped`); o log de todas as
queries SQL continua existindo, mas só liga com `FULL_LOG_APPLICATION=true` no `.env` (padrão `false`).
O resultado da migração não muda.

## Requisitos

### Funcionais (comportamento que deve ser preservado)

- **RF1 — descartado (2026-11-28).** Era a resolução da FK `rules` por lote (D1); fora do objetivo.
- **RF2 — descartado (2026-11-28).** Idem.
- **RF3.** Os logs do `migration-orchestrator` continuam iguais: `starting entity X`,
  `entity X done: status=… inserted=… failed=… skipped=…` e os `error` existentes
  (`MigrationOrchestrator.php:62, 98, 111-119, 124, 133, 138, 150`). Os `warning` de `migration-copy` e
  `migration-source` também ficam.
- **RF4.** A tarefa de crontab `SeedLayoutsAdminLookupTask` continua com a flag
  `DbQueryExecutedListener::SKIP_LOG_CONTEXT_KEY`: mesmo com `FULL_LOG_APPLICATION=true`, as queries do
  seed de cada minuto não vão para o canal `sql`.
- **RF5.** Entidade que termina com `failed > 0` ou `status` `failed`/`completed_with_errors` **sem
  abortar** gera uma linha `error` com o job, a entidade e a mensagem (`error_message` do resultado ou o
  texto padrão de `MigrationOrchestrator.php:107-108`). Vale com a flag ligada ou desligada.
- **RF6.** Com `FULL_LOG_APPLICATION=true`, o canal `sql` loga exatamente como hoje (toda query, com
  tempo e bindings interpolados).

### Não-funcionais (metas)

Medidas no cenário B (ou migração equivalente de ≥ 500 mil `import_records` em dev), com a flag no
padrão (`false`):

- **RNF1 — descartado (2026-11-28).** Meta de queries por lote (D1).
- **RNF2.** Log gerado por um job de migração completo: **≤ 100 KB**, independente do nº de registros
  (hoje 654 MB no job B; sem o canal `sql`, 9,4 KB medidos).
- **RNF3.** **Zero** linhas do canal `sql` no log (hoje 578.011 no job B).
- **RNF4 — descartado (2026-11-28).** Custo do listener ligado; com a flag ligada o custo de C3 continua
  (uso pontual, para diagnóstico).
- **RNF5.** Tempo da fase `import_records` não piora (referência: 1.307 s para 574.966 registros);
  esperado cair alguns minutos, pela interpolação de C3 que deixa de rodar com a flag desligada.

## Design (direção)

### D1. Resolver FKs de entidades sem cache por lote: descartado (2026-11-28)

Motivo: o objetivo é só o tamanho do log; com o log SQL desligado (D2), as 574.937 consultas de C1
deixam de gerar linhas. O custo de tempo de C1 (287,6 s no job B) fica registrado aqui para uma
eventual spec de performance.

### D2. Log SQL atrás de `FULL_LOG_APPLICATION` no `.env`, padrão `false` (resolve C2, C3, A2, A3 e o efeito de C1 no log; RF3, RF4, RF6, RNF2, RNF3, RNF5)

Revisado em 2026-11-28: o usuário pediu para **não apagar** o listener, e sim controlá-lo pelo `.env`
("full-log-aplication", padrão `false`). O nome da variável segue o padrão do `.env` do repositório
(maiúsculas com `_`; hífen não é válido em nome de variável de ambiente): **`FULL_LOG_APPLICATION`**.

- `app/Listener/DbQueryExecutedListener.php` lê `FULL_LOG_APPLICATION` como booleano (mesma conversão
  de `AbstractLegacySource::envBool`, `app/PullMode/Source/AbstractLegacySource.php:185-196`: `true`,
  `1`, `on`, `yes` ligam; ausente ou inválido → `false`). Lê uma vez (construtor), não a cada evento.
- Desligado: `process()` retorna logo no início, antes de qualquer interpolação. A checagem da flag de
  skip (`:56`) continua igual.
- Ligado: comportamento atual, sem mudança (RF6).
- `.env.example`: adicionar `FULL_LOG_APPLICATION=false` com comentário perto de `LOG_MAX_FILES`
  (`.env.example:72-73`): "true grava toda query SQL no canal `sql` (diagnóstico; gera centenas de MB
  em migrações grandes)".
- Nada muda em `SeedLayoutsAdminLookupTask` nem no seu teste.

Alternativa considerada e não escolhida: `listen()` retornar `[]` com a flag desligada (o evento nem
chegaria ao listener). Fica a critério da implementação se o teste de `listen()` for ajustado; o
requisito é só "desligado → nada no canal `sql`".

### D3. Interpolação linear: descartado (2026-11-28)

Motivo: com a flag no padrão o listener não interpola nada; ligado é uso pontual de diagnóstico.

### D4. COPY nativo em dev: descartado desta spec

Consertar o carregamento de `pgsql.so` no container de dev não muda o tamanho do log depois de D2. Fica
como não-objetivo.

### D5. Logar o motivo quando a entidade termina com falhas sem abortar (RF5)

Em `MigrationOrchestrator::run()` (`:57`; bloco de `MigrationOrchestrator.php:106-109`), quando
`$errorSummary[$entity]` é preenchido e o job **não** aborta, logar
`$this->logger->error("[job {$jobId}] entity {$entity} finished with errors: {$mensagem}")`. Uma linha
por entidade, depois da linha `done`. Quando aborta, mantém só o `error` atual (sem duplicar).

## Não-objetivos

- Corrigir a extensão `pgsql` do container de dev (A1/D4).
- Eliminar o N+1 da FK `rules` (C1/D1) — é performance, não tamanho de log.
- Otimizar o listener quando ligado (C3/D3).
- Mudar retenção/rotação do log (`config/autoload/logger.php`, feito em `e8007a0`).
- Mudar os logs `info`/`warning` existentes além do novo `error` de D5.
- Mexer em `migration_record_logs`/`MigrationAuditService` (push-mode legado, inativo).

## Critérios de aceite

1. **CA1 — descartado (2026-11-28).** Era o teste de 1 query por lote (D1).
2. **CA2 — descartado (2026-11-28).** Era o teste do cache de corrotina (D1).
3. **CA3** (RNF3). `DbQueryExecutedListenerTest`: sem `FULL_LOG_APPLICATION` e com
   `FULL_LOG_APPLICATION=false`, `process()` de um `QueryExecuted` não chama o logger; com valor inválido
   também não.
4. **CA4 — descartado (2026-11-28).** Era o benchmark do listener (D3).
5. **CA5** (RF4, RF6). Com `FULL_LOG_APPLICATION=true`, os testes atuais de `DbQueryExecutedListenerTest`
   (interpolação de bindings posicionais, bindings associativos, skip por `Context`, volta a logar após
   remover a flag) continuam verdes; `SeedLayoutsAdminLookupTaskTest` verde sem alteração.
6. **CA6** (RNF2, RNF3, RNF5). Migração em dev de um contrato com ≥ 500 mil `import_records`, com o
   `.env` sem a variável: o arquivo `runtime/logs/hyperf-AAAA-MM-DD.log` cresce ≤ 100 KB no job, sem
   nenhuma linha `sql.`, com as linhas `starting`/`done` de cada entidade; tempo da fase
   `import_records` ≤ 1.307 s por 574.966 registros (ou proporcional). Números antes/depois em
   `validation.md`.
7. **CA7** (RF5). `MigrationOrchestratorTest`: entidade não crítica que retorna `failed=3` e
   `error_message='x'` gera um `error` com o job, a entidade e `x`, e o job segue; entidade crítica que
   aborta continua gerando só o `error` de abort (um, não dois).
8. **CA8** (RF3). Testes existentes de `MigrationOrchestratorTest` sobre os logs `info` continuam verdes.
9. **CA9** (RF6). Smoke em dev: com `FULL_LOG_APPLICATION=true` e o container reiniciado, uma chamada a
   `GET /api/v1/migration/jobs` grava linhas `sql.INFO` no log; com `false`, não grava.

## Riscos

- **Perda de diagnóstico SQL por padrão.** Com a flag desligada, um INSERT que falha só aparece pela
  mensagem do erro (que já vem da `QueryException`, com o SQL) e pelo `error_message` do job. Para
  investigar, ligar a flag e reiniciar o container. Aceito pelo usuário.
- **Flag ligada em produção** volta a gerar ~1,1 KB por `import_record` (C2) e o custo de CPU de C3.
  O comentário no `.env.example` deve deixar isso claro.
- **Mudança de `.env` exige reiniciar** o servidor e o worker (`conciliador-migrator`,
  `conciliador-migrator-worker`): o listener é instanciado no boot.
- **Testes do listener e `env()`**: os testes precisam definir/limpar a variável (`putenv`) antes de
  instanciar o listener, para não vazar estado entre testes.
- **Validação com volume real** exige um legado grande em dev (o `cont_fisconsult` já está migrado;
  retomar pula tudo pelo dedup). Pode ser preciso limpar os mappings do contrato ou usar outro. Para a
  meta de RNF2/RNF3, um contrato menor já prova o ponto (o log não depende mais do volume).

## Questões em aberto

Respondidas pelo usuário em 2026-11-28:
- "o único objetivo é reduzir o tamanho do log, pode deixar de logar todas as queries, logar só os
  erros e os result (insert: x, skipped: y, …)";
- "não apague, altere a por .env (full-log-aplication = default: false)".

1. **Política do log SQL** → desligado por padrão, ligável por `FULL_LOG_APPLICATION=true` (D2).
2. **Produção / `pgsql`** → irrelevante para o objetivo; com o log SQL desligado o COPY não muda o
   tamanho do log.
3. **Bindings em queries pequenas** → sem mudança: com a flag ligada, loga como hoje.

Sem questões pendentes.

## Arquivos envolvidos

- `app/Listener/DbQueryExecutedListener.php` — ler `FULL_LOG_APPLICATION` e não logar quando desligado (D2)
- `test/Cases/Unit/Listener/DbQueryExecutedListenerTest.php` — casos desligado/ligado (D2)
- `.env.example` — `FULL_LOG_APPLICATION=false` com comentário (D2)
- `app/Service/MigrationOrchestrator.php` — `error` quando a entidade termina com falhas sem abortar (:106-124) (D5)
- `test/Cases/Unit/Service/MigrationOrchestratorTest.php` — cobrir D5
- `docs/ai/overview.md` (variáveis de ambiente), `docs/ai/workflows.md` (:16, "inclusive o SQL do canal
  `sql`") e `docs/ai/architecture.md` (:473-476) — documentar a flag e o que o log contém por padrão
