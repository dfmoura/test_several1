<?php

namespace App\Services\Parceiros;

use App\Models\Parceiro;
use App\Models\ParceiroEnderecoEntrega;
use App\Services\Fiscal\NfeChaveAcesso;
use App\Support\Cnpj;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Endereços de entrega alternativos do cliente (ADR-024). */
final class EnderecoEntregaService
{
    public const LIMITE = 20;

    /** @return array<string, list<string>> */
    public static function regras(string $prefixo = ''): array
    {
        $regras = [
            'apelido' => ['required', 'string', 'max:60'],
            'recebedor' => ['nullable', 'string', 'max:60'],
            'telefone' => ['nullable', 'string', 'max:30'],
            'cep' => ['required', 'string', 'max:9'],
            'logradouro' => ['required', 'string', 'max:255'],
            'numero' => ['required', 'string', 'max:20'],
            'complemento' => ['nullable', 'string', 'max:255'],
            'bairro' => ['required', 'string', 'max:255'],
            'municipio' => ['required', 'string', 'max:255'],
            'municipio_ibge' => ['required', 'string', 'max:7'],
            'uf' => ['required', 'string', 'size:2'],
            'preferido' => ['nullable', 'boolean'],
        ];

        $out = [];
        foreach ($regras as $campo => $r) {
            $out[$prefixo.$campo] = $r;
        }

        return $out;
    }

    /**
     * Substitui a lista do cliente, preservando os ids enviados.
     *
     * @param  list<array<string, mixed>>  $lista
     */
    public function sincronizar(Parceiro $cliente, array $lista): void
    {
        if (count($lista) > self::LIMITE) {
            throw ValidationException::withMessages([
                'enderecos_entrega' => 'Limite de '.self::LIMITE.' endereços de entrega por cliente.',
            ]);
        }

        $existentes = $cliente->enderecosEntrega()->get()->keyBy('id');
        $manter = [];
        $temPreferido = false;

        foreach (array_values($lista) as $i => $item) {
            $dados = $this->normalizar($cliente, $item, "enderecos_entrega.{$i}.");
            if ($dados['preferido']) {
                if ($temPreferido) {
                    throw ValidationException::withMessages([
                        'enderecos_entrega' => 'Marque apenas um endereço de entrega como preferido.',
                    ]);
                }
                $temPreferido = true;
            }

            $id = (int) ($item['id'] ?? 0);
            if ($id > 0) {
                $end = $existentes->get($id);
                if (! $end || in_array($id, $manter, true)) {
                    throw ValidationException::withMessages([
                        "enderecos_entrega.{$i}.id" => 'Endereço de entrega não pertence a este cliente.',
                    ]);
                }
                $end->fill($dados)->save();
            } else {
                $end = $cliente->enderecosEntrega()->create($dados);
            }
            $manter[] = (int) $end->id;
        }

        $cliente->enderecosEntrega()->whereNotIn('id', $manter)->delete();
        $cliente->unsetRelation('enderecosEntrega');
    }

    /** @param  array<string, mixed>  $input */
    public function adicionar(Parceiro $cliente, array $input): ParceiroEnderecoEntrega
    {
        return DB::transaction(function () use ($cliente, $input) {
            $cliente = Parceiro::query()->whereKey($cliente->id)->lockForUpdate()->firstOrFail();
            if ($cliente->enderecosEntrega()->count() >= self::LIMITE) {
                throw ValidationException::withMessages([
                    'enderecos_entrega' => 'Limite de '.self::LIMITE.' endereços de entrega por cliente.',
                ]);
            }
            $dados = $this->normalizar($cliente, $input, '');
            if ($dados['preferido']) {
                $cliente->enderecosEntrega()->update(['preferido' => false]);
            }

            return $cliente->enderecosEntrega()->create($dados);
        });
    }

    public function doCliente(Parceiro $cliente, int $id): ParceiroEnderecoEntrega
    {
        $end = ParceiroEnderecoEntrega::query()
            ->where('parceiro_id', $cliente->id)
            ->whereKey($id)
            ->first();
        if (! $end) {
            throw ValidationException::withMessages([
                'endereco_entrega_id' => 'Endereço de entrega não pertence a este cliente.',
            ]);
        }
        $this->assertMesmaUf($cliente, (string) $end->uf, 'endereco_entrega_id');

        return $end;
    }

