import { useEffect, useState } from 'react';
import { api, type OrcamentoPropostaPublica } from '../lib/api';
import { useAuth } from '../lib/auth';

export type CondicaoParcelaPreview = {
  parcela: number;
  dias: number;
  peso_pct: string;
  rotulo: string;
  sinal: boolean;
};

type PreviewData = {
  texto: string;
  reconhecida: boolean;
  vazia: boolean;
  problemas: string[];
  percentual_sinal: string | null;
  parcelas: CondicaoParcelaPreview[];
};

type Props = {
  /** Texto digitado no formulário — consulta o mesmo parser do FAT. */
  texto?: string | null;
  /** Parcelas já resolvidas no DTO da proposta (sem nova chamada). */
  parcelas?: CondicaoParcelaPreview[] | null | OrcamentoPropostaPublica['condicao_parcelas'];
  /** Debounce da consulta (ms). */
  debounceMs?: number;
  compact?: boolean;
};

/**
 * Prévia das parcelas que o faturamento vai gerar a partir da condição.
 * Fonte única: CondicaoPagamentoParser (API consulta ou DTO da proposta).
 */
export function CondicaoPagamentoPreview({
  texto,
  parcelas: parcelasProp,
  debounceMs = 280,
  compact = false,
}: Props) {
  const { empresaId } = useAuth();
  const [data, setData] = useState<PreviewData | null>(null);
  const [loading, setLoading] = useState(false);

  useEffect(() => {
    if (parcelasProp != null) {
      setData(null);
      return;
    }
    const t = (texto ?? '').trim();
    if (!t || !empresaId) {
      setData(null);
      return;
    }
    let cancelled = false;
    const handle = window.setTimeout(() => {
      setLoading(true);
      const qs = new URLSearchParams({ texto: t });
      api
        .get<{ data: PreviewData }>(`/consulta/condicao-pagamento-preview?${qs}`, empresaId)
        .then((res) => {
          if (!cancelled) setData(res.data);
        })
        .catch(() => {
          if (!cancelled) setData(null);
        })
        .finally(() => {
          if (!cancelled) setLoading(false);
        });
    }, debounceMs);
    return () => {
      cancelled = true;
      window.clearTimeout(handle);
    };
  }, [texto, parcelasProp, debounceMs, empresaId]);

  const parcelas = parcelasProp ?? data?.parcelas ?? null;
  const problemas = data?.problemas ?? [];
  const reconhecida = parcelasProp != null ? true : (data?.reconhecida ?? false);
  const percentualSinal = data?.percentual_sinal ?? null;

  if (!texto?.trim() && !parcelasProp?.length) {
    return null;
  }

  if (loading && !parcelas) {
    return <p className="form-hint">Calculando parcelas…</p>;
  }

  if (!parcelas || parcelas.length === 0) {
    if (problemas.length > 0) {
      return (
        <div className="condicao-pgto-preview">
          {problemas.map((p) => (
            <p key={p} className="form-hint" style={{ color: 'var(--danger, #b42318)', margin: '0.25rem 0' }}>
              {p}
            </p>
          ))}
        </div>
      );
    }
    return null;
  }

  return (
    <div className="condicao-pgto-preview">
      {!reconhecida && problemas.length > 0
        ? problemas.map((p) => (
            <p key={p} className="form-hint" style={{ color: 'var(--danger, #b42318)', margin: '0.25rem 0' }}>
              {p}
            </p>
          ))
        : null}
      {reconhecida && percentualSinal ? (
        <p className="form-hint" style={{ margin: '0.25rem 0' }}>
          Sinal declarado na condição: <strong>{percentualSinal}%</strong>
          {compact ? null : ' — usado no aceite quando a política do cliente exige sinal.'}
        </p>
      ) : null}
      <table className="data-table compact" style={{ marginTop: '0.35rem', width: '100%', maxWidth: 420 }}>
        <thead>
          <tr>
            <th>#</th>
            <th>Parcela</th>
            <th>Prazo</th>
            <th>%</th>
          </tr>
        </thead>
        <tbody>
          {parcelas.map((p) => (
            <tr key={p.parcela}>
              <td>{p.parcela}</td>
              <td>
                {p.rotulo}
                {p.sinal ? ' · sinal' : ''}
              </td>
              <td>{p.dias === 0 ? 'à vista' : `${p.dias} dias`}</td>
              <td>{p.peso_pct}%</td>
            </tr>
          ))}
        </tbody>
      </table>
    </div>
  );
}
