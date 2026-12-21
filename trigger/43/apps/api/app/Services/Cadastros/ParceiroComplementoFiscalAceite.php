<?php

namespace App\Services\Cadastros;

use App\Models\Parceiro;
use App\Models\ParceiroFiscalHistorico;
use App\Services\Audit\AuditLogger;
use App\Services\Consulta\CepLookupService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Complemento fiscal do cliente no aceite do ORC.
 *
 * Não substitui ParceiroService (cadastro autenticado) nem o gate de NF-e.
 * Só preenche campo vazio da allowlist; IE informada permanece NAO_VERIFICADA.
 * IBGE, se faltar, tenta a consulta de CEP — o cliente não digita código IBGE.
 */
class ParceiroComplementoFiscalAceite
{
    public const MOTIVO_VIGENCIA = 'Complemento informado pelo cliente no aceite do orçamento';

    public function __construct(
        private readonly AuditLogger $audit,
        private readonly CepLookupService $cepLookup,
    ) {}

    /**
     * Aviso interno no envio da proposta. Não bloqueia o link.
     *
     * @return array{
     *   apto_cadastro: bool,
     *   apto_emissao_nfe: bool,
     *   pendencias: list<string>,
     *   pendencias_emissao: list<string>,
     *   aviso: string|null
     * }
     */
    public function dtoInterno(?Parceiro $parceiro): array
    {
        if ($parceiro === null) {
            return [
                'apto_cadastro' => false,
                'apto_emissao_nfe' => false,
                'pendencias' => ['Parceiro do orçamento'],
                'pendencias_emissao' => [],
                'aviso' => null,
            ];
        }

        $eval = ParceiroFiscalRules::evaluate($parceiro->attributesToFiscalArray());
        $aviso = null;
        if (
            (bool) $parceiro->papel_cliente
            && ParceiroFiscalRules::normalizeIe($parceiro->ie) === null
        ) {
            $aviso = 'IE em branco: o cadastro trata como não contribuinte. Confirme no cadastro se houver inscrição estadual.';
        }

        return [
            'apto_cadastro' => (bool) $eval['completo'],
            'apto_emissao_nfe' => (bool) $eval['apto_emissao_nfe'],
            'pendencias' => $eval['pendencias'],
            'pendencias_emissao' => $eval['pendencias_emissao'],
            'aviso' => $aviso,
        ];
    }

    /**
     * Cartão público pós-aceite. Sem jargão fiscal e sem campo já preenchido.
     *
     * @return array{
     *   precisa: bool,
     *   campos: array{ie: bool, finalidade: bool, email_xml: bool},
     *   sugestao_email: string|null
     * }
     */
    public function dtoPublico(?Parceiro $parceiro): array
    {
        $vazio = [
            'precisa' => false,
            'campos' => [
                'ie' => false,
                'finalidade' => false,
                'email_xml' => false,
            ],
            'sugestao_email' => null,
        ];

        if ($parceiro === null || ! (bool) $parceiro->papel_cliente) {
            return $vazio;
        }

        $eval = ParceiroFiscalRules::evaluate($parceiro->attributesToFiscalArray());
        $ie = ParceiroFiscalRules::normalizeIe($parceiro->ie);
        $pedeIe = $this->pendenciaIe($eval['pendencias']);
        $pedeFinalidade = trim((string) ($parceiro->finalidade ?? '')) === '';
        $pedeEmail = trim((string) ($parceiro->email_xml ?? '')) === '';

        $campos = [
            'ie' => $pedeIe,
            'finalidade' => $pedeFinalidade,
            'email_xml' => $pedeEmail,
        ];

        // IE em branco é “não contribuinte” nas regras atuais: só oferece no cartão
        // quando já há outro dado que o cliente precisa informar.
        if ($ie === null && ($pedeFinalidade || $pedeEmail || $pedeIe)) {
            $campos['ie'] = true;
        }

        $precisa = $campos['ie'] || $campos['finalidade'] || $campos['email_xml'];
        $sugestao = null;
        if ($pedeEmail) {
            $email = trim((string) ($parceiro->email ?? ''));
            $sugestao = $email !== '' ? $email : null;
        }

        return [
            'precisa' => $precisa,
            'campos' => $campos,
            'sugestao_email' => $sugestao,
        ];
    }

    /**
     * @param  array{ie?: mixed, finalidade?: mixed, email_xml?: mixed}  $data
     * @return array{
     *   precisa: bool,
     *   campos: array{ie: bool, finalidade: bool, email_xml: bool},
     *   sugestao_email: string|null
     * }
     */
    public function aplicar(Parceiro $parceiro, array $data): array
    {
        $parceiro->refresh();
        $dtoAntes = $this->dtoPublico($parceiro);
        if (! $dtoAntes['precisa']) {
            return $dtoAntes;
        }

        $incoming = [];
        if ($dtoAntes['campos']['ie'] && array_key_exists('ie', $data)) {
            $ie = ParceiroFiscalRules::normalizeIe($data['ie']);
            if ($ie !== null) {
                $incoming['ie'] = $ie;
            }
        }
        if ($dtoAntes['campos']['finalidade'] && array_key_exists('finalidade', $data)) {
            $finalidade = strtoupper(trim((string) ($data['finalidade'] ?? '')));
            if ($finalidade !== '') {
                if (! in_array($finalidade, ParceiroFiscalRules::FINALIDADES, true)) {
                    throw ValidationException::withMessages([
                        'finalidade' => ['Informe se a mercadoria é para revenda, industrialização ou uso e consumo.'],
                    ]);
                }
                $incoming['finalidade'] = $finalidade;
            }
        }
        if ($dtoAntes['campos']['email_xml'] && array_key_exists('email_xml', $data)) {
            $email = trim((string) ($data['email_xml'] ?? ''));
            if ($email !== '') {
                if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
                    throw ValidationException::withMessages([
                        'email_xml' => ['Informe um e-mail válido para envio da nota fiscal.'],
                    ]);
                }
                $incoming['email_xml'] = $email;
            }
        }

