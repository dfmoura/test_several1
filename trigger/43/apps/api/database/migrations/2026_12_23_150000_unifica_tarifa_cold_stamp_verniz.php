<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A tarifa de cold com verniz existia com dois nomes. A tela editava "COLD STAMP +VERNIZ" e o
 * cálculo lia "COLD STAMP + VERNIZ". Fica um nome só, com o preço que estava na tela.
 * Perda zero na linha antiga é falha de carga (o nome não casava com a tabela de perdas):
 * nesse caso vale a perda que o cálculo já usa.
 * A linha antiga fica inativa: orçamento legado ainda acha o preço pelo nome gravado.
 */
return new class extends Migration
{
    private const ANTIGO = 'COLD STAMP +VERNIZ';

    private const CANONICO = 'COLD STAMP + VERNIZ';

    public function up(): void
    {
        DB::transaction(function () {
            $antigas = DB::table('orc_catalogo_acabamentos')
                ->where('nome', self::ANTIGO)
                ->whereNull('produto_id')
                ->where('ativo', true)
                ->get();

            foreach ($antigas as $antiga) {
                $valores = [
                    'preco_m2' => $antiga->preco_m2,
                    'ativo' => true,
                    'updated_at' => now(),
                ];
                $canonica = DB::table('orc_catalogo_acabamentos')
                    ->where('empresa_id', $antiga->empresa_id)
                    ->where('nome', self::CANONICO)
                    ->whereNull('produto_id')
                    ->first();

                if (! $canonica || (float) $antiga->perda_m2 > 0) {
                    $valores['perda_m2'] = $antiga->perda_m2;
                }

                if ($canonica) {
                    DB::table('orc_catalogo_acabamentos')->where('id', $canonica->id)->update($valores);
                } else {
                    DB::table('orc_catalogo_acabamentos')->insert($valores + [
                        'empresa_id' => $antiga->empresa_id,
                        'nome' => self::CANONICO,
                        'grupo_id' => $antiga->grupo_id,
                        'ordem' => $antiga->ordem,
                        'created_at' => now(),
                    ]);
                }

                DB::table('orc_catalogo_acabamentos')
                    ->where('id', $antiga->id)
                    ->update(['ativo' => false, 'updated_at' => now()]);
            }
        });
    }

    public function down(): void
    {
        DB::table('orc_catalogo_acabamentos')
            ->where('nome', self::ANTIGO)
            ->whereNull('produto_id')
            ->update(['ativo' => true, 'updated_at' => now()]);
    }
};
