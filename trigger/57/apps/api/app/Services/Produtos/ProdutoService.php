<?php

namespace App\Services\Produtos;

use App\Models\EstoqueVolume;
use App\Models\Modelo;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\ProdutoFornecedorCodigo;
use App\Support\Cnpj;
use App\Support\UnidadeEtiqueta;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ProdutoService
{
    /** @var list<string> */
    private const FISCAL_KEYS = [
        'gtin',
        'cfop_saida_padrao',
        'csosn',
        'cst_icms',
        'cst_pis',
        'cst_cofins',
        'aliquota_icms',
        'aliquota_pis',
        'aliquota_cofins',
        'cst_cbs',
        'cclass_trib',
        'aliquota_cbs',
    ];

    /**
     * @return \Illuminate\Support\Collection<int, Produto>
     */
    public function listar(bool $somenteAtivos = false)
    {
        $q = Produto::query()->with(['saldo', 'modelo'])->orderBy('codigo');
        if ($somenteAtivos) {
            $q->where('ativo', true);
        }

        return $q->get();
    }

    public function obter(int $id): Produto
    {
        return Produto::query()->with(['saldo', 'modelo'])->findOrFail($id);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function criar(array $input): Produto
    {
        $un = strtoupper(trim((string) ($input['unidade_comercial'] ?? 'UN'))) ?: 'UN';
        $unInt = strtoupper(trim((string) ($input['unidade_interna'] ?? $un))) ?: $un;

        return Produto::query()->create([
            'codigo' => $this->nextCodigo(),
            'descricao' => trim((string) $input['descricao']),
            'ncm' => $this->ncm((string) ($input['ncm'] ?? '')),
            'cest' => $this->digitsOrNull($input['cest'] ?? null, 7),
            'unidade_comercial' => $un,
            'unidade_interna' => $unInt,
            'fator_conversao' => $this->fator($input['fator_conversao'] ?? '1'),
            'origem' => (int) ($input['origem'] ?? 0),
            'gtin' => $this->gtin($input['gtin'] ?? null),
            'cfop_saida_padrao' => $this->digitsOrNull($input['cfop_saida_padrao'] ?? null, 4),
            'csosn' => $this->digitsOrNull($input['csosn'] ?? null, 3),
            'cst_icms' => $this->digitsOrNull($input['cst_icms'] ?? null, 3),
            'cst_pis' => $this->digitsOrNull($input['cst_pis'] ?? null, 2),
            'cst_cofins' => $this->digitsOrNull($input['cst_cofins'] ?? null, 2),
            'aliquota_icms' => $this->aliquota($input['aliquota_icms'] ?? null),
            'aliquota_pis' => $this->aliquota($input['aliquota_pis'] ?? null),
            'aliquota_cofins' => $this->aliquota($input['aliquota_cofins'] ?? null),
            'cst_cbs' => $this->digitsOrNull($input['cst_cbs'] ?? null, 3),
            'cclass_trib' => $this->digitsOrNull($input['cclass_trib'] ?? null, 6),
            'aliquota_cbs' => $this->aliquota($input['aliquota_cbs'] ?? null),
            'modelo_id' => $this->modeloIdOrNull($input['modelo_id'] ?? null),
            'estoqueavel' => (bool) ($input['estoqueavel'] ?? true),
            'ativo' => (bool) ($input['ativo'] ?? true),
        ]);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function atualizar(Produto $produto, array $input): Produto
    {
        if (array_key_exists('descricao', $input)) {
            $produto->descricao = trim((string) $input['descricao']);
        }
        if (array_key_exists('ncm', $input)) {
            $produto->ncm = $this->ncm((string) ($input['ncm'] ?? ''));
        }
        if (array_key_exists('cest', $input)) {
            $produto->cest = $this->digitsOrNull($input['cest'], 7);
        }
        foreach (['unidade_comercial', 'unidade_interna'] as $campo) {
            $nova = $input[$campo] ?? null;
            if ($nova !== null && UnidadeEtiqueta::ehRolo((string) $nova)
                && ! UnidadeEtiqueta::ehRolo((string) $produto->{$campo})
                && EstoqueVolume::query()->where('produto_id', $produto->id)->exists()) {
                throw ValidationException::withMessages([
                    $campo => 'Este produto é controlado em etiquetas. Use UN — os rolos são informados na observação da NF-e.',
                ]);
            }
        }
        if (array_key_exists('unidade_comercial', $input) && $input['unidade_comercial'] !== null) {
            $produto->unidade_comercial = strtoupper(trim((string) $input['unidade_comercial'])) ?: 'UN';
        }
        if (array_key_exists('unidade_interna', $input) && $input['unidade_interna'] !== null) {
            $produto->unidade_interna = strtoupper(trim((string) $input['unidade_interna'])) ?: 'UN';
        }
        if (array_key_exists('fator_conversao', $input) && $input['fator_conversao'] !== null) {
            $produto->fator_conversao = $this->fator($input['fator_conversao']);
        }
        if (array_key_exists('origem', $input) && $input['origem'] !== null) {
            $produto->origem = (int) $input['origem'];
        }
        foreach (self::FISCAL_KEYS as $key) {
            if (! array_key_exists($key, $input)) {
                continue;
            }
            $produto->{$key} = match ($key) {
                'gtin' => $this->gtin($input[$key]),
                'cfop_saida_padrao' => $this->digitsOrNull($input[$key], 4),
                'csosn' => $this->digitsOrNull($input[$key], 3),
                'cst_icms' => $this->digitsOrNull($input[$key], 3),
                'cst_pis', 'cst_cofins' => $this->digitsOrNull($input[$key], 2),
                'cst_cbs' => $this->digitsOrNull($input[$key], 3),
                'cclass_trib' => $this->digitsOrNull($input[$key], 6),
                'aliquota_icms', 'aliquota_pis', 'aliquota_cofins', 'aliquota_cbs' => $this->aliquota($input[$key]),
                default => $this->nullIfEmpty($input[$key]),
            };
        }
        if (array_key_exists('modelo_id', $input)) {
            $produto->modelo_id = $this->modeloIdOrNull($input['modelo_id']);
        }
        if (array_key_exists('estoqueavel', $input) && $input['estoqueavel'] !== null) {
            $produto->estoqueavel = (bool) $input['estoqueavel'];
        }
        if (array_key_exists('ativo', $input) && $input['ativo'] !== null) {
            $produto->ativo = (bool) $input['ativo'];
        }
        $produto->save();

        return $produto->fresh(['saldo', 'modelo']) ?? $produto;
    }

    /**
     * Resolve SKU via de-para (fornecedor+cProd), vínculo explícito ou cria novo.
     *
     * @param  array<string, mixed>  $item  preview item
     * @return array{produto: Produto, criado: bool, de_para: ProdutoFornecedorCodigo, vinculado: bool}
     */
    public function resolverDoItemXml(
        Parceiro $fornecedor,
        array $item,
        bool $estoqueavel,
        ?int $produtoIdForcado = null,
    ): array {
        $cProd = trim((string) ($item['c_prod'] ?? ''));
        if ($cProd === '') {
            $cProd = 'ITEM-'.((int) ($item['n_item'] ?? 0));
        }

        return DB::transaction(function () use ($fornecedor, $item, $estoqueavel, $cProd, $produtoIdForcado) {
            $map = ProdutoFornecedorCodigo::query()
                ->where('parceiro_id', $fornecedor->id)
                ->where('c_prod', $cProd)
                ->lockForUpdate()
                ->first();

            if ($produtoIdForcado !== null && $produtoIdForcado > 0) {
                return $this->vincularProdutoExistente(
                    $fornecedor,
                    $item,
                    $cProd,
                    $estoqueavel,
                    $produtoIdForcado,
                    $map,
                );
            }

            if ($map) {
                $produto = Produto::query()->lockForUpdate()->findOrFail($map->produto_id);
                $this->preencherLacunasFiscais($produto, $item, $estoqueavel);

                return ['produto' => $produto, 'criado' => false, 'de_para' => $map, 'vinculado' => false];
            }

            $produto = Produto::query()->create([
                'codigo' => $this->nextCodigo(),
                'descricao' => trim((string) ($item['x_prod'] ?? $cProd)) ?: $cProd,
                'ncm' => $this->ncm((string) ($item['ncm'] ?? '')),
                'cest' => $this->digitsOrNull($item['cest'] ?? null, 7),
                'unidade_comercial' => strtoupper(trim((string) ($item['u_com'] ?? 'UN'))) ?: 'UN',
                'unidade_interna' => strtoupper(trim((string) ($item['u_com'] ?? 'UN'))) ?: 'UN',
                'fator_conversao' => '1',
                'origem' => isset($item['origem']) && $item['origem'] !== '' ? (int) $item['origem'] : 0,
                'gtin' => $this->gtin($item['cean'] ?? null),
                'estoqueavel' => $estoqueavel,
                'ativo' => true,
            ]);

            $map = ProdutoFornecedorCodigo::query()->create([
                'parceiro_id' => $fornecedor->id,
                'produto_id' => $produto->id,
                'c_prod' => $cProd,
            ]);

            return ['produto' => $produto, 'criado' => true, 'de_para' => $map, 'vinculado' => false];
        });
    }

    /**
     * Sugestão de de-para / candidatos por NCM (conferência humana, sem gravar).
     *
     * @param  array<string, mixed>  $item
     * @return array{c_prod: string, de_para: ?array{produto_id:int, produto_codigo:string, produto_descricao:string, modelo_id:?int, modelo_codigo:?string, modelo_nome:?string}, candidatos: list<array{id:int, codigo:string, descricao:string, ncm:?string, modelo_id:?int}>}
     */
    public function sugerirParaItem(?Parceiro $fornecedor, array $item): array
    {
        $cProd = trim((string) ($item['c_prod'] ?? ''));
        if ($cProd === '') {
            $cProd = 'ITEM-'.((int) ($item['n_item'] ?? 0));
        }

        $dePara = null;
        if ($fornecedor) {
            $map = ProdutoFornecedorCodigo::query()
                ->where('parceiro_id', $fornecedor->id)
                ->where('c_prod', $cProd)
                ->first();
            if ($map) {
                $p = Produto::query()->with('modelo')->find($map->produto_id);
                if ($p) {
                    $dePara = [
                        'produto_id' => $p->id,
                        'produto_codigo' => $p->codigo,
                        'produto_descricao' => $p->descricao,
                        'modelo_id' => $p->modelo_id ? (int) $p->modelo_id : null,
                        'modelo_codigo' => $p->modelo?->codigo,
                        'modelo_nome' => $p->modelo?->nome,
                    ];
                }
            }
        }

        $ncm = $this->ncm((string) ($item['ncm'] ?? ''));
        $candidatos = [];
        if ($ncm) {
            $q = Produto::query()->where('ativo', true)->where('ncm', $ncm)->orderBy('codigo')->limit(12);
            if ($dePara) {
                $q->where('id', '!=', $dePara['produto_id']);
            }
            foreach ($q->get(['id', 'codigo', 'descricao', 'ncm', 'modelo_id']) as $p) {
                $candidatos[] = [
                    'id' => $p->id,
                    'codigo' => $p->codigo,
                    'descricao' => $p->descricao,
                    'ncm' => $p->ncm,
                    'modelo_id' => $p->modelo_id ? (int) $p->modelo_id : null,
                ];
            }
        }

        return [
            'c_prod' => $cProd,
            'de_para' => $dePara,
            'candidatos' => $candidatos,
        ];
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{produto: Produto, criado: bool, de_para: ProdutoFornecedorCodigo, vinculado: bool}
     */
    private function vincularProdutoExistente(
        Parceiro $fornecedor,
        array $item,
        string $cProd,
        bool $estoqueavel,
        int $produtoId,
        ?ProdutoFornecedorCodigo $map,
    ): array {
        $produto = Produto::query()->lockForUpdate()->find($produtoId);
        if (! $produto || ! $produto->ativo) {
            throw ValidationException::withMessages([
                'produto_id' => 'Produto #'.$produtoId.' não encontrado ou inativo.',
            ]);
        }

        if ($map && (int) $map->produto_id !== $produto->id) {
            throw ValidationException::withMessages([
                'produto_id' => 'cProd '.$cProd.' já está mapeado para outro SKU — ajuste o de-para antes de religar.',
            ]);
        }

        if (! $map) {
            $map = ProdutoFornecedorCodigo::query()->create([
                'parceiro_id' => $fornecedor->id,
                'produto_id' => $produto->id,
                'c_prod' => $cProd,
            ]);
        }

        $this->preencherLacunasFiscais($produto, $item, $estoqueavel);

        return ['produto' => $produto, 'criado' => false, 'de_para' => $map, 'vinculado' => true];
    }

    /**
     * @param  array<string, mixed>  $item
     */
    private function preencherLacunasFiscais(Produto $produto, array $item, bool $estoqueavel): void
    {
        if ($estoqueavel && ! $produto->estoqueavel) {
            $produto->estoqueavel = true;
        }
        $cest = $this->digitsOrNull($item['cest'] ?? null, 7);
        if ($cest && blank($produto->cest)) {
            $produto->cest = $cest;
        }
        if (isset($item['origem']) && $item['origem'] !== null && $item['origem'] !== ''
            && (int) $produto->origem === 0 && (int) $item['origem'] !== 0) {
            $produto->origem = (int) $item['origem'];
        }
        $gtin = $this->gtin($item['cean'] ?? null);
        if ($gtin && blank($produto->gtin)) {
            $produto->gtin = $gtin;
        }
        if ($produto->isDirty()) {
            $produto->save();
        }
    }

    private function nextCodigo(): string
    {
        return \App\Support\CodigoSequencia::next(
            'produto',
            'PRD-',
            5,
            fn () => \App\Support\CodigoSequencia::maxSufixo('produtos'),
        );
    }

    private function ncm(string $ncm): ?string
    {
        $d = Cnpj::onlyDigits($ncm);

        return $d === '' ? null : substr($d, 0, 8);
    }

    private function gtin(mixed $v): ?string
    {
        $s = strtoupper(trim((string) ($v ?? '')));
        if ($s === '' || $s === 'SEM GTIN') {
            return null;
        }
        $d = Cnpj::onlyDigits($s);

        return $d === '' ? null : substr($d, 0, 14);
    }

    private function digitsOrNull(mixed $v, int $max): ?string
    {
        $d = Cnpj::onlyDigits((string) ($v ?? ''));

        return $d === '' ? null : substr($d, 0, $max);
    }

    private function aliquota(mixed $v): ?string
    {
        if ($v === null || $v === '') {
            return null;
        }
        if (! is_numeric($v)) {
            return null;
        }

        return number_format((float) $v, 4, '.', '');
    }

    private function fator(mixed $v): string
    {
        $s = is_numeric($v) ? (string) $v : '1';
        if (bccomp($s, '0', 6) <= 0) {
            return '1.000000';
        }

        return number_format((float) $s, 6, '.', '');
    }

    private function nullIfEmpty(mixed $v): ?string
    {
        if ($v === null) {
            return null;
        }
        $s = trim((string) $v);

        return $s === '' ? null : $s;
    }

    private function modeloIdOrNull(mixed $v): ?int
    {
        if ($v === null || $v === '') {
            return null;
        }
        $id = (int) $v;
        if ($id <= 0) {
            return null;
        }
        if (! Modelo::query()->where('id', $id)->where('ativo', true)->exists()) {
            throw ValidationException::withMessages([
                'modelo_id' => 'Modelo #'.$id.' não encontrado ou inativo.',
            ]);
        }

        return $id;
    }
}
