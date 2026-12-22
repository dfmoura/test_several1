import { useEffect, useState } from 'react';
import { Link, useParams } from 'react-router-dom';
import { FormHelp } from '../components/FormHelp';
import { IconCheck } from '../components/NavIcons';
import { PageHeader } from '../components/PageHeader';
import { StatusPill } from '../components/StatusPill';
import { DocumentoFiscalPreviaCard } from '../components/DocumentoFiscalPrevia';
import { FiscalPendenciasBlock } from '../components/FiscalPendenciasBlock';
import { ParceiroCombobox } from '../components/ParceiroCombobox';
import { ListHomeLink } from '../components/ListHomeLink';
import { VoltarLink } from '../components/VoltarLink';
import { api, type Faturamento, type Parceiro } from '../lib/api';
import { useAuth } from '../lib/auth';
import {
  formatCurrency,
  formatDate,
  formatDecimalBr,
  formatQtyCompact,
  formatUnitPrice,
} from '../lib/format';
import { titStatusLabel } from '../lib/comprasUi';
import { nfStatusLabel, fatTemNfeParaEventoSefaz, nfeCanceladaSefaz, nfePodeEventoSefaz, nfseCanceladaSefin, nfsePodeCancelarSefin, textoPesoNfe } from '../lib/fiscalUi';
import { hrefFaturamentos, hrefFichaCobranca, tituloPreferidoFicha } from '../lib/cobrancaUi';
import { onAbrirFichaClick } from '../lib/fichaNav';

const MOD_FRETE_CIF = '0';
const MOD_FRETE_FOB = '1';
const MOD_FRETE_SEM = '9';

function fatStatusLabel(status: string): string {
  if (status === 'CONFIRMADO') return 'Confirmado';
  if (status === 'ESTORNADO') return 'Estornado';
  return status.replace(/_/g, ' ');
}

function nfLabel(status: string, simulada?: boolean): string {
  return nfStatusLabel(status, simulada);
}

function pesoNaNota(fat: Faturamento): string | null {
  const vol = (fat.documentos_fiscais ?? []).find((d) => d.tipo === 'NFE')?.previa?.volumes?.[0];
  return textoPesoNfe(vol);
}

