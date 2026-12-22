import { useEffect, useState } from 'react';
import { ApiError, api, type OrdemProducao, type OrdemProducaoMaterial } from '../lib/api';
import { formatQtdePick } from '../lib/producaoPick';
import { parseQtdeDigitada } from '../lib/producaoUi';

type Props = {
  op: OrdemProducao;
  material: OrdemProducaoMaterial;
  podeAcertar: boolean;
  busy: boolean;
  onBusy: (v: boolean) => void;
  onOp: (data: OrdemProducao) => void;
  onErr: (msg: string | null) => void;
};

function metrosTxt(v: string | null | undefined): string {
  const n = parseQtdeDigitada(v);
  return n > 0 || v === '0' || v === '0.00' ? formatQtdePick(n, 'm') : '—';
}

/**
 * Depois da saída: o consumo previsto é o padrão.
 * Metro real recalcula o Passa — sem MOV até Confirmar devolução.
 */
export function OpConsumoBobina({
  op,
  material,
  podeAcertar,
  busy,
  onBusy,
  onOp,
  onErr,
}: Props) {
  const c = material.consumo_bobina;
  const previsto = c?.metros_previsto ?? '';
  const efetivo = c?.metros_efetivo ?? previsto;
  const [origem, setOrigem] = useState<'previsto' | 'real'>(
    c?.origem === 'real' ? 'real' : 'previsto',
  );
  const [metros, setMetros] = useState(efetivo);
  const [motivo, setMotivo] = useState('');

  useEffect(() => {
    setOrigem(c?.origem === 'real' ? 'real' : 'previsto');
    setMetros(c?.metros_efetivo ?? c?.metros_previsto ?? '');
    setMotivo('');
  }, [material.id, c?.metros_efetivo, c?.metros_previsto, c?.origem, c?.confirmado]);

  if (!c?.aplica || c.metros_previsto == null) {
    return null;
  }

  const previstoN = parseQtdeDigitada(previsto);
  const metrosN = parseQtdeDigitada(metros);
  const difere = origem === 'real' && Math.abs(metrosN - previstoN) > 0.05;
  const podeSalvar = podeAcertar && Boolean(c.pode_acertar) && !busy;
  const jaIgual =
    Boolean(c.confirmado) &&
    ((origem === 'previsto' && c.origem !== 'real') ||
      (origem === 'real' && Math.abs(metrosN - parseQtdeDigitada(efetivo)) < 0.001));

  const aplicar = async () => {
    if (!podeSalvar) return;
    if (origem === 'real' && (!Number.isFinite(metrosN) || metros.trim() === '')) {
      onErr('Informe os metros reais da faixa do papel.');
      return;
    }
    if (difere && motivo.trim().length < 3) {
      onErr('Informe o motivo do consumo diferente do previsto.');
      return;
    }
    onBusy(true);
    onErr(null);
    try {
      const res = await api.post<{ data: OrdemProducao }>(
        `/ordens-producao/${op.id}/consumo-bobina`,
        {
          material_id: material.id,
          origem,
          metros: origem === 'real' ? String(metrosN) : undefined,
          motivo: difere ? motivo.trim() : undefined,
        },
      );
      onOp(res.data);
    } catch (e) {
      const msg =
        e instanceof ApiError
          ? (e.details ? Object.values(e.details)[0]?.[0] : undefined) ?? e.message
          : e instanceof Error
            ? e.message
            : 'Falha ao acertar o consumo.';
      onErr(msg);
    } finally {
      onBusy(false);
    }
  };

  return (
    <div className="orc-faixas-bloco" style={{ marginTop: '0.45rem' }}>
      <p className="form-hint" style={{ marginTop: 0, marginBottom: '0.35rem' }}>
        <strong>Consumo da bobina</strong>
        {` — previsto ${metrosTxt(previsto)}`}
        {c.metros_teto ? ` · saiu ${metrosTxt(c.metros_teto)}` : ''}
        {c.confirmado
          ? ` · confirmado ${metrosTxt(efetivo)}${c.origem === 'real' ? ' (real)' : ' (previsto)'}`
          : ' · o previsto vale até você acertar'}
        .
      </p>
      {podeAcertar && c.pode_acertar ? (
        <>
          <div className="btn-row" style={{ margin: '0 0 0.4rem', gap: '0.75rem', flexWrap: 'wrap' }}>
            <label style={{ display: 'flex', gap: '0.35rem', alignItems: 'center', margin: 0 }}>
              <input
                type="radio"
                name={`consumo-origem-${material.id}`}
                checked={origem === 'previsto'}
                disabled={busy}
                onChange={() => setOrigem('previsto')}
              />
              Manter o previsto
            </label>
            <label style={{ display: 'flex', gap: '0.35rem', alignItems: 'center', margin: 0 }}>
              <input
                type="radio"
                name={`consumo-origem-${material.id}`}
                checked={origem === 'real'}
                disabled={busy}
                onChange={() => {
                  setOrigem('real');
                  if (!metros) setMetros(previsto);
                }}
              />
              Metros reais
            </label>
          </div>
          {origem === 'real' ? (
            <div className="form-group" style={{ maxWidth: 220, marginBottom: '0.4rem' }}>
              <label htmlFor={`consumo-metros-${material.id}`}>Metros da faixa do papel</label>
              <input
                id={`consumo-metros-${material.id}`}
                inputMode="decimal"
                value={metros}
                disabled={busy}
                onChange={(e) => setMetros(e.target.value)}
              />
            </div>
          ) : null}
          {difere ? (
            <div className="form-group" style={{ maxWidth: 420, marginBottom: '0.4rem' }}>
              <label htmlFor={`consumo-motivo-${material.id}`}>Motivo</label>
              <input
                id={`consumo-motivo-${material.id}`}
                value={motivo}
                disabled={busy}
                onChange={(e) => setMotivo(e.target.value)}
                placeholder="Ex.: acerto maior / sobrou ponta"
              />
            </div>
          ) : null}
          <button
            type="button"
            className="btn btn-secondary btn-sm"
            disabled={!podeSalvar || jaIgual || (origem === 'real' && metros.trim() === '')}
            onClick={() => void aplicar()}
          >
            Acertar consumo
          </button>
        </>
      ) : (
        <p className="form-hint" style={{ marginTop: 0 }}>
          {c.pode_acertar
            ? 'Quem produz ou o estoque acerta o metro antes de devolver a sobra.'
            : 'Consumo já fechado neste material.'}
        </p>
      )}
    </div>
  );
}
