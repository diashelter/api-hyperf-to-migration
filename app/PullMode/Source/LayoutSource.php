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

use App\Service\LookupCacheService;
use Hyperf\Di\Annotation\Inject;

/**
 * Source legada → `layouts`. Lê só os layouts mestres (sem `fk_layout_mestre`)
 * que têm empresa vinculada ou layout replicado.
 *
 * Os replicados ficam no `ReplicatedLayoutSource`, que roda depois deste e
 * resolve o `reference_layout`.
 */
class LayoutSource extends AbstractLegacySource
{
    
    #[Inject]
    protected LookupCacheService $lookupCacheService;
    
    public function entity(): string
    {
        return 'layouts';
    }

    public function targetTable(): string
    {
        return 'layouts';
    }

    public function fkMap(): array
    {
        return [
            'legacy_contract_id' => 'contracts',
        ];
    }

     public function transformRow(array $row, string $_contractId): array
    {

        if (isset($row['code']) && ($row['code'] < 1000 || $row['code'] > 5000)) {
            $row['layouts_admin_id'] = $this->lookupCacheService->resolve('layouts_admin', $row['code']);
        }

        if (isset($row['day_to_add_when_import']) && $row['day_to_add_when_import'] > 999) {
            $row['day_to_add_when_import'] = 999;
        }
        return $row;
    }

