import { useEffect, useId, useRef, useState, type FormEvent } from 'react';
import { createPortal } from 'react-dom';
import { Link } from 'react-router-dom';
import { StatusPill } from './StatusPill';
import { type EmpresaContaFinanceira, type Titulo } from '../lib/api';
import { titStatusLabel } from '../lib/comprasUi';
import { hrefFaturamento } from '../lib/cobrancaUi';
import { titFaixaLabel, titFormaLabel, titOrigemLabel, TIT_FORMAS } from '../lib/financeiroUi';
import { formatCurrency, formatDate } from '../lib/format';

export type TituloBaixaPayload = {
  conta_financeira_id: number;
  valor: string;
  pago_em: string;
  forma?: string;
  observacao?: string;
};

type Props = {
  titulo: Titulo;
  receber: boolean;
  canWrite: boolean;
  contas: EmpresaContaFinanceira[];
  contaId: string;
  onContaId: (id: string) => void;
  baixando: boolean;
  onBaixando: (next: boolean) => void;
  busy: boolean;
  erro: string | null;
  onClose: () => void;
  onBaixar: (payload: TituloBaixaPayload) => Promise<void>;
  onCancelar: (motivo: string) => Promise<void>;
};

function parceiroNome(t: Titulo): string {
  return t.parceiro?.nome_fantasia || t.parceiro?.razao_social || '—';
}

function hojeIso(): string {
  return new Date().toISOString().slice(0, 10);
}

function tituloAberto(t: Titulo): boolean {
  return t.status === 'ABERTO' || t.status === 'PARCIAL';
}

/**
 * Ficha + BX da carteira. Overlay de escritório (`faca-modal` + portal),
 * no mesmo contrato TIT → BX. A ação de caixa sobe para o centro da tela.
 */
