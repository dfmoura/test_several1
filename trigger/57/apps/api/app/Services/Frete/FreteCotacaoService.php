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
     *   insurance_value?: float|null
     * }  $input
     * @return array{opcoes: list<array<string, mixed>>, origem_cep: string, destino_cep: string, n_rolos: int}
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

        $rolo = (array) config('literp.frete.rolo', []);
        $products = [[
            'quantity' => $nRolos,
            'height' => (float) ($rolo['height'] ?? 15),
            'width' => (float) ($rolo['width'] ?? 15),
            'length' => (float) ($rolo['length'] ?? 15),
            'weight' => (float) ($rolo['weight'] ?? 1),
        ]];

        // Sempre o mesmo piso da etiqueta (Correios/SuperFrete) — evita preço cotado
        // sem seguro e etiqueta rejeitada / mais cara depois.
        $min = (float) config('literp.frete.insurance_min', 27);
        $insurance = max((float) ($input['insurance_value'] ?? 0), $min);

        $opcoes = $this->client->cotar([
            'from_postal_code' => $from,
            'to_postal_code' => $to,
            'services' => (string) config('literp.frete.services', '1,2,17'),
            'products' => $products,
            'insurance_value' => $insurance,
        ]);

        return [
            'origem_cep' => $from,
            'destino_cep' => $to,
            'n_rolos' => $nRolos,
            'opcoes' => array_map(static function (array $o): array {
                $pkg = $o['packages'][0] ?? null;

                return [
                    'servico_id' => $o['id'],
                    'servico_nome' => $o['name'],
                    'transportadora' => $o['company_name'],
                    'preco' => number_format((float) $o['price'], 2, '.', ''),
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
