<?php

return [
    'stage' => env('ERP_STAGE', 'local'),
    'fiscal_emissor' => env('FISCAL_EMISSOR', 'stub'),
    /** Local/homolog lab: simula AUTORIZADO + MOV. Sempre false em production. */
    'permitir_autorizacao_lab' => env('ERP_STAGE', 'local') !== 'production',
    // Homolog/prod: fail-closed se env sumir. Local pode relaxar via .env.
    'a1_exige_cnpj_identico' => filter_var(
        env(
            'A1_EXIGE_CNPJ_IDENTICO',
            env('ERP_STAGE', 'local') === 'local' ? false : true
        ),
        FILTER_VALIDATE_BOOLEAN
    ),
    'a1_alerta_dias' => (int) env('A1_ALERTA_DIAS', 30),
    'brasilapi_base' => env('BRASILAPI_BASE', 'https://brasilapi.com.br/api'),
    /** Cache CNPJ BrasilAPI (segundos) — reduz abuso da API free. */
    'cnpj_cache_ttl_sec' => max(60, (int) env('CNPJ_CACHE_TTL_SEC', 86400)),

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
        | Legado. A emissão lê o setup fiscal (ADR-028) e o SKU. Sem fallback silencioso de alíquota.
        | Simples/MEI ignora estes valores (CSOSN + PIS/COFINS NT).
        */
        'tributacao_saida' => [
            'aliquota_icms_interna' => env('NFE_ALIQUOTA_ICMS_INTERNA', '12.0000'),
            'aliquota_icms_interestadual' => env('NFE_ALIQUOTA_ICMS_INTER', '12.0000'),
            'aliquota_pis' => env('NFE_ALIQUOTA_PIS', '1.6500'),
            'aliquota_cofins' => env('NFE_ALIQUOTA_COFINS', '7.6500'),
        ],
        'urls' => [
            'homolog' => [
                // Manifestação do destinatário (cOrgao=91) — Ambiente Nacional.
                'AN' => [
                    'evento' => env('NFE_AN_EVT_HOMOLOG', 'https://hom.nfe.fazenda.gov.br/NFeRecepcaoEvento4/NFeRecepcaoEvento4.asmx'),
                ],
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
                'AN' => [
                    'evento' => env('NFE_AN_EVT_PROD', 'https://www.nfe.fazenda.gov.br/NFeRecepcaoEvento4/NFeRecepcaoEvento4.asmx'),
                ],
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

    /*
    | Checkout público + pré-recebimento Inter (ADR-018 / BL-032…034).
    | public_base_url = subdomínio tunnel (ex. https://sandliterp.triggerti.com).
    */
    'checkout' => [
        'public_base_url' => env('CHECKOUT_PUBLIC_BASE_URL', env('FRONTEND_URL', env('APP_URL'))),
        'require_pagamento' => filter_var(env('CHECKOUT_REQUIRE_PAGAMENTO', true), FILTER_VALIDATE_BOOLEAN),
        'token_ttl_hours' => (int) env('CHECKOUT_TOKEN_TTL_HOURS', 72),
    ],

    /*
    | Cobrança Inter Bolepix — ADR-018.
    | fake = lab · sandbox/production = OAuth + mTLS (cert/key no .env).
    */
    'cobranca' => [
        'driver' => env('INTER_COBRANCA_DRIVER', 'fake'), // fake | sandbox | production
        'client_id' => env('INTER_CLIENT_ID', ''),
        'client_secret' => env('INTER_CLIENT_SECRET', ''),
        'cert_path' => env('INTER_CERT_PATH', ''),
        'key_path' => env('INTER_KEY_PATH', ''),
        'conta_corrente' => env('INTER_CONTA_CORRENTE', ''),
        'webhook_secret' => env('INTER_WEBHOOK_SECRET', ''),
        'timeout_sec' => (float) env('INTER_HTTP_TIMEOUT_SEC', 30),
        // URLs alinhadas ao FLEXOERP/43 (sandbox oficial Inter).
        'token_url' => env(
            'INTER_TOKEN_URL',
            env('INTER_COBRANCA_DRIVER', 'fake') === 'production'
                ? 'https://cdpj.partners.bancointer.com.br/oauth/v2/token'
                : 'https://cdpj-sandbox.partners.bancointer.com.br/oauth/v2/token'
        ),
        'base_url' => env(
            'INTER_BASE_URL',
            env('INTER_COBRANCA_DRIVER', 'fake') === 'production'
                ? 'https://cdpj.partners.bancointer.com.br'
                : 'https://cdpj-sandbox.partners.bancointer.com.br'
        ),
    ],

    /*
    | Frete terceiros — ADR-017 / BL-028…031 (SuperFrete).
    | fake = lab/testes sem rede · sandbox/production = HTTP real.
    | Token só via .env (nunca no front).
    */
    'frete' => [
        'driver' => env('SUPERFRETE_DRIVER', 'sandbox'), // fake | sandbox | production
        'token' => env('SUPERFRETE_TOKEN', ''),
        'base_url' => env(
            'SUPERFRETE_BASE_URL',
            env('SUPERFRETE_DRIVER', 'sandbox') === 'production'
                ? 'https://api.superfrete.com'
                : 'https://sandbox.superfrete.com'
        ),
        // Formato docs: Aplicacao (email@dominio.com)
        'user_agent' => env('SUPERFRETE_USER_AGENT', 'LITERP (ops@literp.local)'),
        'platform' => env('SUPERFRETE_PLATFORM', 'LITERP'),
        // cart/calculator no sandbox costuma passar de 30s.
        'timeout_sec' => (float) env('SUPERFRETE_HTTP_TIMEOUT_SEC', 90),
        // Após checkout, sandbox/production pode demorar ~1–2 min para liberar o PDF.
        'pdf_wait_sec' => (float) env('SUPERFRETE_PDF_WAIT_SEC', 130),
        'pdf_poll_sec' => (int) env('SUPERFRETE_PDF_POLL_SEC', 8),
        // SuperFrete Correios: valor segurado mínimo (erro "abaixo do limite mínimo de R$ 27,00").
        'insurance_min' => (float) env('SUPERFRETE_INSURANCE_MIN', 27),
        // Lab/fake: slots livres no teto de etiquetas aguardando postagem (GET /user).
        'fake_shipments_available' => (int) env('SUPERFRETE_FAKE_SHIPMENTS_AVAILABLE', 50),
        // Catálogo API: 1 PAC · 2 SEDEX · 17 Mini · 3 Jadlog · 31 Loggi · 33 J&T (ADR-017).
        'services' => env('SUPERFRETE_SERVICES', '1,2,17,3,31,33'),
        /**
         * Preço comercial na cotação (default OFF).
         * Ativo: ceil(API) + acréscimo → snapshot/total/NF. Etiqueta SuperFrete = preço API.
         */
        'preco_comercial' => [
            'ativo' => filter_var(env('SUPERFRETE_PRECO_COMERCIAL_ATIVO', false), FILTER_VALIDATE_BOOLEAN),
            'acrescimo' => (float) env('SUPERFRETE_PRECO_COMERCIAL_ACRESCIMO', 10),
        ],
        /** Cubagem estimada do rolo (cotação). */
        'rolo' => [
            'height' => (float) env('FRETE_ROLO_ALTURA_CM', 15),
            'width' => (float) env('FRETE_ROLO_LARGURA_CM', 15),
            'length' => (float) env('FRETE_ROLO_COMPRIMENTO_CM', 15),
            'weight' => (float) env('FRETE_ROLO_PESO_KG', 1),
        ],
    ],

    /*
    | Sessão de acesso (ADR-020) — cookie Sanctum SPA + claim em users.
    | Idle autoritativo no claim (sessao_visto_em); SESSION_LIFETIME deve ser ≥ idle.
    |
    | MFA obrigatório (ADR-019 fase 2 / BL-044):
    | - local/homolog: default false (lab/seed intactos)
    | - production: default true (fail-closed; sobrescreva com AUTH_MFA_REQUIRED=false se break-glass)
    | Sem sessão Sanctum plena até challenge TOTP ou enrollment confirmado.
    */
    'auth' => [
        'idle_minutes' => max(1, (int) env('AUTH_IDLE_MINUTES', 30)),
        'max_usuarios_simultaneos' => max(1, (int) env('AUTH_MAX_USUARIOS_SIMULTANEOS', 1)),
        'mfa_required' => filter_var(
            env(
                'AUTH_MFA_REQUIRED',
                env('ERP_STAGE', 'local') === 'production' ? true : false
            ),
            FILTER_VALIDATE_BOOLEAN
        ),
    ],

    /*
    | E-mail transacional da instalação (ADR-022 / BL-046).
    | Motor = MAIL_* (.env / Compose). From = MAIL_FROM_*. Reply-To = empresas.email.
    | Lab: MAIL_MAILER=log. Gmail: smtp.gmail.com:587 + App Password.
    | Disparos de negócio entram em BLs futuras (flags por caso). Sem SMTP na UI.
    */
    'mail' => [
        'provider_hint' => 'gmail_smtp',
        'reply_to_source' => 'empresas.email',
    ],

    /*
    | Licença / mensalidade da instalação (ADR-021 / BL-045) — TRIGGER ← LITERP.
    | Isolado do checkout de vendas (ADR-018). Lab: enforce false.
    */
    'licenca' => [
        'enforce' => filter_var(
            env(
                'AUTH_LICENCA_ENFORCE',
                env('ERP_STAGE', 'local') === 'production' ? true : false
            ),
            FILTER_VALIDATE_BOOLEAN
        ),
        'alerta_dias' => max(1, (int) env('LICENCA_ALERTA_DIAS', 7)),
        'cobranca_driver' => env('LICENCA_COBRANCA_DRIVER', 'fake'), // fake|sandbox|production
        'mensalidade_default' => env('LICENCA_MENSALIDADE', '200.00'),
        'implantacao_default' => env('LICENCA_IMPLANTACAO', '500.00'),
        /*
         | Prazo para lançar verbas (nuvem / customização / sustentação) antes do
         | fechamento do ciclo. Soft: aviso na UI; itens ainda entram até emitir.
         */
        'verba_cutoff_dias' => max(0, (int) env('LICENCA_VERBA_CUTOFF_DIAS', 3)),
        /*
         | Beneficiário final TRIGGER no Bolepix (Inter). Público — melhora EMV/PDF.
         | Nome fantasia ≤25 chars encaixa no campo 59 do Pix.
         */
        'beneficiario' => [
            'cnpj' => env('LICENCA_BENEFICIARIO_CNPJ', '53369941000163'),
            'razao_social' => env('LICENCA_BENEFICIARIO_RAZAO', 'TRIGGER DESENVOLVIMENTO PROFISSIONAL LTDA'),
            'nome_fantasia' => env('LICENCA_BENEFICIARIO_FANTASIA', 'TRIGGER DATA INTELLIGENCE'),
            'logradouro' => env('LICENCA_BENEFICIARIO_LOGRADOURO', 'ARAGUARI'),
            'numero' => env('LICENCA_BENEFICIARIO_NUMERO', '2815'),
            'complemento' => env('LICENCA_BENEFICIARIO_COMPLEMENTO', 'APT 304'),
            'bairro' => env('LICENCA_BENEFICIARIO_BAIRRO', 'DANIEL FONSECA'),
            'cidade' => env('LICENCA_BENEFICIARIO_CIDADE', 'Uberlandia'),
            'uf' => env('LICENCA_BENEFICIARIO_UF', 'MG'),
            'cep' => env('LICENCA_BENEFICIARIO_CEP', '38400313'),
        ],
    ],
];
