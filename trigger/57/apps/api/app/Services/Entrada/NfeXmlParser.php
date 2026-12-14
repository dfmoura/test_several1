<?php

namespace App\Services\Entrada;

use App\Support\Cnpj;
use Illuminate\Validation\ValidationException;
use SimpleXMLElement;

final class NfeXmlParser
{
    /**
     * @return array{
     *   tipo: string,
     *   chave: ?string,
     *   numero: ?string,
     *   serie: ?string,
     *   emitido_em: ?string,
     *   emitente: array<string, mixed>,
     *   destinatario: array<string, mixed>,
     *   valor_total: ?string,
     *   itens: list<array<string, mixed>>,
     *   warnings: list<string>
     * }
     */
    public function parse(string $xml): array
    {
        $xml = trim($xml);
        if ($xml === '') {
            throw ValidationException::withMessages(['arquivo' => 'XML vazio.']);
        }
        if (strlen($xml) > 5 * 1024 * 1024) {
            throw ValidationException::withMessages(['arquivo' => 'XML excede 5 MB.']);
        }

        libxml_use_internal_errors(true);
        $sx = simplexml_load_string($xml);
        if ($sx === false) {
            throw ValidationException::withMessages(['arquivo' => 'XML inválido / malformado.']);
        }

        $sx->registerXPathNamespace('n', 'http://www.portalfiscal.inf.br/nfe');

        $res = $this->first($sx->xpath('//n:resNFe')) ?? $this->first($sx->xpath('//resNFe'));
        if ($res instanceof SimpleXMLElement) {
            return $this->parseResumo($res);
        }

        $inf = $this->first($sx->xpath('//n:infNFe'))
            ?? $this->first($sx->xpath('//infNFe'));
        if (! $inf instanceof SimpleXMLElement) {
            throw ValidationException::withMessages(['arquivo' => 'Não é um XML de NF-e (infNFe/resNFe ausente).']);
        }

        $attrs = $inf->attributes();
        $id = (string) ($attrs['Id'] ?? '');
        $chave = null;
        if (preg_match('/(\d{44})/', $id, $m)) {
            $chave = $m[1];
        }
        if (! $chave) {
            $prot = $this->first($sx->xpath('//n:chNFe')) ?? $this->first($sx->xpath('//chNFe'));
            if ($prot) {
                $chave = Cnpj::onlyDigits((string) $prot);
            }
        }

        $ide = $inf->ide ?? null;
        $emit = $inf->emit ?? null;
        $dest = $inf->dest ?? null;
        $total = $inf->total->ICMSTot ?? null;

        $warnings = [];
        $emitente = $this->parsePessoa($emit);
        $destinatario = $this->parsePessoa($dest);

        $itens = [];
        foreach ($inf->det ?? [] as $det) {
            $prod = $det->prod ?? null;
            if (! $prod) {
                continue;
            }
            $nItem = (string) ($det->attributes()['nItem'] ?? count($itens) + 1);
            $origem = null;
            $imposto = $det->imposto->ICMS ?? null;
            if ($imposto) {
                foreach ($imposto->children() ?? [] as $icmsNode) {
                    if (isset($icmsNode->orig)) {
                        $origem = (int) (string) $icmsNode->orig;
                        break;
                    }
                }
            }

            $itens[] = [
                'n_item' => (int) $nItem,
                'c_prod' => trim((string) ($prod->cProd ?? '')),
                'x_prod' => trim((string) ($prod->xProd ?? '')),
                'ncm' => Cnpj::onlyDigits((string) ($prod->NCM ?? '')),
                'cest' => Cnpj::onlyDigits((string) ($prod->CEST ?? '')),
                'cfop' => Cnpj::onlyDigits((string) ($prod->CFOP ?? '')),
                'u_com' => trim((string) ($prod->uCom ?? '')),
                'q_com' => (string) ($prod->qCom ?? '0'),
                'v_un_com' => (string) ($prod->vUnCom ?? '0'),
                'v_prod' => (string) ($prod->vProd ?? '0'),
                'cean' => trim((string) ($prod->cEAN ?? '')),
                'origem' => $origem,
                'estoqueavel_sugerido' => true,
            ];
        }

        if ($itens === []) {
            $warnings[] = 'Nenhum item (det/prod) encontrado no XML.';
        }

        $emitidoEm = null;
        if ($ide && ! empty((string) $ide->dhEmi)) {
            $emitidoEm = (string) $ide->dhEmi;
        } elseif ($ide && ! empty((string) $ide->dEmi)) {
            $emitidoEm = (string) $ide->dEmi;
        }

        return [
            'tipo' => 'NFE',
            'chave' => $chave,
            'numero' => $ide ? (string) ($ide->nNF ?? '') : null,
            'serie' => $ide ? (string) ($ide->serie ?? '') : null,
            'emitido_em' => $emitidoEm,
            'emitente' => $emitente,
            'destinatario' => $destinatario,
            'valor_total' => $total ? (string) ($total->vNF ?? null) : null,
            'itens' => $itens,
            'warnings' => $warnings,
        ];
    }

