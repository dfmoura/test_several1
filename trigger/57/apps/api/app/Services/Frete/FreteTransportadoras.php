<?php

namespace App\Services\Frete;

use App\Models\Venda;
use App\Support\Cnpj;

/**
 * CNPJ / razão social para bloco transporta da NF-e.
 * Preferência: snapshot da venda (frete manual / CNPJ persistido);
 * fallback: mapa de nomes curtos da cotação SuperFrete.
 */
final class FreteTransportadoras
{
    /** @var array<string, array{cnpj: string, xnome: string}> */
    private const MAPA = [
        'correios' => [
            'cnpj' => '34028316000103',
            'xnome' => 'EMPRESA BRASILEIRA DE CORREIOS E TELEGRAFOS',
        ],
        'ect' => [
            'cnpj' => '34028316000103',
            'xnome' => 'EMPRESA BRASILEIRA DE CORREIOS E TELEGRAFOS',
        ],
        'jadlog' => [
            'cnpj' => '04884082000135',
            'xnome' => 'JADLOG LOGIATIVA LTDA',
        ],
        'loggi' => [
            'cnpj' => '24339758000130',
            'xnome' => 'LOGGI TECNOLOGIA LTDA',
        ],
        'j&t' => [
            'cnpj' => '31821443000116',
            'xnome' => 'J&T EXPRESS BRAZIL LTDA',
        ],
        'j&t express' => [
            'cnpj' => '31821443000116',
            'xnome' => 'J&T EXPRESS BRAZIL LTDA',
        ],
    ];

    /**
     * Resolve transportador para XML/DANFE a partir do snapshot da venda.
     *
     * @return array{cnpj: ?string, xnome: string}
     */
    public static function resolveParaNfe(?Venda $venda): array
    {
        if (! $venda || ! $venda->temFreteTerceiros()) {
            return ['cnpj' => null, 'xnome' => ''];
        }

        $cnpjSnap = Cnpj::onlyDigits((string) ($venda->frete_transportador_cnpj ?? ''));
        if (strlen($cnpjSnap) === 14) {
            $nome = trim((string) ($venda->frete_transportadora ?: ''));
            if ($nome === '') {
                $nome = self::nomeXml('', '');
            }

            return [
                'cnpj' => $cnpjSnap,
                'xnome' => $nome !== ''
                    ? mb_strtoupper(mb_substr($nome, 0, 60))
                    : '',
            ];
        }

        $xNome = self::nomeXml(
            (string) ($venda->frete_transportadora ?: ''),
            (string) ($venda->frete_servico_nome ?: ''),
        );
        $cnpj = self::cnpj($xNome) ?? self::cnpj((string) ($venda->frete_transportadora ?? ''));

        return ['cnpj' => $cnpj, 'xnome' => $xNome];
    }

    public static function cnpj(?string $nome): ?string
    {
        return self::match($nome)['cnpj'] ?? null;
    }

    /**
     * Nome para xNome no XML/DANFE: razão conhecida ou transportadora/serviço informado.
     */
    public static function nomeXml(string $transportadora, string $servico = ''): string
    {
        $hit = self::match($transportadora) ?? self::match($servico);
        if ($hit !== null) {
            return $hit['xnome'];
        }
        $nome = trim($transportadora !== '' ? $transportadora : $servico);

        return $nome !== '' ? mb_strtoupper($nome) : '';
    }

    /**
     * @return array{cnpj: string, xnome: string}|null
     */
    private static function match(?string $nome): ?array
    {
        $key = mb_strtolower(trim((string) $nome));
        if ($key === '') {
            return null;
        }
        foreach (self::MAPA as $needle => $row) {
            if ($key === $needle || str_contains($key, $needle)) {
                return $row;
            }
        }

        return null;
    }
}
