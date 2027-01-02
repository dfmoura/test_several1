<?php

namespace App\Services\Consulta;

/**
 * Catálogos fiscais estáticos + seed curado de NCM/CEST para revenda lite.
 * CSOSN/CFOP/CST ICMS/PIS: arrays PHP. NCM/CEST: seed → DB (BrasilAPI complementa NCM).
 * CST/cClassTrib IBS/CBS, CST IPI e cEnq: JSON da fonte oficial em resources/fiscal.
 */
final class FiscalCatalogData
{
    /** @var array<string, list<array<string, mixed>>> */
    private static array $jsonCache = [];

    /**
     * NCMs comuns de mercadoria de revenda (seed inicial — ampliado via BrasilAPI).
     *
     * @return list<array{codigo: string, descricao: string, destaque: bool}>
     */
    public static function ncms(): array
    {
        return [
            ['codigo' => '84713012', 'descricao' => 'Máquinas automáticas de processamento de dados, portáteis, peso ≤ 10 kg', 'destaque' => true],
            ['codigo' => '85171231', 'descricao' => 'Telefones celulares e smartphones', 'destaque' => true],
            ['codigo' => '85287200', 'descricao' => 'Aparelhos receptores de televisão', 'destaque' => false],
            ['codigo' => '61091000', 'descricao' => 'T-shirts e camisetas, de malha, de algodão', 'destaque' => true],
            ['codigo' => '62034200', 'descricao' => 'Calças, jardineiras e shorts, de algodão, para homens ou meninos', 'destaque' => false],
            ['codigo' => '64039990', 'descricao' => 'Calçados com sola de borracha/plástico e parte superior de couro — outros', 'destaque' => true],
            ['codigo' => '22021000', 'descricao' => 'Águas, incluindo águas minerais e gaseificadas, adicionadas de açúcar', 'destaque' => true],
            ['codigo' => '22030000', 'descricao' => 'Cervejas de malte', 'destaque' => true],
            ['codigo' => '21069090', 'descricao' => 'Preparações alimentícias diversas — outras', 'destaque' => false],
            ['codigo' => '19059090', 'descricao' => 'Produtos de padaria, pastelaria ou biscoitaria — outros', 'destaque' => false],
            ['codigo' => '33049990', 'descricao' => 'Produtos de beleza ou de maquiagem — outros', 'destaque' => false],
            ['codigo' => '34011190', 'descricao' => 'Sabões para toilette — outros', 'destaque' => false],
            ['codigo' => '39241000', 'descricao' => 'Serviços de mesa e outros utensílios de uso doméstico, de plásticos', 'destaque' => false],
            ['codigo' => '39269090', 'descricao' => 'Outras obras de plástico', 'destaque' => true],
            ['codigo' => '48191000', 'descricao' => 'Caixas de papel ou cartão corrugados', 'destaque' => false],
            ['codigo' => '48211000', 'descricao' => 'Etiquetas de papel ou cartão, impressas', 'destaque' => false],
            ['codigo' => '49019900', 'descricao' => 'Livros, brochuras e impressos semelhantes — outros', 'destaque' => false],
            ['codigo' => '85044010', 'descricao' => 'Carregadores de acumuladores', 'destaque' => true],
            ['codigo' => '85444200', 'descricao' => 'Condutores elétricos com conectores', 'destaque' => false],
            ['codigo' => '94036000', 'descricao' => 'Outros móveis de madeira', 'destaque' => false],
            ['codigo' => '95030099', 'descricao' => 'Outros brinquedos', 'destaque' => false],
            ['codigo' => '96161000', 'descricao' => 'Vaporizadores de toucador e montagens', 'destaque' => false],
            // Genéricos úteis quando XML traz NCM sem descrição local
            ['codigo' => '39199090', 'descricao' => 'Chapas/folhas/tiras autoadesivas de plásticos — outras', 'destaque' => false],
            ['codigo' => '39201099', 'descricao' => 'Chapas/folhas/películas de polímeros de etileno — outras', 'destaque' => false],
        ];
    }

