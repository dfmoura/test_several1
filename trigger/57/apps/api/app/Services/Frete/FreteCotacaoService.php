<?php

namespace App\Services\Frete;

use App\Models\Empresa;
use App\Models\EstoqueVolume;
use App\Models\Parceiro;
use Illuminate\Validation\ValidationException;

/**
 * Monta cotação SuperFrete a partir de cliente + rolos (ADR-017).
 */
final class FreteCotacaoService
{
    public function __construct(
        private readonly SuperFreteClient $client,
    ) {}

    /**
     * @param  array{
     *   parceiro_id: int,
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
        $empresa = Empresa::query()->where('ativa', true)->first()
            ?? Empresa::query()->first();
        if (! $empresa) {
            throw ValidationException::withMessages(['frete' => 'Cadastre a empresa (CEP de origem).']);
        }
        $from = preg_replace('/\D/', '', (string) $empresa->cep) ?? '';
        if (strlen($from) !== 8) {
            throw ValidationException::withMessages(['frete' => 'CEP da empresa inválido para cotação.']);
        }

        $cliente = Parceiro::query()->find((int) $input['parceiro_id']);
        if (! $cliente) {
            throw ValidationException::withMessages(['parceiro_id' => 'Cliente não encontrado.']);
        }
        $to = preg_replace('/\D/', '', (string) $cliente->cep) ?? '';
        if (strlen($to) !== 8) {
            throw ValidationException::withMessages(['frete' => 'CEP do cliente inválido — complete o cadastro.']);
        }

        $nRolos = $this->resolverNRolos($input);
        if ($nRolos < 1) {
            throw ValidationException::withMessages([
                'frete' => 'Informe ao menos 1 rolo (picking ou n_rolos) para cotar.',
            ]);
        }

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
