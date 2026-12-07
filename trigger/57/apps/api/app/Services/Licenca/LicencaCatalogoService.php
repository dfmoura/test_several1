<?php

namespace App\Services\Licenca;

use App\Models\LicencaCatalogo;
use App\Models\User;

final class LicencaCatalogoService
{
    public function singleton(): LicencaCatalogo
    {
        $row = LicencaCatalogo::query()->orderBy('id')->first();
        if ($row) {
            return $row;
        }

        return LicencaCatalogo::query()->create([
            'valor_mensalidade' => number_format((float) config('literp.licenca.mensalidade_default', 200), 2, '.', ''),
            'valor_implantacao' => number_format((float) config('literp.licenca.implantacao_default', 500), 2, '.', ''),
            'ciclo' => 'MONTHLY',
            'descricao_mensalidade' => 'Mensalidade LITERP',
            'descricao_implantacao' => 'Implantação LITERP',
            'implantacao_cobrada' => false,
        ]);
    }

    /**
     * @param  array{valor_mensalidade?: mixed, valor_implantacao?: mixed, descricao_mensalidade?: string, descricao_implantacao?: string}  $data
     */
    public function atualizar(array $data, ?User $actor = null): LicencaCatalogo
    {
        $row = $this->singleton();
        $patch = [];
        if (array_key_exists('valor_mensalidade', $data)) {
            $patch['valor_mensalidade'] = number_format((float) $data['valor_mensalidade'], 2, '.', '');
        }
        if (array_key_exists('valor_implantacao', $data)) {
            $patch['valor_implantacao'] = number_format((float) $data['valor_implantacao'], 2, '.', '');
        }
        if (array_key_exists('descricao_mensalidade', $data) && is_string($data['descricao_mensalidade'])) {
            $patch['descricao_mensalidade'] = mb_substr(trim($data['descricao_mensalidade']), 0, 255);
        }
        if (array_key_exists('descricao_implantacao', $data) && is_string($data['descricao_implantacao'])) {
            $patch['descricao_implantacao'] = mb_substr(trim($data['descricao_implantacao']), 0, 255);
        }
        if ($actor) {
            $patch['atualizado_por_user_id'] = $actor->id;
        }
        $row->fill($patch)->save();

        return $row->fresh() ?? $row;
    }
}
