<?php

namespace App\Services\Parceiros;

use App\Models\Parceiro;
use App\Support\CnaeLista;
use App\Support\Cnpj;
use App\Support\Cpf;
use App\Support\Fiscal\IeIndDest;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ParceiroService
{
    public const FINALIDADES = ['REVENDA', 'INDUSTRIALIZACAO', 'USO_CONSUMO'];

    public function __construct(
        private readonly ClienteAptidao $aptidao,
        private readonly EnderecoEntregaService $enderecosEntrega,
    ) {}

    /**
     * Upsert fornecedor a partir do emitente do XML.
     * Preenche só campos vazios; não sobrescreve IE/endereço preenchidos sem flag.
     *
     * @param  array<string, mixed>  $emitente
     */
    public function upsertFornecedorDoEmitente(array $emitente, bool $sobrescrever = false): Parceiro
    {
        $doc = Cnpj::onlyDigits((string) ($emitente['documento'] ?? ''));
        if ($doc === '' || (strlen($doc) === 14 && ! Cnpj::isValid($doc))) {
            throw ValidationException::withMessages([
                'emitente' => 'Emitente sem CNPJ/CPF válido — não cadastra fornecedor.',
            ]);
        }

        $nome = trim((string) ($emitente['nome'] ?? ''));
        if ($nome === '') {
            throw ValidationException::withMessages(['emitente' => 'Emitente sem nome.']);
        }

        return DB::transaction(function () use ($doc, $nome, $emitente, $sobrescrever) {
            $par = Parceiro::query()->where('documento', $doc)->lockForUpdate()->first();
            $ie = $this->nullIfEmpty($emitente['ie'] ?? null);

            $incoming = [
                'nome' => $nome,
                'ie' => $ie,
                'ind_ie_dest' => IeIndDest::derive($ie),
                'cep' => $this->digitsOrNull($emitente['cep'] ?? null),
                'logradouro' => $this->nullIfEmpty($emitente['logradouro'] ?? null),
                'numero' => $this->nullIfEmpty($emitente['numero'] ?? null),
                'bairro' => $this->nullIfEmpty($emitente['bairro'] ?? null),
                'municipio' => $this->nullIfEmpty($emitente['municipio'] ?? null),
                'municipio_ibge' => $this->digitsOrNull($emitente['municipio_ibge'] ?? null),
                'uf' => isset($emitente['uf']) ? strtoupper(substr((string) $emitente['uf'], 0, 2)) : null,
            ];

            if (! $par) {
                return Parceiro::query()->create([
                    'codigo' => $this->nextCodigo(),
                    'papel' => 'FORNECEDOR',
                    'documento' => $doc,
                    'ativo' => true,
                    ...$incoming,
                ]);
            }

            $papel = $par->papel;
            if ($papel === 'CLIENTE') {
                $papel = 'AMBOS';
            } elseif ($papel !== 'AMBOS') {
                $papel = 'FORNECEDOR';
            }

            foreach ($incoming as $k => $v) {
                if ($v === null) {
                    continue;
                }
                if ($sobrescrever || blank($par->{$k})) {
                    $par->{$k} = $v;
                }
            }
            // Mantém ind coerente com IE quando IE muda ou estava vazio.
            if ($sobrescrever || blank($par->ie) === false) {
                $par->ind_ie_dest = IeIndDest::derive($par->ie);
            }
            $par->papel = $papel;
            $par->ativo = true;
            $par->save();

            return $par->fresh();
        });
    }

    /**
     * @param  array<string, mixed>  $input
     */
    public function upsertCliente(array $input): Parceiro
    {
        $doc = Cnpj::onlyDigits((string) ($input['documento'] ?? ''));
        $this->assertDocumento($doc);

        $nome = trim((string) ($input['nome'] ?? ''));
        if ($nome === '') {
            throw ValidationException::withMessages(['nome' => 'Nome / razão social é obrigatório.']);
        }

        $ie = $this->nullIfEmpty($input['ie'] ?? null);
        // IE manda: indIEDest sempre derivado (override só se IE vazia e ind enviado).
        $ind = IeIndDest::derive($ie);
        if ($ie === null && isset($input['ind_ie_dest']) && $input['ind_ie_dest'] !== '') {
            $sent = (int) $input['ind_ie_dest'];
            if (! in_array($sent, [1, 2, 9], true)) {
                throw ValidationException::withMessages(['ind_ie_dest' => 'indIEDest deve ser 1, 2 ou 9.']);
            }
            $ind = $sent;
            if ($sent === IeIndDest::ISENTO) {
                $ie = 'ISENTO';
            }
        }

        $finalidade = $this->nullIfEmpty($input['finalidade'] ?? null);
        if ($finalidade !== null && ! in_array($finalidade, self::FINALIDADES, true)) {
            throw ValidationException::withMessages([
                'finalidade' => 'Finalidade deve ser REVENDA, INDUSTRIALIZACAO ou USO_CONSUMO.',
            ]);
        }

        $consumidorFinal = array_key_exists('consumidor_final', $input)
            ? (bool) $input['consumidor_final']
            : ($finalidade === 'USO_CONSUMO');

        return DB::transaction(function () use ($doc, $nome, $input, $ind, $ie, $finalidade, $consumidorFinal) {
            $par = Parceiro::query()->where('documento', $doc)->lockForUpdate()->first();

            $email = $this->nullIfEmpty($input['email'] ?? null);
            $emailXml = $this->nullIfEmpty($input['email_xml'] ?? null) ?? $email;

            $payload = [
                'nome' => $nome,
                'nome_fantasia' => $this->nullIfEmpty($input['nome_fantasia'] ?? null),
                'ie' => $ie,
                'ind_ie_dest' => $ind,
                'finalidade' => $finalidade,
                'consumidor_final' => $consumidorFinal,
                'im' => $this->nullIfEmpty($input['im'] ?? null),
                'suframa' => $this->nullIfEmpty($input['suframa'] ?? null),
                'regime' => $this->nullIfEmpty($input['regime'] ?? null),
                'cnae' => array_key_exists('cnae', $input)
                    ? CnaeLista::normalizePrincipal($input['cnae'])
                    : ($par?->cnae),
                'cnae_descricao' => array_key_exists('cnae_descricao', $input)
                    ? $this->nullIfEmpty($input['cnae_descricao'])
                    : ($par?->cnae_descricao),
                'cnaes_secundarios' => array_key_exists('cnaes_secundarios', $input)
                    ? CnaeLista::normalizeSecundarios($input['cnaes_secundarios'])
                    : ($par?->cnaes_secundarios),
                'email' => $email,
                'email_xml' => $emailXml,
                'telefone' => $this->nullIfEmpty($input['telefone'] ?? null),
                'cep' => $this->digitsOrNull($input['cep'] ?? null),
                'logradouro' => $this->nullIfEmpty($input['logradouro'] ?? null),
                'numero' => $this->nullIfEmpty($input['numero'] ?? null),
                'complemento' => $this->nullIfEmpty($input['complemento'] ?? null),
                'bairro' => $this->nullIfEmpty($input['bairro'] ?? null),
                'municipio' => $this->nullIfEmpty($input['municipio'] ?? null),
                'municipio_ibge' => $this->digitsOrNull($input['municipio_ibge'] ?? null),
                'uf' => isset($input['uf']) && $input['uf'] !== ''
                    ? strtoupper(substr((string) $input['uf'], 0, 2))
                    : null,
                'ativo' => true,
            ];

            if (! $par) {
                $par = Parceiro::query()->create([
                    'codigo' => $this->nextCodigo(),
                    'papel' => 'CLIENTE',
                    'documento' => $doc,
                    ...$payload,
                ]);
            } else {
                $papel = $par->papel;
                if ($papel === 'FORNECEDOR') {
                    $papel = 'AMBOS';
                } elseif ($papel !== 'AMBOS') {
                    $papel = 'CLIENTE';
                }

                $par->fill($payload);
                $par->papel = $papel;
                $par->save();
                $par = $par->fresh();
            }

            // Omitir preserva os endereços de entrega já cadastrados (ADR-024).
            if (array_key_exists('enderecos_entrega', $input)) {
                $this->enderecosEntrega->sincronizar($par, $input['enderecos_entrega'] ?? []);
            }

            return $par;
        });
    }

    /**
     * Edição manual de fornecedor (origem canônica continua sendo o XML na entrada).
     *
     * @param  array<string, mixed>  $input
     */
    public function upsertFornecedor(array $input): Parceiro
    {
        $doc = Cnpj::onlyDigits((string) ($input['documento'] ?? ''));
        $this->assertDocumento($doc);

        $nome = trim((string) ($input['nome'] ?? ''));
        if ($nome === '') {
            throw ValidationException::withMessages(['nome' => 'Nome / razão social é obrigatório.']);
        }

        $ie = $this->nullIfEmpty($input['ie'] ?? null);
        $ind = IeIndDest::derive($ie);

        return DB::transaction(function () use ($doc, $nome, $input, $ie, $ind) {
            $par = Parceiro::query()->where('documento', $doc)->lockForUpdate()->first();

            $payload = [
                'nome' => $nome,
                'nome_fantasia' => $this->nullIfEmpty($input['nome_fantasia'] ?? null),
                'ie' => $ie,
                'ind_ie_dest' => $ind,
                'im' => $this->nullIfEmpty($input['im'] ?? null),
                'suframa' => $this->nullIfEmpty($input['suframa'] ?? null),
                'regime' => $this->nullIfEmpty($input['regime'] ?? null),
                'cnae' => array_key_exists('cnae', $input)
                    ? CnaeLista::normalizePrincipal($input['cnae'])
                    : ($par?->cnae),
                'cnae_descricao' => array_key_exists('cnae_descricao', $input)
                    ? $this->nullIfEmpty($input['cnae_descricao'])
                    : ($par?->cnae_descricao),
                'cnaes_secundarios' => array_key_exists('cnaes_secundarios', $input)
                    ? CnaeLista::normalizeSecundarios($input['cnaes_secundarios'])
                    : ($par?->cnaes_secundarios),
                'email' => $this->nullIfEmpty($input['email'] ?? null),
                'telefone' => $this->nullIfEmpty($input['telefone'] ?? null),
                'cep' => $this->digitsOrNull($input['cep'] ?? null),
                'logradouro' => $this->nullIfEmpty($input['logradouro'] ?? null),
                'numero' => $this->nullIfEmpty($input['numero'] ?? null),
                'complemento' => $this->nullIfEmpty($input['complemento'] ?? null),
                'bairro' => $this->nullIfEmpty($input['bairro'] ?? null),
                'municipio' => $this->nullIfEmpty($input['municipio'] ?? null),
                'municipio_ibge' => $this->digitsOrNull($input['municipio_ibge'] ?? null),
                'uf' => isset($input['uf']) && $input['uf'] !== ''
                    ? strtoupper(substr((string) $input['uf'], 0, 2))
                    : null,
                'ativo' => array_key_exists('ativo', $input) ? (bool) $input['ativo'] : true,
            ];

            if (! $par) {
                return Parceiro::query()->create([
                    'codigo' => $this->nextCodigo(),
                    'papel' => 'FORNECEDOR',
                    'documento' => $doc,
                    ...$payload,
                ]);
            }

            $papel = $par->papel;
            if ($papel === 'CLIENTE') {
                $papel = 'AMBOS';
            } elseif ($papel !== 'AMBOS') {
                $papel = 'FORNECEDOR';
            }

            $par->fill($payload);
            $par->papel = $papel;
            $par->save();

            return $par->fresh();
        });
    }

    /**
     * Lista completa de clientes. O corte antigo em 100 escondia cadastros
     * depois da importação; o formato da resposta permanece o mesmo.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Parceiro>
     */
    public function listarClientes()
    {
        return Parceiro::query()
            ->with('enderecosEntrega')
            ->whereIn('papel', ['CLIENTE', 'AMBOS'])
            ->orderBy('nome')
            ->get();
    }

    /**
     * Lista de fornecedores. Sem limite, devolve o cadastro completo para a tela.
     * Chamadas com limite explícito, como a preparação de entrada, permanecem limitadas.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Parceiro>
     */
    public function listarFornecedores(?int $limit = null)
    {
        $query = Parceiro::query()
            ->whereIn('papel', ['FORNECEDOR', 'AMBOS'])
            ->orderBy('nome');

        if ($limit !== null) {
            $query->limit($limit);
        }

        return $query->get();
    }

    public function obterCliente(int $id): Parceiro
    {
        $par = Parceiro::query()->findOrFail($id);
        if (! in_array($par->papel, ['CLIENTE', 'AMBOS'], true)) {
            throw ValidationException::withMessages([
                'parceiro' => 'Parceiro não é cliente. Defina papel CLIENTE/AMBOS.',
            ]);
        }

        return $par;
    }

    public function obterFornecedor(int $id): Parceiro
    {
        $par = Parceiro::query()->findOrFail($id);
        if (! in_array($par->papel, ['FORNECEDOR', 'AMBOS'], true)) {
            throw ValidationException::withMessages([
                'parceiro' => 'Parceiro não é fornecedor.',
            ]);
        }

        return $par;
    }

    /**
     * @return array{apto: bool, itens: array<string, bool>, faltantes: list<string>}
     */
    public function aptidaoCliente(Parceiro $par): array
    {
        return $this->aptidao->avaliar($par);
    }

    private function assertDocumento(string $doc): void
    {
        if (strlen($doc) === 14) {
            if (! Cnpj::isValid($doc)) {
                throw ValidationException::withMessages(['documento' => 'CNPJ inválido.']);
            }

            return;
        }
        if (strlen($doc) === 11) {
            if (! Cpf::isValid($doc)) {
                throw ValidationException::withMessages(['documento' => 'CPF inválido.']);
            }

            return;
        }

        throw ValidationException::withMessages(['documento' => 'Informe CNPJ (14) ou CPF (11) válido.']);
    }

    private function nextCodigo(): string
    {
        return \App\Support\CodigoSequencia::next(
            'parceiro',
            'PAR-',
            5,
            fn () => \App\Support\CodigoSequencia::maxSufixo('parceiros'),
        );
    }

    private function nullIfEmpty(mixed $v): ?string
    {
        $s = trim((string) ($v ?? ''));

        return $s === '' ? null : $s;
    }

    private function digitsOrNull(mixed $v): ?string
    {
        $d = Cnpj::onlyDigits((string) ($v ?? ''));

        return $d === '' ? null : $d;
    }
}
