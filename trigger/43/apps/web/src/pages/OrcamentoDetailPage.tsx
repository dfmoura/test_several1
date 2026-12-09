import { useEffect, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import {
  facaDesenhoFromSnapshot,
  OrcamentoFacaDesenho,
} from '../components/OrcamentoFacaDesenho';
import { ModelosComposicaoTable } from '../components/ModelosComposicaoTable';
import { modeloArteCaptionFromMedida } from '../components/ModeloArteOverlay';
import { FacasComposicaoEditor } from '../components/FacasComposicaoEditor';
import {
  calculoComItensDoOrcamento,
  facasFromSnapshot,
  valorDescontoInformado,
} from '../lib/orcamentoForm';
import { buildItensResultadoUi, rotuloItemOrc } from '../lib/orcamentoResultadoItens';
import { OrcamentoResultado } from '../components/OrcamentoResultado';
import { PageHeader } from '../components/PageHeader';
import { RegistroMetaStrip } from '../components/RegistroMetaStrip';
import { StatusPill } from '../components/StatusPill';
import {
  ApiError,
  api,
  type Orcamento,
  type OrcamentoDestinatarioAprovacao,
  type OrcamentoEnvioAprovacao,
  type OrcamentoDocumentoPronto,
  type OrcamentoParceiroPronto,
  type OrcamentoResult,
} from '../lib/api';
import { useAuth } from '../lib/auth';
import { onAbrirFichaClick } from '../lib/fichaNav';
import { formatDate, formatDateTime, formatPhone, formatCurrency } from '../lib/format';
import { prazoEntregaCompleto } from '../lib/prazoEntrega';
import {
  displaySnap,
  isRevendaSnap,
  isOrcEditavel,
  isOrcEnviavel,
  statusOrcPill,
  type OrcOverrides,
} from '../lib/orcamentoForm';
import { linhagemLabel } from '../lib/orcamentoLinhagem';
import { tipoOperacaoFromSnap, tipoServicoLabel } from '../lib/operacoesSaida';
import { entregaComercialTexto } from '../lib/orcamentoFrete';
import { especFromSnapshot } from '../lib/orcamentoGuiaProducao';
import { pedStatusLabel } from '../lib/producaoUi';
import { SaidaEtiquetaBadge } from '../components/SaidaEtiquetaBadge';
import { saidaEtiquetaLabel } from '../lib/saidaEtiqueta';

type ModeloCompSnap = {
  ordem?: number;
  nome?: string;
  percentual?: number;
  valor_arte?: number;
  arte_url?: string | null;
  tintas?: string[];
  decisao?: 'APROVADO' | 'REPROVADO' | null;
  decidido_em?: string | null;
};

type ItemFichaSnap = {
  ordem: number;
  rotulo: string | null;
  input: Record<string, unknown>;
  result: OrcamentoResult | null;
};

function buildOrcSpecTiles(
  snap: Record<string, unknown>,
  isServico: boolean,
  isRevenda = false,
): Array<[string, unknown]> {
  if (isRevenda) {
    return (
      [
        ['SKU', snap.produto_codigo],
        ['Produto', snap.produto_descricao],
        ['Unidade', snap.unidade],
        ...(Number(snap.valor_gordura) > 0
          ? ([['Gordura', formatCurrency(Number(snap.valor_gordura))]] as Array<[string, unknown]>)
          : []),
        ...(Number(snap.valor_reducao) > 0
          ? ([['Redução', formatCurrency(Number(snap.valor_reducao))]] as Array<[string, unknown]>)
          : []),
      ] as Array<[string, unknown]>
    ).filter((row): row is [string, unknown] => row[1] != null && row[1] !== '');
  }
  if (isServico) {
    return (
      [
        ['Tipo', tipoServicoLabel(String(snap.tipo_servico ?? ''))],
        ['Descrição', snap.descricao_servico],
        ['Unidade', snap.unidade],
        ['Material do cliente', snap.material_cliente ? 'Sim' : 'Não'],
        ['NFS-e (ISS)', snap.codigo_tributacao_nacional_iss],
        ...(Number(snap.valor_gordura) > 0
          ? ([['Gordura', formatCurrency(Number(snap.valor_gordura))]] as Array<[string, unknown]>)
          : []),
        ...(Number(snap.valor_reducao) > 0
          ? ([['Redução', formatCurrency(Number(snap.valor_reducao))]] as Array<[string, unknown]>)
          : []),
      ] as Array<[string, unknown]>
    ).filter((row): row is [string, unknown] => row[1] != null && row[1] !== '');
  }
  return (
    [
      ['Cores', snap.cores],
      ['Papel', snap.papel],
      ['Acabamento', snap.acabamento],
      ['Modelos', snap.modelos],
      ['Colunas', snap.colunas],
      ['Etiq./rolo', snap.etiq_por_rolo],
      ['Tubete', snap.tubete || snap.tubete_rotulo],
      ['Col. rebob.', snap.coluna_rebobinacao],
      ['Matriz', snap.matriz],
      ['Imposto %', snap.imposto_pct],
      ...(Number(snap.valor_gordura) > 0
        ? ([['Gordura', formatCurrency(Number(snap.valor_gordura))]] as Array<[string, unknown]>)
        : []),
      ...(Number(snap.valor_reducao) > 0
        ? ([['Redução', formatCurrency(Number(snap.valor_reducao))]] as Array<[string, unknown]>)
        : []),
      ['Troca produto', snap.tipo_troca_produto],
      ['RPM', snap.rpm],
    ] as Array<[string, unknown]>
  ).filter((row): row is [string, unknown] => row[1] != null && row[1] !== '');
}

function modelosFromSnap(snap: Record<string, unknown>): ModeloCompSnap[] {
  const raw = Array.isArray(snap.modelos_composicao)
    ? (snap.modelos_composicao as ModeloCompSnap[])
    : [];
  return raw.some((m) => String(m?.nome ?? '').trim() !== '') ? raw : [];
}

export function OrcamentoDetailPage() {
  const { id } = useParams();
  const navigate = useNavigate();
  const { hasPermission, produtoFlexorc } = useAuth();
  const canWrite = hasPermission('orcamento.escrever');

  const [orc, setOrc] = useState<Orcamento | null>(null);
  const [loading, setLoading] = useState(true);
  const [pending, setPending] = useState(false);
  const [erro, setErro] = useState<string | null>(null);
  const [envio, setEnvio] = useState<OrcamentoEnvioAprovacao | null>(null);
  const [copiado, setCopiado] = useState(false);
  const [painelEnvio, setPainelEnvio] = useState(false);
  const [destinatarios, setDestinatarios] = useState<OrcamentoDestinatarioAprovacao[]>([]);
  const [avisoDest, setAvisoDest] = useState<string | null>(null);
  const [parceiroPronto, setParceiroPronto] = useState<OrcamentoParceiroPronto | null>(null);
  const [orcamentoPronto, setOrcamentoPronto] = useState<OrcamentoDocumentoPronto | null>(null);
  const [destSelecionado, setDestSelecionado] = useState<string>('');
  const [itemFichaAba, setItemFichaAba] = useState(0);

  useEffect(() => {
    if (!id) return;
    let cancelled = false;
    (async () => {
      setLoading(true);
      setErro(null);
      try {
        const res = await api.get<{ data: Orcamento }>(`/orcamentos/${id}`);
        if (!cancelled) setOrc(res.data);
      } catch (e) {
        if (!cancelled) {
          setErro(e instanceof Error ? e.message : 'Falha ao carregar orçamento');
        }
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [id]);

  useEffect(() => {
    setItemFichaAba(0);
  }, [orc?.id, orc?.itens?.length]);

  const destKey = (d: OrcamentoDestinatarioAprovacao) =>
    d.legado ? 'legado' : String(d.parceiro_contato_id);

  const abrirPainelEnvio = async () => {
    if (!orc || !canWrite) return;
    setPending(true);
    setErro(null);
    try {
      if (orc.aguardando_cliente) {
        await executarEnvio({});
        return;
      }
      const res = await api.get<{
        data: {
          destinatarios: OrcamentoDestinatarioAprovacao[];
          aviso: string | null;
          parceiro_pronto: OrcamentoParceiroPronto;
          orcamento_pronto: OrcamentoDocumentoPronto;
        };
      }>(`/orcamentos/${orc.id}/destinatarios-aprovacao`);
      setDestinatarios(res.data.destinatarios);
      setAvisoDest(res.data.aviso);
      setParceiroPronto(res.data.parceiro_pronto);
      setOrcamentoPronto(res.data.orcamento_pronto);
      setPainelEnvio(true);
      const orcOk = res.data.orcamento_pronto.apto;
      const parOk = res.data.parceiro_pronto.apto;
      if (!orcOk && !parOk) {
        setErro(
          'Complete o orçamento e o cadastro do cliente antes de enviar. Veja a checklist abaixo.',
        );
        return;
      }
      if (!orcOk) {
        setErro('Esta proposta ainda não pode ir ao cliente. Veja a checklist abaixo.');
        return;
      }
      if (!parOk) {
        setErro(
          'Complete o cadastro do cliente antes de enviar a proposta. Veja a checklist abaixo.',
        );
        return;
      }
      if (res.data.destinatarios.length === 0) {
        setErro(
          res.data.aviso ||
            'Cadastre no parceiro um contato autorizado a aprovar (WhatsApp ou e-mail).',
        );
        return;
      }
      setDestSelecionado(destKey(res.data.destinatarios[0]));
    } catch (e) {
      setErro(e instanceof ApiError ? e.message : 'Falha ao carregar destinatários');
    } finally {
      setPending(false);
    }
  };

  const executarEnvio = async (body: Record<string, unknown>) => {
    if (!orc) return;
    setPending(true);
    setErro(null);
    setCopiado(false);
    try {
      const res = await api.post<{ data: OrcamentoEnvioAprovacao }>(
        `/orcamentos/${orc.id}/enviar-aprovacao`,
        body,
      );
      setEnvio(res.data);
      setOrc(res.data.orcamento);
      setPainelEnvio(false);
      try {
        await navigator.clipboard.writeText(res.data.mensagem);
        setCopiado(true);
      } catch {
        // painel com texto
      }
    } catch (e) {
      if (e instanceof ApiError) {
        const first = Object.values(e.details ?? {})[0]?.[0];
        setErro(first || e.message || 'Falha ao gerar link de aprovação');
      } else {
        setErro('Falha ao gerar link de aprovação');
      }
    } finally {
      setPending(false);
    }
  };

  const handleConfirmarEnvio = async () => {
    if (orcamentoPronto && !orcamentoPronto.apto) {
      setErro('Esta proposta ainda não pode ir ao cliente. Complete o orçamento antes de enviar.');
      return;
    }
    if (parceiroPronto && !parceiroPronto.apto) {
      setErro('Complete o cadastro do cliente antes de enviar a proposta.');
      return;
    }
    const d = destinatarios.find((x) => destKey(x) === destSelecionado);
    if (!d) {
      setErro('Selecione o contato que receberá o link.');
      return;
    }
    await executarEnvio(
      d.legado
        ? { usar_contato_legado: true }
        : { parceiro_contato_id: d.parceiro_contato_id },
    );
  };

  const handleDuplicar = async () => {
    if (!orc || !canWrite || orc.status !== 'APROVADO') return;
    setPending(true);
    setErro(null);
    try {
      const res = await api.post<{ data: Orcamento & { copiado_de?: { codigo: string } } }>(
        `/orcamentos/${orc.id}/duplicar`,
      );
      navigate(`/orcamentos/${res.data.id}/editar`, {
        state: { copiadoDe: res.data.copiado_de?.codigo ?? orc.codigo },
      });
    } catch (e) {
      const first = e instanceof ApiError ? Object.values(e.details ?? {})[0]?.[0] : null;
      setErro(first || (e instanceof Error ? e.message : 'Falha ao duplicar orçamento'));
      setPending(false);
    }
  };

  const handleCancelar = async () => {
    if (!orc || !canWrite || !isOrcEditavel(orc.status)) return;
    if (
      !window.confirm(
        `Cancelar ${orc.codigo}? O registro permanece no histórico com status Cancelado.`,
      )
    ) {
      return;
    }
    setPending(true);
    setErro(null);
    try {
      await api.delete(`/orcamentos/${orc.id}`);
      navigate('/orcamentos?status=CANCELADO');
    } catch (e) {
      setErro(e instanceof ApiError ? e.message : 'Falha ao cancelar.');
    } finally {
      setPending(false);
    }
  };

  const handleCopiarDeNovo = async () => {
    if (!envio?.mensagem) return;
    try {
      await navigator.clipboard.writeText(envio.mensagem);
      setCopiado(true);
    } catch {
      setErro('Não foi possível copiar automaticamente — selecione o texto e use Ctrl+C.');
    }
  };

  const handleCopiarLinkAtivo = async () => {
    const url = orc?.link_aprovacao?.url;
    if (!url) return;
    try {
      await navigator.clipboard.writeText(url);
      setCopiado(true);
    } catch {
      setErro('Não foi possível copiar o link — selecione e use Ctrl+C.');
    }
  };

  if (loading) return <p className="loading">Carregando…</p>;
  if (!orc) {
    return (
      <>
        <PageHeader title="Orçamento" description="Não encontrado" />
        {erro ? <p className="form-error">{erro}</p> : null}
        <Link to="/orcamentos" className="btn btn-secondary">
          Voltar à lista
        </Link>
      </>
    );
  }

  const editavel = isOrcEditavel(orc.status) && orc.editavel;
  const enviavel = (orc.enviavel ?? isOrcEnviavel(orc.status)) && canWrite;
  /** Cabeçalho do documento (frete, condições, tipo) — dual-write item 1. */
  const input = orc.input_snapshot ?? {};
  const condicaoSnap = String(input.condicao_pagamento ?? '').trim();
  const formaSnap = String(input.forma_pagamento ?? '').trim();
  const condicoesComerciaisSnap = [condicaoSnap, formaSnap].filter(Boolean).join(' · ');

  const isServico = tipoOperacaoFromSnap(input) === 'SERVICO';
  const isRevendaDoc = isRevendaSnap(input);
  const itensFicha: ItemFichaSnap[] =
    !isServico && orc.itens && orc.itens.length > 0
      ? orc.itens.map((it) => ({
          ordem: it.ordem,
          rotulo: it.rotulo ?? null,
          input: it.input_snapshot ?? {},
          result: it.result_snapshot,
        }))
      : [
          {
            ordem: 1,
            rotulo: null,
            input,
            result: orc.result_snapshot,
          },
        ];
  const multiFicha = !isServico && itensFicha.length > 1;
  const itemFicha =
    itensFicha[Math.min(itemFichaAba, Math.max(0, itensFicha.length - 1))] ?? itensFicha[0];
  const inputItem = itemFicha.input;
  const facaDesenho = facaDesenhoFromSnapshot(inputItem);
  const modelosComp = modelosFromSnap(inputItem);
  const facasComp = facasFromSnapshot(inputItem);
  const faixasItem = itemFicha.result?.faixas ?? orc.result_snapshot?.faixas ?? [];
  const isRevendaItem = isRevendaSnap(inputItem);
  const specTiles = buildOrcSpecTiles(inputItem, isServico, isRevendaItem);
  const facaEscolhida = !isServico && !isRevendaItem && facasComp.length > 0;

  const calculoDetalhe = orc.result_snapshot
    ? calculoComItensDoOrcamento(orc.result_snapshot, orc.itens) ?? orc.result_snapshot
    : null;
  const itensUiDetalhe =
    !isServico && calculoDetalhe
      ? buildItensResultadoUi(
          calculoDetalhe,
          (orc.itens ?? []).map((it) => ({
            ordem: it.ordem,
            rotulo: it.rotulo,
            input_snapshot: it.input_snapshot,
          })),
        )
      : null;

  const lockNote = (() => {
    if (orc.status === 'CANCELADO') {
      return 'Cancelado. Permanece no histórico, sem edição e sem novo envio.';
    }
    if (orc.status === 'APROVADO') {
      if (orc.pedido?.status === 'CANCELADO') {
        return 'Aprovado — pedido cancelado. Sem edição. Duplicar abre um orçamento novo em preparação para nascer outro pedido (linhagem).';
      }
      return 'Aprovado pelo destinatário do link — pronto para seguir. Sem edição. Duplicar abre um orçamento novo em preparação, com as mesmas características.';
    }
    if (orc.status === 'REPROVADO') {
      return 'Rejeitado pelo destinatário. Edite, recalcule e reenvie a um contato autorizado.';
    }
    if (orc.aguardando_cliente) {
      const dest = orc.link_aprovacao?.destino_nome;
      return dest
        ? `Aguardando aprovação de ${dest}. Não edita nem exclui. Use “Copiar link” para lembrete ao mesmo destinatário.`
        : 'Enviado para aprovação — não edita nem exclui. Use “Copiar link” para lembrete.';
    }
    if (editavel) {
      return 'Em preparação: pode editar, cancelar ou enviar o link a um contato autorizado do cadastro.';
    }
    return 'Snapshot travado neste status.';
  })();

  return (
    <>
      <PageHeader
        title={orc.codigo}
        description={
          <>
            <span className="page-header-lead">{orc.cliente_nome}</span>
            <span className="page-header-aside"> · v{orc.versao}</span>
          </>
        }
        actions={
          <div className="btn-row">
            <Link
              to={orc.status === 'CANCELADO' ? '/orcamentos?status=CANCELADO' : '/orcamentos'}
              className="btn btn-secondary"
            >
              Lista
            </Link>
            <a
              href={`/orcamentos/${orc.id}/ficha`}
              className="btn btn-secondary"
              onClick={(e) => onAbrirFichaClick(e, `/orcamentos/${orc.id}/ficha`)}
            >
              Imprimir ficha
            </a>
            <a
              href={`/orcamentos/${orc.id}/ficha-cliente`}
              className="btn btn-secondary"
              onClick={(e) => onAbrirFichaClick(e, `/orcamentos/${orc.id}/ficha-cliente`)}
            >
              Ficha do cliente
            </a>
            {canWrite && orc.status === 'APROVADO' ? (
              <button
                type="button"
                className="btn btn-secondary"
                disabled={pending}
                title="Novo orçamento em preparação, com as mesmas características. O aprovado permanece."
                onClick={() => void handleDuplicar()}
              >
                Duplicar
              </button>
            ) : null}
            {enviavel ? (
              <button
                type="button"
                className="btn btn-primary"
                disabled={pending}
                onClick={() => void abrirPainelEnvio()}
              >
                {orc.aguardando_cliente ? 'Copiar link (lembrete)' : 'Enviar p/ aprovação'}
              </button>
            ) : null}
            {canWrite && editavel ? (
              <>
                <Link to={`/orcamentos/${orc.id}/editar`} className="btn btn-secondary">
                  Editar
                </Link>
                <button
                  type="button"
                  className="btn btn-secondary"
                  disabled={pending}
                  onClick={() => void handleCancelar()}
                >
                  Cancelar
                </button>
              </>
            ) : null}
          </div>
        }
      />

      <RegistroMetaStrip registro={orc} />

      {erro ? <p className="form-error">{erro}</p> : null}

      {orc.aguardando_cliente && orc.link_aprovacao?.url && !envio ? (
        <div className="card orc-share-card" style={{ marginBottom: '1rem' }}>
          <div className="card-body">
            <h3 className="orc-section-title" style={{ marginTop: 0 }}>
              Link ativo
              {copiado ? <span className="orc-share-ok"> · copiado</span> : null}
            </h3>
            <p className="orc-share-hint">
              {orc.link_aprovacao.destino_nome
                ? `Enviado para ${orc.link_aprovacao.destino_nome}. `
                : ''}
              Use “Copiar link (lembrete)” para regenerar a mensagem completa ou copie só a URL abaixo.
            </p>
            <input
              className="orc-share-text"
              readOnly
              value={orc.link_aprovacao.url}
              onFocus={(e) => e.currentTarget.select()}
            />
            <div className="btn-row" style={{ marginTop: '0.75rem' }}>
              <button
                type="button"
                className="btn btn-secondary"
                onClick={() => void handleCopiarLinkAtivo()}
              >
                Copiar URL
              </button>
            </div>
          </div>
        </div>
      ) : null}

      {painelEnvio ? (
        <div className="card orc-share-card" style={{ marginBottom: '1rem' }}>
          <div className="card-body">
            <h3 className="orc-section-title" style={{ marginTop: 0 }}>
              Esta proposta
            </h3>
            {orcamentoPronto?.apto ? (
              <p className="orc-share-hint">Documento pronto para ir ao cliente.</p>
            ) : (
              <>
                <p className="orc-share-hint">
                  Antes de enviar, complete o orçamento (edite, calcule e salve).
                </p>
                {orcamentoPronto && orcamentoPronto.pendencias.length > 0 ? (
                  <ul className="orc-share-hint" style={{ margin: '0.5rem 0 0.75rem', paddingLeft: '1.25rem' }}>
                    {orcamentoPronto.pendencias.map((p) => (
                      <li key={p}>{p}</li>
                    ))}
                  </ul>
                ) : null}
              </>
            )}
            <div className="btn-row" style={{ marginBottom: '1rem' }}>
              {editavel ? (
                <Link to={`/orcamentos/${orc.id}/editar`} className="btn btn-secondary">
                  Editar orçamento
                </Link>
              ) : null}
            </div>

            <h3 className="orc-section-title">Cadastro do cliente</h3>
            {parceiroPronto?.apto ? (
              <p className="orc-share-hint">Dados principais prontos para a proposta.</p>
            ) : (
              <>
                <p className="orc-share-hint">
                  Antes de enviar, complete as informações principais do cliente no cadastro.
                </p>
                {parceiroPronto && parceiroPronto.pendencias.length > 0 ? (
                  <ul className="orc-share-hint" style={{ margin: '0.5rem 0 0.75rem', paddingLeft: '1.25rem' }}>
                    {parceiroPronto.pendencias.map((p) => (
                      <li key={p}>{p}</li>
                    ))}
                  </ul>
                ) : null}
              </>
            )}
            <div className="btn-row" style={{ marginBottom: '1rem' }}>
              <Link to={`/parceiros/${orc.parceiro_id}`} className="btn btn-secondary">
                Abrir cadastro do cliente
              </Link>
            </div>

            {orcamentoPronto?.apto && parceiroPronto?.apto ? (
              <>
                <h3 className="orc-section-title">Quem recebe o link e pode decidir?</h3>
                <p className="orc-share-hint">
                  O estudo exige contato oficial do cadastro (autorizado a aprovar). Não digite
                  telefone/e-mail avulso — se mudou, atualize o parceiro antes.
                </p>
                {avisoDest ? <p className="orc-share-hint">{avisoDest}</p> : null}
                <div className="orc-pub-faixas" role="radiogroup" aria-label="Destinatários">
                  {destinatarios.map((d) => {
                    const key = destKey(d);
                    const selected = destSelecionado === key;
                    return (
                      <label
                        key={key}
                        className={`orc-pub-faixa${selected ? ' is-selected' : ''}`}
                      >
                        <input
                          type="radio"
                          name="destinatario"
                          checked={selected}
                          onChange={() => setDestSelecionado(key)}
                        />
                        <div>
                          <strong>
                            {d.nome}
                            {d.funcao ? ` · ${d.funcao}` : ''}
                            {d.autorizado_aprovar ? '' : ' (principal)'}
                          </strong>
                          <span>
                            {d.canal}
                            {d.whatsapp
                              ? ` · WhatsApp ${formatPhone(d.whatsapp) || d.whatsapp}`
                              : ''}
                            {d.email ? ` · ${d.email}` : ''}
                            {d.legado ? ' · dados do cadastro' : ''}
                          </span>
                        </div>
                      </label>
                    );
                  })}
                </div>
              </>
            ) : null}

            <div className="btn-row" style={{ marginTop: '0.85rem' }}>
              {orcamentoPronto?.apto && parceiroPronto?.apto ? (
                <button
                  type="button"
                  className="btn btn-primary"
                  disabled={pending}
                  onClick={() => void handleConfirmarEnvio()}
                >
                  Gerar link e copiar mensagem
                </button>
              ) : null}
              <button
                type="button"
                className="btn btn-secondary"
                disabled={pending}
                onClick={() => {
                  setPainelEnvio(false);
                  setParceiroPronto(null);
                  setOrcamentoPronto(null);
                  setErro(null);
                }}
              >
                Cancelar
              </button>
            </div>
          </div>
        </div>
      ) : null}

      {envio ? (
        <div className="card orc-share-card" style={{ marginBottom: '1rem' }}>
          <div className="card-body">
            <h3 className="orc-section-title" style={{ marginTop: 0 }}>
              {envio.zap_enviado || envio.email_enviado
                ? 'Proposta enviada'
                : 'Mensagem para o destinatário'}
              {copiado ? <span className="orc-share-ok"> · texto copiado</span> : null}
            </h3>
            <p className="orc-share-hint">
              {envio.destinatario?.nome
                ? `Para ${envio.destinatario.nome}${envio.destinatario.funcao ? ` (${envio.destinatario.funcao})` : ''}. `
                : ''}
              {envio.zap_enviado && envio.zap_destino
                ? `WhatsApp enviado para ${formatPhone(envio.zap_destino) || envio.zap_destino}. `
                : envio.zap_motivo === 'sem_whatsapp_cadastro'
                  ? 'Contato sem WhatsApp no cadastro — use e-mail ou copie o texto. '
                  : envio.zap_motivo === 'falha_envio'
                    ? 'Não foi possível enviar o WhatsApp agora — use o canal abaixo. '
                    : ''}
              {envio.email_enviado && envio.email_destino
                ? `E-mail enviado para ${envio.email_destino}. `
                : envio.email_motivo === 'sem_email_cadastro'
                  ? 'Contato sem e-mail no cadastro — use WhatsApp ou copie o texto. '
                  : envio.email_motivo === 'falha_envio'
                    ? 'Não foi possível enviar o e-mail agora — use o canal abaixo. '
                    : ''}
              O link é pessoal e único — não encaminhe. Clipboard e canal manual continuam
              disponíveis abaixo; após aprovar/recusar o sistema atualiza sozinho e o link
              deixa de funcionar.
            </p>
            <textarea
              className="orc-share-text"
              readOnly
              rows={5}
              value={envio.mensagem}
              onFocus={(e) => e.currentTarget.select()}
            />
            <div className="btn-row" style={{ marginTop: '0.75rem' }}>
              {envio.canal_url && envio.destinatario?.canal === 'WHATSAPP' ? (
                <a
                  className="btn btn-primary"
                  href={envio.canal_url}
                  target="_blank"
                  rel="noopener noreferrer"
                >
                  Abrir WhatsApp
                </a>
              ) : null}
              {envio.canal_url && envio.destinatario?.canal === 'EMAIL' ? (
                <a className="btn btn-primary" href={envio.canal_url}>
                  Abrir e-mail
                </a>
              ) : null}
              <button
                type="button"
                className={envio.canal_url ? 'btn btn-secondary' : 'btn btn-primary'}
                onClick={() => void handleCopiarDeNovo()}
              >
                Copiar texto + link
              </button>
              <a
                className="btn btn-secondary"
                href={`/orcamentos/${orc.id}/ficha-cliente`}
                onClick={(e) =>
                  onAbrirFichaClick(e, `/orcamentos/${orc.id}/ficha-cliente`)
                }
              >
                Abrir proposta
              </a>
            </div>
            <p className="orc-share-hint" style={{ marginTop: '0.65rem', marginBottom: 0 }}>
              “Abrir proposta” é prévia interna: mostra se cada modelo está aprovado ou reprovado,
              sem decidir. Aprovar ou reprovar os modelos, e depois a proposta, fica somente no
              link da mensagem acima.
            </p>
          </div>
        </div>
      ) : null}

      <div className="card orc-detail-resumo" style={{ marginBottom: '1rem' }}>
        <div className="card-body">
          <div className="orc-detail-resumo-head">
            <div className="orc-detail-parceiro">
              <span>Parceiro</span>
              <strong className="orc-detail-parceiro-nome">
                {orc.parceiro?.codigo ?? '—'} — {orc.cliente_nome}
                {orc.parceiro?.is_prospect ? (
                  <span className="orc-detail-parceiro-tag">Prospect</span>
                ) : null}
              </strong>
              <span className="orc-detail-parceiro-entrega">
                {entregaComercialTexto({
                  modo:
                    orc.result_snapshot?.frete?.modo ??
                    String(input.modo_entrega ?? ''),
                  valorFrete:
                    orc.result_snapshot?.frete?.valor_informado ??
                    (input.valor_frete_manual as string | number | null | undefined),
                  modFrete:
                    orc.result_snapshot?.frete?.mod_frete ??
                    (input.mod_frete as string | null | undefined),
                  transportadorNome:
                    orc.result_snapshot?.frete?.transportador_nome ??
                    (input.transportador_nome as string | null | undefined),
                })}
              </span>
            </div>
            <div className="orc-detail-status">
              <span className="orc-detail-status-label">Status</span>
              <div className="orc-detail-status-pills">
                <StatusPill status={statusOrcPill(orc.status, orc.financeiro_status)} />
                {linhagemLabel(orc.linhagem) ? (
                  <StatusPill status={linhagemLabel(orc.linhagem)!} />
                ) : null}
                {produtoFlexorc.financeiro && orc.financeiro_status === 'LIBERADO' ? (
                  <StatusPill status="Liberado" />
                ) : produtoFlexorc.financeiro &&
                  orc.financeiro_status === 'AGUARDA_ADIANTAMENTO' &&
                  orc.status !== 'APROVADO' ? (
                  <StatusPill status="Aguardando pagamento" />
                ) : null}
              </div>
            </div>
          </div>

          <div className="orc-detail-meta">
            {orc.origem_orcamento?.codigo ? (
              <div>
                <span>Origem</span>
                <strong>
                  <Link to={`/orcamentos/${orc.origem_orcamento.id}`}>
                    {orc.origem_orcamento.codigo}
                  </Link>
                </strong>
              </div>
            ) : null}
            {orc.vendedor ? (
              <div>
                <span>Vendedor</span>
                <strong>
                  {orc.vendedor.codigo} — {orc.vendedor.razao_social}
                </strong>
              </div>
            ) : null}
            <div>
              <span>Prazo / validade</span>
              <strong>
                {prazoEntregaCompleto(orc)} · {orc.validade_dias} dias · ±
                {orc.tolerancia_qtd_pct}%
              </strong>
            </div>
            {condicoesComerciaisSnap ? (
              <div>
                <span>Condição / forma</span>
                <strong>{condicoesComerciaisSnap}</strong>
              </div>
            ) : null}
            <div>
              <span>Desconto do documento</span>
              <strong>
                {formatCurrency(valorDescontoInformado(input.valor_desconto))}
              </strong>
            </div>
            {orc.link_aprovacao?.destino_nome ? (
              <div>
                <span>Destinatário do link</span>
                <strong>
                  {orc.link_aprovacao.destino_nome}
                  {orc.link_aprovacao.destino_funcao
                    ? ` · ${orc.link_aprovacao.destino_funcao}`
                    : ''}
                </strong>
              </div>
            ) : null}
            {orc.enviado_em ? (
              <div>
                <span>Enviado</span>
                <strong>{formatDateTime(orc.enviado_em)}</strong>
              </div>
            ) : null}
            {orc.visualizado_em || orc.link_aprovacao?.visualizacoes ? (
              <div>
                <span>Visualizado</span>
                <strong>
                  {orc.visualizado_em ? formatDateTime(orc.visualizado_em) : '—'}
                  {orc.link_aprovacao?.visualizacoes
                    ? ` · ${orc.link_aprovacao.visualizacoes}× no link`
                    : ''}
                </strong>
              </div>
            ) : null}
            {orc.decidido_em ? (
              <div>
                <span>Decisão</span>
                <strong>
                  {formatDateTime(orc.decidido_em)}
                  {orc.aceite_nome_cliente ? ` · ${orc.aceite_nome_cliente}` : ''}
                  {orc.itens &&
                  orc.itens.length > 1 &&
                  orc.itens.some((it) => it.aceite_faixa_index != null)
                    ? ` · ${orc.itens
                        .map(
                          (it) =>
                            `item ${it.ordem} faixa #${(it.aceite_faixa_index ?? 0) + 1}`,
                        )
                        .join(' · ')}`
                    : orc.aceite_faixa_index != null
                      ? ` · faixa #${orc.aceite_faixa_index + 1}`
                      : ''}
                </strong>
              </div>
            ) : null}
          </div>

          {orc.motivo_decisao && orc.status === 'REPROVADO' ? (
            <p className="orc-detail-motivo-recusa">
              <strong>Motivo da recusa:</strong> {orc.motivo_decisao}
            </p>
          ) : null}

          <p className="orc-lock-note">{lockNote}</p>
        </div>
      </div>

      {produtoFlexorc.financeiro &&
      (orc.financeiro_status === 'AGUARDA_ADIANTAMENTO' ||
        orc.financeiro_status === 'LIBERADO') ? (
        <div className="card orc-continuidade-card" style={{ marginBottom: '1rem' }}>
          <div className="card-body">
            <h3 className="orc-section-title" style={{ marginTop: 0 }}>
              Continuidade operacional
            </h3>
            {orc.financeiro_status === 'AGUARDA_ADIANTAMENTO' ? (
              <p className="orc-share-hint" style={{ marginBottom: 0 }}>
                Pedido operacional após confirmação do sinal. Enquanto o PIX não for baixado, a
                produção não abre.
              </p>
            ) : orc.pedido?.status === 'CANCELADO' ? (
              <div className="orc-continuidade-row">
                <div>
                  <p className="orc-share-hint" style={{ marginBottom: '0.35rem' }}>
                    Pedido {orc.pedido.codigo} cancelado
                    {orc.pedido.cancelado_em
                      ? ` em ${formatDate(orc.pedido.cancelado_em)}`
                      : ''}
                    {orc.pedido.motivo_cancelamento
                      ? ` — ${orc.pedido.motivo_cancelamento}`
                      : ''}
                    . Este orçamento permanece; o vínculo 1:1 não reabre. Para novo pedido,
                    duplique o orçamento (linhagem).
                  </p>
                  <div className="orc-continuidade-meta">
                    <span>{orc.pedido.codigo}</span>
                    <StatusPill status={pedStatusLabel(orc.pedido.status)} />
                  </div>
                  <p className="field-note" style={{ margin: '0.5rem 0 0' }}>
                    Sinal quitado neste orçamento, se houver, não migra automaticamente para a
                    cópia — a repetição segue o fluxo financeiro de novo.
                  </p>
                </div>
                <div className="btn-row" style={{ flexShrink: 0 }}>
                  {canWrite ? (
                    <button
                      type="button"
                      className="btn btn-primary"
                      disabled={pending}
                      title="Novo orçamento em preparação, com as mesmas características. O aprovado permanece."
                      onClick={() => void handleDuplicar()}
                    >
                      Duplicar para novo pedido
                    </button>
                  ) : null}
                  <Link to={`/pedidos/${orc.pedido.id}`} className="btn btn-secondary">
                    Ver pedido {orc.pedido.codigo}
                  </Link>
                </div>
              </div>
            ) : orc.pedido ? (
              <div className="orc-continuidade-row">
                <div>
                  <p className="orc-share-hint" style={{ marginBottom: '0.35rem' }}>
                    Orçamento liberado. Segue no pedido com o andamento de produção e expedição.
                  </p>
                  <div className="orc-continuidade-meta">
                    <span>{orc.pedido.codigo}</span>
                    <StatusPill status={pedStatusLabel(orc.pedido.status)} />
                  </div>
                </div>
                <Link to={`/pedidos/${orc.pedido.id}`} className="btn btn-primary">
                  Ver pedido {orc.pedido.codigo}
                </Link>
              </div>
            ) : (
              <div className="orc-continuidade-row">
                <p className="orc-share-hint" style={{ marginBottom: 0 }}>
                  Liberado financeiramente, mas o pedido ainda não aparece neste orçamento. Consulte a
                  lista de pedidos pela referência {orc.codigo}.
                </p>
                <Link to="/pedidos" className="btn btn-secondary">
                  Abrir pedidos
                </Link>
              </div>
            )}
          </div>
        </div>
      ) : null}

      <div className={`card${facaEscolhida || facaDesenho ? ' orc-faca-card' : ''}`} style={{ marginBottom: '1rem' }}>
        <div className="card-body">
          {multiFicha ? (
            <>
              <h3 className="orc-section-title" style={{ marginTop: 0 }}>
                Itens deste orçamento
              </h3>
              <p className="field-note" style={{ margin: '0.25rem 0 0.75rem' }}>
                Cada guia mostra faca, especificação e composição daquele item.
              </p>
              <div
                className="orc-modo-tabs orc-modo-tabs-sub orc-modo-tabs-itens"
                role="tablist"
                aria-label="Itens deste orçamento"
                style={{ marginBottom: '0.85rem' }}
              >
                {itensFicha.map((it, i) => {
                  const rotuloGuia = rotuloItemOrc(it.ordem, it.rotulo);
                  return (
                    <button
                      key={it.ordem}
                      type="button"
                      role="tab"
                      aria-selected={itemFichaAba === i}
                      className={itemFichaAba === i ? 'active' : ''}
                      title={rotuloGuia}
                      onClick={() => setItemFichaAba(i)}
                    >
                      {rotuloGuia}
                    </button>
                  );
                })}
              </div>
            </>
          ) : null}
          {facaEscolhida ? (
            <div className="orc-spec-faca">
              <h3 className="orc-section-title" style={{ marginTop: 0 }}>
                Faca
              </h3>
              <FacasComposicaoEditor facas={facasComp} canWrite={false} />
            </div>
          ) : facaDesenho ? (
            <div className="orc-spec-faca orc-spec-faca--compact">
              <OrcamentoFacaDesenho {...facaDesenho} variant="inline" />
            </div>
          ) : null}
          <h3
            className="orc-section-title"
            style={{ marginTop: facaEscolhida || facaDesenho || multiFicha ? '0.75rem' : 0 }}
          >
            {multiFicha
              ? `Especificação · ${rotuloItemOrc(itemFicha.ordem, itemFicha.rotulo)}`
              : 'Especificação'}
          </h3>
          <div className="orc-spec-grid">
            {specTiles.map(([label, value]) => (
              <div key={label}>
                <span>{label}</span>
                <strong>{displaySnap(value)}</strong>
              </div>
            ))}
            {!isServico && !isRevendaItem ? (
              <div>
                <span>Saída</span>
                <strong>
                  {saidaEtiquetaLabel(String(inputItem.saida_etiqueta ?? '')) ? (
                    <SaidaEtiquetaBadge
                      code={String(inputItem.saida_etiqueta)}
                      variant="dense"
                    />
                  ) : (
                    '—'
                  )}
                </strong>
              </div>
            ) : null}
          </div>
          {modelosComp.length > 0 ? (
            <ModelosComposicaoTable
              variant="data"
              className="orc-modelos-detalhe-page"
              hint={null}
              showValorArte
              arteCaption={modeloArteCaptionFromMedida(String(inputItem.medida ?? ''))}
              arteSaida={String(inputItem.saida_etiqueta ?? '')}
              modelos={modelosComp.map((m, i) => ({
                ordem: Number(m.ordem) || i + 1,
                nome: String(m.nome ?? ''),
                percentual: Number(m.percentual) || 0,
                valor_arte: Math.max(0, Number(m.valor_arte) || 0),
                arte_url: String(m.arte_url ?? '').trim() || null,
                tintas: m.tintas,
                decisao: m.decisao === 'APROVADO' || m.decisao === 'REPROVADO' ? m.decisao : null,
              }))}
              faixas={faixasItem.map((fx, i) => ({
                key: i,
                quantidade: Number(fx.quantidade) || 0,
              }))}
              quantidadesPorFaixa={
                Array.isArray(inputItem.modelos_composicao_quantidades)
                  ? (inputItem.modelos_composicao_quantidades as number[][])
                  : undefined
              }
            />
          ) : null}
          {orc.observacao ? (
            <p style={{ marginBottom: 0, marginTop: '0.85rem' }}>
              <strong>Obs. interna:</strong> {orc.observacao}
            </p>
          ) : null}
        </div>
      </div>

      {calculoDetalhe ? (
        <OrcamentoResultado
          calculo={calculoDetalhe}
          valorDesconto={valorDescontoInformado(input.valor_desconto)}
          modoServico={isServico || isRevendaDoc}
          echoEspecificacao={false}
          itensUi={itensUiDetalhe}
          guiaEspec={isServico || isRevendaDoc ? null : especFromSnapshot(orc.input_snapshot)}
          modelosComposicao={
            isServico || isRevendaDoc
              ? null
              : modelosComp.map((m, i) => ({
                  ordem: Number(m.ordem) || i + 1,
                  nome: String(m.nome ?? ''),
                  percentual: Number(m.percentual) || 0,
                  valor_arte: Math.max(0, Number(m.valor_arte) || 0),
                  arte_url: String(m.arte_url ?? '').trim() || null,
                  tintas: m.tintas,
                  decisao: m.decisao === 'APROVADO' || m.decisao === 'REPROVADO' ? m.decisao : null,
                }))
          }
          parametrosAjuste={
            isServico || isRevendaDoc
              ? null
              : (() => {
                  const faixasIn = Array.isArray(input.faixas)
                    ? (input.faixas as Array<{ comissao_pct?: number }>)
                    : [];
                  return {
                    papel: String(input.papel_tarifa || input.papel || ''),
                    acabamento: String(input.acabamento ?? ''),
                    maquina: String(input.maquina ?? ''),
                    cores: String(input.cores ?? ''),
                    tubete: String(input.tubete ?? ''),
                    tipoTroca: String(input.tipo_troca_produto ?? ''),
                    impostoPct: Number(input.imposto_pct) || 16,
                    comissaoPct: Number(faixasIn[0]?.comissao_pct) || 0,
                    comissaoPctByFaixa: faixasIn.map((f) => Number(f.comissao_pct) || 0),
                    overrides:
                      input.overrides && typeof input.overrides === 'object'
                        ? (input.overrides as OrcOverrides)
                        : {},
                  };
                })()
          }
        />
      ) : (
        <p style={{ color: 'var(--text-muted)' }}>Sem resultado calculado.</p>
      )}
    </>
  );
}