    /**
     * CESTs de referência (Convênio ICMS) — sempre oferecer “Sem CEST” na UI.
     *
     * @return list<array{codigo: string, descricao: string, segmento: ?string, observacao: ?string, ncms: list<string>}>
     */
    public static function cests(): array
    {
        return [
            [
                'codigo' => '2106700',
                'descricao' => 'Água mineral, potável ou natural',
                'segmento' => '21',
                'observacao' => 'Verificar ST por UF antes de informar na NF-e.',
                'ncms' => ['22021000'],
            ],
            [
                'codigo' => '0301100',
                'descricao' => 'Cervejas (segmento bebidas — conferir tabela UF)',
                'segmento' => '03',
                'observacao' => 'ST de bebidas varia por UF; valide com o contador.',
                'ncms' => ['22030000'],
            ],
            [
                'codigo' => '2102400',
                'descricao' => 'Telefones celulares / smartphones (conferir CEST vigente)',
                'segmento' => '21',
                'observacao' => 'Tabela ST de eletrônicos muda; confirme Convênio/UF.',
                'ncms' => ['85171231'],
            ],
            [
                'codigo' => '2805700',
                'descricao' => 'Papéis e cartões revestidos / autoadesivos (referência)',
                'segmento' => '28',
                'observacao' => 'Manter vazio se não houver ST aplicável à operação.',
                'ncms' => ['48211000', '48191000'],
            ],
        ];
    }

    /**
     * @return list<array{codigo: string, descricao: string, regime: string, destaque?: bool}>
     */
    public static function csosn(): array
    {
        return [
            ['codigo' => '101', 'descricao' => 'Tributada pelo Simples Nacional com permissão de crédito', 'regime' => 'SIMPLES', 'destaque' => true],
            ['codigo' => '102', 'descricao' => 'Tributada pelo Simples Nacional sem permissão de crédito', 'regime' => 'SIMPLES', 'destaque' => true],
            ['codigo' => '103', 'descricao' => 'Isenção do ICMS no Simples Nacional para faixa de receita bruta', 'regime' => 'SIMPLES'],
            ['codigo' => '201', 'descricao' => 'Tributada pelo SN com permissão de crédito e com cobrança do ICMS-ST', 'regime' => 'SIMPLES'],
            ['codigo' => '202', 'descricao' => 'Tributada pelo SN sem permissão de crédito e com cobrança do ICMS-ST', 'regime' => 'SIMPLES'],
            ['codigo' => '203', 'descricao' => 'Isenção do ICMS no SN para faixa de receita bruta e com cobrança do ICMS-ST', 'regime' => 'SIMPLES'],
            ['codigo' => '300', 'descricao' => 'Imune', 'regime' => 'SIMPLES'],
            ['codigo' => '400', 'descricao' => 'Não tributada pelo Simples Nacional', 'regime' => 'SIMPLES'],
            ['codigo' => '500', 'descricao' => 'ICMS cobrado anteriormente por ST (substituído) ou por antecipação', 'regime' => 'SIMPLES'],
            ['codigo' => '900', 'descricao' => 'Outros', 'regime' => 'SIMPLES'],
        ];
    }

    /**
     * @return list<array{codigo: string, descricao: string, tipo: string, destaque?: bool}>
     */
    public static function cfops(): array
    {
        return [
            ['codigo' => '1102', 'descricao' => 'Compra para comercialização', 'tipo' => 'ENTRADA', 'destaque' => true],
            ['codigo' => '2102', 'descricao' => 'Compra para comercialização (interestadual)', 'tipo' => 'ENTRADA', 'destaque' => true],
            ['codigo' => '1556', 'descricao' => 'Compra de material para uso ou consumo', 'tipo' => 'ENTRADA', 'destaque' => true],
            ['codigo' => '2556', 'descricao' => 'Compra de material para uso ou consumo (interestadual)', 'tipo' => 'ENTRADA'],
            ['codigo' => '1403', 'descricao' => 'Compra para industrialização em operação com mercadoria sujeita ao regime ST', 'tipo' => 'ENTRADA'],
            ['codigo' => '5102', 'descricao' => 'Venda de mercadoria adquirida ou recebida de terceiros', 'tipo' => 'SAIDA', 'destaque' => true],
            ['codigo' => '6102', 'descricao' => 'Venda de mercadoria de terceiros (interestadual)', 'tipo' => 'SAIDA', 'destaque' => true],
            ['codigo' => '5101', 'descricao' => 'Venda de produção do estabelecimento', 'tipo' => 'SAIDA', 'destaque' => true],
            ['codigo' => '6101', 'descricao' => 'Venda de produção do estabelecimento (interestadual)', 'tipo' => 'SAIDA', 'destaque' => true],
            ['codigo' => '5405', 'descricao' => 'Venda de mercadoria adquirida/recebida de terceiros em operação com ST', 'tipo' => 'SAIDA'],
            ['codigo' => '6108', 'descricao' => 'Venda de mercadoria de terceiros a não contribuinte (interestadual)', 'tipo' => 'SAIDA', 'destaque' => true],
            ['codigo' => '5949', 'descricao' => 'Outra saída de mercadoria ou prestação de serviço não especificado', 'tipo' => 'SAIDA'],
            ['codigo' => '5915', 'descricao' => 'Remessa para conserto ou reparo', 'tipo' => 'SAIDA'],
        ];
    }

