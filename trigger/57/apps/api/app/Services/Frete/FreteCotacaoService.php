<?php

namespace App\Services\Frete;

use App\Models\Empresa;
use App\Models\EstoqueVolume;
use App\Models\Parceiro;
use App\Models\Venda;
use App\Services\Parceiros\EnderecoEntregaService;
use Illuminate\Validation\ValidationException;

/**
 * Monta cotação SuperFrete a partir de cliente + rolos (ADR-017).
 * A simulação usa o mesmo motor, só com CEP de destino, sem gravar venda.
 */
final class FreteCotacaoService
{
    public function __construct(
        private readonly SuperFreteClient $client,
    ) {}

    /**
     * @param  array{
     *   parceiro_id: int,
     *   endereco_entrega_id?: int|null,
     *   venda_id?: int|null,
     *   n_rolos?: int|null,
     *   volume_ids?: list<int>,
     *   insurance_value?: float|null,
     *   rolo_altura_cm?: float|null,
     *   rolo_largura_cm?: float|null,
     *   rolo_comprimento_cm?: float|null,
     *   rolo_peso_kg?: float|null
     * }  $input
     * @return array{
     *   opcoes: list<array<string, mixed>>,
     *   origem_cep: string,
     *   destino_cep: string,
     *   n_rolos: int,
     *   rolo: array{altura_cm: float, largura_cm: float, comprimento_cm: float, peso_kg: float}
     * }
     */
    public function cotar(array $input): array
    {
        $from = $this->cepOrigem();

        $cliente = Parceiro::query()->find((int) $input['parceiro_id']);
        if (! $cliente) {
            throw ValidationException::withMessages(['parceiro_id' => 'Cliente não encontrado.']);
        }
        $to = preg_replace('/\D/', '', (string) $this->cepDestino($cliente, $input)) ?? '';
        if (strlen($to) !== 8) {
            throw ValidationException::withMessages(['frete' => 'CEP do cliente inválido — complete o cadastro.']);
        }

        $nRolos = $this->resolverNRolos($input);
        if ($nRolos < 1) {
            throw ValidationException::withMessages([
                'frete' => 'Informe ao menos 1 rolo (picking ou n_rolos) para cotar.',
            ]);
        }

        return $this->calcular($from, $to, $nRolos, $input);
    }

    /**
     * Estimativa sem cliente e sem venda: CEP destino + rolos. Não persiste.
     *
     * @param  array{
     *   destino_cep: string,
     *   n_rolos: int,
     *   insurance_value?: float|null,
     *   rolo_altura_cm?: float|null,
     *   rolo_largura_cm?: float|null,
     *   rolo_comprimento_cm?: float|null,
     *   rolo_peso_kg?: float|null
     * }  $input
     * @return array{
     *   opcoes: list<array<string, mixed>>,
     *   origem_cep: string,
     *   destino_cep: string,
     *   n_rolos: int,
     *   rolo: array{altura_cm: float, largura_cm: float, comprimento_cm: float, peso_kg: float},
     *   simulacao: true
     * }
     */
    public function simular(array $input): array
    {
        $from = $this->cepOrigem();
        $to = preg_replace('/\D/', '', (string) ($input['destino_cep'] ?? '')) ?? '';
        if (strlen($to) !== 8) {
            throw ValidationException::withMessages([
                'destino_cep' => 'Informe um CEP de destino com 8 dígitos.',
            ]);
        }

        $nRolos = max(0, (int) ($input['n_rolos'] ?? 0));
        if ($nRolos < 1) {
            throw ValidationException::withMessages([
                'n_rolos' => 'Informe ao menos 1 rolo para simular o frete.',
            ]);
        }

        return [
            ...$this->calcular($from, $to, $nRolos, $input),
            'simulacao' => true,
        ];
    }

