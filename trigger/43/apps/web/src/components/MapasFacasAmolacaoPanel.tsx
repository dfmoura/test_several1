import { useCallback, useEffect, useState } from 'react';
import { FornecedorMapaCombobox } from './FornecedorMapaCombobox';
import { StatusPill } from './StatusPill';
import { ApiError, api } from '../lib/api';
import { onAbrirFichaClick } from '../lib/fichaNav';

type FacaRef = {
  id: number;
  medida?: string | null;
  fornecedor?: string | null;
  em_amolacao?: boolean;
  amolacao_id?: number | null;
};

type Amolacao = {
  id: number;
  codigo: string;
  prestador: string;
  os_prestador?: string | null;
  remessa_nf_numero?: string | null;
  remessa_emitida_em?: string | null;
  remessa_chave?: string | null;
  remessa_protocolo?: string | null;
  remessa_ncm?: string | null;
  remessa_valor?: string | null;
  remessa_status?: string | null;
  remessa_autorizada_em?: string | null;
  remessa_cancelada_em?: string | null;
  enviado_em?: string | null;
  previsao_retorno?: string | null;
  retornado_em?: string | null;
  situacao: string;
  obs?: string | null;
  facas: Array<{ id: number; medida?: string | null; n_facas?: number | null }>;
  nfse?: {
    id: number;
    numero?: string | null;
    emit_nome?: string | null;
    situacao?: string | null;
    c_trib_nac?: string | null;
    x_desc_serv?: string | null;
  } | null;
  retorno?: {
    id: number;
    numero?: string | null;
    emit_nome?: string | null;
    cfop?: string | null;
    nat_op?: string | null;
    ncm?: string | null;
    x_prod?: string | null;
    csosn?: string | null;
    remessa_nf_numero?: string | null;
    remessa_emitida_em?: string | null;
  } | null;
};

type RemessaPreview = {
  apto: boolean;
  pendencias: string[];
  cfop?: string | null;
  nat_op?: string | null;
  ncm?: string | null;
  valor?: string | null;
  ja_emitida?: boolean;
  avisos?: string[];
};

function hrefDanfeRemessa(id: number): string {
  return `/mapa-facas/amolacoes/${id}/remessa/danfe`;
}

function hrefPreviaDanfeRemessa(id: number, ncm: string, valor: string): string {
  const qs = new URLSearchParams({ previa: '1' });
  if (ncm.trim()) qs.set('ncm', ncm.trim());
  if (valor.trim()) qs.set('valor', valor.trim());
  return `/mapa-facas/amolacoes/${id}/remessa/danfe?${qs.toString()}`;
}

type Candidatos = {
  nfse: Array<{ id: number; numero?: string | null; emit_nome?: string | null; valor_total?: string | null; situacao: string }>;
  dfe: Array<{
    id: number;
    numero?: string | null;
    emit_nome?: string | null;
    valor_total?: string | null;
    tem_xml: boolean;
    retorno_conserto: boolean;
    cfop?: string | null;
  }>;
};

type Props = {
  faca: FacaRef;
  canWrite: boolean;
  onChanged: () => void;
};

function hojeLocal(): string {
  const d = new Date();
  const m = String(d.getMonth() + 1).padStart(2, '0');
  const day = String(d.getDate()).padStart(2, '0');
  return `${d.getFullYear()}-${m}-${day}`;
}

function situacaoLabel(s: string): string {
  if (s === 'ENVIADA') return 'Enviada';
  if (s === 'RETORNADA') return 'Retornada';
  if (s === 'CANCELADA') return 'Cancelada';
  return s;
}