    public function assertMesmaUf(Parceiro $cliente, string $uf, string $campo): void
    {
        $ufCliente = strtoupper(trim((string) $cliente->uf));
        if ($ufCliente === '') {
            throw ValidationException::withMessages([
                $campo => 'Informe a UF do endereço principal do cliente antes do endereço de entrega.',
            ]);
        }
        if (strtoupper(trim($uf)) !== $ufCliente) {
            throw ValidationException::withMessages([
                $campo => "O endereço de entrega deve estar em {$ufCliente}, o mesmo estado do cliente.",
            ]);
        }
    }

    /** @param  array<string, mixed>  $e */
    public static function resumo(array $e): string
    {
        $cep = Cnpj::onlyDigits((string) ($e['cep'] ?? ''));
        $partes = [
            trim(($e['logradouro'] ?? '').', '.($e['numero'] ?? ''), ', '),
            $e['complemento'] ?? null,
            $e['bairro'] ?? null,
            trim(($e['municipio'] ?? '').'/'.($e['uf'] ?? ''), '/'),
            strlen($cep) === 8 ? 'CEP '.substr($cep, 0, 5).'-'.substr($cep, 5) : null,
        ];
        $txt = implode(' - ', array_filter(array_map(fn ($p) => trim((string) $p), $partes)));
        $recebedor = trim((string) ($e['recebedor'] ?? ''));

        return $recebedor !== '' ? $txt.' (recebedor: '.$recebedor.')' : $txt;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function normalizar(Parceiro $cliente, array $input, string $prefixo): array
    {
        $txt = fn (string $k) => trim((string) preg_replace('/\s+/u', ' ', (string) ($input[$k] ?? '')));
        $falha = fn (string $k, string $m) => throw ValidationException::withMessages([$prefixo.$k => $m]);

        $dados = [];
        foreach ([
            'apelido' => 'o apelido',
            'logradouro' => 'o logradouro',
            'numero' => 'o número',
            'bairro' => 'o bairro',
            'municipio' => 'o município',
        ] as $k => $rotulo) {
            $dados[$k] = $txt($k);
            if ($dados[$k] === '') {
                $falha($k, "Informe {$rotulo} do endereço de entrega.");
            }
        }
        foreach (['logradouro', 'bairro', 'municipio'] as $k) {
            if (mb_strlen($dados[$k]) < 2) {
                $falha($k, 'Endereço de entrega incompleto.');
            }
        }

        $cep = Cnpj::onlyDigits((string) ($input['cep'] ?? ''));
        if (strlen($cep) !== 8) {
            $falha('cep', 'CEP do endereço de entrega deve ter 8 dígitos.');
        }
        $uf = strtoupper($txt('uf'));
        $this->assertMesmaUf($cliente, $uf, $prefixo.'uf');

        $ibge = Cnpj::onlyDigits((string) ($input['municipio_ibge'] ?? ''));
        if (strlen($ibge) !== 7 || substr($ibge, 0, 2) !== NfeChaveAcesso::cuf($uf)) {
            $falha('municipio_ibge', "Código IBGE do endereço de entrega inválido para {$uf}.");
        }

        $telefone = Cnpj::onlyDigits((string) ($input['telefone'] ?? ''));
        if ($telefone !== '' && (strlen($telefone) < 10 || strlen($telefone) > 11)) {
            $falha('telefone', 'Telefone do endereço de entrega deve ter DDD e número.');
        }
        $recebedor = $txt('recebedor');
        if ($recebedor !== '' && mb_strlen($recebedor) < 2) {
            $falha('recebedor', 'Informe o nome de quem recebe.');
        }

        return $dados + [
            'cep' => $cep,
            'uf' => $uf,
            'municipio_ibge' => $ibge,
            'complemento' => $txt('complemento') ?: null,
            'recebedor' => $recebedor ?: null,
            'telefone' => $telefone ?: null,
            'preferido' => (bool) ($input['preferido'] ?? false),
        ];
    }
}