        if ($incoming === []) {
            throw ValidationException::withMessages([
                'complemento' => ['Informe ao menos um dado para a nota fiscal, ou pule esta etapa.'],
            ]);
        }

        $this->completarIbgeSeFaltar($parceiro);

        DB::transaction(function () use ($parceiro, $incoming) {
            $parceiro->refresh();
            $before = $parceiro->only([
                'ie', 'ind_ie_dest', 'ie_status', 'finalidade', 'consumidor_final', 'email_xml', 'ibge',
            ]);
            $beforeFiscal = $parceiro->only(ParceiroFiscalRules::vigenciaFields());

            $attrs = $incoming;
            if (array_key_exists('ie', $attrs)) {
                $sync = ParceiroFiscalRules::syncIeInd(['ie' => $attrs['ie']], $parceiro->getAttributes());
                $attrs['ie'] = $sync['ie'];
                $attrs['ind_ie_dest'] = $sync['ind_ie_dest'];
                $attrs['ie_status'] = $sync['ie_status'];
            }
            if (($attrs['finalidade'] ?? null) === 'USO_CONSUMO') {
                $attrs['consumidor_final'] = true;
            }

            $merged = array_merge($parceiro->attributesToFiscalArray(), $attrs);
            $eval = ParceiroFiscalRules::evaluate($merged);
            $attrs['cadastro_fiscal_completo'] = $eval['completo'];

            $parceiro->fill($attrs);
            $parceiro->save();
            $parceiro->refresh();

            $afterFiscal = $parceiro->only(ParceiroFiscalRules::vigenciaFields());
            if (ParceiroFiscalRules::fiscalChanged($beforeFiscal, $afterFiscal)) {
                $this->rotateFiscalHistorico($parceiro, self::MOTIVO_VIGENCIA);
            }

            $this->audit->log(
                'COMPLEMENTO_FISCAL_CLIENTE',
                'parceiro',
                $parceiro->id,
                $before,
                $parceiro->only([
                    'ie', 'ind_ie_dest', 'ie_status', 'finalidade', 'consumidor_final', 'email_xml', 'ibge',
                ]),
            );
        });

        return $this->dtoPublico($parceiro->fresh());
    }

    public function completarIbgeSeFaltar(Parceiro $parceiro): void
    {
        $ibge = preg_replace('/\D/', '', (string) ($parceiro->ibge ?? '')) ?: '';
        if (strlen($ibge) === 7) {
            return;
        }

        $cep = preg_replace('/\D/', '', (string) ($parceiro->cep ?? '')) ?: '';
        if (strlen($cep) !== 8) {
            return;
        }

        try {
            $consulta = $this->cepLookup->getCep($cep);
        } catch (\Throwable) {
            return;
        }

        $novo = preg_replace('/\D/', '', (string) ($consulta['ibge'] ?? '')) ?: '';
        if (strlen($novo) !== 7) {
            return;
        }

        $parceiro->ibge = $novo;
        $parceiro->save();
    }

    /**
     * @param  list<string>  $pendencias
     */
    private function pendenciaIe(array $pendencias): bool
    {
        foreach ($pendencias as $item) {
            if (str_contains($item, 'IE ') || str_starts_with($item, 'IE')) {
                return true;
            }
        }

        return false;
    }

    private function rotateFiscalHistorico(Parceiro $parceiro, string $motivo): void
    {
        $hoje = now()->toDateString();

        ParceiroFiscalHistorico::query()
            ->where('parceiro_id', $parceiro->id)
            ->whereNull('vigencia_fim')
            ->update(['vigencia_fim' => $hoje]);

        ParceiroFiscalHistorico::query()->create([
            'parceiro_id' => $parceiro->id,
            'vigencia_inicio' => $hoje,
            'vigencia_fim' => null,
            'ie' => $parceiro->ie,
            'im' => $parceiro->im,
            'ind_ie_dest' => $parceiro->ind_ie_dest,
            'ie_status' => $parceiro->ie_status,
            'regime' => $parceiro->regime,
            'finalidade' => $parceiro->finalidade,
            'consumidor_final' => (bool) $parceiro->consumidor_final,
            'suframa' => $parceiro->suframa,
            'area_incentivada' => (bool) $parceiro->area_incentivada,
            'motivo' => $motivo,
            'alterado_por' => null,
        ]);
    }
}
