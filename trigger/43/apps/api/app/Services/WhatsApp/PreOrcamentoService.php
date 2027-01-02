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

        $quantidade = isset($data['quantidade']) ? (int) $data['quantidade'] : null;
        $unidade = in_array($data['quantidade_unidade'] ?? null, ['etiquetas', 'rolos'], true)
            ? (string) $data['quantidade_unidade']
            : null;
        if ($quantidade !== null && ($quantidade < 1 || $unidade === null)) {
            throw ValidationException::withMessages([
                'quantidade' => ['Informe a quantidade e se ela está em etiquetas ou em rolos.'],
            ]);
        }
        $rolos = $unidade === 'rolos' ? $quantidade : (isset($data['quantidade_rolos']) ? (int) $data['quantidade_rolos'] : null);
        $cores = isset($data['cores']) ? (int) $data['cores'] : null;
        if ($cores !== null && ($cores < 1 || $cores > 12)) {
            $cores = null;
        }

        $whatsapp = WhatsAppParceiroService::telefone($data['whatsapp'] ?? '');
        if ($whatsapp === '') {
            throw ValidationException::withMessages([
                'whatsapp' => ['WhatsApp obrigatório.'],
            ]);
        }

        $itens = $this->normalizarItens($data['itens'] ?? null);
        if ($itens !== []) {
            $primeiro = $itens[0];
            $data['uso_etiqueta'] = $primeiro['uso_etiqueta'] ?? ($data['uso_etiqueta'] ?? null);
            $data['tamanho_texto'] = $primeiro['tamanho_texto'] ?? ($data['tamanho_texto'] ?? null);
            $data['largura_mm'] = $primeiro['largura_mm'] ?? ($data['largura_mm'] ?? null);
            $data['altura_mm'] = $primeiro['altura_mm'] ?? ($data['altura_mm'] ?? null);
            $data['material'] = $primeiro['material'] ?? ($data['material'] ?? null);
            $data['cores'] = $primeiro['cores'] ?? ($data['cores'] ?? null);
            $data['acabamento'] = array_key_exists('acabamento', $primeiro) ? $primeiro['acabamento'] : ($data['acabamento'] ?? null);
            $data['acabamento_texto'] = $primeiro['acabamento_texto'] ?? ($data['acabamento_texto'] ?? null);
            $todosModelos = [];
            foreach ($itens as $item) {
                foreach ($item['modelos'] ?? [] as $modelo) {
                    $todosModelos[] = $modelo;
                }
            }
            $soma = $this->somaEtiquetas($todosModelos);
            if ($soma !== null) {
                $quantidade = $soma;
                $unidade = 'etiquetas';
                $rolos = null;
            } elseif (($primeiro['modelos'][0]['quantidade'] ?? null) !== null) {
                $quantidade = (int) $primeiro['modelos'][0]['quantidade'];
                $unidade = in_array($primeiro['modelos'][0]['quantidade_unidade'] ?? null, ['etiquetas', 'rolos'], true)
                    ? (string) $primeiro['modelos'][0]['quantidade_unidade']
                    : $unidade;
                $rolos = $unidade === 'rolos' ? $quantidade : null;
            }
            $cores = isset($data['cores']) ? (int) $data['cores'] : null;
            if ($cores !== null && ($cores < 1 || $cores > 12)) {
                $cores = null;
            }
        }

        return DB::transaction(function () use ($empresa, $data, $conversa, $quantidade, $unidade, $rolos, $cores, $whatsapp, $itens) {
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
                'quantidade' => $quantidade,
                'quantidade_unidade' => $unidade,
                'quantidade_texto' => isset($data['quantidade_texto']) ? mb_substr((string) $data['quantidade_texto'], 0, 80) : null,
                'material' => in_array($data['material'] ?? null, ['plastico', 'papel'], true) ? $data['material'] : null,
                'cores' => $cores,
                'acabamento' => array_key_exists('acabamento', $data) && $data['acabamento'] !== null ? (bool) $data['acabamento'] : null,
                'acabamento_texto' => isset($data['acabamento_texto']) ? mb_substr((string) $data['acabamento_texto'], 0, 180) : null,
                'itens' => $itens !== [] ? $itens : null,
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

            if ($itens !== []) {
                $this->gravarArtesDosItens($pre, $itens);
            } elseif (! empty($data['arte_origem'])) {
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
            'quantidade' => $pre->quantidade,
            'quantidade_unidade' => $pre->quantidade_unidade,
            'quantidade_texto' => $pre->quantidade_texto,
            'quantidade_rotulo' => self::rotuloQuantidade($pre),
            'quantidade_etiquetas' => self::etiquetasParaOrcamento($pre),
            'material' => $pre->material,
            'cores' => $pre->cores,
            'acabamento' => $pre->acabamento,
            'acabamento_texto' => $pre->acabamento_texto,
            'itens' => $this->apresentarItens($pre),
            'quantidade_rolos' => $pre->quantidade_rolos,
            'etiq_por_rolo' => $pre->etiq_por_rolo,
            'arte_link' => $pre->arte_link,
            'tem_arte' => filled($pre->arte_path) || $this->itensTemArte($pre),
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

    public static function rotuloQuantidade(PreOrcamento $pre): ?string
    {
        if ($pre->quantidade && $pre->quantidade_unidade === 'rolos') {
            return number_format($pre->quantidade, 0, ',', '.').' '.($pre->quantidade === 1 ? 'rolo' : 'rolos');
        }
        if ($pre->quantidade && $pre->quantidade_unidade === 'etiquetas') {
            return number_format($pre->quantidade, 0, ',', '.').' etiquetas';
        }
        if ($pre->quantidade_rolos) {
            $etiquetas = $pre->quantidade_rolos * max(1, (int) $pre->etiq_por_rolo);

            return $pre->quantidade_rolos.' rolos ('.number_format($etiquetas, 0, ',', '.').' etiquetas)';
        }

        return $pre->quantidade_texto;
    }

    /** Quantidade em etiquetas só quando dá para saber sem inventar o rolo. */
    public static function etiquetasParaOrcamento(PreOrcamento $pre): ?int
    {
        if ($pre->quantidade && $pre->quantidade_unidade === 'etiquetas') {
            return $pre->quantidade;
        }
        if (! $pre->quantidade && $pre->quantidade_rolos && $pre->etiq_por_rolo) {
            return $pre->quantidade_rolos * $pre->etiq_por_rolo;
        }

        return null;
    }

    private function gravarArte(PreOrcamento $pre, string $origem, string $mime, string $nome): void
    {
        $path = $this->copiarArte($pre, $origem, '0-0');
        if ($path === null) {
            return;
        }
        $pre->arte_path = $path;
        $pre->arte_mime = $mime;
        $pre->arte_nome = mb_substr($nome, 0, 180);
        $pre->save();
    }

    /**
     * @param  list<array<string, mixed>>  $itens
     */
    private function gravarArtesDosItens(PreOrcamento $pre, array $itens): void
    {
        $primeira = true;
        foreach ($itens as $i => $item) {
            foreach (($item['modelos'] ?? []) as $j => $modelo) {
                $origem = (string) ($modelo['arte_origem'] ?? '');
                if ($origem === '') {
                    continue;
                }
                $path = $this->copiarArte($pre, $origem, $i.'-'.$j);
                if ($path === null) {
                    continue;
                }
                $itens[$i]['modelos'][$j]['arte_path'] = $path;
                $itens[$i]['modelos'][$j]['arte_mime'] = (string) ($modelo['arte_mime'] ?? 'image/jpeg');
                $itens[$i]['modelos'][$j]['arte_nome'] = mb_substr((string) ($modelo['arte_nome'] ?? 'arte'), 0, 180);
                unset($itens[$i]['modelos'][$j]['arte_origem']);
                if ($primeira) {
                    $pre->arte_path = $path;
                    $pre->arte_mime = $itens[$i]['modelos'][$j]['arte_mime'];
                    $pre->arte_nome = $itens[$i]['modelos'][$j]['arte_nome'];
                    $primeira = false;
                }
            }
        }
        $pre->itens = $itens;
        $pre->save();
    }

    private function copiarArte(PreOrcamento $pre, string $origem, string $sufixo): ?string
    {
        $disco = Storage::disk('local');
        if (! $disco->exists($origem)) {
            return null;
        }
        $ext = pathinfo($origem, PATHINFO_EXTENSION) ?: 'jpg';
        $path = 'pre-orc-artes/'.$pre->empresa_id.'/'.$pre->id.'-'.$sufixo.'.'.$ext;
        $disco->copy($origem, $path);

        return $path;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function normalizarItens(mixed $itens): array
    {
        if (! is_array($itens)) {
            return [];
        }
        $saida = [];
        foreach (array_values($itens) as $item) {
            if (! is_array($item)) {
                continue;
            }
            $modelos = [];
            foreach (array_values(is_array($item['modelos'] ?? null) ? $item['modelos'] : []) as $modelo) {
                if (! is_array($modelo)) {
                    continue;
                }
                $qtd = isset($modelo['quantidade']) ? (int) $modelo['quantidade'] : null;
                $unidade = in_array($modelo['quantidade_unidade'] ?? null, ['etiquetas', 'rolos'], true)
                    ? (string) $modelo['quantidade_unidade']
                    : null;
                $modelos[] = [
                    'nome' => mb_substr(trim((string) ($modelo['nome'] ?? 'Arte')), 0, 120) ?: 'Arte',
                    'quantidade' => $qtd && $qtd > 0 ? $qtd : null,
                    'quantidade_unidade' => $unidade,
                    'quantidade_texto' => isset($modelo['quantidade_texto']) ? mb_substr((string) $modelo['quantidade_texto'], 0, 80) : null,
                    'arte_origem' => $modelo['arte_origem'] ?? null,
                    'arte_mime' => $modelo['arte_mime'] ?? null,
                    'arte_nome' => $modelo['arte_nome'] ?? null,
                    'arte_link' => $modelo['arte_link'] ?? null,
                    'arte_pendente' => $modelo['arte_pendente'] ?? null,
                ];
            }
            if ($modelos === []) {
                continue;
            }
            $cores = isset($item['cores']) ? (int) $item['cores'] : null;
            $saida[] = [
                'uso_etiqueta' => $item['uso_etiqueta'] ?? null,
                'tamanho_texto' => $item['tamanho_texto'] ?? null,
                'largura_mm' => $item['largura_mm'] ?? null,
                'altura_mm' => $item['altura_mm'] ?? null,
                'material' => in_array($item['material'] ?? null, ['plastico', 'papel'], true) ? $item['material'] : null,
                'cores' => $cores !== null && $cores >= 1 && $cores <= 12 ? $cores : null,
                'acabamento' => array_key_exists('acabamento', $item) && $item['acabamento'] !== null ? (bool) $item['acabamento'] : null,
                'acabamento_texto' => isset($item['acabamento_texto']) ? mb_substr((string) $item['acabamento_texto'], 0, 180) : null,
                'modelos' => $modelos,
            ];
        }

        return $saida;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function apresentarItens(PreOrcamento $pre): array
    {
        $itens = is_array($pre->itens) ? $pre->itens : [];
        if ($itens === []) {
            $itens = [[
                'uso_etiqueta' => $pre->uso_etiqueta,
                'tamanho_texto' => $pre->tamanho_texto,
                'largura_mm' => $pre->largura_mm,
                'altura_mm' => $pre->altura_mm,
                'material' => $pre->material,
                'cores' => $pre->cores,
                'acabamento' => $pre->acabamento,
                'acabamento_texto' => $pre->acabamento_texto,
                'modelos' => [[
                    'nome' => $pre->arte_nome ?: 'Arte',
                    'quantidade' => $pre->quantidade ?: $pre->quantidade_rolos,
                    'quantidade_unidade' => $pre->quantidade_unidade ?: ($pre->quantidade_rolos ? 'rolos' : null),
                    'quantidade_texto' => $pre->quantidade_texto,
                    'arte_path' => $pre->arte_path,
                    'arte_nome' => $pre->arte_nome,
                    'arte_link' => $pre->arte_link,
                    'arte_pendente' => $pre->arte_path || $pre->arte_link ? null : 'pendente',
                ]],
            ]];
        }

        $saida = [];
        foreach (array_values($itens) as $i => $item) {
            $modelos = [];
            foreach (array_values(is_array($item['modelos'] ?? null) ? $item['modelos'] : []) as $j => $modelo) {
                $qtd = isset($modelo['quantidade']) ? (int) $modelo['quantidade'] : null;
                $unidade = $modelo['quantidade_unidade'] ?? null;
                $modelos[] = [
                    'ordem' => $j + 1,
                    'nome' => $modelo['nome'] ?? 'Arte',
                    'quantidade' => $qtd,
                    'quantidade_unidade' => $unidade,
                    'quantidade_texto' => $modelo['quantidade_texto'] ?? null,
                    'quantidade_rotulo' => $this->rotuloModelo($qtd, is_string($unidade) ? $unidade : null, $modelo['quantidade_texto'] ?? null),
                    'quantidade_etiquetas' => $unidade === 'etiquetas' ? $qtd : null,
                    'tem_arte' => filled($modelo['arte_path'] ?? null) || ($i === 0 && $j === 0 && filled($pre->arte_path)),
                    'arte_nome' => $modelo['arte_nome'] ?? null,
                    'arte_link' => $modelo['arte_link'] ?? null,
                    'arte_pendente' => $modelo['arte_pendente'] ?? null,
                ];
            }
            $soma = $this->somaEtiquetas($item['modelos'] ?? []);
            $saida[] = [
                'ordem' => $i + 1,
                'uso_etiqueta' => $item['uso_etiqueta'] ?? null,
                'tamanho_texto' => $item['tamanho_texto'] ?? null,
                'largura_mm' => $item['largura_mm'] ?? null,
                'altura_mm' => $item['altura_mm'] ?? null,
                'material' => $item['material'] ?? null,
                'cores' => $item['cores'] ?? null,
                'acabamento' => array_key_exists('acabamento', $item) ? $item['acabamento'] : null,
                'acabamento_texto' => $item['acabamento_texto'] ?? null,
                'quantidade_etiquetas' => $soma,
                'quantidade_rotulo' => $soma !== null
                    ? number_format($soma, 0, ',', '.').' etiquetas'
                    : (($modelos[0]['quantidade_rotulo'] ?? null)),
                'modelos' => $modelos,
            ];
        }

        return $saida;
    }

    public function arteDoItem(PreOrcamento $pre, int $item, int $modelo): ?array
    {
        $itens = is_array($pre->itens) ? array_values($pre->itens) : [];
        $alvo = $itens[$item]['modelos'][$modelo] ?? null;
        if (is_array($alvo) && filled($alvo['arte_path'] ?? null)) {
            return [
                'path' => $alvo['arte_path'],
                'mime' => $alvo['arte_mime'] ?? 'application/octet-stream',
                'nome' => $alvo['arte_nome'] ?? 'arte',
            ];
        }
        if ($item === 0 && $modelo === 0 && filled($pre->arte_path)) {
            return [
                'path' => $pre->arte_path,
                'mime' => $pre->arte_mime ?: 'application/octet-stream',
                'nome' => $pre->arte_nome ?: 'arte',
            ];
        }

        return null;
    }

    private function itensTemArte(PreOrcamento $pre): bool
    {
        foreach (is_array($pre->itens) ? $pre->itens : [] as $item) {
            foreach (($item['modelos'] ?? []) as $modelo) {
                if (filled($modelo['arte_path'] ?? null)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  list<array<string, mixed>>  $modelos
     */
    private function somaEtiquetas(array $modelos): ?int
    {
        if ($modelos === []) {
            return null;
        }
        $soma = 0;
        foreach ($modelos as $modelo) {
            if (($modelo['quantidade_unidade'] ?? null) !== 'etiquetas' || empty($modelo['quantidade'])) {
                return null;
            }
            $soma += (int) $modelo['quantidade'];
        }

        return $soma;
    }

    private function rotuloModelo(?int $quantidade, ?string $unidade, mixed $texto): ?string
    {
        if ($quantidade && $unidade === 'rolos') {
            return number_format($quantidade, 0, ',', '.').' '.($quantidade === 1 ? 'rolo' : 'rolos');
        }
        if ($quantidade && $unidade === 'etiquetas') {
            return number_format($quantidade, 0, ',', '.').' etiquetas';
        }

        return is_string($texto) && $texto !== '' ? $texto : null;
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
