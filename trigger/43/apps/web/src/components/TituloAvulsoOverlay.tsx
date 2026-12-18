import { useEffect, useId, useRef, useState, type FormEvent } from 'react';
import { createPortal } from 'react-dom';
import { IconCheck, IconClose } from './NavIcons';
import { type NaturezaGerencial, type Parceiro } from '../lib/api';

export type TituloAvulsoPayload = {
  parceiro_id: number;
  natureza_id: number;
  valor: string;
  emissao: string;
  vencimento: string;
  documento?: string;
  observacao?: string;
};

type Props = {
  receber: boolean;
  parceiros: Parceiro[];
  naturezas: NaturezaGerencial[];
  busy: boolean;
  erro: string | null;
  onClose: () => void;
  onCriar: (payload: TituloAvulsoPayload) => Promise<void>;
};

function hojeIso(): string {
  return new Date().toISOString().slice(0, 10);
}

/**
 * Lançamento pontual da carteira. Mesmo overlay de escritório da ficha/BX:
 * o formulário sobe para o centro, sem cair no fim da lista.
 */
export function TituloAvulsoOverlay({
  receber,
  parceiros,
  naturezas,
  busy,
  erro,
  onClose,
  onCriar,
}: Props) {
  const titleId = useId();
  const painelRef = useRef<HTMLDivElement>(null);
  const parceiroRef = useRef<HTMLSelectElement>(null);
  const origemFoco = useRef<HTMLElement | null>(null);
  const busyRef = useRef(busy);
  const onCloseRef = useRef(onClose);
  busyRef.current = busy;
  onCloseRef.current = onClose;

  const [parceiroId, setParceiroId] = useState('');
  const [naturezaId, setNaturezaId] = useState('');
  const [valor, setValor] = useState('');
  const [emissao, setEmissao] = useState(() => hojeIso());
  const [vencimento, setVencimento] = useState(() => hojeIso());
  const [documento, setDocumento] = useState('');
  const [obs, setObs] = useState('');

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
    const t = window.setTimeout(() => parceiroRef.current?.focus(), 0);
    return () => window.clearTimeout(t);
  }, []);

  const submit = (e: FormEvent) => {
    e.preventDefault();
    if (busy) return;
    void onCriar({
      parceiro_id: Number(parceiroId),
      natureza_id: Number(naturezaId),
      valor,
      emissao,
      vencimento,
      documento: documento || undefined,
      observacao: obs || undefined,
    });
  };

  if (typeof document === 'undefined') return null;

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
            <h2 id={titleId}>Lançamento pontual</h2>
            <p className="faca-modal-sub">
              {receber ? 'Receita' : 'Despesa'} que não nasce de faturamento, compra ou comissão.
              Naturezas de venda, estoque e comissão permanecem nos documentos de origem.
            </p>
          </div>
          <button
            type="button"
            className="btn-icon"
            title="Fechar"
            aria-label="Fechar lançamento pontual"
            disabled={busy}
            onClick={onClose}
          >
            <IconClose />
          </button>
        </div>

        <form className="fin-tit-overlay-form" onSubmit={submit}>
          <div className="fin-tit-overlay-body">
            {erro ? <div className="alert alert-error">{erro}</div> : null}
            <div className="form-grid">
              <div className="form-group span-2">
                <label>Parceiro</label>
                <select
                  ref={parceiroRef}
                  required
                  value={parceiroId}
                  onChange={(e) => setParceiroId(e.target.value)}
                >
                  <option value="">Selecione…</option>
                  {parceiros.map((p) => (
                    <option key={p.id} value={p.id}>
                      {p.codigo} — {p.nome_fantasia || p.razao_social}
                    </option>
                  ))}
                </select>
              </div>
              <div className="form-group span-2">
                <label>Natureza gerencial</label>
                <select required value={naturezaId} onChange={(e) => setNaturezaId(e.target.value)}>
                  <option value="">Selecione…</option>
                  {naturezas.map((n) => (
                    <option key={n.id} value={n.id}>
                      {n.codigo_exibicao} — {n.nome}
                    </option>
                  ))}
                </select>
              </div>
              <div className="form-group">
                <label>Valor</label>
                <input
                  required
                  inputMode="decimal"
                  value={valor}
                  onChange={(e) => setValor(e.target.value)}
                />
              </div>
              <div className="form-group">
                <label>Emissão</label>
                <input
                  type="date"
                  required
                  value={emissao}
                  onChange={(e) => setEmissao(e.target.value)}
                />
              </div>
              <div className="form-group">
                <label>Vencimento</label>
                <input
                  type="date"
                  required
                  value={vencimento}
                  onChange={(e) => setVencimento(e.target.value)}
                />
              </div>
              <div className="form-group">
                <label>Documento</label>
                <input value={documento} onChange={(e) => setDocumento(e.target.value)} />
              </div>
              <div className="form-group span-2">
                <label>Observação</label>
                <input value={obs} onChange={(e) => setObs(e.target.value)} />
              </div>
            </div>
          </div>
          <div className="form-actions fin-tit-overlay-foot">
            <button type="submit" className="btn btn-primary" disabled={busy}>
              <IconCheck />
              Criar TIT
            </button>
          </div>
        </form>
      </div>
    </div>,
    document.body,
  );
}
