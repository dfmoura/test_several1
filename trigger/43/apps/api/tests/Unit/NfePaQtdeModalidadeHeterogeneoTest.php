<?php

namespace Tests\Unit;

use App\Models\PaEmbalagem;
use App\Models\PaEmbalagemBobina;
use App\Services\Fiscal\NfePaQtdeModalidade;
use Illuminate\Support\Collection;
use Tests\TestCase;

class NfePaQtdeModalidadeHeterogeneoTest extends TestCase
{
    public function test_bobinas_heterogeneas_detectadas(): void
    {
        $emb = new PaEmbalagem([
            'qtde_bobinas' => 36,
            'qtde_etiquetas' => '35500',
            'etiq_por_rolo' => 1000,
        ]);
        $emb->setRelation('bobinas', new Collection([
            new PaEmbalagemBobina(['qtde_etiquetas' => '1000']),
            new PaEmbalagemBobina(['qtde_etiquetas' => '1000']),
            new PaEmbalagemBobina(['qtde_etiquetas' => '500']),
        ]));

        $svc = app(NfePaQtdeModalidade::class);
        $this->assertTrue($svc->bobinasHeterogeneas($emb));
    }

    public function test_aplicar_rolo_heterogeneo_vira_milheiro(): void
    {
        $emb = new PaEmbalagem([
            'qtde_bobinas' => 36,
            'qtde_etiquetas' => '35500',
            'etiq_por_rolo' => 1000,
        ]);
        $emb->setRelation('bobinas', new Collection([
            new PaEmbalagemBobina(['qtde_etiquetas' => '1000']),
            new PaEmbalagemBobina(['qtde_etiquetas' => '500']),
        ]));

        $svc = app(NfePaQtdeModalidade::class);
        $out = $svc->aplicarItem(
            [
                'familia_fiscal' => 'PA-ETQ',
                'qtde' => '35500.0000',
                'valor' => '2224.67',
                'unidade' => 'UN',
                'preco_unitario' => '0.0626667606',
            ],
            new Collection([$emb]),
            NfePaQtdeModalidade::MODO_ROLO,
        );

        $this->assertSame(NfePaQtdeModalidade::UNIDADE_MILHEIRO, $out['linha']['unidade']);
        $this->assertSame('35.5000', $out['linha']['qtde']);
    }
}
