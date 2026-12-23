<?php

namespace App\Support;

use App\Models\Orcamento;
use App\Models\PedidoItem;
use App\Support\FacaPosicao;
use App\Support\SaidaEtiqueta;
use Illuminate\Support\Facades\Validator as ValidatorFacade;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class OrcamentoValidationRules
{
    /**
     * Regras de cálculo/criação. Aceita payload explícito (ex.: duplicar)
     * para não depender do request HTTP.
     *
     * @param  array<string, mixed>|null  $raw
     * @return array<string, mixed>
     */
    public static function calcularRules(?array $raw = null): array
    {
        $raw ??= request()->all();
        if (isset($raw['itens']) && is_array($raw['itens'])) {
            return self::multiItemRules($raw);
        }

        $tipo = TipoOperacaoSaida::fromInput($raw['tipo_operacao'] ?? $raw['necessidade'] ?? null);
        if ($tipo === TipoOperacaoSaida::CESSAO_BEM) {
            return [
                'tipo_operacao' => ['required', 'string'],
                'parceiro_id' => ['nullable', 'integer'],
            ];
        }
        if ($tipo === TipoOperacaoSaida::SERVICO) {
            return self::servicoRules();
        }
        if (PedidoItem::isRevenda($raw['necessidade'] ?? null)) {
            return self::revendaRules();
        }

        return self::industrializacaoRules();
    }

    /**
     * Mesmo contrato do POST /orcamentos e /calcular — usado também no duplicar.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function validateCalculo(array $data): array
    {
        $validator = ValidatorFacade::make($data, self::calcularRules($data));
        $validator->after(static fn (Validator $v) => self::after($v));

        return $validator->validate();
    }

    /**
     * Payload multi-item: cabeçalho na raiz + jobs em itens[].
     *
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private static function multiItemRules(array $raw): array
    {
        $tipo = TipoOperacaoSaida::fromInput($raw['tipo_operacao'] ?? $raw['necessidade']);
        if ($tipo === TipoOperacaoSaida::CESSAO_BEM) {
            return [
                'tipo_operacao' => ['required', 'string'],
                'parceiro_id' => ['nullable', 'integer'],
                'itens' => ['prohibited'],
            ];
        }

        if ($tipo === TipoOperacaoSaida::SERVICO) {
            return array_merge(self::comuns(), [
                'tipo_operacao' => ['required', 'string', Rule::in([TipoOperacaoSaida::SERVICO])],
                'itens' => ['required', 'array', 'min:1', 'max:20'],
                'itens.*.rotulo' => ['nullable', 'string', 'max:120'],
            ], self::prefixRules('itens.*.', self::servicoJobRules()));
        }

        $base = array_merge(self::comuns(), [
            'tipo_operacao' => ['nullable', 'string', Rule::in([TipoOperacaoSaida::INDUSTRIALIZACAO])],
            'itens' => ['required', 'array', 'min:1', 'max:20'],
            'itens.*.rotulo' => ['nullable', 'string', 'max:120'],
            'itens.*.necessidade' => ['nullable', 'string', Rule::in(['PRODUCAO', 'REVENDA'])],
        ]);

        foreach (array_values($raw['itens']) as $i => $row) {
            if (! is_array($row)) {
                continue;
            }
            $jobRules = PedidoItem::isRevenda($row['necessidade'] ?? null)
                ? self::revendaJobRules()
                : self::industrializacaoJobRules();
            $base = array_merge($base, self::prefixRules('itens.'.$i.'.', $jobRules));
        }

        return $base;
    }

    /**
     * @param  array<string, mixed>  $rules
     * @return array<string, mixed>
     */
    private static function prefixRules(string $prefix, array $rules): array
    {
        $out = [];
        foreach ($rules as $key => $rule) {
            $out[$prefix.$key] = $rule;
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public static function industrializacaoRules(): array
    {
        return array_merge(self::comuns(), self::industrializacaoJobRules(), [
            'tipo_operacao' => ['nullable', 'string', Rule::in([TipoOperacaoSaida::INDUSTRIALIZACAO])],
            // Snapshot comercial → PED (PedidoService::resolverNecessidade). Default PRODUCAO.
            'necessidade' => ['nullable', 'string', Rule::in(['PRODUCAO', 'SERVICO', 'REVENDA'])],
        ]);
    }

    /**
     * Campos de job (posição) — industrialização.
     *
     * @return array<string, mixed>
     */
    public static function industrializacaoJobRules(): array
    {
        return [
            'medida' => ['required', 'string', 'max:64'],
            'largura_cm' => ['required', 'numeric', 'gt:0'],
            'puxada_cm' => ['required', 'numeric', 'gt:0'],
            'cores' => [
                'required',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (OrcamentoCores::chave($value) === null) {
                        $fail('Cores inválidas. Use 0 (lisa), 1–8 ou 4V.');
                    }
                },
            ],
            'papel' => ['required', 'string', 'max:180'],
            'papel_tarifa' => ['nullable', 'string', 'max:120'],
            'papel_produto_id' => ['nullable', 'integer', 'min:1'],
            'papel_produto_codigo' => ['nullable', 'string', 'max:40'],
            'acabamento' => ['required', 'string', 'max:180'],
            'acabamento_tarifa' => ['nullable', 'string', 'max:120'],
            'acabamento_tarifa_composta' => ['nullable', 'boolean'],
            'acabamento_complemento' => ['nullable', 'string', Rule::in(AcabamentoComplemento::TODOS)],
            'acabamento_produto_id' => ['nullable', 'integer', 'min:1'],
            'acabamento_produto_codigo' => ['nullable', 'string', 'max:40'],
            'modelos' => ['required', 'integer', 'min:1'],
            // Composição operacional (nome + % qty + valor_arte). Motor usa só `modelos`.
            // Ausente → equal-split no service; presente → validado em ModelosComposicao.
            'modelos_composicao' => ['sometimes', 'nullable', 'array'],
            'modelos_composicao.*.ordem' => ['nullable', 'integer', 'min:1'],
            'modelos_composicao.*.nome' => ['nullable', 'string', 'max:120'],
            'modelos_composicao.*.percentual' => ['nullable', 'numeric', 'gt:0', 'lte:100'],
            'modelos_composicao.*.valor_arte' => ['nullable', 'numeric', 'min:0'],
            'modelos_composicao.*.arte_url' => ArteModeloUrl::validationRule(),
            'modelos_composicao.*.tintas' => ['sometimes', 'nullable'],
            'modelos_composicao.*.tintas.*' => ['nullable', 'string', 'max:40'],
            'modelos_composicao.*.natureza' => [
                'sometimes',
                'nullable',
                'string',
                'in:NOVO,REPETICAO,REPETICAO_ALTERADA',
            ],
            'modelos_composicao_quantidades' => ['sometimes', 'nullable', 'array'],
            'modelos_composicao_quantidades.*' => ['nullable', 'array'],
            'modelos_composicao_quantidades.*.*' => ['nullable', 'integer', 'min:0'],
            'colunas' => ['required', 'integer', 'min:1'],
            'etiq_por_rolo' => ['required', 'integer', 'min:1'],
            'tubete' => ['required', 'string', 'max:32'],
            'tubete_rotulo' => ['nullable', 'string', 'max:180'],
            'tubete_produto_id' => ['nullable', 'integer', 'min:1'],
            'tubete_produto_codigo' => ['nullable', 'string', 'max:40'],
            // Medida nomeada no pedido. Vazio = padrão do tubete. Não entra em R1–R20.
            'caixa_medida' => ['nullable', 'string', 'max:40'],
            'z' => ['nullable', 'numeric', 'min:0'],
            'maquina' => ['required', 'string', 'max:64'],
            'maquina_roda_servico' => ['nullable', 'string', 'max:64'],
            'imposto_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            // Pad comercial R$ pós-motor — ADR_ORC_GORDURA_COMERCIAL (interno; fora do DTO público).
            'valor_gordura' => ['nullable', 'numeric', 'min:0'],
            'valor_reducao' => ['nullable', 'numeric', 'min:0'],
            'matriz' => ['nullable', 'string', Rule::in(['SIM', 'NAO', 'S', 'N', 'YES', 'TRUE', '1', '0'])],
            'coluna_rebobinacao' => ['nullable', 'integer', 'min:1'],
            // Sentido de saída na bobina — ADR_ORC_SAIDA_ETIQUETA (fora do motor).
            'saida_etiqueta' => SaidaEtiqueta::validationRule(),
            'tipo_troca_produto' => ['nullable', 'string', 'max:64'],
            'rpm' => ['nullable', 'numeric', 'gt:0'],
            'faixas' => ['required', 'array', 'min:1'],
            'faixas.*.quantidade' => ['required', 'integer', 'min:1'],
            'faixas.*.comissao_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'overrides' => ['nullable', 'array'],
            'overrides.papel' => ['nullable', 'array'],
            'overrides.papel.*' => ['nullable', 'numeric', 'min:0'],
            'overrides.tinta_acima_m2' => ['nullable', 'numeric', 'min:0'],
            'overrides.tinta_faixa_m2' => ['nullable', 'numeric', 'min:0'],
            'overrides.tinta_valor_ate_30_por_cor' => ['nullable', 'numeric', 'min:0'],
            'overrides.preco_caixa' => ['nullable', 'numeric', 'min:0'],
            'overrides.matriz_cm2' => ['nullable', 'numeric', 'min:0'],
            'overrides.setup_horas' => ['nullable', 'numeric', 'min:0'],
            'overrides.limite_metragem_bobina' => ['nullable', 'numeric', 'min:0'],
            'overrides.minutos_troca_bobina' => ['nullable', 'numeric', 'min:0'],
            'overrides.ceiling_etiqueta' => ['nullable', 'numeric', 'min:0'],
            'overrides.acabamentos' => ['nullable', 'array'],
            'overrides.acabamentos.*' => ['nullable', 'numeric', 'min:0'],
            'overrides.tubete' => ['nullable', 'array'],
            'overrides.tubete.*' => ['nullable', 'numeric', 'min:0'],
            'overrides.hora_parada_h' => ['nullable', 'array'],
            'overrides.hora_parada_h.*' => ['nullable', 'numeric', 'min:0'],
            'overrides.hora_maquina' => ['nullable', 'array'],
            'overrides.hora_maquina.*' => ['nullable', 'array'],
            'overrides.hora_maquina.*.*' => ['nullable', 'numeric', 'min:0'],
            // Etiqueta: 0..1 na escrita nova (teto no service). max:20 = teto duro de legado.
            'facas' => ['sometimes', 'nullable', 'array', 'max:20'],
            'facas.*.ordem' => ['nullable', 'integer', 'min:1'],
            'facas.*.principal' => ['nullable', 'boolean'],
            'facas.*.mapa_faca_id' => ['nullable', 'integer', 'min:1'],
            'facas.*.n_facas' => ['nullable', 'integer'],
            'facas.*.label' => ['nullable', 'string', 'max:120'],
            'facas.*.medida' => ['nullable', 'string', 'max:64'],
            'facas.*.formato' => ['nullable', 'string', 'max:64'],
            'facas.*.puxada_cm' => ['nullable', 'numeric', 'gt:0'],
            'facas.*.largura_cm' => ['nullable', 'numeric', 'gt:0'],
            'facas.*.z' => ['nullable', 'numeric', 'min:0'],
            'facas.*.maquina' => ['nullable', 'string', 'max:64'],
            'facas.*.colunas_mapa' => ['nullable', 'string', 'max:64'],
            'facas.*.posicao' => FacaPosicao::validationRule(),
            'facas.*.contorno_svg' => ['nullable', 'string', 'max:32768'],
            'facas.*.diametro_cm' => ['nullable', 'numeric', 'gt:0'],
            'facas.*.tamanho_raw' => ['nullable', 'string', 'max:64'],
            'facas.*.tamanho_tipo' => ['nullable', 'string', 'max:32'],
            'facas.*.faca_nova' => ['nullable', 'boolean'],
            'facas.*.valor_faca' => ['nullable', 'numeric', 'min:0'],
            'facas.*.prazo_faca_dias' => ['nullable', 'integer', 'min:0', 'max:365'],
            'faca_nova' => ['sometimes', 'boolean'],
            'formato_faca' => ['nullable', 'string', 'max:64'],
            'valor_faca_nova' => ['nullable', 'numeric', 'min:0'],
            'prazo_faca_dias' => ['nullable', 'integer', 'min:0', 'max:365'],
            'faca_colunas_mapa' => ['nullable', 'string', 'max:64'],
            'faca_posicao' => FacaPosicao::validationRule(),
            'faca_contorno_svg' => ['nullable', 'string', 'max:32768'],
            'faca_diametro_cm' => ['nullable', 'numeric', 'gt:0'],
            'faca_tamanho_raw' => ['nullable', 'string', 'max:64'],
            'faca_tamanho_tipo' => ['nullable', 'string', 'max:32'],
        ];
    }

    /**
     * Prestação de serviço — sem BOM de etiqueta (ADR_OPERACOES_SAIDA).
     *
     * @return array<string, mixed>
     */
    public static function servicoRules(): array
    {
        return array_merge(self::comuns(), self::servicoJobRules(), [
            'tipo_operacao' => ['required', 'string', Rule::in([TipoOperacaoSaida::SERVICO])],
        ]);
    }

    /**
     * Campos de job (posição) — prestação de serviço.
     *
     * @return array<string, mixed>
     */
    public static function servicoJobRules(): array
    {
        return [
            'tipo_servico' => ['required', 'string', Rule::in(CatalogoServicoSaida::TIPOS)],
            'descricao_servico' => ['required', 'string', 'min:3', 'max:2000'],
            'material_cliente' => ['sometimes', 'boolean'],
            'unidade' => ['nullable', 'string', 'max:8'],
            'horas_maquina' => ['nullable', 'numeric', 'min:0', 'max:10000'],
            'maquina' => ['nullable', 'string', 'max:64'],
            'cessao_bem_id' => ['nullable', 'integer'],
            'faixas' => ['required', 'array', 'min:1'],
            'faixas.*.quantidade' => ['required', 'numeric', 'gt:0'],
            'faixas.*.valor_unitario' => ['required', 'numeric', 'gt:0'],
            'faixas.*.comissao_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'valor_gordura' => ['nullable', 'numeric', 'min:0'],
            'valor_reducao' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /**
     * Revenda — SKU REV, preço comercial, fora do motor (ADR_ORC_ITEM_REVENDA).
     *
     * @return array<string, mixed>
     */
    public static function revendaRules(): array
    {
        return array_merge(self::comuns(), self::revendaJobRules(), [
            'tipo_operacao' => ['nullable', 'string', Rule::in([TipoOperacaoSaida::INDUSTRIALIZACAO])],
            'necessidade' => ['required', 'string', Rule::in([PedidoItem::NEC_REVENDA])],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function revendaJobRules(): array
    {
        return [
            'produto_id' => ['required', 'integer', 'min:1'],
            'descricao_comercial' => ['nullable', 'string', 'max:255'],
            'unidade' => ['nullable', 'string', 'max:8'],
            'faixas' => ['required', 'array', 'min:1'],
            'faixas.*.quantidade' => ['required', 'numeric', 'gt:0'],
            'faixas.*.valor_unitario' => ['required', 'numeric', 'gt:0'],
            'faixas.*.comissao_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'valor_gordura' => ['nullable', 'numeric', 'min:0'],
            'valor_reducao' => ['nullable', 'numeric', 'min:0'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function listRules(): array
    {
        return [
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', Rule::in(Orcamento::STATUSES)],
            'parceiro_id' => ['nullable', 'integer'],
            'vendedor_parceiro_id' => ['nullable', 'integer'],
            ...ListPeriodo::rules(),
        ];
    }

    public static function after(Validator $validator): void
    {
        $tipo = TipoOperacaoSaida::fromInput($validator->getData()['tipo_operacao'] ?? null);
        if ($tipo === TipoOperacaoSaida::CESSAO_BEM) {
            $validator->errors()->add(
                'tipo_operacao',
                'Cessão de equipamento (comodato) não é orçamento. Cadastre no patrimônio do bem — não gera NFS-e nem NF-e.'
            );
        }

        $data = $validator->getData();
        self::validarCaixaMedida($validator, 'caixa_medida', $data['caixa_medida'] ?? null);
        foreach ($data['itens'] ?? [] as $i => $item) {
            if (! is_array($item)) {
                continue;
            }
            self::validarCaixaMedida($validator, 'itens.'.$i.'.caixa_medida', $item['caixa_medida'] ?? null);
        }
    }

    private static function validarCaixaMedida(Validator $validator, string $campo, mixed $valor): void
    {
        if ($valor === null || $valor === '') {
            return;
        }
        if (CaixaMedida::rotuloCanonico(trim((string) $valor)) === null) {
            $validator->errors()->add($campo, 'Informe a medida da caixa com três lados, como 250x200x200.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function comuns(): array
    {
        return [
            'parceiro_id' => ['required', 'integer'],
            'prazo_entrega_dias' => ['nullable', 'integer', 'min:1', 'max:365'],
            'validade_dias' => ['nullable', 'integer', 'min:1', 'max:365'],
            'tolerancia_qtd_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'observacao' => ['nullable', 'string', 'max:4000'],
            // Prova pública da arte (PDF/imagem/Drive/Figma…) — só URL; sem embed no ERP.
            'url_arte' => UrlArtePublica::validationRule(),
            'condicao_pagamento' => ['nullable', 'string', 'max:64'],
            'forma_pagamento' => ['nullable', 'string', 'max:32'],
            'vendedor_parceiro_id' => ['nullable', 'integer'],
            'modo_entrega' => [
                'nullable',
                'string',
                Rule::in(['RETIRAR', 'ENTREGA_PROPRIA', 'ENTREGA_TERCEIROS', 'ENTREGAR']),
            ],
            'valor_frete_manual' => ['nullable', 'numeric', 'min:0'],
            'valor_desconto' => ['nullable', 'numeric', 'min:0'],
            // CIF/FOB + PAR — só fazem sentido em ENTREGA_TERCEIROS (limpo no serviço).
            'mod_frete' => ['nullable', 'string', Rule::in(['0', '1'])],
            'transportador_id' => ['nullable', 'integer', 'min:1'],
        ];
    }
}
