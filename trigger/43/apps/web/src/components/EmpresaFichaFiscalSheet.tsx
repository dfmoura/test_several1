import type { ReactNode } from 'react';
import { TriggerAttribution } from './TriggerAttribution';
import { BRAND } from '../lib/brand';
import { crtLabel } from '../lib/empresaFiscal';
import {
  destinoFiscalLabel,
  finalidadeFiscalLabel,
  fonteEmissaoLabel,
  regimeFiscalLabel,
  type FichaFiscalEmissaoLinha,
} from '../lib/fichaFiscal';
import { formatCnae, formatCnpj, formatDate, formatDateTime, formatPercent } from '../lib/format';
import { ieStatusLabel } from '../lib/parceiroFiscal';

function dash(value: string | number | null | undefined): string {
  if (value === null || value === undefined) return '—';
  const s = String(value).trim();
  return s === '' ? '—' : s;
}

function formatDateTimeBr(d: Date): string {
  return d.toLocaleString('pt-BR', {
    day: '2-digit',
    month: '2-digit',
    year: 'numeric',
    hour: '2-digit',
    minute: '2-digit',
  });
}

type KvProps = {
  label: string;
  value: ReactNode;
  wide?: boolean;
};

function Kv({ label, value, wide }: KvProps) {
  return (
    <div className={`ficha-kv${wide ? ' ficha-kv-wide' : ''}`}>
      <span className="ficha-kv-label">{label}</span>
      <span className="ficha-kv-value">{value}</span>
    </div>
  );
}

function Section({
  title,
  children,
}: {
  title: string;
  children: ReactNode;
}) {
  return (
    <section className="ficha-section">
      <h3>{title}</h3>
      <div className="ficha-section-body">{children}</div>
    </section>
  );
}

export type FichaFiscalNcmGrupo = {
  rotulo: string;
  ativos: number;
  com_ncm: number;
  faltando_total: number;
  faltando: string[];
};

export type FichaFiscalSnapshot = {
  gerado_em: string;
  veredito: { apto: boolean; frase: string };
  emitente: {
    id: number;
    codigo: string;
    razao_social: string;
    nome_fantasia: string | null;
    cnpj: string | null;
    ie: string | null;
    ie_status: string | null;
    im: string | null;
    iest: string | null;
    cnae: string | null;
    uf: string | null;
    municipio: string | null;
    regime: string | null;
    crt: number | null;
    regime_desde: string | null;
    venda_ativa: boolean;
    situacao: string | null;
    cadastro_completo: boolean;
    apto_emissao_nfe: boolean;
    pendencias: string[];
    pendencias_emissao: string[];
  };
  diagnostico: {
    crt: number;
    regime: string | null;
    exige_perfil: boolean;
    apto_emissao_regime: boolean;
    mensagem: string;
  };
  aptidao_go_live: {
    apto: boolean;
    itens: Array<{
      id: string;
      ok: boolean;
      obrigatorio: boolean;
      titulo: string;
      detalhe: string;
    }>;
    pendencias: string[];
    avisos: string[];
  };
  operacoes: Array<{
    codigo: string;
    nome: string;
    finalidade: string;
    nat_op: string;
    cfop_interno: string;
    cfop_interestadual: string;
  }>;
  nota_mista: string;
  emissao: FichaFiscalEmissaoLinha[];
  usa_fallback_defaults: boolean;
  perfis_emissao: Array<{
    id: number;
    operacao_finalidade: string | null;
    vigencia_inicio: string | null;
    aplica_crt: number[] | null;
    csosn: string | null;
    cst_icms: string | null;
    p_icms: string | null;
    cst_pis: string | null;
    p_pis: string | null;
    cst_cofins: string | null;
    p_cofins: string | null;
    cst_ipi: string | null;
    c_enq: string | null;
    p_ipi: string | null;
    base_legal_icms: string | null;
    eh_default: boolean;
  }>;
  perfis_outros_enquadramentos: Array<{
    id: number;
    operacao_finalidade: string | null;
    aplica_crt: number[] | null;
    csosn: string | null;
  }>;
  a1: {
    cadastrado: boolean;
    apto_operacao: boolean;
    valido_ate: string | null;
    cnpj_bate_com_empresa: boolean | null;
    status: string | null;
  };
  canal: { driver: string; fake: boolean; rotulo: string };
  ibs_cbs: {
    ano: number;
    p_ibs_uf: string;
    p_ibs_mun: string;
    p_cbs: string;
    entra_vnf: boolean;
    nota: string;
  };
  ncm: {
    venda: { pa: FichaFiscalNcmGrupo; rev: FichaFiscalNcmGrupo; nota: string };
    cadastro: {
      mp: FichaFiscalNcmGrupo;
      emb: FichaFiscalNcmGrupo;
      muc: FichaFiscalNcmGrupo;
      svc: FichaFiscalNcmGrupo;
      nota: string;
    };
  };
  compra: { xml_soberano: boolean; nota: string };
  fora_desta_ficha: string[];
  leitura: string;
};

