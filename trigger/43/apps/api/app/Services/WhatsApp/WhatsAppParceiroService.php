<?php

namespace App\Services\WhatsApp;

use App\Models\Empresa;
use App\Models\Orcamento;
use App\Models\Parceiro;
use App\Models\ParceiroContato;
use App\Services\Cadastros\EmpresaFiscalRules;
use App\Services\Cadastros\ParceiroService;
use App\Support\TelefoneBr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class WhatsAppParceiroService
{
    public function __construct(private readonly ParceiroService $parceiroService) {}

    /**
     * @return array{situacao: string, parceiros: list<array<string, mixed>>}
     */
    public function buscarPorWhatsApp(Empresa $empresa, string $whatsapp): array
    {
        $canon = self::telefone($whatsapp);
        if ($canon === '' || strlen($canon) < 10) {
            return ['situacao' => 'novo', 'parceiros' => []];
        }

        $ids = [];
        $parceiros = Parceiro::query()
            ->where('empresa_id', $empresa->id)
            ->where(function ($q) {
                $q->whereNotNull('whatsapp')->orWhereNotNull('telefone');
            })
            ->get(['id', 'whatsapp', 'telefone']);

        foreach ($parceiros as $parceiro) {
            if ($this->mesmoTelefone($canon, $parceiro->whatsapp) || $this->mesmoTelefone($canon, $parceiro->telefone)) {
                $ids[$parceiro->id] = true;
            }
        }

        $contatos = ParceiroContato::query()
            ->whereIn('parceiro_id', Parceiro::query()->where('empresa_id', $empresa->id)->select('id'))
            ->where(function ($q) {
                $q->whereNotNull('whatsapp')->orWhereNotNull('telefone');
            })
            ->get(['parceiro_id', 'whatsapp', 'telefone']);

        foreach ($contatos as $contato) {
            if ($this->mesmoTelefone($canon, $contato->whatsapp) || $this->mesmoTelefone($canon, $contato->telefone)) {
                $ids[$contato->parceiro_id] = true;
            }
        }

        $encontrados = Parceiro::query()
            ->where('empresa_id', $empresa->id)
            ->whereIn('id', array_keys($ids))
            ->orderBy('id')
            ->get();

        $lista = $encontrados->map(fn (Parceiro $p) => $this->resumo($p))->values()->all();

        // No modo teste, colaboradores e fornecedores simulam um cliente novo.
        if (strtolower(trim((string) config('erp.whatsapp_atendimento.modo'))) === 'teste') {
            $lista = array_values(array_filter($lista, fn (array $p) => $p['comercial']));
        }

        return [
            'situacao' => $lista === [] ? 'novo' : (count($lista) > 1 ? 'ambiguo' : 'existente'),
            'parceiros' => $lista,
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function buscarPorDocumento(Empresa $empresa, string $documento): ?array
    {
        $digits = preg_replace('/\D/', '', $documento) ?? '';
        if ($digits === '') {
            return null;
        }

        $parceiro = Parceiro::query()
            ->where('empresa_id', $empresa->id)
            ->where('cnpj_cpf', $digits)
            ->first();

        return $parceiro ? $this->resumo($parceiro) : null;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function gravar(Empresa $empresa, array $data): array
    {
        $whatsapp = self::telefone($data['whatsapp'] ?? null) ?: null;
        $documento = preg_replace('/\D/', '', (string) ($data['cnpj_cpf'] ?? '')) ?? '';
        $documento = $documento !== '' ? $documento : null;

        if ($documento !== null) {
            $ok = strlen($documento) === 11
                ? EmpresaFiscalRules::isValidCpf($documento)
                : (strlen($documento) === 14 && EmpresaFiscalRules::isValidCnpj($documento));
            if (! $ok) {
                throw ValidationException::withMessages([
                    'cnpj_cpf' => ['Informe um CPF ou CNPJ válido.'],
                ]);
            }

            $existenteDoc = Parceiro::query()
                ->where('empresa_id', $empresa->id)
                ->where('cnpj_cpf', $documento)
                ->first();
            if ($existenteDoc) {
                $porZap = $whatsapp ? $this->buscarPorWhatsApp($empresa, $whatsapp) : ['parceiros' => []];
                $idsZap = array_column($porZap['parceiros'], 'id');
                if (! in_array($existenteDoc->id, $idsZap, true)) {
                    return [
                        'conflito' => true,
                        'motivo' => 'documento_de_outro_parceiro',
                        'parceiro' => $this->resumo($existenteDoc),
                    ];
                }

                $this->completar($existenteDoc, $data, $whatsapp);

                return ['conflito' => false, 'parceiro' => $this->resumo($existenteDoc->fresh())];
            }
        }

        if ($whatsapp) {
            $porZap = $this->buscarPorWhatsApp($empresa, $whatsapp);
            if ($porZap['situacao'] === 'ambiguo') {
                return [
                    'conflito' => true,
                    'motivo' => 'whatsapp_ambiguo',
                    'parceiros' => $porZap['parceiros'],
                ];
            }
            if ($porZap['situacao'] === 'existente') {
                $parceiro = Parceiro::query()->findOrFail($porZap['parceiros'][0]['id']);
                $this->completar($parceiro, $data, $whatsapp);

                return ['conflito' => false, 'parceiro' => $this->resumo($parceiro->fresh())];
            }
        }

        $nome = trim((string) ($data['nome'] ?? $data['razao_social'] ?? ''));
        $municipio = trim((string) ($data['municipio'] ?? ''));
        $uf = strtoupper(trim((string) ($data['uf'] ?? '')));
        if ($nome === '' || $municipio === '' || strlen($uf) !== 2) {
            throw ValidationException::withMessages([
                'cadastro' => ['Nome, cidade e UF são obrigatórios para abrir o cadastro.'],
            ]);
        }

        $parceiro = $this->parceiroService->createProspectRapido($empresa, [
            'nome' => $nome,
            'whatsapp' => $whatsapp,
            'email' => $data['email'] ?? null,
            'cep' => $data['cep'] ?? null,
            'logradouro' => $data['logradouro'] ?? null,
            'numero' => $data['numero'] ?? null,
            'complemento' => $data['complemento'] ?? null,
            'bairro' => $data['bairro'] ?? null,
            'municipio' => $municipio,
            'uf' => $uf,
            'ibge' => $data['ibge'] ?? null,
            'cnpj_cpf' => $documento,
            'origem_lead' => 'WhatsApp',
        ]);

        $this->completar($parceiro, $data, $whatsapp);

        return ['conflito' => false, 'parceiro' => $this->resumo($parceiro->fresh())];
    }

    /**
     * Completa só os campos vazios de um parceiro já identificado pelo WhatsApp.
     *
     * @param  array<string, mixed>  $data
     */
    public function completarExistente(Parceiro $parceiro, array $data, string $whatsapp): void
    {
        unset($data['razao_social']);
        $doc = preg_replace('/\D/', '', (string) ($data['cnpj_cpf'] ?? '')) ?? '';
        if ($doc !== '' && Parceiro::query()
            ->where('empresa_id', $parceiro->empresa_id)
            ->where('cnpj_cpf', $doc)
            ->whereKeyNot($parceiro->id)
            ->exists()) {
            unset($data['cnpj_cpf']);
        }
        $this->completar($parceiro, $data, self::telefone($whatsapp) ?: null);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function orcamentosRecentes(Empresa $empresa, Parceiro $parceiro, int $limite = 5): array
    {
        $lista = [];
        $orcamentos = Orcamento::query()
            ->where('empresa_id', $empresa->id)
            ->where('parceiro_id', $parceiro->id)
            ->whereIn('status', [
                Orcamento::STATUS_ENVIADO,
                Orcamento::STATUS_VISUALIZADO,
                Orcamento::STATUS_APROVADO,
                Orcamento::STATUS_REPROVADO,
                Orcamento::STATUS_VENCIDO,
            ])
            ->with('itens')
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        foreach ($orcamentos as $orc) {
            $item = $orc->itens->first();
            $snap = array_merge(
                is_array($orc->input_snapshot) ? $orc->input_snapshot : [],
                is_array($item?->input_snapshot) ? array_filter($item->input_snapshot, fn ($v) => $v !== null && $v !== '') : [],
            );
            $medida = is_scalar($snap['medida'] ?? null) ? trim((string) $snap['medida']) : '';
            if ($medida === '' && is_numeric($snap['largura_cm'] ?? null) && is_numeric($snap['puxada_cm'] ?? null)) {
                $medida = $snap['largura_cm'].'x'.$snap['puxada_cm'].' cm';
            }
            if ($medida === '') {
                continue;
            }
            $faixas = is_array($snap['faixas'] ?? null) ? array_values($snap['faixas']) : [];
            $indice = (int) ($item?->aceite_faixa_index ?? $orc->aceite_faixa_index ?? 0);
            $faixa = $faixas[$indice] ?? $faixas[0] ?? [];
            $qtd = is_array($faixa) && is_numeric($faixa['quantidade'] ?? null) ? (int) $faixa['quantidade'] : null;

            $lista[] = [
                'id' => $orc->id,
                'codigo' => $orc->codigo,
                'data' => $orc->created_at?->format('d/m/Y'),
                'medida' => mb_substr($medida, 0, 80),
                'quantidade' => $qtd,
            ];
            if (count($lista) >= $limite) {
                break;
            }
        }

        return $lista;
    }

    /**
     * @return array<string, mixed>
     */
    public function resumo(Parceiro $parceiro): array
    {
        $parceiro->loadMissing('contatos');

        return [
            'id' => $parceiro->id,
            'codigo' => $parceiro->codigo,
            'nome' => $parceiro->razao_social,
            'nome_fantasia' => $parceiro->nome_fantasia,
            'tipo_pessoa' => $parceiro->tipo_pessoa,
            'cnpj_cpf' => $parceiro->cnpj_cpf,
            'is_prospect' => (bool) $parceiro->is_prospect,
            'comercial' => (bool) $parceiro->is_prospect || (bool) $parceiro->papel_cliente,
            'situacao' => $parceiro->situacao,
            'whatsapp' => $parceiro->whatsapp,
            'email' => $parceiro->email,
            'contato_nome' => $parceiro->contato_nome,
            'cep' => $parceiro->cep,
            'logradouro' => $parceiro->logradouro,
            'numero' => $parceiro->numero,
            'complemento' => $parceiro->complemento,
            'bairro' => $parceiro->bairro,
            'municipio' => $parceiro->municipio,
            'uf' => $parceiro->uf,
            'cadastro_comercial_completo' => filled($parceiro->cnpj_cpf)
                && filled($parceiro->logradouro)
                && filled($parceiro->municipio)
                && filled($parceiro->uf),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function completar(Parceiro $parceiro, array $data, ?string $whatsapp): void
    {
        DB::transaction(function () use ($parceiro, $data, $whatsapp) {
            $locked = Parceiro::query()->whereKey($parceiro->id)->lockForUpdate()->firstOrFail();
            $patch = [];
            foreach ([
                'email' => 'email',
                'contato_nome' => 'contato_nome',
                'cep' => 'cep',
                'logradouro' => 'logradouro',
                'numero' => 'numero',
                'complemento' => 'complemento',
                'bairro' => 'bairro',
                'municipio' => 'municipio',
                'uf' => 'uf',
                'ibge' => 'ibge',
            ] as $from => $to) {
                $valor = trim((string) ($data[$from] ?? ''));
                if ($valor !== '' && blank($locked->{$to})) {
                    $patch[$to] = $from === 'uf' ? strtoupper($valor) : $valor;
                }
            }
            if ($whatsapp && blank($locked->whatsapp)) {
                $patch['whatsapp'] = $whatsapp;
            }
            $doc = preg_replace('/\D/', '', (string) ($data['cnpj_cpf'] ?? '')) ?? '';
            if ($doc !== '' && blank($locked->cnpj_cpf)) {
                $patch['cnpj_cpf'] = $doc;
                $patch['tipo_pessoa'] = strlen($doc) === 11 ? 'PF' : 'PJ';
            }
            $razao = trim((string) ($data['razao_social'] ?? ''));
            if ($razao !== '' && (bool) $locked->is_prospect) {
                $patch['razao_social'] = $razao;
            }
            if ($patch !== []) {
                $locked->fill($patch)->save();
            }

            $contatoNome = trim((string) ($data['contato_nome'] ?? $data['nome'] ?? ''));
            if ($contatoNome !== '' && $whatsapp) {
                $ja = ParceiroContato::query()
                    ->where('parceiro_id', $locked->id)
                    ->where('whatsapp', $whatsapp)
                    ->exists();
                if (! $ja) {
                    ParceiroContato::query()->create([
                        'parceiro_id' => $locked->id,
                        'nome' => $contatoNome,
                        'whatsapp' => $whatsapp,
                        'email' => $data['email'] ?? null,
                        'principal' => ! ParceiroContato::query()->where('parceiro_id', $locked->id)->exists(),
                        'autorizado_aprovar' => false,
                        'ordem' => 0,
                    ]);
                }
            }
        });
    }

    /**
     * WhatsApp costuma entregar celular BR sem o nono dígito.
     */
    public static function telefone(mixed $raw): string
    {
        $n = TelefoneBr::canonical($raw);
        if (strlen($n) === 10 && in_array($n[2], ['6', '7', '8', '9'], true)) {
            return substr($n, 0, 2).'9'.substr($n, 2);
        }

        return $n;
    }

    private function mesmoTelefone(string $canon, mixed $raw): bool
    {
        $outro = self::telefone($raw);

        return $outro !== '' && $outro === $canon;
    }
}
