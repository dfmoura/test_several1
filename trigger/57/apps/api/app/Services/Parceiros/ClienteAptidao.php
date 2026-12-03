<?php

namespace App\Services\Parceiros;

use App\Models\Parceiro;
use App\Support\Cnpj;
use App\Support\Cpf;
use App\Support\Fiscal\IeIndDest;

final class ClienteAptidao
{
    /**
     * @return array{apto: bool, itens: array<string, bool>, faltantes: list<string>, recomendados?: list<string>}
     */
    public function avaliar(?Parceiro $par): array
    {
        if (! $par) {
            return [
                'apto' => false,
                'itens' => [
                    'documento' => false,
                    'nome' => false,
                    'ind_ie_dest' => false,
                    'ie_coerente' => false,
                    'endereco' => false,
                    'municipio_ibge' => false,
                    'email' => false,
                    'finalidade' => false,
                    'papel_cliente' => false,
                ],
                'faltantes' => ['cliente'],
            ];
        }

        $doc = Cnpj::onlyDigits($par->documento);
        $docOk = (strlen($doc) === 14 && Cnpj::isValid($doc))
            || (strlen($doc) === 11 && Cpf::isValid($doc));

        $ind = (int) ($par->ind_ie_dest ?: IeIndDest::derive($par->ie));
        $ie = strtoupper(trim((string) ($par->ie ?? '')));
        $ieCoerente = match ($ind) {
            IeIndDest::CONTRIBUINTE => $ie !== '' && $ie !== 'ISENTO' && preg_match('/\d/', $ie) === 1,
            IeIndDest::ISENTO => $ie === '' || in_array($ie, ['ISENTO', 'ISENTA'], true),
            IeIndDest::NAO_CONTRIBUINTE => true,
            default => false,
        };

        $emailOk = filled($par->email) || filled($par->email_xml);
        $finalidade = (string) ($par->finalidade ?? '');
        // Finalidade recomendada; se vazia, ainda permite emitir (lite) mas checklist marca pendência.
        $finalidadeOk = $finalidade === '' || in_array($finalidade, ParceiroService::FINALIDADES, true);

        $itens = [
            'documento' => $docOk,
            'nome' => filled($par->nome),
            'ind_ie_dest' => in_array($ind, [1, 2, 9], true),
            'ie_coerente' => $ieCoerente,
            'endereco' => filled($par->logradouro) && filled($par->cep) && filled($par->uf),
            'municipio_ibge' => filled($par->municipio_ibge),
            'email' => $emailOk,
            'finalidade' => in_array($finalidade, ParceiroService::FINALIDADES, true),
            'papel_cliente' => in_array($par->papel, ['CLIENTE', 'AMBOS'], true),
        ];

        // Aptidão de emissão: itens críticos (finalidade é recomendada, não bloqueante no lite).
        $criticos = [
            'documento', 'nome', 'ind_ie_dest', 'ie_coerente',
            'endereco', 'municipio_ibge', 'email', 'papel_cliente',
        ];

        $pendencias = [];
        foreach ($itens as $k => $ok) {
            if (! $ok) {
                $pendencias[] = $k;
            }
        }

        $bloqueantes = array_values(array_filter($pendencias, fn ($k) => in_array($k, $criticos, true)));

        return [
            'apto' => $bloqueantes === [],
            'itens' => $itens,
            // faltantes = só o que bloqueia faturar/emitir (não inclui recomendados).
            'faltantes' => $bloqueantes,
            'recomendados' => array_values(array_filter($pendencias, fn ($k) => ! in_array($k, $criticos, true))),
        ];
    }
}