export function TituloFichaOverlay({
  titulo,
  receber,
  canWrite,
  contas,
  contaId,
  onContaId,
  baixando,
  onBaixando,
  busy,
  erro,
  onClose,
  onBaixar,
  onCancelar,
}: Props) {
  const titleId = useId();
  const painelRef = useRef<HTMLDivElement>(null);
  const valorRef = useRef<HTMLInputElement>(null);
  const origemFoco = useRef<HTMLElement | null>(null);
  const busyRef = useRef(busy);
  const onCloseRef = useRef(onClose);
  busyRef.current = busy;
  onCloseRef.current = onClose;

  const [valor, setValor] = useState(titulo.saldo);
  const [pagoEm, setPagoEm] = useState(() => hojeIso());
  const [forma, setForma] = useState('PIX');
  const [obsBaixa, setObsBaixa] = useState('');
  const [cancelando, setCancelando] = useState(false);
  const [motivoCancel, setMotivoCancel] = useState('');

  const podeBaixar = canWrite && tituloAberto(titulo);
  const emBaixa = podeBaixar && baixando;

  useEffect(() => {
    setValor(titulo.saldo);
    setPagoEm(hojeIso());
    setForma('PIX');
    setObsBaixa('');
    setCancelando(false);
    setMotivoCancel('');
  }, [titulo.id, titulo.saldo]);

  useEffect(() => {
    origemFoco.current = document.activeElement instanceof HTMLElement ? document.activeElement : null;
    const prevOverflow = document.body.style.overflow;
    document.body.style.overflow = 'hidden';
    const onKey = (e: KeyboardEvent) => {
      if (e.key !== 'Escape' || busyRef.current) return;
      e.preventDefault();
      onCloseRef.current();
    };
    window.addEventListener('keydown', onKey);
    return () => {
      document.body.style.overflow = prevOverflow;
      window.removeEventListener('keydown', onKey);
      origemFoco.current?.focus();
    };
  }, []);

  useEffect(() => {
    const t = window.setTimeout(() => {
      if (emBaixa) valorRef.current?.focus();
      else painelRef.current?.focus();
    }, 0);
    return () => window.clearTimeout(t);
  }, [emBaixa, titulo.id]);

  const submitBaixa = (e: FormEvent) => {
    e.preventDefault();
    if (!podeBaixar || busy) return;
    void onBaixar({
      conta_financeira_id: Number(contaId),
      valor,
      pago_em: pagoEm,
      forma: forma || undefined,
      observacao: obsBaixa || undefined,
    });
  };

  const submitCancelar = (e: FormEvent) => {
    e.preventDefault();
    if (busy) return;
    void onCancelar(motivoCancel);
  };

  if (typeof document === 'undefined') return null;

  const acaoLabel = receber ? 'Baixar' : 'Pagar';
  const registroLabel = receber ? 'Registrar recebimento' : 'Registrar pagamento';

  return createPortal(
    <div
      className="faca-modal fin-tit-overlay"
      role="dialog"
      aria-modal="true"
      aria-labelledby={titleId}
    >
      <button
        type="button"
        className="faca-modal-backdrop"
        aria-label="Fechar"
        disabled={busy}
        onClick={() => {
          if (!busy) onClose();
        }}
      />
      <div className="faca-modal-panel fin-tit-overlay-panel" ref={painelRef} tabIndex={-1}>
        <div className="faca-modal-head">
          <div>
            <h2 id={titleId}>{titulo.codigo}</h2>
            <p className="faca-modal-sub">
              {titOrigemLabel(titulo.origem)}
              {' · '}
              {parceiroNome(titulo)}
              {' · saldo '}
              {formatCurrency(titulo.saldo)}
            </p>
          </div>
          <button
            type="button"
            className="btn btn-secondary btn-sm"
            disabled={busy}
            onClick={onClose}
          >
            Fechar
          </button>
        </div>

        <form
          className={emBaixa || cancelando ? 'fin-tit-overlay-form' : 'fin-tit-overlay-shell'}
          onSubmit={
            emBaixa ? submitBaixa : cancelando ? submitCancelar : (e) => e.preventDefault()
          }
        >
        <div className="fin-tit-overlay-body">
          {erro ? <div className="alert alert-error">{erro}</div> : null}

          <dl className="fin-ficha-dl">
            <div>
              <dt>{receber ? 'Cliente' : 'Parceiro'}</dt>
              <dd>{parceiroNome(titulo)}</dd>
            </div>
            <div>
              <dt>Natureza</dt>
              <dd>
                {titulo.natureza
                  ? `${titulo.natureza.codigo_exibicao} · ${titulo.natureza.nome}`
                  : '—'}
              </dd>
            </div>
            <div>
              <dt>Documento</dt>
              <dd>{titulo.documento || '—'}</dd>
            </div>
            <div>
              <dt>Vencimento</dt>
              <dd>
                {formatDate(titulo.vencimento)}
                {titulo.vencido ? ` · ${titFaixaLabel(titulo.faixa_aging)}` : ''}
              </dd>
            </div>
            <div>
              <dt>Valor / saldo</dt>
              <dd>
                {formatCurrency(titulo.valor)} / {formatCurrency(titulo.saldo)}
              </dd>
            </div>
            <div>
              <dt>Status</dt>
              <dd>
                <StatusPill status={titStatusLabel(titulo.status)} />
              </dd>
            </div>
          </dl>

          <p className="btn-row fin-tit-overlay-links">
            {titulo.pedido ? <Link to={`/pedidos/${titulo.pedido.id}`}>{titulo.pedido.codigo}</Link> : null}
            {titulo.faturamento ? (
              <Link to={hrefFaturamento(titulo.faturamento.id)}>{titulo.faturamento.codigo}</Link>
            ) : null}
            {titulo.orcamento ? (
              <Link to={`/orcamentos/${titulo.orcamento.id}`}>{titulo.orcamento.codigo}</Link>
            ) : null}
            {titulo.ordem_compra ? (
              <Link to={`/compras/ordens/${titulo.ordem_compra.id}`}>{titulo.ordem_compra.codigo}</Link>
            ) : null}
          </p>
          {titulo.observacao ? <p className="muted">{titulo.observacao}</p> : null}

          {(titulo.cobrancas ?? []).length > 0 ? (
            <div className="fin-tit-overlay-bloco">
              <h4 className="fin-subh">Cobrança</h4>
              <ul className="fin-list">
                {titulo.cobrancas?.map((c) => (
                  <li key={c.id}>
                    {c.codigo} · {c.status}
                    {c.pix_copia_cola ? (
                      <button
                        type="button"
                        className="btn btn-secondary btn-sm"
                        style={{ marginLeft: '0.5rem' }}
                        onClick={() => void navigator.clipboard.writeText(c.pix_copia_cola ?? '')}
                      >
                        Copiar PIX
                      </button>
                    ) : null}
                  </li>
                ))}
              </ul>
            </div>
          ) : null}

          {(titulo.baixas ?? []).length > 0 ? (
            <div className="fin-tit-overlay-bloco">
              <h4 className="fin-subh">Baixas</h4>
              <ul className="fin-list">
                {titulo.baixas?.map((b) => (
                  <li key={b.id}>
                    {b.codigo} · {formatCurrency(b.valor)} em {formatDate(b.pago_em)} ·{' '}
                    {titFormaLabel(b.forma)}
                    {b.conta_financeira ? ` · ${b.conta_financeira.codigo}` : ''}
                  </li>
                ))}
              </ul>
            </div>
          ) : null}

          {emBaixa ? (
            <div className="fin-tit-overlay-bloco">
              <h4 className="fin-subh">{registroLabel}</h4>
              <div className="form-grid">
                <div className="form-group span-2">
                  <label>Conta financeira</label>
                  <select required value={contaId} onChange={(e) => onContaId(e.target.value)}>
                    <option value="">Selecione…</option>
                    {contas.map((c) => (
                      <option key={c.id} value={c.id}>
                        {c.codigo} — {c.descricao}
                      </option>
                    ))}
                  </select>
                </div>
                <div className="form-group">
                  <label>Valor</label>
                  <input
                    ref={valorRef}
                    required
                    inputMode="decimal"
                    value={valor}
                    onChange={(e) => setValor(e.target.value)}
                  />
                </div>
                <div className="form-group">
                  <label>Pago em</label>
                  <input
                    type="date"
                    required
                    value={pagoEm}
                    onChange={(e) => setPagoEm(e.target.value)}
                  />
                </div>
                <div className="form-group">
                  <label>Forma</label>
                  <select value={forma} onChange={(e) => setForma(e.target.value)}>
                    {TIT_FORMAS.map((f) => (
                      <option key={f} value={f}>
                        {titFormaLabel(f)}
                      </option>
                    ))}
                  </select>
                </div>
                <div className="form-group span-2">
                  <label>Observação</label>
                  <input value={obsBaixa} onChange={(e) => setObsBaixa(e.target.value)} />
                </div>
              </div>
            </div>
          ) : null}

          {podeBaixar && !emBaixa && cancelando ? (
            <div className="fin-tit-overlay-bloco">
              <div className="form-group">
                <label>Motivo do cancelamento</label>
                <input
                  required
                  minLength={3}
                  value={motivoCancel}
                  onChange={(e) => setMotivoCancel(e.target.value)}
                />
              </div>
            </div>
          ) : null}
        </div>

        {emBaixa ? (
          <div className="form-actions fin-tit-overlay-foot">
            <button type="submit" className="btn btn-primary" disabled={busy}>
              Confirmar BX
            </button>
            <button
              type="button"
              className="btn btn-secondary"
              disabled={busy}
              onClick={() => onBaixando(false)}
            >
              Voltar
            </button>
          </div>
        ) : podeBaixar && cancelando ? (
          <div className="form-actions fin-tit-overlay-foot">
            <button type="submit" className="btn btn-primary" disabled={busy}>
              Confirmar cancelamento
            </button>
            <button
              type="button"
              className="btn btn-secondary"
              disabled={busy}
              onClick={() => setCancelando(false)}
            >
              Voltar
            </button>
          </div>
        ) : podeBaixar ? (
          <div className="form-actions fin-tit-overlay-foot">
            <button type="button" className="btn btn-primary" onClick={() => onBaixando(true)}>
              {acaoLabel}
            </button>
            {titulo.origem === 'AVULSO' && titulo.status === 'ABERTO' ? (
              <button
                type="button"
                className="btn btn-secondary"
                onClick={() => setCancelando(true)}
              >
                Cancelar lançamento
              </button>
            ) : null}
          </div>
        ) : null}
        </form>
      </div>
    </div>,
    document.body,
  );
}