export type EmpresaFichaFiscalSheetProps = {
  ficha: FichaFiscalSnapshot;
  emitidoPor: string;
  emitidoEm: Date;
};

function ncmLinha(g: FichaFiscalNcmGrupo): string {
  return `${g.com_ncm} de ${g.ativos} com NCM de 8 dígitos`;
}

function impostosLinha(p: EmpresaFichaFiscalSheetProps['ficha']['perfis_emissao'][number]): string {
  const icms = p.csosn
    ? `CSOSN ${p.csosn}`
    : p.cst_icms
      ? `CST ${p.cst_icms} ${formatPercent(p.p_icms)}`
      : '—';
  const pis = p.cst_pis ? `PIS ${p.cst_pis} ${formatPercent(p.p_pis)}` : '';
  const cofins = p.cst_cofins ? `COFINS ${p.cst_cofins} ${formatPercent(p.p_cofins)}` : '';
  const ipi = p.cst_ipi
    ? `IPI ${p.cst_ipi}${p.c_enq ? ` cEnq ${p.c_enq}` : ''}${p.p_ipi ? ` ${formatPercent(p.p_ipi)}` : ''}`
    : '';
  return [icms, pis, cofins, ipi].filter(Boolean).join(' · ');
}

export function EmpresaFichaFiscalSheet({
  ficha,
  emitidoPor,
  emitidoEm,
}: EmpresaFichaFiscalSheetProps) {
  const e = ficha.emitente;
  const crt = e.crt;

  return (
    <article className="ficha-sheet" aria-label={`Ficha fiscal ${e.codigo}`}>
      <header className="ficha-masthead">
        <div className="ficha-masthead-brand">
          <img src={BRAND.licensee.logo} alt={BRAND.licensee.logoAlt} className="ficha-logo" />
          <div>
            <strong className="ficha-org">{e.razao_social}</strong>
            <span className="ficha-doc-label">Ficha fiscal · cadastro e impostos da EMP</span>
          </div>
        </div>
        <div className="ficha-masthead-id">
          <span className="ficha-doc-code">{e.codigo}</span>
          <span className="ficha-doc-when">{formatDateTimeBr(emitidoEm)}</span>
        </div>
      </header>

      <div className="ficha-title-block">
        <div className="ficha-title-main">
          <h2 className="ficha-razao">{e.razao_social}</h2>
          {e.nome_fantasia ? <p className="ficha-fantasia">{e.nome_fantasia}</p> : null}
        </div>
        <div className="ficha-title-meta">
          <span className={`ficha-chip ${ficha.veredito.apto ? 'ficha-chip-papel' : 'ficha-chip-urgente'}`}>
            {ficha.veredito.apto ? 'Apto' : 'Pendente'}
          </span>
          {e.regime ? <span className="ficha-chip ficha-chip-muted">{regimeFiscalLabel(e.regime)}</span> : null}
          {crt != null ? <span className="ficha-chip ficha-chip-muted">{crtLabel(crt)}</span> : null}
        </div>
      </div>

      <div className="ficha-kv-strip">
        <Kv label="CNPJ" value={formatCnpj(e.cnpj) || '—'} />
        <Kv label="IE" value={dash(e.ie)} />
        <Kv label="Foto" value={formatDateTime(ficha.gerado_em)} />
      </div>

      <Section title="Veredito para o contador">
        <p className="ficha-inline-list">{ficha.veredito.frase}</p>
        <p className="ficha-note">{ficha.diagnostico.mensagem}</p>
        <p className="ficha-note">{ficha.leitura}</p>
      </Section>

      <Section title="Emitente">
        <div className="ficha-kv-grid cols-4">
          <Kv label="CNPJ" value={formatCnpj(e.cnpj) || '—'} />
          <Kv label="IE" value={dash(e.ie)} />
          <Kv label="Status IE" value={e.ie_status ? ieStatusLabel(e.ie_status) : '—'} />
          <Kv label="IM" value={dash(e.im)} />
          <Kv label="IEST" value={dash(e.iest)} />
          <Kv label="CNAE" value={e.cnae ? formatCnae(e.cnae) : '—'} />
          <Kv
            label="Município / UF"
            value={[e.municipio, e.uf].filter(Boolean).join(' / ') || '—'}
          />
          <Kv label="Regime" value={regimeFiscalLabel(e.regime)} />
          <Kv label="CRT" value={crt != null ? crtLabel(crt) : '—'} />
          <Kv label="Regime desde" value={formatDate(e.regime_desde)} />
          <Kv label="Cadastro fiscal" value={e.cadastro_completo ? 'Completo' : 'Incompleto'} />
          <Kv label="Venda" value={e.venda_ativa ? 'Ativa' : 'Desligada'} />
        </div>
        {e.pendencias.length > 0 ? (
          <p className="ficha-note">Pendências cadastrais: {e.pendencias.join(' · ')}</p>
        ) : null}
        {e.pendencias_emissao.length > 0 ? (
          <p className="ficha-note">Bloqueios de emissão: {e.pendencias_emissao.join(' · ')}</p>
        ) : null}
      </Section>

      <Section title="O que a NF-e usa agora">
        {ficha.usa_fallback_defaults ? (
          <p className="ficha-note">
            Regime normal sem perfil completo. A tabela abaixo é fallback do motor — a emissão CRT 3
            permanece bloqueada até o parecer.
          </p>
        ) : null}
        <table className="ficha-table">
          <colgroup>
            <col style={{ width: '18%' }} />
            <col style={{ width: '16%' }} />
            <col style={{ width: '10%' }} />
            <col style={{ width: '28%' }} />
            <col style={{ width: '28%' }} />
          </colgroup>
          <thead>
            <tr>
              <th>Operação</th>
              <th>Destino</th>
              <th>CFOP</th>
              <th>ICMS / PIS / COFINS / IPI</th>
              <th>Natureza da operação</th>
            </tr>
          </thead>
          <tbody>
            {ficha.emissao.map((linha) => (
              <tr key={`${linha.finalidade}-${linha.destino}`}>
                <td>
                  {finalidadeFiscalLabel(linha.finalidade)}
                  <span className="ficha-note" style={{ display: 'block', margin: '0.15rem 0 0' }}>
                    {fonteEmissaoLabel(linha.fonte, ficha.usa_fallback_defaults)}
                  </span>
                </td>
                <td>{destinoFiscalLabel(linha.destino, linha.uf_destino)}</td>
                <td>{dash(linha.cfop)}</td>
                <td>
                  {linha.csosn
                    ? `CSOSN ${linha.csosn}`
                    : linha.cst_icms
                      ? `CST ${linha.cst_icms} ${formatPercent(linha.p_icms)}`
                      : '—'}
                  {` · PIS ${dash(linha.cst_pis)} ${formatPercent(linha.p_pis)}`}
                  {` · COFINS ${dash(linha.cst_cofins)} ${formatPercent(linha.p_cofins)}`}
                  {linha.cst_ipi
                    ? ` · IPI ${linha.cst_ipi}${linha.c_enq ? `/${linha.c_enq}` : ''} ${formatPercent(linha.p_ipi)}`
                    : ''}
                  {linha.base_legal_icms ? (
                    <span className="ficha-note" style={{ display: 'block', margin: '0.15rem 0 0' }}>
                      Base legal: {linha.base_legal_icms}
                    </span>
                  ) : null}
                </td>
                <td>{dash(linha.nat_op)}</td>
              </tr>
            ))}
          </tbody>
        </table>
        <p className="ficha-note">
          Pedido com produção e revenda: uma NF-e, CFOP no item, natureza do conjunto
          “{ficha.nota_mista}”.
          {crt === 4 ? ' MEI (CRT 4): CFOP de venda 5102 na mesma UF e 6102 em outra UF.' : ''}
        </p>
      </Section>

      <Section title="Operações cadastradas">
        <table className="ficha-table">
          <thead>
            <tr>
              <th>Código</th>
              <th>Finalidade</th>
              <th>Natureza</th>
              <th>CFOP mesma UF</th>
              <th>CFOP outra UF</th>
            </tr>
          </thead>
          <tbody>
            {ficha.operacoes.map((op) => (
              <tr key={op.codigo}>
                <td>{op.codigo}</td>
                <td>{finalidadeFiscalLabel(op.finalidade)}</td>
                <td>{dash(op.nat_op)}</td>
                <td>{dash(op.cfop_interno)}</td>
                <td>{dash(op.cfop_interestadual)}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </Section>

      <Section title="Perfis vigentes deste CRT">
        {ficha.perfis_emissao.length === 0 ? (
          <p className="ficha-empty">Nenhum perfil vigente para o CRT atual.</p>
        ) : (
          <table className="ficha-table">
            <thead>
              <tr>
                <th>Finalidade</th>
                <th>Desde</th>
                <th>Impostos</th>
                <th>Base legal ICMS</th>
              </tr>
            </thead>
            <tbody>
              {ficha.perfis_emissao.map((p) => (
                <tr key={p.id}>
                  <td>
                    {finalidadeFiscalLabel(p.operacao_finalidade)}
                    {p.eh_default ? ' · default' : ''}
                  </td>
                  <td>{formatDate(p.vigencia_inicio)}</td>
                  <td>{impostosLinha(p)}</td>
                  <td>{dash(p.base_legal_icms)}</td>
                </tr>
              ))}
            </tbody>
          </table>
        )}
        {ficha.perfis_outros_enquadramentos.length > 0 ? (
          <p className="ficha-note">
            Há {ficha.perfis_outros_enquadramentos.length} perfil(is) canônico(s) de outro CRT
            gravado(s) nesta EMP. Eles não entram na NF-e enquanto o CRT vigente for {crt ?? '—'}.
          </p>
        ) : null}
      </Section>

      <Section title="Aptidão para emitir">
        <table className="ficha-table">
          <thead>
            <tr>
              <th>Item</th>
              <th>Situação</th>
              <th>Detalhe</th>
            </tr>
          </thead>
          <tbody>
            {ficha.aptidao_go_live.itens.map((item) => (
              <tr key={item.id}>
                <td>
                  {item.titulo}
                  {item.obrigatorio ? '' : ' · aviso'}
                </td>
                <td>{item.ok ? 'OK' : item.obrigatorio ? 'Pendente' : 'Aviso'}</td>
                <td>{item.detalhe}</td>
              </tr>
            ))}
          </tbody>
        </table>
      </Section>

      <Section title="Certificado A1 e canal">
        <div className="ficha-kv-grid cols-4">
          <Kv label="A1 no cofre" value={ficha.a1.cadastrado ? 'Sim' : 'Não'} />
          <Kv label="A1 apto" value={ficha.a1.apto_operacao ? 'Sim' : 'Não'} />
          <Kv
            label="Validade"
            value={ficha.a1.valido_ate ? formatDateTime(ficha.a1.valido_ate) : '—'}
          />
          <Kv
            label="CNPJ do A1"
            value={
              ficha.a1.cnpj_bate_com_empresa == null
                ? '—'
                : ficha.a1.cnpj_bate_com_empresa
                  ? 'Confere com a EMP'
                  : 'Diverge da EMP'
            }
          />
        </div>
        <p className="ficha-note">{ficha.canal.rotulo} A ficha não exibe o arquivo nem a senha.</p>
      </Section>

      <Section title="IBS / CBS">
        <div className="ficha-kv-grid cols-4">
          <Kv label="Ano" value={String(ficha.ibs_cbs.ano)} />
          <Kv label="IBS UF" value={formatPercent(ficha.ibs_cbs.p_ibs_uf)} />
          <Kv label="IBS município" value={formatPercent(ficha.ibs_cbs.p_ibs_mun)} />
          <Kv label="CBS" value={formatPercent(ficha.ibs_cbs.p_cbs)} />
        </div>
        <p className="ficha-note">{ficha.ibs_cbs.nota}</p>
      </Section>

      <Section title="NCM do cadastro de mercadoria">
        <table className="ficha-table">
          <thead>
            <tr>
              <th>Família</th>
              <th>Cobertura</th>
              <th>Sem NCM de 8 dígitos</th>
            </tr>
          </thead>
          <tbody>
            {[ficha.ncm.venda.pa, ficha.ncm.venda.rev].map((g) => (
              <tr key={g.rotulo}>
                <td>{g.rotulo}</td>
                <td>{ncmLinha(g)}</td>
                <td>
                  {g.faltando_total === 0
                    ? '—'
                    : `${g.faltando.join(', ')}${
                        g.faltando_total > g.faltando.length
                          ? ` · +${g.faltando_total - g.faltando.length}`
                          : ''
                      }`}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
        <p className="ficha-note">{ficha.ncm.venda.nota}</p>
        <table className="ficha-table" style={{ marginTop: '0.5rem' }}>
          <thead>
            <tr>
              <th>Cadastro de apoio</th>
              <th>Cobertura</th>
              <th>Sem NCM de 8 dígitos</th>
            </tr>
          </thead>
          <tbody>
            {[
              ficha.ncm.cadastro.mp,
              ficha.ncm.cadastro.emb,
              ficha.ncm.cadastro.muc,
              ficha.ncm.cadastro.svc,
            ].map((g) => (
              <tr key={g.rotulo}>
                <td>{g.rotulo}</td>
                <td>{ncmLinha(g)}</td>
                <td>
                  {g.faltando_total === 0
                    ? '—'
                    : `${g.faltando_total} SKU(s)${
                        g.faltando.length ? ` · ${g.faltando.slice(0, 8).join(', ')}` : ''
                      }${g.faltando_total > 8 ? '…' : ''}`}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
        <p className="ficha-note">{ficha.ncm.cadastro.nota}</p>
      </Section>

      <Section title="Compra">
        <p className="ficha-inline-list">{ficha.compra.nota}</p>
      </Section>

      <Section title="Fora desta ficha">
        <ul className="ficha-inline-list" style={{ margin: 0, paddingLeft: '1.1rem' }}>
          {ficha.fora_desta_ficha.map((item) => (
            <li key={item}>{item}</li>
          ))}
        </ul>
      </Section>

      <Section title="Ciência do contador">
        <div className="ficha-kv-grid cols-2">
          <Kv label="Enquadramento conferido em" value="____ / ____ / ________" />
          <Kv label="Nome / CRC" value="______________________________" />
        </div>
        <p className="ficha-note">
          O ERP emite o que está no perfil. Alíquota e CST são parecer do contador — esta ficha não
          grava alteração.
        </p>
      </Section>

      <footer className="ficha-footer">
        <span>Uso interno · ficha fiscal · emitido por {emitidoPor}</span>
        <TriggerAttribution
          variant="print"
          className="ficha-powered"
          logoClassName="ficha-trigger"
        />
      </footer>
    </article>
  );
}