export function FaturamentoDetailPage() {
  const { id } = useParams();
  const { hasPermission } = useAuth();
  const [fat, setFat] = useState<Faturamento | null>(null);
  const [loading, setLoading] = useState(true);
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);
  const [estornarAberto, setEstornarAberto] = useState(false);
  const [motivoEstorno, setMotivoEstorno] = useState('');
  const [cancelAberto, setCancelAberto] = useState(false);
  const [justCancel, setJustCancel] = useState('');
  const [cancelNfseAberto, setCancelNfseAberto] = useState(false);
  const [motivoNfse, setMotivoNfse] = useState('');
  const [codigoMotivoNfse, setCodigoMotivoNfse] = useState('1');
  const [cceAberto, setCceAberto] = useState(false);
  const [textoCce, setTextoCce] = useState('');
  const [modFreteEdit, setModFreteEdit] = useState(MOD_FRETE_SEM);
  const [transportadorEdit, setTransportadorEdit] = useState<Parceiro | null>(null);
  const [nfeQtdeModoEdit, setNfeQtdeModoEdit] = useState('ETIQUETA');

  const load = async () => {
    setLoading(true);
    setErr(null);
    try {
      const res = await api.get<{ data: Faturamento }>(`/faturamentos/${id}`);
      setFat(res.data);
      setModFreteEdit(res.data.mod_frete ?? MOD_FRETE_SEM);
      setNfeQtdeModoEdit(res.data.nfe_qtde_modo ?? res.data.nfe_qtde_modo_sugerido ?? 'ETIQUETA');
      setTransportadorEdit(
        res.data.transportador
          ? ({
              id: res.data.transportador.id,
              codigo: res.data.transportador.codigo,
              razao_social: res.data.transportador.razao_social,
              nome_fantasia: res.data.transportador.nome_fantasia ?? null,
              cnpj_cpf: res.data.transportador.cnpj_cpf ?? null,
              ie: res.data.transportador.ie ?? null,
              logradouro: res.data.transportador.logradouro ?? null,
              numero: res.data.transportador.numero ?? null,
              complemento: res.data.transportador.complemento ?? null,
              bairro: res.data.transportador.bairro ?? null,
              municipio: res.data.transportador.municipio ?? null,
              uf: res.data.transportador.uf ?? null,
              cep: res.data.transportador.cep ?? null,
              papel_transportadora: true,
            } as Parceiro)
          : null,
      );
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Falha ao carregar.');
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    setEstornarAberto(false);
    setMotivoEstorno('');
    setMsg(null);
    void load();
  }, [id]);

  const estornar = async () => {
    if (!fat) return;
    setBusy(true);
    setErr(null);
    setMsg(null);
    try {
      const res = await api.post<{ data: Faturamento }>(`/faturamentos/${fat.id}/estornar`, {
        motivo: motivoEstorno.trim(),
      });
      setFat(res.data);
      setMsg(
        `Faturamento estornado. Cobranças canceladas. O pedido ${res.data.pedido?.codigo ?? ''} voltou para a fila de faturamento.`,
      );
      setEstornarAberto(false);
      setMotivoEstorno('');
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Não foi possível estornar o faturamento.');
    } finally {
      setBusy(false);
    }
  };

  const emitirNf = async () => {
    if (!fat) return;
    setBusy(true);
    setErr(null);
    setMsg(null);
    try {
      const res = await api.post<{ data: Faturamento }>(`/faturamentos/${fat.id}/emitir-nf`);
      setFat(res.data);
      setMsg(
        res.data.nf_simulada
          ? 'Autorização de teste concluída. Sem valor fiscal — em homolog/produção usa o certificado A1 da empresa.'
          : 'Emissão via certificado A1 concluída. Confira o status das notas abaixo.',
      );
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Não foi possível emitir as notas.');
    } finally {
      setBusy(false);
    }
  };

  const consultarNf = async () => {
    if (!fat) return;
    setBusy(true);
    setErr(null);
    try {
      const res = await api.post<{ data: Faturamento }>(`/faturamentos/${fat.id}/consultar-nf`);
      setFat(res.data);
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Não foi possível consultar a SEFAZ.');
    } finally {
      setBusy(false);
    }
  };

  const cancelarNf = async () => {
    if (!fat) return;
    setBusy(true);
    setErr(null);
    setMsg(null);
    try {
      const res = await api.post<{ data: Faturamento & { evento?: { status?: string; protocolo?: string | null; mensagem?: string | null } } }>(
        `/faturamentos/${fat.id}/cancelar-nf`,
        { justificativa: justCancel.trim() },
      );
      setFat(res.data);
      const ev = res.data.evento;
      if (res.data.nf_status === 'CANCELADA') {
        setMsg(
          ev?.protocolo
            ? `NF-e cancelada na SEFAZ · protocolo ${ev.protocolo}.`
            : 'NF-e cancelada na SEFAZ.',
        );
      } else {
        setMsg(
          ev?.mensagem
            ? `SEFAZ: ${ev.mensagem}`
            : 'Resposta da SEFAZ recebida. Confira o status da NF-e.',
        );
      }
      setCancelAberto(false);
      setJustCancel('');
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Não foi possível cancelar a NF-e.');
    } finally {
      setBusy(false);
    }
  };

  const cancelarNfse = async () => {
    if (!fat) return;
    setBusy(true);
    setErr(null);
    setMsg(null);
    try {
      const res = await api.post<{ data: Faturamento & { evento?: { ok?: boolean; mensagem?: string } } }>(
        `/faturamentos/${fat.id}/cancelar-nfse`,
        { motivo: motivoNfse.trim(), codigo_motivo: codigoMotivoNfse },
      );
      setFat(res.data);
      const ev = res.data.evento;
      setMsg(ev?.ok ? 'NFS-e cancelada na SEFIN Nacional.' : ev?.mensagem ?? 'A SEFIN não registrou o cancelamento.');
      if (ev?.ok) {
        setCancelNfseAberto(false);
        setMotivoNfse('');
      }
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Não foi possível cancelar a NFS-e.');
    } finally {
      setBusy(false);
    }
  };

  const cartaCorrecao = async () => {
    if (!fat) return;
    setBusy(true);
    setErr(null);
    setMsg(null);
    try {
      const res = await api.post<{ data: Faturamento }>(`/faturamentos/${fat.id}/carta-correcao`, {
        texto: textoCce.trim(),
      });
      setFat(res.data);
      setMsg('Carta de correção registrada na SEFAZ.');
      setCceAberto(false);
      setTextoCce('');
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Não foi possível enviar a carta de correção.');
    } finally {
      setBusy(false);
    }
  };

  const salvarTransporte = async () => {
    if (!fat) return;
    setBusy(true);
    setErr(null);
    setMsg(null);
    try {
      const res = await api.put<{ data: Faturamento }>(`/faturamentos/${fat.id}/transporte`, {
        mod_frete: modFreteEdit,
        transportador_id: transportadorEdit?.id ?? null,
      });
      setFat(res.data);
      setMsg('Transporte da NF-e atualizado. A prévia foi regenerada.');
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Não foi possível atualizar o transporte.');
    } finally {
      setBusy(false);
    }
  };

  const salvarNfeQtdeModo = async () => {
    if (!fat) return;
    setBusy(true);
    setErr(null);
    setMsg(null);
    try {
      const res = await api.put<{ data: Faturamento }>(`/faturamentos/${fat.id}/nfe-qtde-modo`, {
        nfe_qtde_modo: nfeQtdeModoEdit,
      });
      setFat(res.data);
      setNfeQtdeModoEdit(res.data.nfe_qtde_modo ?? nfeQtdeModoEdit);
      setMsg('Quantidade da NF-e atualizada. A prévia foi regenerada.');
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Não foi possível atualizar a quantidade da NF.');
    } finally {
      setBusy(false);
    }
  };

  const cobrancaHref = fat
    ? (() => {
        const tit = tituloPreferidoFicha(fat.titulos);
        return tit ? hrefFichaCobranca(fat.id, tit.id) : null;
      })()
    : null;

  return (
    <>
      <PageHeader
        title={fat?.codigo ?? 'Faturamento'}
        description={
          fat
            ? `${fat.parceiro?.razao_social ?? '—'} · ${fat.pedido?.codigo ?? 'PED —'}`
            : loading
              ? 'Carregando…'
              : 'Faturamento não encontrado.'
        }
        actions={
          <div className="btn-row">
            <VoltarLink fallback={hrefFaturamentos()} />
            {fat?.pedido?.id ? (
              <Link to={`/pedidos/${fat.pedido.id}`} className="btn btn-secondary">
                {fat.pedido.codigo}
              </Link>
            ) : null}
            {fat?.pedido?.id &&
            fat.status === 'CONFIRMADO' &&
            fat.pedido.status &&
            ['FATURADO', 'EM_ENTREGA', 'ENTREGUE', 'ENCERRADO'].includes(fat.pedido.status) ? (
              <ListHomeLink to="/expedicao" className="btn btn-secondary">
                Expedição
              </ListHomeLink>
            ) : null}
            {fat &&
            fatTemNfeParaEventoSefaz(fat) &&
            hasPermission('faturamento.escrever') ? (
              <button
                type="button"
                className="btn btn-primary"
                disabled={busy}
                onClick={() => {
                  setCancelAberto(true);
                  setCceAberto(false);
                  window.requestAnimationFrame(() => {
                    document.getElementById('nfe-eventos-sefaz')?.scrollIntoView({
                      behavior: 'smooth',
                      block: 'start',
                    });
                  });
                }}
              >
                Cancelar NF-e
              </button>
            ) : null}
          </div>
        }
      />

      {msg && <div className="alert alert-success">{msg}</div>}
      {err && <div className="alert alert-error">{err}</div>}
      {fat && fatTemNfeParaEventoSefaz(fat) && hasPermission('faturamento.escrever') ? (
        <div className="alert alert-info">
          NF-e autorizada na SEFAZ — cancelamento (prazo 24h) e carta de correção estão no card{' '}
          <strong>Notas fiscais</strong> abaixo.
        </div>
      ) : null}

      {loading || !fat ? (
        loading ? (
          <div className="loading">Carregando…</div>
        ) : (
          <div className="empty-state">Faturamento não encontrado.</div>
        )
      ) : (
        <>
          <div className="card" style={{ marginBottom: '1rem' }}>
            <div className="card-body">
              <div className="detail-meta">
                <div>
                  <span>Documento</span>
                  <strong>
                    <StatusPill status={fatStatusLabel(fat.status)} />
                  </strong>
                </div>
                <div>
                  <span>Bruto</span>
                  <strong>{formatCurrency(fat.valor_bruto)}</strong>
                </div>
                {fat.valor_desconto && Number(fat.valor_desconto) > 0 ? (
                  <div>
                    <span>Desconto</span>
                    <strong>{formatCurrency(fat.valor_desconto)}</strong>
                  </div>
                ) : null}
                <div>
                  <span>Sinal apropriado</span>
                  <strong>
                    {formatCurrency(fat.valor_adiantamento)}
                    {fat.adiantamento ? ` · ${fat.adiantamento.codigo}` : ''}
                  </strong>
                </div>
                <div>
                  <span>Saldo cobrado</span>
                  <strong>{formatCurrency(fat.valor_a_cobrar)}</strong>
                </div>
                <div>
                  <span>Condição</span>
                  <strong>
                    {fat.condicao_pagamento ?? '—'}
                    {fat.forma_pagamento ? ` · ${fat.forma_pagamento}` : ''}
                  </strong>
                </div>
                <div>
                  <span>Notas</span>
                  <strong>
                    <StatusPill status={nfLabel(fat.nf_status, fat.nf_simulada)} />
                  </strong>
                </div>
                <div>
                  <span>Faturado em</span>
                  <strong>{formatDate(fat.faturado_em ?? fat.created_at)}</strong>
                </div>
              </div>
              {fat.status === 'ESTORNADO' ? (
                <p className="form-hint" style={{ marginBottom: 0 }}>
                  Estornado em {formatDate(fat.estornado_em)}
                  {fat.motivo_estorno ? ` — ${fat.motivo_estorno}` : ''}.
                </p>
              ) : (
                <div className="form-group__label-row" style={{ marginTop: '0.35rem' }}>
                  <span className="form-hint" style={{ margin: 0 }}>
                    {fat.nf_status === 'AUTORIZADA'
                      ? fat.nf_simulada
                        ? 'Autorização de teste (sem valor fiscal).'
                        : 'Nota autorizada na SEFAZ.'
                      : 'Cobrança gerada · nota em prévia.'}
                  </span>
                  <FormHelp label="Sobre o status fiscal deste faturamento">
                    {fat.nf_status === 'AUTORIZADA' ? (
                      fat.nf_simulada ? (
                        <p>
                          Autorização de teste (sem certificado A1). Sem valor fiscal. Em
                          homolog/produção com A1 apto, emita novamente para a SEFAZ — a
                          numeração sintética é substituída.
                        </p>
                      ) : (
                        <p>
                          Nota autorizada na SEFAZ. O estoque de produto acabado só baixa neste
                          momento.
                        </p>
                      )
                    ) : (
                      <p>
                        A cobrança do saldo já foi gerada. A nota abaixo é prévia do que irá à
                        SEFAZ com o A1 da empresa — pendências de cadastro não desfazem o
                        faturamento. Sem chave, número ou XML autorizado até a SEFAZ responder.
                      </p>
                    )}
                  </FormHelp>
                </div>
              )}
            </div>
          </div>

          <div className="card fat-nfe-emissao" style={{ marginBottom: '1rem' }}>
            <div className="card-body">
              <div className="panel-title">
                <div className="form-group__label-row">
                  <h3>Emissão NF-e</h3>
                  <FormHelp label="Sobre emissão NF-e">
                    <p>
                      Transporte: modalidade e transportador gravados no faturamento — alimentam
                      a emissão SEFAZ. Volumes da NF: só etiqueta = caixas da embalagem PA; só
                      revenda = caixas da A separar; misto = caixas do pedido.
                    </p>
                    {pesoNaNota(fat) ? (
                      <p>
                        Peso na NF-e: {pesoNaNota(fat)}. O mesmo número vai no DANFE, em peso
                        líquido e peso bruto.
                      </p>
                    ) : null}
                    <p>
                      Quantidade: padrão por rolo quando há embalagem PA. Casos pequenos usam
                      etiqueta (UN). Cobrança e estoque continuam em etiquetas — a tabela Itens
                      abaixo não muda.
                    </p>
                    {!fat.embalagem ? (
                      <p>
                        Sem embalagem PA confirmada na OP: a NF fica em etiqueta (UN), sem
                        bobinas (ROLO). Embalar na OP antes se precisar de ROLO — não bloqueia o
                        faturamento.
                      </p>
                    ) : null}
                  </FormHelp>
                </div>
              </div>

              <div className="fat-nfe-block">
                <div className="form-group__label-row fat-nfe-block__head">
                  <strong>Transporte</strong>
                </div>
                {fat.pode_editar_transporte && hasPermission('faturamento.escrever') ? (
                  <div className="fat-nfe-row">
                    <div className="form-group fat-nfe-mod">
                      <label htmlFor="fat-det-mod-frete">Modalidade</label>
                      <select
                        id="fat-det-mod-frete"
                        value={modFreteEdit}
                        onChange={(e) => setModFreteEdit(e.target.value)}
                        disabled={busy}
                      >
                        <option value={MOD_FRETE_CIF}>CIF (emitente)</option>
                        <option value={MOD_FRETE_FOB}>FOB (destinatário)</option>
                        <option value={MOD_FRETE_SEM}>Sem frete</option>
                      </select>
                    </div>
                    <ParceiroCombobox
                      className="fat-nfe-parceiro"
                      label="Transportadora"
                      papel="transportadora"
                      value={transportadorEdit}
                      onChange={setTransportadorEdit}
                      disabled={busy}
                      placeholder="Buscar transportadora…"
                      showSummary={false}
                    />
                    <button
                      type="button"
                      className="btn btn-secondary btn-sm fat-nfe-save"
                      disabled={busy}
                      onClick={() => void salvarTransporte()}
                      title="Gravar transporte da NF-e"
                      aria-label="Salvar transporte da NF-e"
                    >
                      <IconCheck />
                      Salvar
                    </button>
                  </div>
                ) : (
                  <div className="detail-meta">
                    <div>
                      <span>Modalidade</span>
                      <strong>{fat.mod_frete_label ?? '—'}</strong>
                    </div>
                    <div>
                      <span>Transportador</span>
                      <strong>
                        {fat.transportador
                          ? `${fat.transportador.codigo} — ${fat.transportador.razao_social}`
                          : '—'}
                      </strong>
                    </div>
                  </div>
                )}
              </div>

              <div className="fat-nfe-block">
                <div className="form-group__label-row fat-nfe-block__head">
                  <strong>Quantidade</strong>
                </div>
                {fat.pode_editar_nfe_qtde_modo && hasPermission('faturamento.escrever') ? (
                  <div className="fat-nfe-row">
                    <div className="form-group fat-nfe-mod fat-nfe-mod--qtde">
                      <label htmlFor="fat-det-nfe-qtde">Modalidade</label>
                      <select
                        id="fat-det-nfe-qtde"
                        value={nfeQtdeModoEdit}
                        onChange={(e) => setNfeQtdeModoEdit(e.target.value)}
                        disabled={busy}
                      >
                        {(fat.nfe_qtde_modo_opcoes ?? []).map((o) => (
                          <option key={o.value} value={o.value}>
                            {o.label ?? o.value}
                            {o.exige_embalagem ? ' — exige embalagem' : ''}
                          </option>
                        ))}
                      </select>
                    </div>
                    <button
                      type="button"
                      className="btn btn-secondary btn-sm fat-nfe-save"
                      disabled={busy}
                      onClick={() => void salvarNfeQtdeModo()}
                      title="Gravar quantidade da NF-e"
                      aria-label="Salvar quantidade da NF-e"
                    >
                      <IconCheck />
                      Salvar
                    </button>
                  </div>
                ) : (
                  <div className="detail-meta">
                    <div>
                      <span>Modalidade</span>
                      <strong>{fat.nfe_qtde_modo_label ?? '—'}</strong>
                    </div>
                  </div>
                )}
              </div>

              {(() => {
                const nfeDocs = (fat.documentos_fiscais ?? []).filter((d) => d.tipo === 'NFE');
                const ecoItens = nfeDocs.flatMap((d) => d.previa?.itens ?? []);
                if (ecoItens.length === 0) return null;
                return (
                  <div className="nf-qtde-eco" role="status">
                    <p className="nf-qtde-eco-title">O que vai / foi na nota (não é a tabela Itens)</p>
                    <div className="table-wrap">
                      <table className="data-table">
                        <thead>
                          <tr>
                            <th>#</th>
                            <th>Qtde fiscal</th>
                            <th>Un</th>
                            <th>Obs. do item (infAdProd)</th>
                          </tr>
                        </thead>
                        <tbody>
                          {ecoItens.map((it) => (
                            <tr key={`eco-nf-${it.numero}-${it.codigo ?? ''}`}>
                              <td>{it.numero}</td>
                              <td>
                                <strong>{formatQtyCompact(it.quantidade)}</strong>
                              </td>
                              <td>
                                <strong>{it.unidade || '—'}</strong>
                              </td>
                              <td className="nf-qtde-eco-obs">
                                {it.informacoes_adicionais?.trim()
                                  ? it.informacoes_adicionais
                                  : '—'}
                              </td>
                            </tr>
                          ))}
                        </tbody>
                      </table>
                    </div>
                  </div>
                );
              })()}
            </div>
          </div>

          {(fat.documentos_fiscais ?? []).length > 0 ? (
            <div className="card" style={{ marginBottom: '1rem' }}>
              <div className="card-body">
                <div className="panel-title">
                  <div className="form-group__label-row">
                    <h3>Notas fiscais</h3>
                    <FormHelp label="Sobre notas fiscais">
                      <p>
                        NF-e (produto) via certificado A1 da empresa na SEFAZ. Numeração no ERP;
                        chave e protocolo vêm do fisco. Em ambiente local a NF-e pode autorizar só
                        para teste (sem valor fiscal). NFS-e de serviço sai na SEFIN Nacional com
                        o mesmo A1: neste computador e na homologação, produção restrita; na nuvem
                        de produção, a SEFIN de produção.
                      </p>
                      {fatTemNfeParaEventoSefaz(fat) ? (
                        <p>
                          Com NF autorizada: use Cancelar NF-e ou Carta de correção nesta seção.
                        </p>
                      ) : null}
                    </FormHelp>
                  </div>
                </div>
                {fat.checklist_emissao ? (
                  <FiscalPendenciasBlock
                    pendencias={fat.checklist_emissao.pendencias}
                    avisos={fat.checklist_emissao.avisos}
                    apto={fat.checklist_emissao.apto_emissao}
                    titlePendencias="Pendências para emitir / reenviar"
                  />
                ) : null}
                <div className="nf-previa-list">
                  {fat.documentos_fiscais?.map((d) => (
                    <DocumentoFiscalPreviaCard
                      key={d.id}
                      doc={d}
                      faturamentoId={fat.id}
                      cobrancaHref={cobrancaHref}
                      onAbrirCancelamentoSefaz={
                        nfePodeEventoSefaz(d) && hasPermission('faturamento.escrever')
                          ? () => {
                              setCancelAberto(true);
                              setCceAberto(false);
                              setCancelNfseAberto(false);
                              window.requestAnimationFrame(() => {
                                document.getElementById('nfe-eventos-sefaz')?.scrollIntoView({
                                  behavior: 'smooth',
                                  block: 'start',
                                });
                              });
                            }
                          : undefined
                      }
                      onAbrirCancelamentoNfse={
                        nfsePodeCancelarSefin(d) && hasPermission('faturamento.escrever')
                          ? () => {
                              setCancelNfseAberto(true);
                              setCancelAberto(false);
                              setCceAberto(false);
                              window.requestAnimationFrame(() => {
                                document.getElementById('nfse-cancelamento')?.scrollIntoView({
                                  behavior: 'smooth',
                                  block: 'start',
                                });
                              });
                            }
                          : undefined
                      }
                    />
                  ))}
                </div>
                {fat.status === 'CONFIRMADO' && hasPermission('faturamento.escrever') ? (
                  <div className="btn-row" style={{ marginTop: '1rem', flexWrap: 'wrap' }}>
                    <button
                      type="button"
                      className="btn btn-primary"
                      disabled={busy}
                      onClick={() => void emitirNf()}
                    >
                      {fat.nf_simulada ? 'Emitir com A1 (substituir teste)' : 'Emitir / reenviar NF-e'}
                    </button>
                    <button
                      type="button"
                      className="btn btn-secondary"
                      disabled={busy}
                      onClick={() => void consultarNf()}
                    >
                      Atualizar status
                    </button>
                    {fatTemNfeParaEventoSefaz(fat) ? (
                      <>
                        <button
                          type="button"
                          className="btn btn-secondary"
                          disabled={busy}
                          onClick={() => {
                            setCceAberto((v) => !v);
                            setCancelAberto(false);
                          }}
                        >
                          Carta de correção
                        </button>
                        <button
                          type="button"
                          className="btn btn-primary"
                          disabled={busy}
                          onClick={() => {
                            setCancelAberto((v) => !v);
                            setCceAberto(false);
                          }}
                        >
                          Cancelar NF-e
                        </button>
                      </>
                    ) : null}
                  </div>
                ) : null}

                {fatTemNfeParaEventoSefaz(fat) && hasPermission('faturamento.escrever') ? (
                  <div id="nfe-eventos-sefaz" style={{ marginTop: '1rem' }}>
                    <div className="form-group__label-row">
                      <h4 style={{ margin: 0 }}>Eventos SEFAZ</h4>
                      <FormHelp label="Sobre eventos SEFAZ">
                        <p>
                          Cancelamento (110111, prazo 24h) e carta de correção (110110) usam o
                          certificado A1 da empresa. A CC-e não altera valores nem destinatário.
                        </p>
                      </FormHelp>
                    </div>

                    {cceAberto ? (
                      <div style={{ marginTop: '0.75rem' }}>
                        <label className="field">
                          <span>Texto da carta de correção (mín. 15 caracteres)</span>
                          <textarea
                            rows={3}
                            value={textoCce}
                            onChange={(e) => setTextoCce(e.target.value)}
                            disabled={busy}
                            placeholder="Descreva a correção a registrar na SEFAZ…"
                          />
                        </label>
                        <div className="btn-row" style={{ marginTop: '0.5rem' }}>
                          <button
                            type="button"
                            className="btn btn-primary"
                            disabled={busy || textoCce.trim().length < 15}
                            onClick={() => void cartaCorrecao()}
                          >
                            Enviar CC-e à SEFAZ
                          </button>
                          <button
                            type="button"
                            className="btn btn-secondary"
                            disabled={busy}
                            onClick={() => setCceAberto(false)}
                          >
                            Fechar
                          </button>
                        </div>
                      </div>
                    ) : null}

                    {cancelAberto ? (
                      <div style={{ marginTop: '0.75rem' }}>
                        <label className="field">
                          <span>Justificativa do cancelamento (mín. 15 caracteres)</span>
                          <textarea
                            rows={3}
                            value={justCancel}
                            onChange={(e) => setJustCancel(e.target.value)}
                            disabled={busy}
                            placeholder="Motivo do cancelamento perante a SEFAZ…"
                          />
                        </label>
                        <div className="form-group__label-row" style={{ margin: '0.35rem 0' }}>
                          <span className="form-hint" style={{ margin: 0 }}>
                            Consequências do cancelamento
                          </span>
                          <FormHelp label="Consequências do cancelamento NF-e">
                            <p>
                              Após autorização do cancelamento, a NF-e fica cancelada e a saída de
                              estoque de venda é estornada (se houver). O faturamento permanece no
                              histórico.
                            </p>
                          </FormHelp>
                        </div>
                        <div className="btn-row" style={{ marginTop: '0.5rem' }}>
                          <button
                            type="button"
                            className="btn btn-primary"
                            disabled={busy || justCancel.trim().length < 15}
                            onClick={() => void cancelarNf()}
                          >
                            Confirmar cancelamento na SEFAZ
                          </button>
                          <button
                            type="button"
                            className="btn btn-secondary"
                            disabled={busy}
                            onClick={() => setCancelAberto(false)}
                          >
                            Fechar
                          </button>
                        </div>
                      </div>
                    ) : null}
                  </div>
                ) : null}

                {(fat.documentos_fiscais ?? []).some(nfsePodeCancelarSefin) &&
                hasPermission('faturamento.escrever') ? (
                  <div id="nfse-cancelamento" style={{ marginTop: '1rem' }}>
                    {!cancelNfseAberto ? (
                      <button
                        type="button"
                        className="btn btn-primary"
                        disabled={busy}
                        onClick={() => setCancelNfseAberto(true)}
                      >
                        Cancelar NFS-e
                      </button>
                    ) : (
                      <div>
                        <label className="field">
                          <span>Motivo</span>
                          <select
                            value={codigoMotivoNfse}
                            onChange={(e) => setCodigoMotivoNfse(e.target.value)}
                            disabled={busy}
                          >
                            <option value="1">1 — Erro na emissão</option>
                            <option value="2">2 — Serviço não prestado</option>
                            <option value="9">9 — Outros</option>
                          </select>
                        </label>
                        <label className="field">
                          <span>Descrição (mín. 15 caracteres)</span>
                          <textarea
                            rows={3}
                            value={motivoNfse}
                            onChange={(e) => setMotivoNfse(e.target.value)}
                            disabled={busy}
                            placeholder="Descreva o motivo perante a SEFIN…"
                          />
                        </label>
                        <div className="form-group__label-row" style={{ margin: '0.35rem 0' }}>
                          <span className="form-hint" style={{ margin: 0 }}>
                            Consequências do cancelamento
                          </span>
                          <FormHelp label="Consequências do cancelamento NFS-e">
                            <p>
                              O cancelamento vai à SEFIN Nacional com o certificado A1. A NFS-e
                              fica cancelada. O estoque não se move. O faturamento permanece no
                              histórico.
                            </p>
                          </FormHelp>
                        </div>
                        <div className="btn-row" style={{ marginTop: '0.5rem' }}>
                          <button
                            type="button"
                            className="btn btn-primary"
                            disabled={busy || motivoNfse.trim().length < 15}
                            onClick={() => void cancelarNfse()}
                          >
                            Confirmar cancelamento na SEFIN
                          </button>
                          <button
                            type="button"
                            className="btn btn-secondary"
                            disabled={busy}
                            onClick={() => setCancelNfseAberto(false)}
                          >
                            Fechar
                          </button>
                        </div>
                      </div>
                    )}
                  </div>
                ) : null}

                {(fat.documentos_fiscais ?? []).some(nfeCanceladaSefaz) ? (
                  <p className="form-hint" style={{ marginTop: '1rem', marginBottom: 0 }}>
                    NF-e cancelada na SEFAZ. Não há novo cancelamento para este documento.
                  </p>
                ) : null}
                {(fat.documentos_fiscais ?? []).some(nfseCanceladaSefin) ? (
                  <p className="form-hint" style={{ marginTop: '1rem', marginBottom: 0 }}>
                    NFS-e cancelada na SEFIN Nacional. Não há novo cancelamento para este documento.
                  </p>
                ) : null}
              </div>
            </div>
          ) : null}

          {hasPermission('faturamento.escrever') && fat.pode_estornar ? (
            <div className="card" style={{ marginBottom: '1rem' }}>
              <div className="card-body">
                <div className="panel-title">
                  <div className="form-group__label-row">
                    <h3>Estornar faturamento</h3>
                    <FormHelp label="Sobre estornar faturamento">
                      <p>
                        A nota ainda não foi autorizada. Estornar cancela as cobranças deste
                        documento e devolve o pedido à fila para faturar de novo. O sinal já
                        recebido permanece. Não apaga o histórico.
                      </p>
                    </FormHelp>
                  </div>
                </div>
                {!estornarAberto ? (
                  <button
                    type="button"
                    className="btn btn-secondary"
                    disabled={busy}
                    onClick={() => setEstornarAberto(true)}
                  >
                    Estornar faturamento e cobranças
                  </button>
                ) : (
                  <div>
                    <div className="form-group" style={{ maxWidth: 480 }}>
                      <label>Motivo</label>
                      <input
                        value={motivoEstorno}
                        onChange={(e) => setMotivoEstorno(e.target.value)}
                        placeholder="Ex.: condição de pagamento incorreta; cliente errado"
                        autoFocus
                      />
                    </div>
                    <div className="btn-row" style={{ marginTop: '0.75rem' }}>
                      <button
                        type="button"
                        className="btn btn-danger"
                        disabled={busy || motivoEstorno.trim().length < 3}
                        onClick={() => void estornar()}
                      >
                        Confirmar estorno
                      </button>
                      <button
                        type="button"
                        className="btn btn-secondary"
                        disabled={busy}
                        onClick={() => {
                          setEstornarAberto(false);
                          setMotivoEstorno('');
                        }}
                      >
                        Desistir
                      </button>
                    </div>
                  </div>
                )}
              </div>
            </div>
          ) : null}

          {fat.status === 'CONFIRMADO' && !fat.pode_estornar && (fat.bloqueios_estorno ?? []).length > 0 ? (
            <p className="form-hint" style={{ marginTop: '-0.5rem', marginBottom: '1rem' }}>
              {fat.bloqueios_estorno?.join(' ')}
            </p>
          ) : null}

          <div className="card" style={{ marginBottom: '1rem' }}>
            <div className="card-body">
              <div className="panel-title">
                <div className="form-group__label-row">
                  <h3>Itens (cobrança / estoque)</h3>
                  <FormHelp label="Sobre itens de cobrança e estoque">
                    <p>
                      Quantidade comercial em etiquetas (UN). A unidade e a qtde da NF-e (ex.: RL
                      por bobina) e a obs. do item ficam no card Quantidade na NF-e e na prévia /
                      DANFE.
                    </p>
                  </FormHelp>
                </div>
              </div>
              <div className="table-wrap">
                <table className="data-table">
                  <thead>
                    <tr>
                      <th>Descrição</th>
                      <th>Qtde</th>
                      <th>Preço</th>
                      <th>Valor</th>
                    </tr>
                  </thead>
                  <tbody>
                    {(fat.itens ?? []).map((it) => (
                      <tr key={it.id}>
                        <td>{it.descricao}</td>
                        <td>
                          {formatDecimalBr(it.qtde, 0)} {it.unidade}
                        </td>
                        <td>{formatUnitPrice(it.preco_unitario)}</td>
                        <td>{formatCurrency(it.valor)}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </div>
          </div>

          <div className="card">
            <div className="card-body">
              <h3>Títulos e cobranças</h3>
              {(fat.titulos ?? []).length === 0 ? (
                <p className="muted">Nenhum título novo — o sinal cobriu o valor faturável.</p>
              ) : (
                <div className="table-wrap">
                  <table className="data-table">
                    <thead>
                      <tr>
                        <th>Título</th>
                        <th>Parcela</th>
                        <th>Vencimento</th>
                        <th>Valor</th>
                        <th>Status</th>
                        <th>Cobrança</th>
                        <th></th>
                      </tr>
                    </thead>
                    <tbody>
                      {(fat.titulos ?? []).map((t) => {
                        const cob = t.cobrancas?.[0];
                        return (
                          <tr key={t.id}>
                            <td>
                              <Link to="/financeiro/contas-a-receber">{t.codigo}</Link>
                            </td>
                            <td>{t.parcela ?? 1}</td>
                            <td>{formatDate(t.vencimento)}</td>
                            <td>{formatCurrency(t.valor)}</td>
                            <td>
                              <StatusPill status={titStatusLabel(t.status)} />
                            </td>
                            <td>
                              {cob ? (
                                <span>
                                  {cob.codigo} · {cob.status}
                                  {cob.pix_copia_cola ? ' · PIX' : ''}
                                </span>
                              ) : (
                                '—'
                              )}
                            </td>
                            <td>
                              <a
                                href={hrefFichaCobranca(fat.id, t.id)}
                                className="btn btn-secondary"
                                onClick={(e) => onAbrirFichaClick(e, hrefFichaCobranca(fat.id, t.id))}
                              >
                                Ficha
                              </a>
                            </td>
                          </tr>
                        );
                      })}
                    </tbody>
                  </table>
                </div>
              )}
            </div>
          </div>
        </>
      )}
    </>
  );
}
