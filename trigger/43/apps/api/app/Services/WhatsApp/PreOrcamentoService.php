<?php

namespace App\Services\WhatsApp;

use App\Models\Empresa;
use App\Models\Orcamento;
use App\Models\PreOrcamento;
use App\Models\User;
use App\Models\WhatsAppConversa;
use App\Services\Codigo\CodigoGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

class PreOrcamentoService
{
    public const ETIQ_POR_ROLO = 1000;

    public const MIN_ROLOS = 10;

    public function __construct(private readonly CodigoGenerator $codigoGenerator) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function abrir(Empresa $empresa, array $data): PreOrcamento
    {
        $conversa = trim((string) ($data['conversa_ref'] ?? ''));
        if ($conversa !== '') {
            $existente = PreOrcamento::query()
                ->where('empresa_id', $empresa->id)
                ->where('conversa_ref', $conversa)
                ->first();
            if ($existente) {
                return $existente;
            }
        }

        $rolos = isset($data['quantidade_rolos']) ? (int) $data['quantidade_rolos'] : null;
        if ($rolos !== null && $rolos < self::MIN_ROLOS) {
            throw ValidationException::withMessages([
                'quantidade_rolos' => ['A tiragem mínima é 10 rolos.'],
            ]);
        }

        $whatsapp = WhatsAppParceiroService::telefone($data['whatsapp'] ?? '');
        if ($whatsapp === '') {
            throw ValidationException::withMessages([
                'whatsapp' => ['WhatsApp obrigatório.'],
            ]);
        }

        return DB::transaction(function () use ($empresa, $data, $conversa, $rolos, $whatsapp) {
            $pre = PreOrcamento::query()->create([
                'empresa_id' => $empresa->id,
                'codigo' => $this->proximoCodigo($empresa),
                'parceiro_id' => $data['parceiro_id'] ?? null,
                'status' => PreOrcamento::STATUS_ABERTO,
                'origem' => 'WHATSAPP',
                'conversa_ref' => $conversa !== '' ? $conversa : null,
                'whatsapp' => $whatsapp,
                'contato_nome' => $data['contato_nome'] ?? null,
                'uso_etiqueta' => $data['uso_etiqueta'] ?? null,
                'tamanho_texto' => $data['tamanho_texto'] ?? null,
                'largura_mm' => $data['largura_mm'] ?? null,
                'altura_mm' => $data['altura_mm'] ?? null,
                'quantidade_rolos' => $rolos,
                'etiq_por_rolo' => self::ETIQ_POR_ROLO,
                'arte_link' => $data['arte_link'] ?? null,
                'texto_original' => $data['texto_original'] ?? null,
                'pendencias' => $data['pendencias'] ?? [
                    'faca', 'papel', 'cores', 'acabamento', 'tubete', 'maquina', 'colunas', 'saida_etiqueta',
                ],
                'cadastro_snapshot' => $data['cadastro_snapshot'] ?? null,
                'conversa_snapshot' => $data['conversa_snapshot'] ?? null,
            ]);

            if (! empty($data['arte_origem'])) {
                $this->gravarArte($pre, (string) $data['arte_origem'], (string) ($data['arte_mime'] ?? 'image/jpeg'), (string) ($data['arte_nome'] ?? 'arte'));
            }

            return $pre->fresh(['parceiro']);
        });
    }

    public function vincular(PreOrcamento $pre, Orcamento $orcamento): PreOrcamento
    {
        if ((int) $orcamento->empresa_id !== (int) $pre->empresa_id) {
            throw ValidationException::withMessages([
                'orcamento_id' => ['Orçamento de outra empresa.'],
            ]);
        }
        if (in_array($pre->status, [PreOrcamento::STATUS_CONVERTIDO, PreOrcamento::STATUS_CANCELADO], true)) {
            throw ValidationException::withMessages([
                'status' => ['Este pré-orçamento não pode mais ser vinculado.'],
            ]);
        }
        if (! $pre->parceiro_id) {
            throw ValidationException::withMessages([
                'parceiro_id' => ['Confira o cadastro do cliente antes de vincular o orçamento.'],
            ]);
        }
        if ((int) $orcamento->parceiro_id !== (int) $pre->parceiro_id) {
            throw ValidationException::withMessages([
                'orcamento_id' => ['O orçamento precisa ser do mesmo parceiro.'],
            ]);
        }

        $pre->orcamento_id = $orcamento->id;
        $pre->status = PreOrcamento::STATUS_CONVERTIDO;
        $pre->save();

        return $pre->fresh(['parceiro', 'orcamento']);
    }