    private function cepOrigem(): string
    {
        $empresa = Empresa::query()->where('ativa', true)->first()
            ?? Empresa::query()->first();
        if (! $empresa) {
            throw ValidationException::withMessages(['frete' => 'Cadastre a empresa (CEP de origem).']);
        }
        $from = preg_replace('/\D/', '', (string) $empresa->cep) ?? '';
        if (strlen($from) !== 8) {
            throw ValidationException::withMessages(['frete' => 'CEP da empresa inválido para cotação.']);
        }

        return $from;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{
     *   opcoes: list<array<string, mixed>>,
     *   origem_cep: string,
     *   destino_cep: string,
     *   n_rolos: int,
     *   rolo: array{altura_cm: float, largura_cm: float, comprimento_cm: float, peso_kg: float}
     * }
     */
    private function calcular(string $from, string $to, int $nRolos, array $input): array
    {
        $rolo = $this->resolverRolo($input);
        $products = [[
            'quantity' => $nRolos,
            'height' => $rolo['altura_cm'],
            'width' => $rolo['largura_cm'],
            'length' => $rolo['comprimento_cm'],
            'weight' => $rolo['peso_kg'],
        ]];

        // Sempre o mesmo piso da etiqueta (Correios/SuperFrete) — evita preço cotado
        // sem seguro e etiqueta rejeitada / mais cara depois.
        $min = (float) config('literp.frete.insurance_min', 27);
        $insurance = max((float) ($input['insurance_value'] ?? 0), $min);

        $opcoes = $this->client->cotar([
            'from_postal_code' => $from,
            'to_postal_code' => $to,
            'services' => FreteServicos::listaCotacao(),
            'products' => $products,
            'insurance_value' => $insurance,
        ]);

        return [
            'origem_cep' => $from,
            'destino_cep' => $to,
            'n_rolos' => $nRolos,
            'rolo' => $rolo,
            'opcoes' => array_map(static function (array $o): array {
                $pkg = $o['packages'][0] ?? null;

                return [
                    'servico_id' => $o['id'],
                    'servico_nome' => $o['name'],
                    'transportadora' => $o['company_name'],
                    // Comercial (flag); etiqueta SuperFrete continua com o preço da API.
                    'preco' => FretePrecoComercial::aplicar($o['price'] ?? 0),
                    'prazo_dias' => $o['delivery_time'],
                    'caixa' => $pkg ? [
                        'altura' => $pkg['height'],
                        'largura' => $pkg['width'],
                        'comprimento' => $pkg['length'],
                        'peso_kg' => $pkg['weight'],
                    ] : null,
                ];
            }, $opcoes),
        ];
    }

    /**
     * Default = config literp.frete.rolo; override opcional na requisição (por cotação).
     *
     * @param  array<string, mixed>  $input
     * @return array{altura_cm: float, largura_cm: float, comprimento_cm: float, peso_kg: float}
     */
    private function resolverRolo(array $input): array
    {
        $cfg = (array) config('literp.frete.rolo', []);
        $altura = $this->dimensaoOpcional($input['rolo_altura_cm'] ?? null, (float) ($cfg['height'] ?? 15), 1.0, 200.0);
        $largura = $this->dimensaoOpcional($input['rolo_largura_cm'] ?? null, (float) ($cfg['width'] ?? 15), 1.0, 200.0);
        $comprimento = $this->dimensaoOpcional($input['rolo_comprimento_cm'] ?? null, (float) ($cfg['length'] ?? 15), 1.0, 200.0);
        $peso = $this->dimensaoOpcional($input['rolo_peso_kg'] ?? null, (float) ($cfg['weight'] ?? 1), 0.1, 100.0);

        return [
            'altura_cm' => $altura,
            'largura_cm' => $largura,
            'comprimento_cm' => $comprimento,
            'peso_kg' => $peso,
        ];
    }

    private function dimensaoOpcional(mixed $valor, float $default, float $min, float $max): float
    {
        if ($valor === null || $valor === '') {
            return $default;
        }
        $n = (float) $valor;
        if (! is_finite($n)) {
            return $default;
        }

        return max($min, min($max, $n));
    }

    /**
     * Destino da cotação (ADR-024): cópia da venda, endereço escolhido ou cliente.
     *
     * @param  array<string, mixed>  $input
     */
    private function cepDestino(Parceiro $cliente, array $input): ?string
    {
        if (! empty($input['venda_id'])) {
            $venda = Venda::query()->whereKey((int) $input['venda_id'])->where('parceiro_id', $cliente->id)->first();
            if (! $venda) {
                throw ValidationException::withMessages(['venda_id' => 'Venda não encontrada para este cliente.']);
            }

            return $venda->enderecoEntrega()['cep'] ?? $cliente->cep;
        }
        if (! empty($input['endereco_entrega_id'])) {
            return (new EnderecoEntregaService)->doCliente($cliente, (int) $input['endereco_entrega_id'])->cep;
        }

        return $cliente->cep;
    }

    /**
     * @param  array{n_rolos?: int|null, volume_ids?: list<int>}  $input
     */
    private function resolverNRolos(array $input): int
    {
        $ids = array_values(array_unique(array_map('intval', $input['volume_ids'] ?? [])));
        if ($ids !== []) {
            return EstoqueVolume::query()->whereIn('id', $ids)->count();
        }

        return max(0, (int) ($input['n_rolos'] ?? 0));
    }
}
