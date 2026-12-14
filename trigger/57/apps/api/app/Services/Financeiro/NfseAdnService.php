<?php

namespace App\Services\Financeiro;

use App\Models\Empresa;
use App\Models\User;
use App\Services\A1\A1Tls;
use App\Services\A1\CertificadoA1Service;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use RuntimeException;

/**
 * Caixa de NFS-e tomadas no ADN nacional, com o A1 da empresa.
 * A produção restrita não distribui as notas já tomadas.
 */
final class NfseAdnService
{
    public function __construct(
        private readonly CertificadoA1Service $a1,
        private readonly FinanceiroService $fin,
    ) {}

    /**
     * @return array{importadas: int, mensagem: string, ultimo_nsu: string}
     */
    public function sincronizar(?User $user): array
    {
        if (! $this->a1->aptoOperacional()) {
            throw ValidationException::withMessages([
                'certificado' => 'O certificado A1 precisa estar vigente e com o CNPJ da empresa para buscar as NFS-e.',
            ]);
        }

        $empresa = Empresa::query()->first();
        $cnpj = preg_replace('/\D/', '', (string) ($empresa?->cnpj ?? '')) ?: '';
        if (strlen($cnpj) !== 14) {
            throw ValidationException::withMessages(['empresa' => 'Cadastre o CNPJ da empresa antes de buscar as NFS-e.']);
        }

        $estado = DB::table('nfse_sync_estado')->orderBy('id')->first();
        if (! $estado) {
            $id = DB::table('nfse_sync_estado')->insertGetId([
                'ultimo_nsu' => '0',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $estado = DB::table('nfse_sync_estado')->where('id', $id)->first();
        }

        $nsu = (string) ($estado->ultimo_nsu ?: '0');
        $material = $this->a1->materializar();
        $importadas = 0;
        $vistas = 0;

        try {
            for ($rodada = 0; $rodada < 12; $rodada++) {
                $antes = $nsu;
                $lote = $this->buscar($nsu, $cnpj, $material['path'], $material['senha']);
                foreach ($lote['documentos'] as $doc) {
                    $vistas++;
                    if (strtoupper($doc['tipo']) === 'EVENTO') {
                        continue;
                    }
                    if ($this->fin->nfseGuardarXml($doc['xml'], $user?->id)) {
                        $importadas++;
                    }
                }
                if ($lote['max_nsu'] !== null && $lote['max_nsu'] !== '') {
                    $nsu = $lote['max_nsu'];
                }
                if ($lote['documentos'] === [] || $nsu === $antes) {
                    break;
                }
            }
        } catch (RuntimeException $e) {
            DB::table('nfse_sync_estado')->where('id', $estado->id)->update([
                'sync_mensagem' => mb_substr($e->getMessage(), 0, 500),
                'ultima_sync_em' => now(),
                'updated_at' => now(),
            ]);
            throw ValidationException::withMessages(['nfse' => $e->getMessage()]);
        } finally {
            $this->a1->liberar($material);
        }

        $mensagem = $importadas === 0
            ? ($vistas === 0
                ? 'Nenhuma NFS-e nova no Ambiente de Dados Nacional.'
                : 'O ADN respondeu, sem NFS-e nova para a caixa.')
            : $importadas.' NFS-e carregada(s) com o certificado A1.';

        DB::table('nfse_sync_estado')->where('id', $estado->id)->update([
            'ultimo_nsu' => $nsu,
            'sync_mensagem' => $mensagem,
            'ultima_sync_em' => now(),
            'updated_at' => now(),
        ]);

        return [
            'importadas' => $importadas,
            'mensagem' => $mensagem,
            'ultimo_nsu' => $nsu,
        ];
    }

    /**
     * @return array{documentos: list<array{nsu: string, tipo: string, xml: string}>, max_nsu: ?string}
     */
    public function interpretar(array $data, string $ultimoNsu): array
    {
        $status = (string) ($data['StatusProcessamento'] ?? '');
        if ($status === 'REJEICAO') {
            $erros = $data['Erros'] ?? [];
            $msg = 'O Ambiente de Dados Nacional rejeitou a consulta de NFS-e.';
            if (is_array($erros) && isset($erros[0]) && is_array($erros[0])) {
                $msg = (string) ($erros[0]['Descricao'] ?? $msg);
            }
            throw new RuntimeException($msg);
        }

        $docs = [];
        $lote = $data['LoteDFe'] ?? [];
        if (is_array($lote)) {
            foreach ($lote as $doc) {
                if (! is_array($doc) || ! isset($doc['NSU'], $doc['ArquivoXml'])) {
                    continue;
                }
                $xml = $this->xmlDoLote((string) $doc['ArquivoXml']);
                if ($xml === null) {
                    continue;
                }
                $docs[] = [
                    'nsu' => (string) $doc['NSU'],
                    'tipo' => (string) ($doc['TipoDocumento'] ?? 'NFSE'),
                    'xml' => $xml,
                ];
            }
        }

        $max = null;
        foreach ($docs as $d) {
            if ($max === null || (int) $d['nsu'] > (int) $max) {
                $max = $d['nsu'];
            }
        }

        return [
            'documentos' => $docs,
            'max_nsu' => $max ?? ($status === 'NENHUM_DOCUMENTO_LOCALIZADO' ? $ultimoNsu : $max),
        ];
    }

    /**
     * @return array{documentos: list<array{nsu: string, tipo: string, xml: string}>, max_nsu: ?string}
     */
    private function buscar(string $nsu, string $cnpj, string $pfx, string $senha): array
    {
        $url = 'https://adn.nfse.gov.br/contribuintes/DFe/'.rawurlencode($nsu).'?lote=true&cnpjConsulta='.$cnpj;
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Não foi possível consultar o Ambiente de Dados Nacional.');
        }
        curl_setopt_array($ch, array_replace([
            CURLOPT_HTTPGET => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
            CURLOPT_TIMEOUT => 45,
            CURLOPT_CONNECTTIMEOUT => 20,
        ], A1Tls::opcoesCurl($pfx, $senha)));
        $resp = curl_exec($ch);
        $errno = curl_errno($ch);
        $err = curl_error($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($errno !== 0 || ! is_string($resp)) {
            throw new RuntimeException('Falha de rede ao buscar NFS-e: '.($err !== '' ? $err : 'resposta vazia'));
        }

        $json = json_decode($resp, true);
        if ($http === 404 && is_array($json) && ($json['StatusProcessamento'] ?? '') === 'NENHUM_DOCUMENTO_LOCALIZADO') {
            return ['documentos' => [], 'max_nsu' => $nsu];
        }
        if ($http >= 400) {
            throw new RuntimeException($this->mensagemHttp($http, $resp));
        }
        if (! is_array($json)) {
            throw new RuntimeException('O Ambiente de Dados Nacional devolveu uma resposta inválida.');
        }

        return $this->interpretar($json, $nsu);
    }

    private function xmlDoLote(string $b64): ?string
    {
        $raw = base64_decode($b64, true);
        if ($raw === false || $raw === '') {
            return null;
        }
        $xml = @gzdecode($raw);
        if (is_string($xml) && $xml !== '') {
            return $xml;
        }
        $trim = ltrim($raw);

        return str_starts_with($trim, '<') ? $raw : null;
    }

    private function mensagemHttp(int $http, string $body): string
    {
        $json = json_decode($body, true);
        $desc = '';
        if (is_array($json)) {
            $erros = $json['Erros'] ?? [];
            if (is_array($erros) && isset($erros[0]) && is_array($erros[0])) {
                $desc = trim((string) ($erros[0]['Descricao'] ?? ''));
            }
        }
        if ($desc === '') {
            $desc = trim(preg_replace('/\s+/', ' ', strip_tags($body)) ?? '');
        }

        return 'ADN HTTP '.$http.($desc !== '' ? ': '.mb_substr($desc, 0, 180) : '.');
    }
}