export function MapasFacasAmolacaoPanel({ faca, canWrite, onChanged }: Props) {
  const [items, setItems] = useState<Amolacao[]>([]);
  const [aberta, setAberta] = useState<Amolacao | null>(null);
  const [candidatos, setCandidatos] = useState<Candidatos | null>(null);
  const [erro, setErro] = useState('');

  const mensagemErro = (e: unknown, fallback: string) => {
    if (e instanceof ApiError && e.details) {
      const detalhes = Object.values(e.details).flat().filter(Boolean);
      if (detalhes.length) return detalhes.join(' ');
    }
    return e instanceof Error ? e.message : fallback;
  };
  const [saving, setSaving] = useState(false);
  const [form, setForm] = useState({
    prestador: faca.fornecedor ?? '',
    os_prestador: '',
    remessa_nf_numero: '',
    enviado_em: hojeLocal(),
    previsao_retorno: '',
    obs: '',
  });
  const [nfseId, setNfseId] = useState('');
  const [dfeId, setDfeId] = useState('');
  const [preview, setPreview] = useState<RemessaPreview | null>(null);
  const [ncm, setNcm] = useState('');
  const [valorRemessa, setValorRemessa] = useState('');
  const [remessaExterna, setRemessaExterna] = useState('');
  const [justificativaCancel, setJustificativaCancel] = useState('');

  const load = useCallback(async () => {
    setErro('');
    try {
      const res = await api.get<{ items: Amolacao[] }>(`/facas/amolacoes?mapa_faca_id=${faca.id}`);
      setItems(res.items ?? []);
      const abertaAgora = (res.items ?? []).find((i) => i.situacao === 'ENVIADA') ?? null;
      setAberta(abertaAgora);
      if (abertaAgora) {
        try {
          const prev = await api.get<{ data: RemessaPreview }>(`/facas/amolacoes/${abertaAgora.id}/remessa/preview`);
          setPreview(prev.data);
          setNcm((atual) => atual || prev.data.ncm || '');
        } catch {
          setPreview(null);
        }
      } else {
        setPreview(null);
      }
    } catch (e) {
      setErro(mensagemErro(e, 'Falha ao carregar amolação.'));
    }
  }, [faca.id]);

  useEffect(() => {
    setForm((p) => ({ ...p, prestador: faca.fornecedor ?? p.prestador }));
    void load();
  }, [faca.fornecedor, load]);

  const carregarCandidatos = async () => {
    try {
      const res = await api.get<{ data: Candidatos }>('/facas/amolacoes/candidatos');
      setCandidatos(res.data);
    } catch (e) {
      setErro(mensagemErro(e, 'Falha ao ler as caixas fiscais.'));
    }
  };

  const enviar = async () => {
    if (!canWrite) return;
    setSaving(true);
    setErro('');
    try {
      await api.post('/facas/amolacoes', {
        mapa_faca_ids: [faca.id],
        prestador: form.prestador,
        os_prestador: form.os_prestador || null,
        remessa_nf_numero: form.remessa_nf_numero || null,
        enviado_em: form.enviado_em || null,
        previsao_retorno: form.previsao_retorno || null,
        obs: form.obs || null,
      });
      await load();
      onChanged();
    } catch (e) {
      setErro(mensagemErro(e, 'Falha ao enviar a faca.'));
    } finally {
      setSaving(false);
    }
  };

  const acao = async (path: string, body?: Record<string, unknown>) => {
    if (!canWrite) return;
    setSaving(true);
    setErro('');
    try {
      await api.post(path, body ?? {});
      await load();
      onChanged();
    } catch (e) {
      setErro(mensagemErro(e, 'Falha na operação.'));
    } finally {
      setSaving(false);
    }
  };

  return (
    <section className="mapa-facas-amolacao" aria-label="Amolação da faca">
      <div className="mapa-facas-amolacao-head">
        <h3>Amolação</h3>
        <StatusPill status={faca.em_amolacao ? 'em amolação' : 'na casa'} />
      </div>
      <p className="hint">
        Ciclo do ferramental. Remessa 5915/6915 não é venda. A NFS-e do serviço continua na
        Caixa de NFS-e. O retorno da NF-e não entra no estoque.
      </p>
      {erro ? <div className="alert alert-error">{erro}</div> : null}

      {aberta ? (
        <div className="mapa-facas-amolacao-aberta">
          <p>
            <strong>{aberta.codigo}</strong> · {aberta.prestador}
            {aberta.os_prestador ? ` · OS ${aberta.os_prestador}` : ''}
            {aberta.enviado_em ? ` · enviada em ${aberta.enviado_em}` : ''}
          </p>
          <dl className="mapa-facas-amolacao-fiscal">
            <div>
              <dt>Remessa</dt>
              <dd>
                {aberta.remessa_status === 'CANCELADO'
                  ? `NF ${aberta.remessa_nf_numero || '—'} cancelada${aberta.remessa_chave ? ' · XML no acervo' : ''}`
                  : aberta.remessa_nf_numero
                    ? `NF ${aberta.remessa_nf_numero}${aberta.remessa_emitida_em ? ` · ${aberta.remessa_emitida_em}` : ''}${aberta.remessa_chave ? ` · emitida no ERP${aberta.remessa_protocolo ? ` · prot. ${aberta.remessa_protocolo}` : ''}` : ' · emitida fora'}`
                    : 'Ainda sem NF-e de remessa'}
              </dd>
            </div>
            {aberta.retorno ? (
              <div>
                <dt>Retorno (XML)</dt>
                <dd>
                  NF {aberta.retorno.numero} · CFOP {aberta.retorno.cfop || '—'}
                  {aberta.retorno.ncm ? ` · NCM ${aberta.retorno.ncm}` : ''}
                  {aberta.retorno.csosn ? ` · CSOSN do prestador ${aberta.retorno.csosn}` : ''}
                </dd>
              </div>
            ) : null}
            {aberta.nfse ? (
              <div>
                <dt>NFS-e</dt>
                <dd>
                  {aberta.nfse.numero} · {aberta.nfse.situacao}
                  {aberta.nfse.c_trib_nac ? ` · ${aberta.nfse.c_trib_nac}` : ''}
                </dd>
              </div>
            ) : null}
          </dl>
          {aberta.remessa_chave ? (
            <div className="btn-row">
              <a
                className="btn btn-secondary"
                href={hrefDanfeRemessa(aberta.id)}
                onClick={(e) => onAbrirFichaClick(e, hrefDanfeRemessa(aberta.id))}
              >
                Imprimir DANFE
              </a>
              <button
                type="button"
                className="btn btn-ghost"
                disabled={saving}
                onClick={() =>
                  void api
                    .download(
                      `/facas/amolacoes/${aberta.id}/remessa/xml`,
                      `NFe-${aberta.remessa_chave}.xml`,
                    )
                    .catch((e) => setErro(mensagemErro(e, 'Falha ao baixar o XML da remessa.')))
                }
              >
                Baixar XML da remessa
              </button>
            </div>
          ) : null}
          {canWrite && aberta.remessa_status === 'AUTORIZADO' && aberta.remessa_chave ? (
            <div className="mapa-facas-amolacao-docs">
              <label className="form-group span-full">
                <span>Justificativa do cancelamento (mín. 15)</span>
                <input
                  value={justificativaCancel}
                  onChange={(e) => setJustificativaCancel(e.target.value)}
                  maxLength={255}
                />
              </label>
              <button
                type="button"
                className="btn btn-secondary"
                disabled={saving || justificativaCancel.trim().length < 15}
                onClick={() =>
                  void acao(`/facas/amolacoes/${aberta.id}/cancelar-remessa`, {
                    justificativa: justificativaCancel.trim(),
                  })
                }
              >
                Cancelar remessa
              </button>
            </div>
          ) : null}
          {canWrite && (!aberta.remessa_nf_numero || aberta.remessa_status === 'CANCELADO') ? (
            <div className="mapa-facas-amolacao-docs">
              <label className="form-group">
                <span>NCM da faca</span>
                <input value={ncm} onChange={(e) => setNcm(e.target.value)} maxLength={8} inputMode="numeric" />
              </label>
              <label className="form-group">
                <span>Valor da remessa (R$)</span>
                <input value={valorRemessa} onChange={(e) => setValorRemessa(e.target.value)} inputMode="decimal" />
              </label>
              {preview?.pendencias?.length ? (
                <p className="hint span-full">{preview.pendencias.join(' ')}</p>
              ) : preview?.cfop ? (
                <p className="hint span-full">
                  CFOP {preview.cfop} · {preview.nat_op}
                </p>
              ) : null}
              {preview?.avisos?.length ? (
                <p className="hint span-full">{preview.avisos.join(' ')}</p>
              ) : null}
              <div className="btn-row span-full">
                <a
                  className="btn btn-ghost"
                  href={hrefPreviaDanfeRemessa(aberta.id, ncm, valorRemessa)}
                  aria-disabled={!ncm || !valorRemessa}
                  onClick={(e) => {
                    if (!ncm || !valorRemessa) {
                      e.preventDefault();
                      return;
                    }
                    onAbrirFichaClick(e, hrefPreviaDanfeRemessa(aberta.id, ncm, valorRemessa));
                  }}
                >
                  Prévia DANFE
                </a>
                <button
                  type="button"
                  className="btn btn-secondary"
                  disabled={saving || !valorRemessa}
                  onClick={() =>
                    void acao(`/facas/amolacoes/${aberta.id}/emitir-remessa`, {
                      ncm: ncm || undefined,
                      valor: valorRemessa,
                    })
                  }
                >
                  Emitir remessa
                </button>
              </div>
              <label className="form-group">
                <span>Ou registrar NF emitida fora</span>
                <input value={remessaExterna} onChange={(e) => setRemessaExterna(e.target.value)} maxLength={40} />
              </label>
              <button
                type="button"
                className="btn btn-ghost"
                disabled={saving || !remessaExterna.trim()}
                onClick={() =>
                  void acao(`/facas/amolacoes/${aberta.id}/registrar-remessa`, {
                    remessa_nf_numero: remessaExterna.trim(),
                  })
                }
              >
                Registrar remessa
              </button>
            </div>
          ) : null}
          {canWrite ? (
            <div className="btn-row">
              <button type="button" className="btn btn-primary" disabled={saving} onClick={() => void acao(`/facas/amolacoes/${aberta.id}/retornar`)}>
                Registrar retorno
              </button>
              <button
                type="button"
                className="btn btn-secondary"
                disabled={saving}
                onClick={() => void acao(`/facas/amolacoes/${aberta.id}/cancelar`)}
              >
                Cancelar envio
              </button>
              <button type="button" className="btn btn-ghost" disabled={saving} onClick={() => void carregarCandidatos()}>
                Buscar documentos nas caixas
              </button>
            </div>
          ) : null}
        </div>
      ) : canWrite ? (
        <form
          className="mapa-facas-amolacao-form"
          onSubmit={(e) => {
            e.preventDefault();
            void enviar();
          }}
        >
          <div className="form-grid">
            <FornecedorMapaCombobox
              className="span-full"
              label="Prestador"
              value={form.prestador}
              onChange={(prestador) => setForm((p) => ({ ...p, prestador }))}
              disabled={saving}
            />
            <label className="form-group">
              <span>OS do prestador</span>
              <input value={form.os_prestador} onChange={(e) => setForm((p) => ({ ...p, os_prestador: e.target.value }))} maxLength={40} />
            </label>
            <label className="form-group">
              <span>NF de remessa (se já emitida fora)</span>
              <input
                value={form.remessa_nf_numero}
                onChange={(e) => setForm((p) => ({ ...p, remessa_nf_numero: e.target.value }))}
                maxLength={40}
              />
            </label>
            <label className="form-group">
              <span>Enviada em</span>
              <input type="date" value={form.enviado_em} onChange={(e) => setForm((p) => ({ ...p, enviado_em: e.target.value }))} />
            </label>
            <label className="form-group">
              <span>Previsão de retorno</span>
              <input
                type="date"
                value={form.previsao_retorno}
                onChange={(e) => setForm((p) => ({ ...p, previsao_retorno: e.target.value }))}
              />
            </label>
            <label className="form-group span-full">
              <span>Obs.</span>
              <input value={form.obs} onChange={(e) => setForm((p) => ({ ...p, obs: e.target.value }))} maxLength={500} />
            </label>
          </div>
          <button type="submit" className="btn btn-primary" disabled={saving || !form.prestador.trim()}>
            Enviar para amolar
          </button>
        </form>
      ) : (
        <p className="hint">Faca na casa.</p>
      )}

      {aberta && canWrite && candidatos ? (
        <div className="mapa-facas-amolacao-docs">
          <label className="form-group">
            <span>NFS-e do serviço</span>
            <select value={nfseId} onChange={(e) => setNfseId(e.target.value)}>
              <option value="">Selecionar NFS-e da caixa</option>
              {candidatos.nfse.map((n) => (
                <option key={n.id} value={n.id}>
                  {(n.numero || n.id) + ' · ' + (n.emit_nome || 'Prestador') + (n.valor_total ? ` · R$ ${n.valor_total}` : '')}
                </option>
              ))}
            </select>
          </label>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={saving || !nfseId}
            onClick={() => void acao(`/facas/amolacoes/${aberta.id}/vincular-nfse`, { nfse_tomada_id: Number(nfseId) })}
          >
            Vincular NFS-e
          </button>
          <label className="form-group">
            <span>NF-e de retorno</span>
            <select value={dfeId} onChange={(e) => setDfeId(e.target.value)}>
              <option value="">Selecionar NF-e da caixa</option>
              {candidatos.dfe
                .filter((d) => d.retorno_conserto)
                .map((d) => (
                  <option key={d.id} value={d.id}>
                    {(d.numero || d.id) + ' · ' + (d.emit_nome || 'Prestador') + (d.cfop ? ` · CFOP ${d.cfop}` : '')}
                  </option>
                ))}
            </select>
          </label>
          <button
            type="button"
            className="btn btn-secondary"
            disabled={saving || !dfeId}
            onClick={() => void acao(`/facas/amolacoes/${aberta.id}/vincular-retorno`, { dfe_documento_id: Number(dfeId) })}
          >
            Vincular retorno
          </button>
        </div>
      ) : null}

      {items.length > 0 ? (
        <ul className="mapa-facas-amolacao-hist">
          {items.map((item) => (
            <li key={item.id}>
              <strong>{item.codigo}</strong> · {situacaoLabel(item.situacao)} · {item.prestador}
              {item.remessa_nf_numero ? ` · remessa ${item.remessa_nf_numero}` : ''}
              {item.nfse ? ` · NFS-e ${item.nfse.numero || item.nfse.id}` : ''}
              {item.retorno ? ` · retorno ${item.retorno.numero || item.retorno.id}` : ''}
              {item.remessa_chave || (item.situacao !== 'CANCELADA' && canWrite) ? (
                <span className="mapa-facas-amolacao-hist-acoes">
                  {item.remessa_chave ? (
                    <>
                      <a
                        className="btn btn-ghost btn-sm"
                        href={hrefDanfeRemessa(item.id)}
                        onClick={(e) => onAbrirFichaClick(e, hrefDanfeRemessa(item.id))}
                      >
                        DANFE
                      </a>
                      <button
                        type="button"
                        className="btn btn-ghost btn-sm"
                        disabled={saving}
                        onClick={() =>
                          void api
                            .download(
                              `/facas/amolacoes/${item.id}/remessa/xml`,
                              `NFe-${item.remessa_chave}.xml`,
                            )
                            .catch((e) => setErro(mensagemErro(e, 'Falha ao baixar o XML da remessa.')))
                        }
                      >
                        XML
                      </button>
                    </>
                  ) : null}
                  {item.situacao !== 'CANCELADA' && canWrite ? (
                    <>
                      {!aberta ? (
                        <button type="button" className="btn btn-ghost btn-sm" disabled={saving} onClick={() => void carregarCandidatos().then(() => setAberta(item.situacao === 'ENVIADA' ? item : aberta))}>
                          Documentos
                        </button>
                      ) : null}
                      {item.nfse ? (
                        <button type="button" className="btn btn-ghost btn-sm" disabled={saving} onClick={() => void acao(`/facas/amolacoes/${item.id}/desvincular-nfse`)}>
                          Soltar NFS-e
                        </button>
                      ) : null}
                      {item.retorno ? (
                        <button type="button" className="btn btn-ghost btn-sm" disabled={saving} onClick={() => void acao(`/facas/amolacoes/${item.id}/desvincular-retorno`)}>
                          Soltar retorno
                        </button>
                      ) : null}
                    </>
                  ) : null}
                </span>
              ) : null}
            </li>
          ))}
        </ul>
      ) : null}

      {!aberta && items.some((i) => i.situacao === 'RETORNADA' && (!i.nfse || !i.retorno)) && canWrite ? (
        <div className="mapa-facas-amolacao-docs">
          <p className="hint">Retorno físico registrado. Vincule os documentos quando estiverem nas caixas.</p>
          <button type="button" className="btn btn-ghost" disabled={saving} onClick={() => void carregarCandidatos()}>
            Buscar documentos nas caixas
          </button>
          {candidatos
            ? items
                .filter((i) => i.situacao === 'RETORNADA')
                .slice(0, 1)
                .map((item) => (
                  <div key={item.id}>
                    {!item.nfse ? (
                      <>
                        <select value={nfseId} onChange={(e) => setNfseId(e.target.value)}>
                          <option value="">NFS-e da caixa</option>
                          {candidatos.nfse.map((n) => (
                            <option key={n.id} value={n.id}>
                              {(n.numero || n.id) + ' · ' + (n.emit_nome || 'Prestador')}
                            </option>
                          ))}
                        </select>
                        <button
                          type="button"
                          className="btn btn-secondary"
                          disabled={saving || !nfseId}
                          onClick={() => void acao(`/facas/amolacoes/${item.id}/vincular-nfse`, { nfse_tomada_id: Number(nfseId) })}
                        >
                          Vincular NFS-e
                        </button>
                      </>
                    ) : null}
                    {!item.retorno ? (
                      <>
                        <select value={dfeId} onChange={(e) => setDfeId(e.target.value)}>
                          <option value="">NF-e de retorno</option>
                          {candidatos.dfe
                            .filter((d) => d.retorno_conserto)
                            .map((d) => (
                              <option key={d.id} value={d.id}>
                                {(d.numero || d.id) + ' · ' + (d.emit_nome || 'Prestador')}
                              </option>
                            ))}
                        </select>
                        <button
                          type="button"
                          className="btn btn-secondary"
                          disabled={saving || !dfeId}
                          onClick={() => void acao(`/facas/amolacoes/${item.id}/vincular-retorno`, { dfe_documento_id: Number(dfeId) })}
                        >
                          Vincular retorno
                        </button>
                      </>
                    ) : null}
                  </div>
                ))
            : null}
        </div>
      ) : null}
    </section>
  );
}
