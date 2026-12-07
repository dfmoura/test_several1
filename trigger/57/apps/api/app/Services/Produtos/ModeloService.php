<?php

namespace App\Services\Produtos;

use App\Models\Modelo;
use App\Models\Produto;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Catálogo de modelos comerciais (ADR_016) — select-or-create na entrada.
 */
final class ModeloService
{
    /**
     * @return \Illuminate\Support\Collection<int, Modelo>
     */
    public function listar(bool $somenteAtivos = true)
    {
        $q = Modelo::query()->orderBy('nome');
        if ($somenteAtivos) {
            $q->where('ativo', true);
        }

        return $q->get();
    }

    public function obter(int $id): Modelo
    {
        return Modelo::query()->findOrFail($id);
    }

    /**
     * @param  array{nome: string, ativo?: bool}  $input
     */
    public function criar(array $input): Modelo
    {
        $nome = trim((string) ($input['nome'] ?? ''));
        if ($nome === '') {
            throw ValidationException::withMessages(['nome' => 'Informe o nome do modelo.']);
        }

        $norm = $this->normalizar($nome);
        $existente = Modelo::query()->where('nome_normalizado', $norm)->first();
        if ($existente) {
            throw ValidationException::withMessages([
                'nome' => 'Já existe o modelo '.$existente->codigo.' ('.$existente->nome.').',
            ]);
        }

        return Modelo::query()->create([
            'codigo' => $this->nextCodigo(),
            'nome' => $nome,
            'nome_normalizado' => $norm,
            'ativo' => (bool) ($input['ativo'] ?? true),
        ]);
    }

    /**
     * Resolve modelo: id explícito, texto novo (reusa por nome_normalizado) ou null.
     *
     * @return array{modelo: ?Modelo, criado: bool}|null  null = humano não pediu modelo
     */
    public function resolver(?int $modeloId, ?string $modeloNovo): ?array
    {
        $temId = $modeloId !== null && $modeloId > 0;
        $nome = trim((string) ($modeloNovo ?? ''));
        $temNovo = $nome !== '';

        if (! $temId && ! $temNovo) {
            return null;
        }

        return DB::transaction(function () use ($temId, $modeloId, $temNovo, $nome) {
            if ($temId) {
                $modelo = Modelo::query()->lockForUpdate()->find($modeloId);
                if (! $modelo || ! $modelo->ativo) {
                    throw ValidationException::withMessages([
                        'modelo_id' => 'Modelo #'.$modeloId.' não encontrado ou inativo.',
                    ]);
                }

                return ['modelo' => $modelo, 'criado' => false];
            }

            $norm = $this->normalizar($nome);
            $modelo = Modelo::query()
                ->where('nome_normalizado', $norm)
                ->lockForUpdate()
                ->first();

            if ($modelo) {
                if (! $modelo->ativo) {
                    throw ValidationException::withMessages([
                        'modelo_novo' => 'Modelo "'.$modelo->nome.'" está inativo.',
                    ]);
                }

                return ['modelo' => $modelo, 'criado' => false];
            }

            $modelo = Modelo::query()->create([
                'codigo' => $this->nextCodigo(),
                'nome' => $nome,
                'nome_normalizado' => $norm,
                'ativo' => true,
            ]);

            return ['modelo' => $modelo, 'criado' => true];
        });
    }

    /**
     * Aplica modelo resolvido ao SKU (preenche lacuna ou atualiza se explícito).
     *
     * @param  array{modelo: Modelo, criado: bool}  $resolved
     */
    public function aplicarAoProduto(Produto $produto, array $resolved): Produto
    {
        $modelo = $resolved['modelo'];
        if ((int) ($produto->modelo_id ?? 0) === (int) $modelo->id) {
            return $produto;
        }

        $produto->modelo_id = $modelo->id;
        $produto->save();

        return $produto->fresh(['modelo']) ?? $produto;
    }

    /**
     * Na entrada, o modelo é por item (n_item). O SKU guarda só um default.
     * Se a mesma NF grava modelos distintos no mesmo SKU (mesmo cProd em várias linhas),
     * o 1º modelo atualiza o default do SKU; os demais ficam só no item — sem sobrescrever.
     *
     * @param  array{modelo: Modelo, criado: bool}  $resolved
     * @param  array<int, int>  $modeloSkuNesteDoc  produto_id => modelo_id já gravado neste prep/confirm
     * @return array{produto: Produto, gravou_sku: bool}
     */
    public function aplicarAoProdutoNaEntrada(Produto $produto, array $resolved, array &$modeloSkuNesteDoc): array
    {
        $modelo = $resolved['modelo'];
        $pid = (int) $produto->id;
        $mid = (int) $modelo->id;

        if (isset($modeloSkuNesteDoc[$pid]) && $modeloSkuNesteDoc[$pid] !== $mid) {
            return ['produto' => $produto, 'gravou_sku' => false];
        }

        $produto = $this->aplicarAoProduto($produto, $resolved);
        $modeloSkuNesteDoc[$pid] = $mid;

        return ['produto' => $produto, 'gravou_sku' => true];
    }

    public function normalizar(string $nome): string
    {
        $s = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $nome) ?? $nome), 'UTF-8');

        return $s;
    }

    private function nextCodigo(): string
    {
        return \App\Support\CodigoSequencia::next(
            'modelo',
            'MOD-',
            5,
            fn () => \App\Support\CodigoSequencia::maxSufixo('modelos'),
        );
    }
}