    /**
     * Liga o orçamento recém-gravado. Falha de vínculo não desfaz o orçamento.
     */
    public function vincularAposCriar(int $preOrcamentoId, Orcamento $orcamento): ?string
    {
        $pre = PreOrcamento::query()
            ->where('empresa_id', $orcamento->empresa_id)
            ->whereKey($preOrcamentoId)
            ->first();
        if ($pre === null) {
            return 'Pré-orçamento não encontrado nesta empresa. O orçamento foi gravado.';
        }

        try {
            $this->vincular($pre, $orcamento);
        } catch (ValidationException $e) {
            return collect($e->errors())->flatten()->first() ?: 'Não foi possível vincular o pré-orçamento.';
        }

        return null;
    }

    public function assumir(PreOrcamento $pre, User $user): PreOrcamento
    {
        $pre->status = PreOrcamento::STATUS_EM_ATENDIMENTO;
        $pre->assumido_em = now();
        $pre->assumido_por = $user->id;
        $pre->save();
        $this->conversa($pre)?->pausar('comercial');

        return $pre->fresh(['parceiro', 'orcamento']);
    }

    public function encerrarAtendimento(PreOrcamento $pre): PreOrcamento
    {
        if ($pre->status === PreOrcamento::STATUS_EM_ATENDIMENTO) {
            $pre->status = $pre->orcamento_id ? PreOrcamento::STATUS_CONVERTIDO : PreOrcamento::STATUS_ABERTO;
            $pre->save();
        }
        $this->conversa($pre)?->retomar();

        return $pre->fresh(['parceiro', 'orcamento']);
    }

    public function cancelar(PreOrcamento $pre): PreOrcamento
    {
        if ($pre->status === PreOrcamento::STATUS_CONVERTIDO) {
            throw ValidationException::withMessages([
                'status' => ['Pré-orçamento já convertido.'],
            ]);
        }
        $pre->status = PreOrcamento::STATUS_CANCELADO;
        $pre->save();

        return $pre;
    }

    /**
     * @return array<string, mixed>
     */
    public function apresentar(PreOrcamento $pre): array
    {
        $pre->loadMissing(['parceiro', 'orcamento']);

        return [
            'id' => $pre->id,
            'codigo' => $pre->codigo,
            'status' => $pre->status,
            'origem' => $pre->origem,
            'conversa_ref' => $pre->conversa_ref,
            'whatsapp' => $pre->whatsapp,
            'contato_nome' => $pre->contato_nome,
            'uso_etiqueta' => $pre->uso_etiqueta,
            'tamanho_texto' => $pre->tamanho_texto,
            'largura_mm' => $pre->largura_mm,
            'altura_mm' => $pre->altura_mm,
            'quantidade_rolos' => $pre->quantidade_rolos,
            'etiq_por_rolo' => $pre->etiq_por_rolo,
            'arte_link' => $pre->arte_link,
            'tem_arte' => filled($pre->arte_path),
            'arte_nome' => $pre->arte_nome,
            'texto_original' => $pre->texto_original,
            'pendencias' => $pre->pendencias,
            'cadastro_snapshot' => $pre->cadastro_snapshot,
            'conversa_snapshot' => $pre->conversa_snapshot,
            'parceiro' => $pre->parceiro ? [
                'id' => $pre->parceiro->id,
                'codigo' => $pre->parceiro->codigo,
                'nome' => $pre->parceiro->razao_social,
                'is_prospect' => (bool) $pre->parceiro->is_prospect,
            ] : null,
            'orcamento' => $pre->orcamento ? [
                'id' => $pre->orcamento->id,
                'codigo' => $pre->orcamento->codigo,
                'status' => $pre->orcamento->status,
            ] : null,
            'assumido_em' => optional($pre->assumido_em)?->toIso8601String(),
            'created_at' => optional($pre->created_at)?->toIso8601String(),
            'updated_at' => optional($pre->updated_at)?->toIso8601String(),
        ];
    }

    private function gravarArte(PreOrcamento $pre, string $origem, string $mime, string $nome): void
    {
        $disco = Storage::disk('local');
        if (! $disco->exists($origem)) {
            return;
        }
        $path = 'pre-orc-artes/'.$pre->empresa_id.'/'.$pre->id.'.'.pathinfo($origem, PATHINFO_EXTENSION);
        $disco->copy($origem, $path);
        $pre->arte_path = $path;
        $pre->arte_mime = $mime;
        $pre->arte_nome = mb_substr($nome, 0, 180);
        $pre->save();
    }

    private function proximoCodigo(Empresa $empresa): string
    {
        return $this->codigoGenerator->nextCode($empresa->id, 'PRE-'.now()->format('Y'), 5);
    }

    private function conversa(PreOrcamento $pre): ?WhatsAppConversa
    {
        return WhatsAppConversa::query()
            ->where('empresa_id', $pre->empresa_id)
            ->where('whatsapp', WhatsAppParceiroService::telefone($pre->whatsapp))
            ->first();
    }
}