    /**
     * Resumo AN (resNFe) — entra na caixa; confirmação exige XML completo (itens).
     *
     * @return array{
     *   tipo: string,
     *   chave: ?string,
     *   numero: ?string,
     *   serie: ?string,
     *   emitido_em: ?string,
     *   emitente: array<string, mixed>,
     *   destinatario: array<string, mixed>,
     *   valor_total: ?string,
     *   itens: list<array<string, mixed>>,
     *   warnings: list<string>,
     *   resumo: bool
     * }
     */
    private function parseResumo(SimpleXMLElement $res): array
    {
        $chave = Cnpj::onlyDigits((string) ($res->chNFe ?? ''));
        $emitDoc = Cnpj::onlyDigits((string) ($res->CNPJ ?? $res->CPF ?? ''));

        return [
            'tipo' => 'NFE',
            'chave' => $chave !== '' ? $chave : null,
            'numero' => $chave !== '' && strlen($chave) === 44 ? (string) (int) substr($chave, 25, 9) : null,
            'serie' => $chave !== '' && strlen($chave) === 44 ? (string) (int) substr($chave, 22, 3) : null,
            'emitido_em' => trim((string) ($res->dhEmi ?? '')) ?: null,
            'emitente' => [
                'documento' => $emitDoc !== '' ? $emitDoc : null,
                'nome' => trim((string) ($res->xNome ?? '')),
                'ie' => null,
                'uf' => null,
                'municipio' => null,
                'municipio_ibge' => null,
                'logradouro' => null,
                'numero' => null,
                'bairro' => null,
                'cep' => null,
            ],
            'destinatario' => [
                'documento' => null,
                'nome' => null,
                'ie' => null,
                'uf' => null,
                'municipio' => null,
                'municipio_ibge' => null,
                'logradouro' => null,
                'numero' => null,
                'bairro' => null,
                'cep' => null,
            ],
            'valor_total' => trim((string) ($res->vNF ?? '')) ?: null,
            'itens' => [],
            'warnings' => [
                'RESUMO_AN: só metadados do fisco. Use “Buscar XML completo no fisco” (registra ciência se preciso) ou envie o XML do fornecedor antes de confirmar estoque.',
            ],
            'resumo' => true,
        ];
    }

    /**
     * @return array{documento: ?string, nome: ?string, ie: ?string, uf: ?string, municipio: ?string, municipio_ibge: ?string, logradouro: ?string, numero: ?string, bairro: ?string, cep: ?string}
     */
    private function parsePessoa(?SimpleXMLElement $node): array
    {
        if (! $node) {
            return [
                'documento' => null,
                'nome' => null,
                'ie' => null,
                'uf' => null,
                'municipio' => null,
                'municipio_ibge' => null,
                'logradouro' => null,
                'numero' => null,
                'bairro' => null,
                'cep' => null,
            ];
        }

        $doc = null;
        if (! empty((string) ($node->CNPJ ?? ''))) {
            $doc = Cnpj::onlyDigits((string) $node->CNPJ);
        } elseif (! empty((string) ($node->CPF ?? ''))) {
            $doc = Cnpj::onlyDigits((string) $node->CPF);
        }

        $ender = $node->enderEmit ?? $node->enderDest ?? null;

        return [
            'documento' => $doc,
            'nome' => trim((string) ($node->xNome ?? '')),
            'ie' => trim((string) ($node->IE ?? '')),
            'uf' => $ender ? strtoupper(trim((string) ($ender->UF ?? ''))) : null,
            'municipio' => $ender ? trim((string) ($ender->xMun ?? '')) : null,
            'municipio_ibge' => $ender ? Cnpj::onlyDigits((string) ($ender->cMun ?? '')) : null,
            'logradouro' => $ender ? trim((string) ($ender->xLgr ?? '')) : null,
            'numero' => $ender ? trim((string) ($ender->nro ?? '')) : null,
            'bairro' => $ender ? trim((string) ($ender->xBairro ?? '')) : null,
            'cep' => $ender ? Cnpj::onlyDigits((string) ($ender->CEP ?? '')) : null,
        ];
    }

    /**
     * @param  array<int, SimpleXMLElement>|false|null  $nodes
     */
    private function first(array|false|null $nodes): ?SimpleXMLElement
    {
        if (! is_array($nodes) || $nodes === []) {
            return null;
        }

        return $nodes[0];
    }
}
