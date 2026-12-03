<?php

return [
    'stage' => env('ERP_STAGE', 'local'),
    'fiscal_emissor' => env('FISCAL_EMISSOR', 'stub'),
    /** Local/homolog lab: simula AUTORIZADO + MOV. Sempre false em production. */
    'permitir_autorizacao_lab' => env('ERP_STAGE', 'local') !== 'production',
    'a1_exige_cnpj_identico' => (bool) env('A1_EXIGE_CNPJ_IDENTICO', false),
    'a1_alerta_dias' => (int) env('A1_ALERTA_DIAS', 30),
    'brasilapi_base' => env('BRASILAPI_BASE', 'https://brasilapi.com.br/api'),

    /*
    | CEP (endereço NF-e) — padrão trigger/43, lite.
    | ViaCEP é o contrato (logradouro/IBGE). BrasilAPI CEP v1 e OpenCEP só
    | completam campo vazio ou entram se a primária cair. Sem geo/rota.
    */
    'cep' => [
        'timeout_sec' => (float) env('CEP_HTTP_TIMEOUT_SEC', 5),
        'cache_ttl_days' => (int) env('CEP_CACHE_TTL_DAYS', 90),
        'viacep_base' => env('VIACEP_BASE', 'https://viacep.com.br/ws'),
        'brasilapi_base' => env('BRASILAPI_BASE', 'https://brasilapi.com.br/api'),
        'opencep_base' => env('OPENCEP_BASE', 'https://opencep.com/v1'),
    ],

    /** SoD ADR-012: bloqueia pares proibidos (ADMIN bypass). */
    'sod_enforce' => filter_var(env('SOD_ENFORCE', true), FILTER_VALIDATE_BOOLEAN),
    /** Pasta padrão lab para `dfe:importar-xml-pasta` (host path montado no container se houver). */
    'dfe_import_pasta' => env('DFE_IMPORT_PASTA', storage_path('app/dfe-inbox')),

    /*
    | DF-e entrada — BL-008b (padrão 43, lite).
    | local: pasta dfe-inbox · homolog/prod: AN (DFE_DRIVER=sefaz) ou fake (ensaio).
    */
    'dfe' => [
        'driver' => env('DFE_DRIVER', 'sefaz'), // sefaz | fake
        'stages_permitidos' => ['homolog', 'production'],
        'timeout_sec' => (float) env('DFE_HTTP_TIMEOUT_SEC', 45),
        /** Cooldown pós cStat 656 (consumo indevido) — padrão 43. */
        'cooldown_consumo_indevido_min' => max(1, (int) env('DFE_COOLDOWN_656_MIN', 60)),
        'urls' => [
            'homolog' => env(
                'DFE_URL_HOMOLOG',
                'https://hom1.nfe.fazenda.gov.br/NFeDistribuicaoDFe/NFeDistribuicaoDFe.asmx'
            ),
            'production' => env(
                'DFE_URL_PRODUCTION',
                'https://www1.nfe.fazenda.gov.br/NFeDistribuicaoDFe/NFeDistribuicaoDFe.asmx'
            ),
        ],
    ],

    /*
    | Emissão NF-e saída — ADR / BL-020 (padrão 43, lite).
    | local: stub/lab_oficial · homolog/prod: SEFAZ (NFE_DRIVER=sefaz) ou fake (ensaio).
    */
    'nfe' => [
        'driver' => env('NFE_DRIVER', 'sefaz'), // sefaz | fake
        'stages_permitidos' => ['homolog', 'production'],
        'timeout_sec' => (float) env('NFE_HTTP_TIMEOUT_SEC', 60),
        /*
        | Defaults CRT 2/3 quando o SKU não tem alíquota (espelho NF lab 6881 / MG).
        | SKU prevalece. Simples/MEI ignora estes valores (CSOSN + PIS/COFINS NT).
        */
        'tributacao_saida' => [
            'aliquota_icms_interna' => env('NFE_ALIQUOTA_ICMS_INTERNA', '12.0000'),
            'aliquota_icms_interestadual' => env('NFE_ALIQUOTA_ICMS_INTER', '12.0000'),
            'aliquota_pis' => env('NFE_ALIQUOTA_PIS', '1.6500'),
            'aliquota_cofins' => env('NFE_ALIQUOTA_COFINS', '7.6500'),
        ],
        'urls' => [
            'homolog' => [
                'SVRS' => [
                    'autorizacao' => env('NFE_SVRS_AUT_HOMOLOG', 'https://nfe-homologacao.svrs.rs.gov.br/ws/NfeAutorizacao/NFeAutorizacao4.asmx'),
                    'ret_autorizacao' => env('NFE_SVRS_RET_HOMOLOG', 'https://nfe-homologacao.svrs.rs.gov.br/ws/NfeRetAutorizacao/NFeRetAutorizacao4.asmx'),
                    'evento' => env('NFE_SVRS_EVT_HOMOLOG', 'https://nfe-homologacao.svrs.rs.gov.br/ws/recepcaoevento/recepcaoevento4.asmx'),
                ],
                'MG' => [
                    'autorizacao' => env('NFE_MG_AUT_HOMOLOG', 'https://hnfe.fazenda.mg.gov.br/nfe2/services/NFeAutorizacao4'),
                    'ret_autorizacao' => env('NFE_MG_RET_HOMOLOG', 'https://hnfe.fazenda.mg.gov.br/nfe2/services/NFeRetAutorizacao4'),
                    'evento' => env('NFE_MG_EVT_HOMOLOG', 'https://hnfe.fazenda.mg.gov.br/nfe2/services/NFeRecepcaoEvento4'),
                    'consulta' => env('NFE_MG_CONS_HOMOLOG', 'https://hnfe.fazenda.mg.gov.br/nfe2/services/NFeConsultaProtocolo4'),
                ],
                'SP' => [
                    'autorizacao' => env('NFE_SP_AUT_HOMOLOG', 'https://homologacao.nfe.fazenda.sp.gov.br/ws/nfeautorizacao4.asmx'),
                    'ret_autorizacao' => env('NFE_SP_RET_HOMOLOG', 'https://homologacao.nfe.fazenda.sp.gov.br/ws/nferetautorizacao4.asmx'),
                    'evento' => env('NFE_SP_EVT_HOMOLOG', 'https://homologacao.nfe.fazenda.sp.gov.br/ws/nferecepcaoevento4.asmx'),
                ],
                'PR' => [
                    'autorizacao' => env('NFE_PR_AUT_HOMOLOG', 'https://homologacao.nfe.sefa.pr.gov.br/nfe/NFeAutorizacao4'),
                    'ret_autorizacao' => env('NFE_PR_RET_HOMOLOG', 'https://homologacao.nfe.sefa.pr.gov.br/nfe/NFeRetAutorizacao4'),
                    'evento' => env('NFE_PR_EVT_HOMOLOG', 'https://homologacao.nfe.sefa.pr.gov.br/nfe/NFeRecepcaoEvento4'),
                ],
                'RS' => [
                    'autorizacao' => env('NFE_RS_AUT_HOMOLOG', 'https://nfe-homologacao.sefazrs.rs.gov.br/ws/NfeAutorizacao/NFeAutorizacao4.asmx'),
                    'ret_autorizacao' => env('NFE_RS_RET_HOMOLOG', 'https://nfe-homologacao.sefazrs.rs.gov.br/ws/NfeRetAutorizacao/NFeRetAutorizacao4.asmx'),
                    'evento' => env('NFE_RS_EVT_HOMOLOG', 'https://nfe-homologacao.sefazrs.rs.gov.br/ws/recepcaoevento/recepcaoevento4.asmx'),
                ],
            ],
            'production' => [
                'SVRS' => [
                    'autorizacao' => env('NFE_SVRS_AUT_PROD', 'https://nfe.svrs.rs.gov.br/ws/NfeAutorizacao/NFeAutorizacao4.asmx'),
                    'ret_autorizacao' => env('NFE_SVRS_RET_PROD', 'https://nfe.svrs.rs.gov.br/ws/NfeRetAutorizacao/NFeRetAutorizacao4.asmx'),
                    'evento' => env('NFE_SVRS_EVT_PROD', 'https://nfe.svrs.rs.gov.br/ws/recepcaoevento/recepcaoevento4.asmx'),
                ],
                'MG' => [
                    'autorizacao' => env('NFE_MG_AUT_PROD', 'https://nfe.fazenda.mg.gov.br/nfe2/services/NFeAutorizacao4'),
                    'ret_autorizacao' => env('NFE_MG_RET_PROD', 'https://nfe.fazenda.mg.gov.br/nfe2/services/NFeRetAutorizacao4'),
                    'evento' => env('NFE_MG_EVT_PROD', 'https://nfe.fazenda.mg.gov.br/nfe2/services/NFeRecepcaoEvento4'),
                    'consulta' => env('NFE_MG_CONS_PROD', 'https://nfe.fazenda.mg.gov.br/nfe2/services/NFeConsultaProtocolo4'),
                ],
                'SP' => [
                    'autorizacao' => env('NFE_SP_AUT_PROD', 'https://nfe.fazenda.sp.gov.br/ws/nfeautorizacao4.asmx'),
                    'ret_autorizacao' => env('NFE_SP_RET_PROD', 'https://nfe.fazenda.sp.gov.br/ws/nferetautorizacao4.asmx'),
                    'evento' => env('NFE_SP_EVT_PROD', 'https://nfe.fazenda.sp.gov.br/ws/nferecepcaoevento4.asmx'),
                ],
                'PR' => [
                    'autorizacao' => env('NFE_PR_AUT_PROD', 'https://nfe.sefa.pr.gov.br/nfe/NFeAutorizacao4'),
                    'ret_autorizacao' => env('NFE_PR_RET_PROD', 'https://nfe.sefa.pr.gov.br/nfe/NFeRetAutorizacao4'),
                    'evento' => env('NFE_PR_EVT_PROD', 'https://nfe.sefa.pr.gov.br/nfe/NFeRecepcaoEvento4'),
                ],
                'RS' => [
                    'autorizacao' => env('NFE_RS_AUT_PROD', 'https://nfe.sefazrs.rs.gov.br/ws/NfeAutorizacao/NFeAutorizacao4.asmx'),
                    'ret_autorizacao' => env('NFE_RS_RET_PROD', 'https://nfe.sefazrs.rs.gov.br/ws/NfeRetAutorizacao/NFeRetAutorizacao4.asmx'),
                    'evento' => env('NFE_RS_EVT_PROD', 'https://nfe.sefazrs.rs.gov.br/ws/recepcaoevento/recepcaoevento4.asmx'),
                ],
            ],
        ],
    ],
];