    /**
     * @return list<array{codigo: string, descricao: string, grupo: string, destaque?: bool}>
     */
    public static function cstIcms(): array
    {
        return [
            ['codigo' => '00', 'descricao' => 'Tributada integralmente', 'grupo' => 'ICMS', 'destaque' => true],
            ['codigo' => '10', 'descricao' => 'Tributada e com cobrança do ICMS por ST', 'grupo' => 'ICMS'],
            ['codigo' => '20', 'descricao' => 'Com redução de base de cálculo', 'grupo' => 'ICMS'],
            ['codigo' => '30', 'descricao' => 'Isenta ou não tributada e com cobrança do ICMS por ST', 'grupo' => 'ICMS'],
            ['codigo' => '40', 'descricao' => 'Isenta', 'grupo' => 'ICMS'],
            ['codigo' => '41', 'descricao' => 'Não tributada', 'grupo' => 'ICMS'],
            ['codigo' => '50', 'descricao' => 'Suspensão', 'grupo' => 'ICMS'],
            ['codigo' => '51', 'descricao' => 'Diferimento', 'grupo' => 'ICMS'],
            ['codigo' => '60', 'descricao' => 'ICMS cobrado anteriormente por ST', 'grupo' => 'ICMS'],
            ['codigo' => '70', 'descricao' => 'Com redução de BC e cobrança do ICMS por ST', 'grupo' => 'ICMS'],
            ['codigo' => '90', 'descricao' => 'Outras', 'grupo' => 'ICMS'],
        ];
    }

    /**
     * @return list<array{codigo: string, descricao: string, grupo: string, destaque?: bool}>
     */
    public static function cstPisCofins(): array
    {
        return [
            ['codigo' => '01', 'descricao' => 'Operação tributável com alíquota básica', 'grupo' => 'PIS_COFINS'],
            ['codigo' => '02', 'descricao' => 'Operação tributável com alíquota diferenciada', 'grupo' => 'PIS_COFINS'],
            ['codigo' => '04', 'descricao' => 'Operação tributável monofásica — alíquota zero', 'grupo' => 'PIS_COFINS'],
            ['codigo' => '05', 'descricao' => 'Operação tributável por ST', 'grupo' => 'PIS_COFINS'],
            ['codigo' => '06', 'descricao' => 'Operação tributável a alíquota zero', 'grupo' => 'PIS_COFINS'],
            ['codigo' => '07', 'descricao' => 'Operação isenta da contribuição', 'grupo' => 'PIS_COFINS', 'destaque' => true],
            ['codigo' => '08', 'descricao' => 'Operação sem incidência da contribuição', 'grupo' => 'PIS_COFINS'],
            ['codigo' => '09', 'descricao' => 'Operação com suspensão da contribuição', 'grupo' => 'PIS_COFINS'],
            ['codigo' => '49', 'descricao' => 'Outras operações de saída', 'grupo' => 'PIS_COFINS', 'destaque' => true],
            ['codigo' => '50', 'descricao' => 'Operação com direito a crédito — receita tributada mercado interno', 'grupo' => 'PIS_COFINS'],
            ['codigo' => '70', 'descricao' => 'Operação de aquisição sem direito a crédito', 'grupo' => 'PIS_COFINS'],
            ['codigo' => '98', 'descricao' => 'Outras operações de entrada', 'grupo' => 'PIS_COFINS'],
            ['codigo' => '99', 'descricao' => 'Outras operações', 'grupo' => 'PIS_COFINS'],
        ];
    }

