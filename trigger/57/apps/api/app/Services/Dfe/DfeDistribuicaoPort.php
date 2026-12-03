<?php

namespace App\Services\Dfe;

use App\Models\Empresa;

/**
 * Canal NFeDistribuicaoDFe (Ambiente Nacional).
 * Implementações: local (sem SEFAZ) · homolog/prod (fatia seguinte).
 */
interface DfeDistribuicaoPort
{
    /**
     * @return array{
     *   ambiente: string,
     *   chamado: bool,
     *   mensagem: string,
     *   ult_nsu: int,
     *   max_nsu: int,
     *   documentos: list<array{nsu: int, schema: string, xml: string}>
     * }
     */
    public function distPorNsu(Empresa $empresa, int $ultNsu): array;
}