    public function sql(): string
    {
        $columns = <<<'SQL'
            SELECT DISTINCT
                layout.pk                                                              AS code,
                layout.pk                                                              AS legacy_id,
                layout.nome                                                            AS name,
                CASE layout.setor WHEN 'C' THEN 'Contábil' ELSE 'Fiscal' END           AS sector,
                COALESCE(NULLIF(layout.formato, ''), 'PDF')                            AS format,
                COALESCE(INITCAP(layout.tipomovimento), 'Ambos')                       AS movement_type,
                COALESCE(layout.linha, 1)                                              AS start_row,

                layout.numdocumento                                                    AS num_doc_column,
                layout.parcela                                                         AS parcel_separator,
                layout."data"                                                          AS date_column,
                layout.historico                                                       AS history_column,
                layout.historicocontinua                                               AS history_2_lines_column,
                layout.fornecedor                                                      AS client_supplier_column,
                layout.cpfcnpj_forn                                                    AS cpf_cnpj_column,
                layout.dc                                                              AS debit_credit_column,
                layout.datavencimento                                                  AS due_date_column,
                layout.banco                                                           AS bank_column,
                layout.participante                                                    AS third_party_participant_column,
                layout.infadicional                                                    AS additional_information_column,
                LEFT(layout.infadicional2::text, 10)                                   AS complement_column,
                layout.contadeb                                                        AS debit_account_column,
                layout.contacred                                                       AS credit_account_column,
                layout.filial                                                          AS filial_column,
                layout.infadicional3                                                   AS additional_information_3_column,
                layout.ignorar                                                         AS ignore_history,
                layout.obs                                                             AS comments,

                layout.valor                                                           AS credit_value_column,
                layout.valor_debito                                                    AS debit_value_column,
                layout.juros                                                           AS interest_column,
                layout.multa                                                           AS fine_column,
                layout.desconto                                                        AS discounts_column,
                layout.valordevolucao                                                  AS refund_values_column,
                layout.valoroutros                                                     AS other_values_column,

                CASE layout.dataanterior           WHEN 1 THEN TRUE ELSE FALSE END     AS consider_previous_date,
                CASE layout.fornecedoranterior     WHEN 1 THEN TRUE ELSE FALSE END     AS consider_previous_client_supplier,
                CASE layout.inforadicionalanterior WHEN 1 THEN TRUE ELSE FALSE END     AS consider_previous_adicional_information,
                CASE layout.historicoanterior      WHEN 1 THEN TRUE ELSE FALSE END     AS consider_previous_history,
                CASE layout.filialanterior         WHEN 1 THEN TRUE ELSE FALSE END     AS consider_previous_filial,
                CASE layout.bancoanterior          WHEN 1 THEN TRUE ELSE FALSE END     AS consider_previous_bank,
                CASE layout.historicosomenteprimeiralinha WHEN 1 THEN TRUE ELSE FALSE END AS consider_history_only_fline,

                FALSE     AS is_default_layout,
                FALSE                                                                  AS is_layout_master,
                layout.fk_layout_mestre                                                AS reference_layout,

                CASE layout.possui_cd_cc     WHEN 1 THEN TRUE ELSE FALSE END           AS has_d_c_account,
                CASE layout.cpfcnpj_to_part  WHEN 1 THEN TRUE ELSE FALSE END           AS copy_third_party_participant_doc,
                CASE layout.solicitarmes     WHEN 1 THEN TRUE ELSE FALSE END           AS request_month,
                CASE layout.solicitarano     WHEN 1 THEN TRUE ELSE FALSE END           AS request_year,
                CASE layout.solicitar_serie  WHEN 1 THEN TRUE ELSE FALSE END           AS request_serie,
                CASE layout.solicitar_especie WHEN 1 THEN TRUE ELSE FALSE END          AS request_especie,
                CURRENT_DATABASE()                                                     AS legacy_contract_id,

                CASE layout.agruparcd                    WHEN 1 THEN TRUE ELSE FALSE END AS consider_dc_for_accounting_rules,
                CASE layout.agrupahistorico              WHEN 1 THEN TRUE ELSE FALSE END AS consider_history_for_accounting_rules,
                CASE layout.agruparcpfcnpj               WHEN 1 THEN TRUE ELSE FALSE END AS consider_participant_doc_for_accounting_rules,
                CASE layout.agruparfornecedorconciliacao WHEN 1 THEN TRUE ELSE FALSE END AS consider_participant_for_accounting_rules,
                CASE layout.agruparbanco                 WHEN 1 THEN TRUE ELSE FALSE END AS consider_bank_for_accounting_rules,
                CASE layout.agruparfilial                WHEN 1 THEN TRUE ELSE FALSE END AS consider_filial_for_accounting_rules,
                CASE layout.agruparinfadicional          WHEN 1 THEN TRUE ELSE FALSE END AS consider_additional_info_for_accounting_rules,
                FALSE                                                           AS consider_additional_info_2_for_accounting_rules,
                CASE layout.agruparinfadicional3         WHEN 1 THEN TRUE ELSE FALSE END AS consider_additional_info_3_for_accounting_rules,
                FALSE                                                           AS consider_rule_extra_for_accounting_rules,

                CASE layout.numdocnohistorico      WHEN 1 THEN TRUE ELSE FALSE END     AS include_document_number_in_history_when_export,
                CASE layout.historicoremoverquebra WHEN 1 THEN TRUE ELSE FALSE END     AS remove_line_break_in_history_when_export,
                CASE layout.mantervalor            WHEN 1 THEN TRUE ELSE FALSE END     AS keep_original_values_when_import,
                layout.parcela_padrao                                                  AS parcel_separator_when_import,
                CASE WHEN layout.diaadd BETWEEN 0 AND 999 THEN layout.diaadd::text ELSE NULL END AS day_to_add_when_import,

                CASE layout.alterar_numerodocumento WHEN 1 THEN TRUE ELSE FALSE END    AS show_document_number,
                CASE layout.mostrarparcela         WHEN 1 THEN TRUE ELSE FALSE END     AS show_parcel,
                CASE layout.naoexibir              WHEN 1 THEN TRUE ELSE FALSE END     AS hide_in_list,
                CASE layout.mostrarfornecedor      WHEN 1 THEN TRUE ELSE FALSE END     AS show_participant,
                CASE layout.mostrarbanco           WHEN 1 THEN TRUE ELSE FALSE END     AS show_bank,
                CASE layout.editargrid             WHEN 1 THEN TRUE ELSE FALSE END     AS enable_edit_in_grid,
                CASE layout.mostrarfilial          WHEN 1 THEN TRUE ELSE FALSE END     AS show_filial,
                CASE layout.mostrar_compl          WHEN 1 THEN TRUE ELSE FALSE END     AS show_complement,
                CASE layout.mostrar_infoadd        WHEN 1 THEN TRUE ELSE FALSE END     AS show_additional_info_1,
                FALSE                                                           AS show_additional_info_2,
                CASE layout.mostrar_infoadd3       WHEN 1 THEN TRUE ELSE FALSE END     AS show_additional_info_3,
                CASE layout.alterar_numerodocumento WHEN 1 THEN TRUE ELSE FALSE END    AS change_document_number,
                CASE layout.invertersinal          WHEN 1 THEN TRUE ELSE FALSE END     AS invert_sign,
                CASE layout.imp_lnc_bloqueado      WHEN 1 THEN TRUE ELSE FALSE END     AS import_blocked_entries,
                CASE layout.extrato                WHEN 1 THEN TRUE ELSE FALSE END     AS bank_statement,
                CASE layout.parcela_padrao         WHEN 1 THEN TRUE ELSE FALSE END     AS bring_1_as_default_parcel,
                COALESCE(layout.confronto_banco, FALSE)                                AS confront_consider_banks,

                NULL                                                            AS layouts_admin_id,
                NULL                                                            AS tariff_column,
                NULL                                                            AS addition_column,
                FALSE                                                           AS request_password,
                FALSE                                                           AS request_input,
                FALSE                                                           AS request_input_title,
                FALSE                                                           AS participant_marking_enabled,

                NULL                                                            AS pis_column,
                NULL                                                            AS cofins_column,
                NULL                                                            AS csll_column,
                NULL                                                            AS irrf_column,
                NULL                                                            AS pis_cosirf_column,
                NULL                                                            AS cofins_cosirf_column,
                NULL                                                            AS csll_cosirf_column,
                NULL                                                            AS irpj_cosirf_column,
                NULL                                                            AS irrfp_column
        SQL;

        return $columns . "\n" . $this->fromClause() . "\nORDER BY layout.pk";
    }

    public function countSql(): ?string
    {
        return "SELECT COUNT(DISTINCT layout.pk) AS count\n" . $this->fromClause();
    }

    public function validationRules(): array
    {
        return [
            'name' => 'required|string|max:255',
            'format' => 'required|string',
            'sector' => 'nullable|in:Contábil,Fiscal',
            'movement_type' => 'required|in:Ambos,Pagar,Receber',
            'start_row' => 'required|integer|min:1',
        ];
    }

    /**
     * FROM/JOIN/WHERE compartilhado por `sql()`, `countSql()` e pelas regras do
     * `LegacyDuplicateValidationService`. Os JOINs repetem o layout por empresa e por
     * filho: quem usa precisa do DISTINCT.
     */
    public function fromClause(): string
    {
        return <<<'SQL'
            FROM public.layout
            LEFT JOIN layout_empresa ON layout.pk = layout_empresa.fk_layoutimp
            LEFT JOIN layout layout_filho ON layout.pk = layout_filho.fk_layout_mestre
            WHERE layout.visivel = 1
              AND layout.tipo = 'IMP'
              and layout.fk_layout_mestre is null
              AND (layout_empresa.pk is not null or layout_filho.pk is not null)
        SQL;
    }
}