    /**
     * CST IBS/CBS — tabela oficial do Portal Conformidade Fácil (SVRS / IT 2025.002).
     *
     * @return list<array<string, mixed>>
     */
    public static function cstCbs(): array
    {
        return self::jsonItens('cst-ibs-cbs.json');
    }

    /**
     * cClassTrib — 3 primeiros dígitos = CST IBS/CBS. Fonte: SVRS, 182 códigos.
     *
     * @return list<array<string, mixed>>
     */
    public static function cClassTrib(): array
    {
        return self::jsonItens('cclass-trib.json');
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function cstCbsPorCodigo(string $codigo): ?array
    {
        $codigo = str_pad(substr(preg_replace('/\D/', '', $codigo) ?: '', 0, 3), 3, '0', STR_PAD_LEFT);
        foreach (self::cstCbs() as $row) {
            if (($row['codigo'] ?? '') === $codigo) {
                return $row;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function cClassTribPorCodigo(string $codigo): ?array
    {
        $codigo = str_pad(substr(preg_replace('/\D/', '', $codigo) ?: '', 0, 6), 6, '0', STR_PAD_LEFT);
        foreach (self::cClassTrib() as $row) {
            if (($row['codigo'] ?? '') === $codigo) {
                return $row;
            }
        }

        return null;
    }

    /**
     * CST IPI (leiaute NF-e / MOC). Setup de saída usa tipo SAIDA.
     *
     * @return list<array<string, mixed>>
     */
    public static function cstIpi(): array
    {
        return self::jsonItens('cst-ipi.json');
    }

    /**
     * Código de enquadramento legal do IPI (MOC 7.0, Tabela 8-6).
     *
     * @return list<array<string, mixed>>
     */
    public static function cEnqIpi(): array
    {
        return self::jsonItens('c-enq-ipi.json');
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function jsonItens(string $arquivo): array
    {
        if (isset(self::$jsonCache[$arquivo])) {
            return self::$jsonCache[$arquivo];
        }

        $path = resource_path('fiscal/'.$arquivo);
        if (! is_file($path)) {
            throw new \RuntimeException('Catálogo fiscal ausente: '.$arquivo);
        }

        $payload = json_decode((string) file_get_contents($path), true);
        $itens = is_array($payload['itens'] ?? null) ? $payload['itens'] : null;
        if (! is_array($itens) || $itens === []) {
            throw new \RuntimeException('Catálogo fiscal inválido: '.$arquivo);
        }

        self::$jsonCache[$arquivo] = array_values($itens);

        return self::$jsonCache[$arquivo];
    }

    /**
     * @return list<array{codigo: string, descricao: string}>
     */
    public static function origens(): array
    {
        return [
            ['codigo' => '0', 'descricao' => 'Nacional, exceto as indicadas nos códigos 3, 4, 5 e 8'],
            ['codigo' => '1', 'descricao' => 'Estrangeira — importação direta, exceto a indicada no código 6'],
            ['codigo' => '2', 'descricao' => 'Estrangeira — adquirida no mercado interno, exceto a indicada no código 7'],
            ['codigo' => '3', 'descricao' => 'Nacional, Conteúdo de Importação superior a 40% e inferior ou igual a 70%'],
            ['codigo' => '4', 'descricao' => 'Nacional, produção conforme processos produtivos básicos'],
            ['codigo' => '5', 'descricao' => 'Nacional, Conteúdo de Importação inferior ou igual a 40%'],
            ['codigo' => '6', 'descricao' => 'Estrangeira — importação direta, sem similar nacional (CAMEX)'],
            ['codigo' => '7', 'descricao' => 'Estrangeira — adquirida no mercado interno, sem similar nacional (CAMEX)'],
            ['codigo' => '8', 'descricao' => 'Nacional, Conteúdo de Importação superior a 70%'],
        ];
    }
}
