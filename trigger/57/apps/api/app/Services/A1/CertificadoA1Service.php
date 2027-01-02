<?php

namespace App\Services\A1;

use App\Models\CertificadoA1;
use App\Models\Empresa;
use App\Models\User;
use App\Support\Cnpj;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CertificadoA1Service
{
    public const MAX_BYTES = 2 * 1024 * 1024;

    public function __construct(
        private readonly CertificadoA1Crypto $crypto,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function metadados(?Empresa $empresa = null): ?array
    {
        $row = CertificadoA1::query()->first();
        if (! $row) {
            return null;
        }

        $empresa ??= Empresa::query()->first();
        $this->reconciliarCnpjTitular($row, $empresa);

        return $this->toPublic($row->fresh(), $empresa);
    }

    /**
     * Recorte da ficha fiscal: validade e CNPJ, sem gravar reconciliação.
     *
     * @return array{status: string, valido_ate: ?string, cnpj_identico: bool|null}|null
     */
    public function resumoFicha(?Empresa $empresa = null): ?array
    {
        $row = CertificadoA1::query()->first();
        if (! $row) {
            return null;
        }

        $empresa ??= Empresa::query()->first();
        $pub = $this->toPublic($row, $empresa);

        return [
            'status' => (string) ($pub['status'] ?? ''),
            'valido_ate' => isset($pub['valido_ate']) ? (string) $pub['valido_ate'] : null,
            'cnpj_identico' => $pub['cnpj_identico'] ?? null,
        ];
    }

    public function aptoOperacional(?Empresa $empresa = null): bool
    {
        $empresa ??= Empresa::query()->first();
        $row = CertificadoA1::query()->first();
        if (! $empresa || ! $row) {
            return false;
        }

        $pub = $this->toPublic($row, $empresa);

        return ($pub['status'] === 'VIGENTE' || $pub['status'] === 'A_VENCER')
            && ($pub['cnpj_identico'] === true);
    }

    public function armazenar(UploadedFile $arquivo, string $senha, User $user, Empresa $empresa): array
    {
        $ext = strtolower($arquivo->getClientOriginalExtension() ?: '');
        if (! in_array($ext, ['pfx', 'p12'], true)) {
            throw ValidationException::withMessages(['arquivo' => 'Envie um arquivo .pfx ou .p12.']);
        }

        $bytes = file_get_contents($arquivo->getRealPath() ?: $arquivo->getPathname());
        if ($bytes === false || $bytes === '') {
            throw ValidationException::withMessages(['arquivo' => 'Não foi possível ler o certificado.']);
        }
        if (strlen($bytes) > self::MAX_BYTES) {
            throw ValidationException::withMessages(['arquivo' => 'Certificado excede 2 MB.']);
        }

        $meta = $this->lerPkcs12($bytes, $senha, Cnpj::onlyDigits($empresa->cnpj));
        $this->aplicarPoliticaCnpj($empresa, $meta['cnpj_certificado']);

        $row = DB::transaction(function () use ($bytes, $senha, $meta, $arquivo, $user) {
            $existente = CertificadoA1::query()->lockForUpdate()->first();
            $payload = [
                'pfx_cipher' => $this->crypto->encryptBinary($bytes),
                'senha_cipher' => $this->crypto->encryptPassword($senha),
                'arquivo_nome' => $this->sanitizarNome($arquivo->getClientOriginalName()),
                'tamanho_bytes' => strlen($bytes),
                'subject_cn' => $meta['subject_cn'],
                'issuer_cn' => $meta['issuer_cn'],
                'serial' => $meta['serial'],
                'fingerprint_sha256' => $meta['fingerprint_sha256'],
                'cnpj_certificado' => $meta['cnpj_certificado'],
                'valido_de' => $meta['valido_de'],
                'valido_ate' => $meta['valido_ate'],
                'tem_cadeia' => $meta['tem_cadeia'],
                'uploaded_by' => $user->id,
                'uploaded_at' => now(),
            ];

            if ($existente) {
                $existente->fill($payload)->save();

                return $existente->fresh();
            }

            return CertificadoA1::query()->create($payload);
        });

        unset($bytes, $senha);

        $out = $this->toPublic($row, $empresa);
        if ($out['aviso_cnpj']) {
            $out['aviso'] = $out['aviso_cnpj'];
        }

        return $out;
    }

    public function remover(): void
    {
        CertificadoA1::query()->delete();
    }

    /**
     * Materializa PFX em arquivo temp 0600. Sempre chamar liberar() no finally.
     *
     * @return array{path: string, senha: string, fingerprint: string}
     */
    public function materializar(): array
    {
        $row = CertificadoA1::query()->first();
        if (! $row) {
            throw ValidationException::withMessages(['certificado' => 'Nenhum A1 no cofre.']);
        }

        $bytes = $this->crypto->decryptBinary($row->pfx_cipher);
        $senha = $this->crypto->decryptPassword($row->senha_cipher);
        $path = tempnam(sys_get_temp_dir(), 'literp_a1_');
        if ($path === false) {
            throw ValidationException::withMessages(['certificado' => 'Falha ao materializar A1.']);
        }
        $final = $path.'.pfx';
        @unlink($path);
        if (file_put_contents($final, $bytes) === false) {
            throw ValidationException::withMessages(['certificado' => 'Falha ao gravar A1 temporário.']);
        }
        chmod($final, 0600);
        unset($bytes);

        return [
            'path' => $final,
            'senha' => $senha,
            'fingerprint' => (string) $row->fingerprint_sha256,
        ];
    }

    /**
     * @param  array{path?: string, senha?: string}|null  $handle
     */
    public function liberar(?array $handle): void
    {
        if (! $handle) {
            return;
        }
        if (! empty($handle['path']) && is_file($handle['path'])) {
            @unlink($handle['path']);
        }
        if (isset($handle['senha'])) {
            $handle['senha'] = str_repeat("\0", strlen((string) $handle['senha']));
            unset($handle['senha']);
        }
    }

    /**
     * Reextrai CNPJ do titular a partir do CN já gravado (corrige falso positivo da AC).
     */
    private function reconciliarCnpjTitular(CertificadoA1 $row, ?Empresa $empresa): void
    {
        $preferido = $empresa ? Cnpj::onlyDigits((string) $empresa->cnpj) : null;
        $novo = $this->extrairCnpjTitular('', (string) $row->subject_cn, $preferido);
        if (! $novo || $novo === $row->cnpj_certificado) {
            return;
        }

        $row->cnpj_certificado = $novo;
        $row->save();
    }

    /**
     * @return array<string, mixed>
     */
    private function lerPkcs12(string $bytes, string $senha, ?string $cnpjEmpresaPreferido = null): array
    {
        $certs = [];
        $ok = @openssl_pkcs12_read($bytes, $certs, $senha);
        if (! $ok || empty($certs['cert'])) {
            throw ValidationException::withMessages([
                'senha' => 'Senha incorreta ou arquivo PKCS#12 inválido (OpenSSL legacy ativo para A1 ICP-Brasil).',
            ]);
        }

        $parsed = openssl_x509_parse($certs['cert']);
        if ($parsed === false) {
            throw ValidationException::withMessages(['arquivo' => 'Não foi possível interpretar o certificado.']);
        }

        $validoDe = isset($parsed['validFrom_time_t'])
            ? now()->setTimestamp((int) $parsed['validFrom_time_t'])
            : null;
        $validoAte = isset($parsed['validTo_time_t'])
            ? now()->setTimestamp((int) $parsed['validTo_time_t'])
            : null;

        if ($validoAte && $validoAte->isPast()) {
            throw ValidationException::withMessages(['arquivo' => 'Certificado vencido — envie um A1 vigente.']);
        }
        if ($validoDe && $validoDe->isFuture()) {
            throw ValidationException::withMessages(['arquivo' => 'Certificado ainda não é válido.']);
        }

        $subject = $parsed['subject'] ?? [];
        $issuer = $parsed['issuer'] ?? [];
        $dn = $this->flattenDn($subject);
        $cn = (string) ($subject['CN'] ?? '');
        // Nunca usar issuer no haystack — CNPJ da AC gerava falso positivo.
        $cnpj = $this->extrairCnpjTitular($dn, $cn, $cnpjEmpresaPreferido);

        $fingerprint = openssl_x509_fingerprint($certs['cert'], 'sha256');
        $temCadeia = ! empty($certs['extracerts']) && is_array($certs['extracerts']) && count($certs['extracerts']) > 0;

        return [
            'subject_cn' => $cn,
            'issuer_cn' => (string) ($issuer['CN'] ?? ''),
            'serial' => isset($parsed['serialNumberHex'])
                ? strtoupper((string) $parsed['serialNumberHex'])
                : (string) ($parsed['serialNumber'] ?? ''),
            'fingerprint_sha256' => $fingerprint ? strtolower($fingerprint) : null,
            'cnpj_certificado' => $cnpj,
            'valido_de' => $validoDe,
            'valido_ate' => $validoAte,
            'tem_cadeia' => $temCadeia,
        ];
    }

    /**
     * @param  array<string, mixed>  $subject
     */
    private function flattenDn(array $subject): string
    {
        $parts = [];
        foreach ($subject as $k => $v) {
            if (is_array($v)) {
                $v = implode(' ', $v);
            }
            $parts[] = $k.'='.$v;
        }

        return implode(',', $parts);
    }

    /**
     * Extrai CNPJ do titular (ICP-Brasil), não da AC.
     * Prioridade: match com empresa → CN "NOME:CNPJ" → OID 2.16.76.1.3.3 → serialNumber → demais no subject.
     */
    private function extrairCnpjTitular(string $dn, string $cn, ?string $preferido = null): ?string
    {
        $ordenados = [];

        $push = function (?string $digits, int $prio) use (&$ordenados): void {
            if (! $digits || ! Cnpj::isValid($digits)) {
                return;
            }
            $ordenados[] = ['cnpj' => $digits, 'prio' => $prio];
        };

        // 1) Padrão ICP-Brasil no CN: "RAZAO:14digitos"
        if (preg_match('/:(\d{14})\b/', $cn, $m)) {
            $push($m[1], 10);
        }

        // 2) 14 dígitos contínuos no CN (após remover espaços do nome)
        $cnDigitsBlob = preg_replace('/\s+/', '', $cn) ?? '';
        if (preg_match_all('/(\d{14})/', $cnDigitsBlob, $mm)) {
            foreach ($mm[1] as $cand) {
                $push($cand, 20);
            }
        }

        // 3) OID ICP-Brasil — CNPJ da pessoa jurídica no certificado
        if (preg_match('/(?:2\.16\.76\.1\.3\.3|OID\.2\.16\.76\.1\.3\.3)[=:\s]*(\d{14})/i', $dn, $m)) {
            $push($m[1], 30);
        }

        // 4) serialNumber= (titular em vários A1)
        if (preg_match('/serialNumber[=:\s]*(\d{14})/i', $dn, $m)) {
            $push($m[1], 40);
        }

        // 5) Demais CNPJs formatados só no subject DN (baixa prioridade; evita AC se já houver no CN)
        if (preg_match_all('/(\d{2}\.?\d{3}\.?\d{3}\/?\d{4}-?\d{2})/', $dn, $mm)) {
            foreach ($mm[1] as $raw) {
                $push(Cnpj::onlyDigits($raw), 80);
            }
        }

        if ($ordenados === []) {
            return null;
        }

        if ($preferido) {
            foreach ($ordenados as $row) {
                if ($row['cnpj'] === $preferido) {
                    return $preferido;
                }
            }
        }

        usort($ordenados, fn ($a, $b) => $a['prio'] <=> $b['prio']);

        return $ordenados[0]['cnpj'];
    }

    private function aplicarPoliticaCnpj(Empresa $empresa, ?string $cnpjCert): void
    {
        $exige = (bool) config('literp.a1_exige_cnpj_identico', false)
            || config('literp.stage') === 'production';

        if (! $exige) {
            return;
        }

        if (! $cnpjCert || $cnpjCert !== Cnpj::onlyDigits($empresa->cnpj)) {
            throw ValidationException::withMessages([
                'arquivo' => 'Em produção o CNPJ do certificado deve ser idêntico ao CNPJ da empresa.',
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function toPublic(CertificadoA1 $row, ?Empresa $empresa): array
    {
        $alertaDias = (int) config('literp.a1_alerta_dias', 30);
        $status = $this->statusVigencia($row, $alertaDias);
        $dias = null;
        if ($row->valido_ate) {
            $dias = (int) now()->startOfDay()->diffInDays($row->valido_ate->copy()->startOfDay(), false);
        }

        $cnpjEmpresa = $empresa ? Cnpj::onlyDigits($empresa->cnpj) : null;
        $cnpjIdentico = $row->cnpj_certificado && $cnpjEmpresa && $row->cnpj_certificado === $cnpjEmpresa;
        $avisoCnpj = null;
        if ($row->cnpj_certificado && $cnpjEmpresa && ! $cnpjIdentico) {
            $avisoCnpj = 'CNPJ do certificado ('.Cnpj::format($row->cnpj_certificado).') difere do cadastro da empresa ('.Cnpj::format($cnpjEmpresa).').';
        }
        if (! $row->cnpj_certificado) {
            $avisoCnpj = 'Não foi possível extrair CNPJ do certificado — confira o arquivo ICP-Brasil.';
        }

        $avisoCadeia = $row->tem_cadeia
            ? null
            : 'O arquivo não inclui intermediárias. Exporte o A1 com a cadeia de certificação para evitar rejeição SEFAZ (cStat 283).';

        return [
            'presente' => true,
            'arquivo_nome' => $row->arquivo_nome,
            'tamanho_bytes' => $row->tamanho_bytes,
            'subject_cn' => $row->subject_cn,
            'issuer_cn' => $row->issuer_cn,
            'serial' => $row->serial,
            'fingerprint_sha256' => $row->fingerprint_sha256,
            'cnpj_certificado' => $row->cnpj_certificado,
            'cnpj_certificado_formatado' => $row->cnpj_certificado ? Cnpj::format($row->cnpj_certificado) : null,
            'cnpj_identico' => $cnpjIdentico,
            'valido_de' => $row->valido_de?->toIso8601String(),
            'valido_ate' => $row->valido_ate?->toIso8601String(),
            'status' => $status,
            'dias_para_vencer' => $dias,
            'tem_cadeia' => $row->tem_cadeia,
            'aviso_cadeia' => $avisoCadeia,
            'aviso_cnpj' => $avisoCnpj,
            'apto' => ($status === 'VIGENTE' || $status === 'A_VENCER') && $cnpjIdentico === true,
            'uploaded_at' => $row->uploaded_at?->toIso8601String(),
        ];
    }

    private function statusVigencia(CertificadoA1 $row, int $alertaDias): string
    {
        if (! $row->valido_de || ! $row->valido_ate) {
            return 'DESCONHECIDO';
        }
        if ($row->valido_de->isFuture()) {
            return 'AINDA_NAO_VALIDO';
        }
        if ($row->valido_ate->isPast()) {
            return 'VENCIDO';
        }
        $dias = (int) now()->startOfDay()->diffInDays($row->valido_ate->copy()->startOfDay(), false);
        if ($dias <= $alertaDias) {
            return 'A_VENCER';
        }

        return 'VIGENTE';
    }

    private function sanitizarNome(?string $nome): string
    {
        $nome = basename((string) $nome);
        $nome = preg_replace('/[^A-Za-z0-9._-]+/', '_', $nome) ?: 'certificado.pfx';

        return substr($nome, 0, 180);
    }
}
