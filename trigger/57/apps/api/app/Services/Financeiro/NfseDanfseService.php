<?php

namespace App\Services\Financeiro;

use App\Models\NfseTomada;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * XML guardado da NFS-e tomada e DANFSe em HTML, no layout auxiliar nacional.
 */
final class NfseDanfseService
{
    public function xml(NfseTomada $nota): string
    {
        if (! $nota->xml_path || ! Storage::disk('local')->exists($nota->xml_path)) {
            throw ValidationException::withMessages(['xml' => 'XML desta NFS-e não está guardado.']);
        }

        return (string) Storage::disk('local')->get($nota->xml_path);
    }

    public function html(NfseTomada $nota): string
    {
        $xml = $this->xml($nota);
        $doc = new \DOMDocument('1.0', 'UTF-8');
        if (! @$doc->loadXML($xml)) {
            throw ValidationException::withMessages(['xml' => 'XML desta NFS-e está inválido.']);
        }
        $xp = new \DOMXPath($doc);

        $inf = $xp->query('//*[local-name()="infNFSe"]')->item(0);
        $dps = $xp->query('//*[local-name()="infDPS"]')->item(0);
        $emit = $xp->query('//*[local-name()="emit"]')->item(0);
        $prest = $dps instanceof \DOMElement ? $this->no($xp, $dps, 'prest') : null;
        $toma = $xp->query('//*[local-name()="toma"]')->item(0);
        $raiz = $xp->query('//*[local-name()="NFSe"]')->item(0);

        $chave = preg_replace('/\D/', '', (string) $nota->chave) ?: (string) $nota->chave;
        if (strlen($chave) !== 50 && $inf instanceof \DOMElement) {
            $id = preg_replace('/\D/', '', $inf->getAttribute('Id')) ?: '';
            if (strlen($id) === 50) {
                $chave = $id;
            }
        }

        $versao = $raiz instanceof \DOMElement ? ($raiz->getAttribute('versao') ?: '1.01') : '1.01';
        $tpAmb = $this->txt($xp, 'tpAmb');
        $consulta = strlen($chave) === 50
            ? (($tpAmb === '1' ? 'https://www.nfse.gov.br' : 'https://www.producaorestrita.nfse.gov.br').'/ConsultaPublica/?tpc=1&chave='.$chave)
            : '';

        $municipioEmi = $this->txt($xp, 'xLocEmi');
        $prefeitura = $municipioEmi !== '' ? 'Prefeitura Municipal de '.$municipioEmi : '';
        $contatoPref = $this->contatoPrefeitura($this->primeiro($xp, ['cLocEmi', 'cMun']));

        $prestador = $emit instanceof \DOMElement ? $emit : $prest;
        $logo = $this->logo();
        $qr = $consulta !== '' ? NfseDanfseQr::svg($consulta) : '';

        $cTrib = $this->txt($xp, 'cTribNac');
        $xTrib = $this->txt($xp, 'xTribNac');
        $tribNac = trim($this->codigoTrib($cTrib).($xTrib !== '' ? ' - '.$xTrib : ''));
        $cNbs = $this->txt($xp, 'cNBS');
        $xNbs = $this->txt($xp, 'xNBS');
        $nbs = trim($this->codigoNbs($cNbs).($xNbs !== '' ? ' - '.$xNbs : ''));

        $tpRet = $this->txt($xp, 'tpRetISSQN');
        $issRetido = $tpRet !== '' && $tpRet !== '1';
        $vServ = $this->primeiro($xp, ['vServico', 'vServ']) ?: (string) $nota->valor_total;
        $vLiq = $this->txt($xp, 'vLiq') ?: $vServ;
        $pTotSn = $this->txt($xp, 'pTotTribSN');

        $titulo = 'DANFSe '.($nota->numero ?: $nota->codigo);

        $html = '<!doctype html><html lang="pt-BR"><head><meta charset="utf-8"><title>'.$this->e($titulo).'</title><style>
@page{size:A4;margin:8mm}
body{margin:0;background:#ececec;color:#000;font-family:"Courier New",Courier,monospace}
.folha{width:190mm;margin:10px auto;background:#fff;padding:6mm;box-sizing:border-box}
.danfse{border:0.4pt solid #333}
.cab{display:grid;grid-template-columns:42mm 1fr 58mm;align-items:center;min-height:18mm;border-bottom:0.4pt solid #333;padding:1.6mm 2mm}
.cab img{width:36mm;height:auto;display:block}
.cab .tit{text-align:center}
.cab .tit strong{display:block;font-size:13px}
.cab .tit span{display:block;font-size:11px;font-weight:700;margin-top:1mm}
.cab .pref{text-align:right;font-size:7px;line-height:1.3}
.faixa{border-bottom:0.4pt solid #333;padding:1.6mm 1.8mm 1.8mm}
.faixa h2{margin:0 0 1.2mm;font-size:8px;font-weight:700}
.faixa h2 small{display:block;font-weight:400;font-size:7.5px}
.grade{display:grid;gap:1.5mm 2.2mm}
.g4{grid-template-columns:repeat(4,1fr)}
.g3{grid-template-columns:1fr 1fr 1.35fr}
.g2{grid-template-columns:1.15fr 1.85fr}
.campo{min-width:0}
.campo b{display:block;font-size:7px;font-weight:700;line-height:1.15}
.campo span{display:block;font-size:8px;line-height:1.25;margin-top:0.5mm;overflow-wrap:anywhere}
.ident{display:grid;grid-template-columns:1fr 52mm;gap:2.5mm;align-items:center}
.ident .chave{margin-bottom:1.6mm}
.qr{display:grid;grid-template-columns:18mm 1fr;gap:1.6mm;align-items:center}
.qr svg{width:18mm;height:18mm;display:block}
.qr p{margin:0;font-size:6px;line-height:1.2;color:#444}
.parte{display:grid;grid-template-columns:repeat(4,1fr);gap:1.5mm 2.2mm;align-items:start}
.parte h2{margin:0;font-size:8px;font-weight:700}
.parte h2 small{display:block;font-weight:400;font-size:7.5px}
.span2{grid-column:span 2}
.desc{margin-top:1.6mm}
.linha{border-top:0.4pt solid #333;margin:1.6mm 0 1.2mm}
.sub{margin:0 0 1.2mm;font-size:8px;font-weight:700}
.rodape{margin:2mm 0 0;text-align:center;font-size:7px;color:#444}
@media print{body{background:#fff}.folha{margin:0;width:auto;padding:0}}
</style></head><body><div class="folha"><article class="danfse">';

        $html .= '<header class="cab">'
            .($logo !== '' ? '<img src="'.$logo.'" alt="NFS-e">' : '<div></div>')
            .'<div class="tit"><strong>DANFSe v'.$this->e($versao).'</strong><span>Documento Auxiliar da NFS-e</span></div>'
            .'<div class="pref">'.$this->e($prefeitura)
            .($contatoPref['telefone'] !== '' ? '<br>'.$this->e($contatoPref['telefone']) : '')
            .($contatoPref['email'] !== '' ? '<br>'.$this->e($contatoPref['email']) : '')
            .'</div>'
            .'</header>';

        $html .= '<section class="faixa ident"><div>'
            .'<div class="chave">'.$this->campo('Chave de Acesso da NFS-e', $chave).'</div>'
            .'<div class="grade g3">'
            .$this->campo('Número da NFS-e', $this->txt($xp, 'nNFSe') ?: (string) $nota->numero)
            .$this->campo('Competência da NFS-e', $this->data($this->txt($xp, 'dCompet') ?: (string) $nota->emitido_em?->toDateString()))
            .$this->campo('Data e Hora da emissão da NFS-e', $this->quando($this->txt($xp, 'dhProc') ?: $this->txt($xp, 'dhEmi')))
            .'</div><div class="grade g3" style="margin-top:1.5mm">'
            .$this->campo('Número da DPS', $this->txt($xp, 'nDPS'))
            .$this->campo('Série da DPS', $this->txt($xp, 'serie'))
            .$this->campo('Data e Hora da emissão da DPS', $this->quando($this->noTexto($xp, $dps, 'dhEmi') ?: $this->txt($xp, 'dhEmi')))
            .'</div></div><div class="qr">'.$qr
            .'<p>A autenticidade desta NFS-e pode ser verificada pela leitura deste código QR ou pela consulta da chave de acesso no portal nacional da NFS-e</p>'
            .'</div></section>';

        $html .= $this->parte($xp, $prestador, true);
        $html .= $this->parte($xp, $toma instanceof \DOMElement ? $toma : null, false);

        $html .= '<section class="faixa"><h2>SERVIÇO PRESTADO</h2><div class="grade g4">'
            .$this->campo('Código de Tributação Nacional', $tribNac)
            .$this->campo('Código de Tributação Municipal', $this->txt($xp, 'cTribMun'))
            .$this->campo('Local da Prestação', $this->local($this->txt($xp, 'xLocPrestacao'), $prestador, $xp))
            .$this->campo('País de Prestação', $this->pais($this->txt($xp, 'cPaisPrestacao')) ?: 'Brasil')
            .'</div><div class="desc">'
            .$this->campo('Descrição do Serviço', $this->txt($xp, 'xDescServ') ?: $xTrib)
            .'</div></section>';

        $html .= '<section class="faixa"><h2>TRIBUTAÇÃO MUNICIPAL</h2><div class="grade g4">'
            .$this->campo('Tributação do ISSQN', $this->tribIssqn($this->txt($xp, 'tribISSQN')))
            .$this->campo('País Resultado da Prestação do Serviço', $this->paisResultado($xp))
            .$this->campo('Município de Incidência do ISSQN', $this->local($this->txt($xp, 'xLocIncid'), $prestador, $xp))
            .$this->campo('Regime Especial de Tributação', $this->regimeEspecial($this->txt($xp, 'regEspTrib')))
            .'</div><div class="grade g4" style="margin-top:1.4mm">'
            .$this->campo('Tipo de Imunidade', $this->imunidade($this->txt($xp, 'tpImunidade')))
            .$this->campo('Suspensão da Exigibilidade do ISSQN', $this->suspensao($this->txt($xp, 'tpSusp')))
            .$this->campo('Número Processo Suspensão', $this->txt($xp, 'nProcesso'))
            .$this->campo('Benefício Municipal', $this->txt($xp, 'nBM'))
            .'</div><div class="grade g4" style="margin-top:1.4mm">'
            .$this->campo('Valor do Serviço', $this->moeda($vServ), true)
            .$this->campo('Desconto incondicionado', $this->moeda($this->txt($xp, 'vDescIncond')), true)
            .$this->campo('Total Deduções/Reduções', $this->moeda($this->txt($xp, 'vDR')) ?: 'R$ 0,00', true)
            .$this->campo('Cálculo do BM', $this->moeda($this->txt($xp, 'vCalcBM')) ?: 'R$ 0,00', true)
            .'</div><div class="grade g4" style="margin-top:1.4mm">'
            .$this->campo('BC ISSQN', $this->moeda($this->txt($xp, 'vBC')), true)
            .$this->campo('Alíquota Aplicada %', $this->txt($xp, 'pAliqAplic') !== '' ? $this->txt($xp, 'pAliqAplic') : $this->txt($xp, 'pAliq'))
            .$this->campo('Retenção do ISSQN', $this->retencaoIss($tpRet))
            .$this->campo('ISSQN Apurado', $issRetido ? '' : $this->moeda($this->txt($xp, 'vISSQN')), true)
            .'</div><div class="linha"></div><p class="sub">TRIBUTAÇÃO FEDERAL</p><div class="grade g4">'
            .$this->campo('IRRF', $this->moeda($this->txt($xp, 'vRetIRRF')), true)
            .$this->campo('Contribuição Previdenciária - Retida', $this->moeda($this->txt($xp, 'vRetCP')), true)
            .$this->campo('Contribuições Sociais - Retidas', $this->moeda($this->txt($xp, 'vRetCSLL')), true)
            .$this->campo('Descrição Contrib. Sociais - Retidas', $this->retencaoPis($this->txt($xp, 'tpRetPisCofins')))
            .'</div><div class="grade g4" style="margin-top:1.4mm">'
            .$this->campo('PIS - Débito Apuração Própria', $this->moeda($this->txt($xp, 'vPis')), true)
            .$this->campo('COFINS - Débito Apuração Própria', $this->moeda($this->txt($xp, 'vCofins')), true)
            .'</div></section>';

        $html .= '<section class="faixa"><h2>VALOR TOTAL DA NFS-E</h2><div class="grade g4">'
            .$this->campo('Valor do Serviço', $this->moeda($vServ), true)
            .$this->campo('Desconto Condicionado', $this->moeda($this->txt($xp, 'vDescCond')), true)
            .$this->campo('Desconto Incondicionado', $this->moeda($this->txt($xp, 'vDescIncond')) ?: 'R$ 0,00', true)
            .$this->campo('ISSQN Retido', $issRetido ? $this->moeda($this->txt($xp, 'vISSQN')) : '', true)
            .'</div><div class="grade g4" style="margin-top:1.4mm">'
            .$this->campo('IRRF, CP, CSLL - Retidos', $this->moeda($this->txt($xp, 'vTotalRet')) ?: 'R$ 0,00', true)
            .$this->campo('PIS/COFINS Retidos', $this->moeda($this->pisCofinsRetidos($xp)) ?: 'R$ 0,00', true)
            .$this->campo('Valor Líquido da NFS-e', $this->moeda($vLiq), true)
            .'</div><div class="linha"></div><p class="sub">TOTAIS APROXIMADOS DOS TRIBUTOS</p><div class="grade g3">'
            .$this->campo('Federais', $pTotSn !== '' && is_numeric($pTotSn) ? number_format((float) $pTotSn, 2, ',', '.').'% (SN)' : $this->tributoAprox($this->txt($xp, 'vTotTribFed'), $this->txt($xp, 'pTotTribFed')))
            .$this->campo('Estaduais', $this->tributoAprox($this->txt($xp, 'vTotTribEst'), $this->txt($xp, 'pTotTribEst')))
            .$this->campo('Municipais', $this->tributoAprox($this->txt($xp, 'vTotTribMun'), $this->txt($xp, 'pTotTribMun')))
            .'</div></section>';

        $info = $this->txt($xp, 'xInfComp');
        $descServ = $this->txt($xp, 'xDescServ');
        if ($info !== '' && $info === $descServ) {
            $info = '';
        }
        $html .= '<section class="faixa"><h2>INFORMAÇÕES COMPLEMENTARES</h2>'
            .($info !== '' ? '<div class="campo"><span>'.$this->e($info).'</span></div>' : '')
            .($nbs !== '' ? $this->campo('NBS', $nbs) : '')
            .($this->txt($xp, 'chSubstda') !== '' ? $this->campo('NFSe Substituta', $this->txt($xp, 'chSubstda')) : '')
            .'</section>';

        $html .= '</article><p class="rodape">Documento gerado localmente conforme Nota Técnica 008/2026 — DANFSe v2.0. Consulte a autenticidade pelo QR Code ou no portal nacional da NFS-e.</p></div></body></html>';

        return $html;
    }

    private function parte(\DOMXPath $xp, ?\DOMElement $no, bool $emitente): string
    {
        $titulo = $emitente
            ? '<h2>EMITENTE DA NFS-e<small>Prestador do Serviço</small></h2>'
            : '<h2>TOMADOR DO SERVIÇO</h2>';
        if (! $no instanceof \DOMElement) {
            return '<section class="faixa">'.$titulo.'<div class="campo"><span>Não identificado na NFS-e</span></div></section>';
        }

        $doc = $this->filho($xp, $no, 'CNPJ') ?: $this->filho($xp, $no, 'CPF') ?: $this->filho($xp, $no, 'NIF');
        $endereco = trim(implode(' ', array_filter([
            $this->filho($xp, $no, 'xLgr'),
            $this->filho($xp, $no, 'nro'),
            $this->filho($xp, $no, 'xCpl'),
            $this->filho($xp, $no, 'xBairro') !== '' ? '- '.$this->filho($xp, $no, 'xBairro') : '',
        ])));

        $html = '<section class="faixa"><div class="parte">'.$titulo
            .$this->campo('CNPJ / CPF / NIF', $this->documento($doc))
            .$this->campo('Inscrição Municipal', $this->filho($xp, $no, 'IM'))
            .$this->campo('Telefone', $this->telefone($this->filho($xp, $no, 'fone')))
            .'<div class="span2">'.$this->campo('Nome / Nome empresarial', $this->filho($xp, $no, 'xNome')).'</div>'
            .'<div class="span2">'.$this->campo('E-mail', $this->filho($xp, $no, 'email')).'</div>'
            .'<div class="span2">'.$this->campo('Endereço', $endereco).'</div>'
            .$this->campo('Municipio', $this->municipioParte($xp, $no, $emitente))
            .$this->campo('CEP', $this->cep($this->filho($xp, $no, 'CEP')));

        if ($emitente) {
            $html .= '<div class="span2">'.$this->campo('Simples Nacional na Data de Competência', $this->simples($this->txt($xp, 'opSimpNac'))).'</div>'
                .'<div class="span2">'.$this->campo('Regime de Apuração Tributária pelo SN', $this->regimeSn($this->txt($xp, 'regApTribSN'))).'</div>';
        }

        $html .= '</div>';

        return $html.'</section>';
    }

    private function campo(string $rotulo, string $valor, bool $moeda = false): string
    {
        $texto = $valor !== '' ? $valor : '';
        if ($moeda && $texto !== '' && ! str_starts_with($texto, 'R$')) {
            $texto = 'R$ '.$texto;
        }

        return '<div class="campo"><b>'.$this->e($rotulo).'</b><span>'.$this->e($texto).'</span></div>';
    }

    /** @return array{telefone: string, email: string} */
    private function contatoPrefeitura(string $ibge): array
    {
        $path = base_path('resources/nfse/prefeitura-contatos.json');
        if ($ibge === '' || ! is_file($path)) {
            return ['telefone' => '', 'email' => ''];
        }
        $base = json_decode((string) file_get_contents($path), true);
        $item = is_array($base) ? ($base[$ibge] ?? null) : null;
        if (! is_array($item)) {
            return ['telefone' => '', 'email' => ''];
        }
        $fone = preg_replace('/\D/', '', (string) ($item['telefone'] ?? '')) ?: '';
        $telefone = match (strlen($fone)) {
            11 => preg_replace('/^(\d{2})(\d{5})(\d{4})$/', '($1)$2-$3', $fone) ?: $fone,
            10 => preg_replace('/^(\d{2})(\d{4})(\d{4})$/', '($1)$2-$3', $fone) ?: $fone,
            default => $fone,
        };

        return [
            'telefone' => $telefone,
            'email' => trim((string) ($item['email'] ?? '')),
        ];
    }

    private function municipioParte(\DOMXPath $xp, \DOMElement $no, bool $emitente): string
    {
        $nome = $this->filho($xp, $no, 'xMun');
        $uf = $this->filho($xp, $no, 'UF');
        $cMun = $this->filho($xp, $no, 'cMun');
        if ($emitente && $nome === '') {
            $nome = $this->txt($xp, 'xLocEmi') ?: $nome;
        }
        if ($nome === '' && $cMun !== '') {
            foreach ([['cLocEmi', 'xLocEmi'], ['cLocIncid', 'xLocIncid'], ['cLocPrestacao', 'xLocPrestacao']] as [$codigo, $rotulo]) {
                if ($this->txt($xp, $codigo) === $cMun && $this->txt($xp, $rotulo) !== '') {
                    $nome = $this->txt($xp, $rotulo);
                    break;
                }
            }
        }
        if ($uf === '' && $cMun !== '') {
            foreach (['emit', 'prest', 'toma'] as $parte) {
                $nodes = $xp->query('//*[local-name()="'.$parte.'"]');
                $alvo = $nodes !== false ? $nodes->item(0) : null;
                if (! $alvo instanceof \DOMElement) {
                    continue;
                }
                if ($this->filho($xp, $alvo, 'cMun') === $cMun && $this->filho($xp, $alvo, 'UF') !== '') {
                    $uf = $this->filho($xp, $alvo, 'UF');
                    break;
                }
            }
        }
        if ($nome === '') {
            return '';
        }

        return $uf !== '' ? $nome.' - '.$uf : $nome;
    }

    private function logo(): string
    {
        $path = base_path('resources/nfse/logo-nfse-horizontal.png');
        if (! is_file($path)) {
            return '';
        }

        return 'data:image/png;base64,'.base64_encode((string) file_get_contents($path));
    }

    private function no(\DOMXPath $xp, \DOMNode $ctx, string $nome): ?\DOMElement
    {
        $nodes = $xp->query('.//*[local-name()="'.$nome.'"]', $ctx);
        $item = $nodes !== false ? $nodes->item(0) : null;

        return $item instanceof \DOMElement ? $item : null;
    }

    private function noTexto(\DOMXPath $xp, ?\DOMNode $ctx, string $nome): string
    {
        if (! $ctx instanceof \DOMNode) {
            return '';
        }
        $nodes = $xp->query('.//*[local-name()="'.$nome.'"]', $ctx);
        if ($nodes === false || $nodes->length < 1) {
            return '';
        }

        return trim((string) $nodes->item(0)?->textContent);
    }

    /** @param  list<string>  $nomes */
    private function primeiro(\DOMXPath $xp, array $nomes): string
    {
        foreach ($nomes as $nome) {
            $valor = $this->txt($xp, $nome);
            if ($valor !== '') {
                return $valor;
            }
        }

        return '';
    }

    private function filho(\DOMXPath $xp, \DOMNode $ctx, string $nome): string
    {
        $nodes = $xp->query('.//*[local-name()="'.$nome.'"]', $ctx);
        if ($nodes === false || $nodes->length < 1) {
            return '';
        }

        return trim((string) $nodes->item(0)?->textContent);
    }

    private function txt(\DOMXPath $xp, string $nome): string
    {
        $nodes = $xp->query('//*[local-name()="'.$nome.'"]');
        if ($nodes === false || $nodes->length < 1) {
            return '';
        }

        return trim((string) $nodes->item(0)?->textContent);
    }

    private function local(string $nome, ?\DOMElement $prestador, \DOMXPath $xp): string
    {
        $nome = trim($nome);
        if ($nome === '') {
            return '';
        }
        if (preg_match('/ - [A-Z]{2}$/', $nome)) {
            return $nome;
        }
        $uf = $prestador instanceof \DOMElement ? $this->filho($xp, $prestador, 'UF') : '';

        return $uf !== '' ? $nome.' - '.$uf : $nome;
    }

    private function pais(string $codigo): string
    {
        if ($codigo === '' || $codigo === '105' || $codigo === 'BR') {
            return $codigo === '' ? '' : 'Brasil';
        }

        return $codigo;
    }

    private function paisResultado(\DOMXPath $xp): string
    {
        $codigo = $this->txt($xp, 'cPaisConsum') ?: $this->txt($xp, 'cPaisResult');
        if ($codigo !== '') {
            return $this->pais($codigo) ?: 'Brasil';
        }
        if ($this->txt($xp, 'tribISSQN') === '3') {
            return '';
        }

        return 'Brasil';
    }

    private function simples(string $codigo): string
    {
        return match ($codigo) {
            '1' => 'Não Optante',
            '2' => 'Optante - Microempreendedor Individual (MEI)',
            '3' => 'Optante - Microempresa ou Empresa de Pequeno Porte (ME/EPP)',
            default => '',
        };
    }

    private function regimeSn(string $codigo): string
    {
        return match ($codigo) {
            '1' => 'Regime de apuração dos tributos federais e municipal pelo SN',
            '2' => 'Regime de apuração dos tributos federais pelo SN e o ISSQN pela NFS-e conforme respectiva legislação municipal do tributo',
            '3' => 'Regime de apuração dos tributos federais e municipal pela NFS-e conforme respectivas legilações federal e municipal de cada tributo',
            default => '',
        };
    }

    private function tribIssqn(string $codigo): string
    {
        return match ($codigo) {
            '1' => 'Operação tributável',
            '2' => 'Imunidade',
            '3' => 'Exportação de serviço',
            '4' => 'Não Incidência',
            default => '',
        };
    }

    private function imunidade(string $codigo): string
    {
        return match ($codigo) {
            '0' => 'Imunidade (tipo não informado na nota de origem)',
            '1' => 'Patrimônio, renda ou serviços, uns dos outros (CF88, Art 150, VI, a)',
            '2' => 'Templos de qualquer culto (CF88, Art 150, VI, b)',
            '3' => 'Patrimônio, renda ou serviços dos partidos políticos, inclusive suas fundações, das entidades sindicais dos trabalhadores, das instituições de educação e de assistência social, sem fins lucrativos (CF88, Art 150, VI, c)',
            '4' => 'Livros, jornais, periódicos e o papel destinado a sua impressão (CF88, Art 150, VI, d)',
            '5' => 'Fonogramas e videofonogramas musicais produzidos no Brasil contendo obras musicais ou literomusicais de autores brasileiros (CF88, Art 150, VI, e)',
            default => '',
        };
    }

    private function suspensao(string $codigo): string
    {
        return match ($codigo) {
            '' => 'Não',
            '1' => 'Exigibilidade do ISSQN Suspensa por Decisão Judicial',
            '2' => 'Exigibilidade do ISSQN Suspensa por Processo Administrativo',
            default => '',
        };
    }

    private function regimeEspecial(string $codigo): string
    {
        return match ($codigo) {
            '', '0' => 'Nenhum',
            '1' => 'Ato Cooperado (Cooperativa)',
            '2' => 'Estimativa',
            '3' => 'Microempresa Municipal',
            '4' => 'Notário ou Registrador',
            '5' => 'Profissional Autônomo',
            '6' => 'Sociedade de Profissionais',
            default => 'Nenhum',
        };
    }

    private function retencaoIss(string $codigo): string
    {
        return match ($codigo) {
            '1' => 'Não Retido',
            '2' => 'Retido pelo Tomador',
            '3' => 'Retido pelo Intermediário',
            default => '',
        };
    }

    private function retencaoPis(string $codigo): string
    {
        return match ($codigo) {
            '0' => 'PIS/COFINS/CSLL Não Retidos',
            '1' => 'PIS/COFINS Retidos (transição)',
            '2' => 'PIS/COFINS Não Retidos (transição)',
            '3' => 'PIS/COFINS/CSLL Retidos',
            '4' => 'PIS/COFINS Retidos, CSLL Não Retido',
            '5' => 'PIS Retido, COFINS/CSLL Não Retidos',
            '6' => 'COFINS Retido, PIS/CSLL Não Retidos',
            '7' => 'PIS Não Retido, COFINS/CSLL Retidos',
            '8' => 'PIS/COFINS Não Retidos, CSLL Retido',
            '9' => 'COFINS Não Retido, PIS/CSLL Retidos',
            default => '',
        };
    }

    private function pisCofinsRetidos(\DOMXPath $xp): string
    {
        $tipo = $this->txt($xp, 'tpRetPisCofins');
        if ($tipo === '' || $tipo === '0' || $tipo === '2') {
            return $this->txt($xp, 'vRetCSLL') !== '' ? '0' : '';
        }

        return $this->txt($xp, 'vRetCSLL');
    }

    private function tributoAprox(string $valor, string $percentual): string
    {
        if ($valor !== '' && is_numeric($valor) && (float) $valor > 0) {
            return $this->moeda($valor);
        }
        if ($percentual !== '' && is_numeric($percentual) && (float) $percentual > 0) {
            return number_format((float) $percentual, 2, ',', '.').'%';
        }

        return '';
    }

    private function codigoTrib(string $codigo): string
    {
        $d = preg_replace('/\D/', '', $codigo) ?: '';
        if (strlen($d) < 6) {
            return $codigo;
        }

        return substr($d, 0, 2).'.'.substr($d, 2, 2).'.'.substr($d, 4);
    }

    private function codigoNbs(string $codigo): string
    {
        $d = preg_replace('/\D/', '', $codigo) ?: '';
        if (strlen($d) < 9) {
            return $codigo;
        }

        return substr($d, 0, 1).'.'.substr($d, 1, 4).'.'.substr($d, 5, 2).'.'.substr($d, 7, 2);
    }

    private function documento(string $valor): string
    {
        $d = preg_replace('/\D/', '', $valor) ?: '';
        if (strlen($d) === 14) {
            return preg_replace('/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/', '$1.$2.$3/$4-$5', $d) ?: $valor;
        }
        if (strlen($d) === 11) {
            return preg_replace('/^(\d{3})(\d{3})(\d{3})(\d{2})$/', '$1.$2.$3-$4', $d) ?: $valor;
        }

        return $valor;
    }

    private function cep(string $valor): string
    {
        $d = preg_replace('/\D/', '', $valor) ?: '';
        if (strlen($d) !== 8) {
            return $valor;
        }

        return substr($d, 0, 5).'-'.substr($d, 5);
    }

    private function telefone(string $valor): string
    {
        $d = preg_replace('/\D/', '', $valor) ?: '';
        if (strlen($d) === 11) {
            return preg_replace('/^(\d{2})(\d{5})(\d{4})$/', '($1) $2-$3', $d) ?: $valor;
        }
        if (strlen($d) === 10) {
            return preg_replace('/^(\d{2})(\d{4})(\d{4})$/', '($1) $2-$3', $d) ?: $valor;
        }

        return $valor;
    }

    private function moeda(string $valor): string
    {
        if ($valor === '' || ! is_numeric($valor)) {
            return '';
        }

        return 'R$ '.number_format((float) $valor, 2, ',', '.');
    }

    private function data(string $valor): string
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $valor, $m)) {
            return $m[3].'/'.$m[2].'/'.$m[1];
        }

        return $valor;
    }

    private function quando(string $valor): string
    {
        if ($valor === '') {
            return '';
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2}):(\d{2})/', $valor, $m)) {
            return $m[3].'/'.$m[2].'/'.$m[1].' '.$m[4].':'.$m[5].':'.$m[6];
        }
        $ts = strtotime($valor);
        if ($ts === false) {
            return $valor;
        }

        return date('d/m/Y H:i:s', $ts);
    }

    private function e(string $valor): string
    {
        return htmlspecialchars($valor, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
