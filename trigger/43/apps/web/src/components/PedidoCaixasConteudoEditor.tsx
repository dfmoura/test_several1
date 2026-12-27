import { useEffect, useMemo, useState } from 'react';
import { Link } from 'react-router-dom';
import { api, type CaixasEnvioPacking } from '../lib/api';
import { formatDecimalBr } from '../lib/format';
import { NumericInput } from './NumericInput';

export type CaixasConteudoPayload = Array<
  | {
      sequencia: number;
      bobina_chaves: string[];
      revenda: Array<{ pedido_item_id: number; qtde: string }>;
    }
  | { sequencia: number; qtde: string }
>;

type Props = {
  pedidoId: number;
  packing: CaixasEnvioPacking;
  canWrite: boolean;
  onChanged: () => void;
  /** A separar: mostra só as caixas desta linha de revenda. */
  pedidoItemId?: number | null;
  /** Antes de gravar as caixas: a sugestão entra no mesmo gesto da confirmação. */
  rascunho?: boolean;
  onRascunhoChange?: (payload: CaixasConteudoPayload, pronto: boolean) => void;
};

type ModeloGrupo = {
  key: string;
  nome: string;
  bobinas: CaixasEnvioPacking['bobinas'];
};

type CaixaPacking = CaixasEnvioPacking['caixas'][number];

function qtdeEscala(raw: string | number | null | undefined): number {
  const n = Number(String(raw ?? '0').replace(',', '.'));
  if (!Number.isFinite(n)) return 0;
  return Math.round(n * 10000);
}

function qtdeDeEscala(n: number): number {
  return n / 10000;
}

function qtdeCanon(n: number): string {
  return (qtdeEscala(n) / 10000).toFixed(4).replace(/\.?0+$/, '') || '0';
}

function modeloKey(b: CaixasEnvioPacking['bobinas'][number]): string {
  return `${b.pedido_item_id ?? 0}:${b.modelo_ordem ?? ''}:${b.modelo_nome}`;
}

function agruparModelos(bobinas: CaixasEnvioPacking['bobinas']): ModeloGrupo[] {
  const map = new Map<string, ModeloGrupo>();
  for (const b of bobinas) {
    const key = modeloKey(b);
    const atual = map.get(key);
    if (atual) {
      atual.bobinas.push(b);
    } else {
      map.set(key, { key, nome: b.modelo_nome, bobinas: [b] });
    }
  }
  return [...map.values()];
}

function contarRolos(
  packing: CaixasEnvioPacking,
  modelos: ModeloGrupo[],
): Record<string, number> {
  const porChave = new Map(packing.bobinas.map((b) => [b.chave, b]));
  const counts: Record<string, number> = {};
  for (const cx of packing.caixas) {
    for (const modelo of modelos) {
      counts[`${cx.sequencia}:${modelo.key}`] = 0;
    }
    for (const chave of cx.bobina_chaves) {
      const bobina = porChave.get(chave);
      if (!bobina) continue;
      const k = `${cx.sequencia}:${modeloKey(bobina)}`;
      counts[k] = (counts[k] ?? 0) + 1;
    }
  }
  const vazio = packing.caixas.every((cx) => cx.bobina_chaves.length === 0);
  if (vazio && packing.caixas.length > 0) {
    packing.bobinas.forEach((b, i) => {
      const seq = packing.caixas[i % packing.caixas.length]?.sequencia ?? 1;
      const k = `${seq}:${modeloKey(b)}`;
      counts[k] = (counts[k] ?? 0) + 1;
    });
  }
  return counts;
}

function ultimaSequencia(caixas: CaixaPacking[]): number | null {
  return caixas.length > 0 ? caixas[caixas.length - 1].sequencia : null;
}

function qtdePackingInteira(ln: { unidade?: string | null; qtde_inteira?: boolean }): boolean {
  if (typeof ln.qtde_inteira === 'boolean') return ln.qtde_inteira;
  const un = String(ln.unidade ?? '')
    .trim()
    .toUpperCase();
  return un === 'UN' || un === 'RL' || un === 'CX' || un === 'PCT' || un === 'PC';
}

function aplicarRestanteRolos(
  modelos: ModeloGrupo[],
  caixas: CaixaPacking[],
  rolosCx: Record<string, number>,
): Record<string, number> {
  const ultima = ultimaSequencia(caixas);
  if (ultima == null || caixas.length < 2) return rolosCx;
  const out = { ...rolosCx };
  for (const modelo of modelos) {
    let soma = 0;
    for (const cx of caixas) {
      if (cx.sequencia === ultima) continue;
      soma += Math.max(0, Math.trunc(rolosCx[`${cx.sequencia}:${modelo.key}`] ?? 0));
    }
    out[`${ultima}:${modelo.key}`] = modelo.bobinas.length - soma;
  }
  return out;
}

function aplicarRestanteRevMisto(
  packing: CaixasEnvioPacking,
  qtdeRev: Record<string, number>,
): Record<string, number> {
  const ultima = ultimaSequencia(packing.caixas);
  if (ultima == null || packing.caixas.length < 2) return qtdeRev;
  const out = { ...qtdeRev };
  for (const ln of packing.revenda) {
    let soma = 0;
    for (const cx of packing.caixas) {
      if (cx.sequencia === ultima) continue;
      soma += qtdeEscala(qtdeRev[`${cx.sequencia}:${ln.pedido_item_id}`] ?? 0);
    }
    out[`${ultima}:${ln.pedido_item_id}`] = qtdeDeEscala(qtdeEscala(ln.qtde_pedida) - soma);
  }
  return out;
}

function aplicarRestanteRevenda(
  packing: CaixasEnvioPacking,
  caixas: CaixaPacking[],
  qtdeRev: Record<string, number>,
): Record<string, number> {
  const ultima = ultimaSequencia(caixas);
  if (ultima == null || caixas.length < 2) return qtdeRev;
  const out = { ...qtdeRev };
  const itemId = caixas[0]?.pedido_item_id ?? packing.revenda[0]?.pedido_item_id ?? 0;
  const linha = packing.revenda.find((ln) => ln.pedido_item_id === itemId);
  const pedido = qtdeEscala(linha?.qtde_pedida ?? 0);
  let soma = 0;
  for (const cx of caixas) {
    if (cx.sequencia === ultima) continue;
    soma += qtdeEscala(qtdeRev[String(cx.sequencia)] ?? 0);
  }
  out[String(ultima)] = qtdeDeEscala(pedido - soma);
  return out;
}

function alocarChaves(
  packing: CaixasEnvioPacking,
  modelos: ModeloGrupo[],
  rolosCx: Record<string, number>,
): Record<string, number> {
  const atual = new Map<string, number>();
  for (const cx of packing.caixas) {
    for (const chave of cx.bobina_chaves) {
      atual.set(chave, cx.sequencia);
    }
  }

  const countsAtuais = contarRolos(packing, modelos);
  const mesmos =
    packing.caixas.some((cx) => cx.bobina_chaves.length > 0) &&
    packing.caixas.every((cx) =>
      modelos.every(
        (m) =>
          (countsAtuais[`${cx.sequencia}:${m.key}`] ?? 0) ===
          Math.trunc(rolosCx[`${cx.sequencia}:${m.key}`] ?? 0),
      ),
    );
  if (mesmos) {
    const keep: Record<string, number> = {};
    for (const [chave, seq] of atual) keep[chave] = seq;
    return keep;
  }

  const roloCaixa: Record<string, number> = {};
  for (const modelo of modelos) {
    const porCaixa = new Map<number, CaixasEnvioPacking['bobinas']>();
    const livres: CaixasEnvioPacking['bobinas'] = [];
    for (const bobina of modelo.bobinas) {
      const seq = atual.get(bobina.chave);
      if (seq) {
        const lista = porCaixa.get(seq) ?? [];
        lista.push(bobina);
        porCaixa.set(seq, lista);
      } else {
        livres.push(bobina);
      }
    }
    for (const cx of packing.caixas) {
      const alvo = Math.max(0, Math.trunc(rolosCx[`${cx.sequencia}:${modelo.key}`] ?? 0));
      const atuais = porCaixa.get(cx.sequencia) ?? [];
      for (const bobina of atuais.slice(0, alvo)) {
        roloCaixa[bobina.chave] = cx.sequencia;
      }
      livres.push(...atuais.slice(alvo));
    }
    for (const cx of packing.caixas) {
      const alvo = Math.max(0, Math.trunc(rolosCx[`${cx.sequencia}:${modelo.key}`] ?? 0));
      let falta =
        alvo -
        modelo.bobinas.filter((b) => roloCaixa[b.chave] === cx.sequencia).length;
      while (falta > 0 && livres.length > 0) {
        const bobina = livres.shift();
        if (!bobina) break;
        roloCaixa[bobina.chave] = cx.sequencia;
        falta -= 1;
      }
    }
  }
  return roloCaixa;
}

export function montarPayloadConteudo(
  packing: CaixasEnvioPacking,
  qtdeRev: Record<string, number>,
  roloCaixa: Record<string, number>,
): CaixasConteudoPayload {
  return packing.caixas.map((cx) => {
    if (packing.misto) {
      return {
        sequencia: cx.sequencia,
        bobina_chaves: packing.bobinas
          .filter((b) => roloCaixa[b.chave] === cx.sequencia)
          .map((b) => b.chave),
        revenda: packing.revenda.map((ln) => ({
          pedido_item_id: ln.pedido_item_id,
          qtde: qtdeCanon(qtdeRev[`${cx.sequencia}:${ln.pedido_item_id}`] ?? 0),
        })),
      };
    }
    return {
      sequencia: cx.sequencia,
      qtde: qtdeCanon(qtdeRev[String(cx.sequencia)] ?? 0),
    };
  });
}

/**
 * Conferência do que vai em cada caixa de envio.
 * Misto: rolos por modelo e revenda por caixa. Só-REV: quantidade desta linha.
 * Com mais de uma caixa, a última leva o restante.
 */
export function PedidoCaixasConteudoEditor({
  pedidoId,
  packing,
  canWrite,
  onChanged,
  pedidoItemId = null,
  rascunho = false,
  onRascunhoChange,
}: Props) {
  const modelos = useMemo(() => agruparModelos(packing.bobinas), [packing.bobinas]);
  const [qtdeRev, setQtdeRev] = useState<Record<string, number>>({});
  const [rolosCx, setRolosCx] = useState<Record<string, number>>({});
  const [busy, setBusy] = useState(false);
  const [err, setErr] = useState<string | null>(null);
  const [msg, setMsg] = useState<string | null>(null);

  useEffect(() => {
    const qtdes: Record<string, number> = {};
    for (const cx of packing.caixas) {
      if (packing.misto) {
        for (const ln of packing.revenda) {
          const gravado = cx.revenda.find((r) => r.pedido_item_id === ln.pedido_item_id);
          qtdes[`${cx.sequencia}:${ln.pedido_item_id}`] = qtdeDeEscala(qtdeEscala(gravado?.qtde));
        }
      } else {
        qtdes[String(cx.sequencia)] = qtdeDeEscala(qtdeEscala(cx.qtde));
      }
    }
    setQtdeRev(qtdes);
    setRolosCx(packing.misto ? contarRolos(packing, agruparModelos(packing.bobinas)) : {});
    setErr(null);
    setMsg(null);
  }, [packing]);

  const caixasVisiveis = useMemo(() => {
    if (!pedidoItemId) return packing.caixas;
    return packing.caixas.filter((cx) => cx.pedido_item_id === pedidoItemId);
  }, [packing.caixas, pedidoItemId]);

  const editavel = canWrite && packing.pode_editar && !busy;
  const usaRestante = canWrite && packing.pode_editar && caixasVisiveis.length > 1;
  const ultimaSeq = ultimaSequencia(caixasVisiveis);

  const rolosEfetivos = useMemo(
    () =>
      packing.misto && usaRestante
        ? aplicarRestanteRolos(modelos, packing.caixas, rolosCx)
        : rolosCx,
    [packing.misto, packing.caixas, usaRestante, modelos, rolosCx],
  );

  const qtdeEfetiva = useMemo(() => {
    if (!usaRestante) return qtdeRev;
    return packing.misto
      ? aplicarRestanteRevMisto(packing, qtdeRev)
      : aplicarRestanteRevenda(packing, caixasVisiveis, qtdeRev);
  }, [usaRestante, packing, caixasVisiveis, qtdeRev]);

  const roloCaixa = useMemo(
    () => (packing.misto ? alocarChaves(packing, modelos, rolosEfetivos) : {}),
    [packing, modelos, rolosEfetivos],
  );

  const faltas = useMemo(() => {
    const msgs: string[] = [];
    if (packing.misto) {
      for (const modelo of modelos) {
        const soma = packing.caixas.reduce(
          (acc, cx) => acc + Math.trunc(rolosEfetivos[`${cx.sequencia}:${modelo.key}`] ?? 0),
          0,
        );
        if (soma !== modelo.bobinas.length) {
          msgs.push(
            `${modelo.nome}: as caixas somam ${soma} ${soma === 1 ? 'rolo' : 'rolos'}; o pedido tem ${modelo.bobinas.length}.`,
          );
        }
        if (ultimaSeq != null) {
          const resto = Math.trunc(rolosEfetivos[`${ultimaSeq}:${modelo.key}`] ?? 0);
          if (resto < 0) {
            msgs.push(`${modelo.nome}: as caixas anteriores já passam dos ${modelo.bobinas.length} rolos.`);
          }
        }
      }
      for (const ln of packing.revenda) {
        const soma = packing.caixas.reduce(
          (acc, cx) => acc + qtdeEscala(qtdeEfetiva[`${cx.sequencia}:${ln.pedido_item_id}`] ?? 0),
          0,
        );
        const pedido = qtdeEscala(ln.qtde_pedida);
        if (soma !== pedido) {
          msgs.push(
            `${ln.nome}: as caixas somam ${formatDecimalBr(qtdeDeEscala(soma), 4, { stripTrailingZeros: true })} ${ln.unidade}; o pedido é ${formatDecimalBr(qtdeDeEscala(pedido), 4, { stripTrailingZeros: true })} ${ln.unidade}.`,
          );
        }
        if (ultimaSeq != null) {
          const resto = qtdeEscala(qtdeEfetiva[`${ultimaSeq}:${ln.pedido_item_id}`] ?? 0);
          if (resto < 0) {
            msgs.push(
              `${ln.nome}: as caixas anteriores já passam de ${formatDecimalBr(ln.qtde_pedida, 4, { stripTrailingZeros: true })} ${ln.unidade}.`,
            );
          }
        }
      }
      for (const cx of packing.caixas) {
        const temRolo = modelos.some(
          (m) => Math.trunc(rolosEfetivos[`${cx.sequencia}:${m.key}`] ?? 0) > 0,
        );
        const temRev = packing.revenda.some(
          (ln) => qtdeEscala(qtdeEfetiva[`${cx.sequencia}:${ln.pedido_item_id}`] ?? 0) > 0,
        );
        if (!temRolo && !temRev) {
          msgs.push(`Caixa ${cx.sequencia} está vazia.`);
        }
      }
    } else {
      const porItem = new Map<number, { pedido: number; soma: number; unidade: string; nome: string }>();
      for (const ln of packing.revenda) {
        porItem.set(ln.pedido_item_id, {
          pedido: qtdeEscala(ln.qtde_pedida),
          soma: 0,
          unidade: ln.unidade,
          nome: ln.nome,
        });
      }
      for (const cx of packing.caixas) {
        const itemId = cx.pedido_item_id ?? 0;
        const q = qtdeEscala(qtdeEfetiva[String(cx.sequencia)] ?? 0);
        if (q <= 0) {
          msgs.push(
            usaRestante && cx.sequencia === ultimaSeq
              ? `Caixa ${cx.sequencia} precisa ficar com o restante.`
              : `${cx.codigo} precisa de quantidade.`,
          );
        }
        const row = porItem.get(itemId);
        if (row) row.soma += q;
      }
      for (const row of porItem.values()) {
        if (row.soma !== row.pedido) {
          msgs.push(
            `${row.nome}: as caixas somam ${formatDecimalBr(qtdeDeEscala(row.soma), 4, { stripTrailingZeros: true })} ${row.unidade}; a linha é ${formatDecimalBr(qtdeDeEscala(row.pedido), 4, { stripTrailingZeros: true })} ${row.unidade}.`,
          );
        }
      }
    }
    return msgs;
  }, [packing, qtdeEfetiva, rolosEfetivos, modelos, ultimaSeq, usaRestante]);

  const pronto = faltas.length === 0;
  const conferencia = useMemo(() => {
    if (!packing.misto) return '';
    const partes = modelos.map((m) => {
      const soma = packing.caixas.reduce(
        (acc, cx) => acc + Math.max(0, Math.trunc(rolosEfetivos[`${cx.sequencia}:${m.key}`] ?? 0)),
        0,
      );
      return `${m.nome} ${soma}/${m.bobinas.length}`;
    });
    for (const ln of packing.revenda) {
      const soma = packing.caixas.reduce(
        (acc, cx) => acc + qtdeEscala(qtdeEfetiva[`${cx.sequencia}:${ln.pedido_item_id}`] ?? 0),
        0,
      );
      partes.push(
        `${ln.nome} ${formatDecimalBr(qtdeDeEscala(soma), 4, { stripTrailingZeros: true })}/${formatDecimalBr(ln.qtde_pedida, 4, { stripTrailingZeros: true })} ${ln.unidade}`,
      );
    }
    return partes.join(' · ');
  }, [packing, modelos, rolosEfetivos, qtdeEfetiva]);
  const payload = useMemo(
    () => montarPayloadConteudo(packing, qtdeEfetiva, roloCaixa),
    [packing, qtdeEfetiva, roloCaixa],
  );

  useEffect(() => {
    if (!rascunho || !onRascunhoChange) return;
    onRascunhoChange(payload, pronto);
  }, [rascunho, onRascunhoChange, payload, pronto]);

  const salvar = async () => {
    if (!canWrite || !packing.pode_editar) return;
    setBusy(true);
    setErr(null);
    setMsg(null);
    try {
      await api.post(`/pedidos/${pedidoId}/caixas/conteudo`, { caixas: payload });
      setMsg('Conteúdo das caixas gravado. A etiqueta declara o que vai em cada volume.');
      onChanged();
    } catch (e) {
      setErr(e instanceof Error ? e.message : 'Não foi possível gravar o conteúdo das caixas.');
    } finally {
      setBusy(false);
    }
  };

  const umaCaixa = packing.caixas.length === 1;
  if (!rascunho && umaCaixa) {
    return (
      <div className="btn-row" style={{ marginTop: '1rem' }}>
        <Link to={`/pedidos/${pedidoId}/embalagem/etiquetas`} className="btn btn-secondary">
          Imprimir etiquetas das caixas
        </Link>
      </div>
    );
  }

  return (
    <div style={{ marginTop: rascunho ? '0.75rem' : '1rem' }}>
      <div className="form-section">
        <h3>{rascunho ? 'O que vai em cada caixa' : 'Conteúdo das caixas'}</h3>
        <p className="muted" style={{ marginTop: 0 }}>
          {rascunho
            ? packing.misto
              ? 'A sugestão já reparte os rolos e a revenda em peça inteira. Ajuste as primeiras caixas; a última leva o restante. A confirmação grava tudo junto.'
              : 'A sugestão já reparte a quantidade em peça inteira. Ajuste as primeiras caixas; a última leva o restante. A confirmação grava tudo junto.'
            : usaRestante
              ? 'A etiqueta declara este conteúdo. Ajuste as primeiras caixas; a última leva o restante. Vale até a NF.'
              : 'A etiqueta declara este conteúdo. Pode ajustar até a NF.'}
        </p>
      </div>

      {err ? (
        <p className="form-error" role="alert">
          {err}
        </p>
      ) : null}
      {msg ? <p className="alert-success">{msg}</p> : null}

      {packing.misto ? (
        <p className="muted" style={{ marginTop: 0 }}>
          {modelos
            .map((m) => `${m.nome}: ${m.bobinas.length} ${m.bobinas.length === 1 ? 'rolo' : 'rolos'}`)
            .join(' · ')}
          {packing.revenda.length > 0
            ? ` · ${packing.revenda
                .map(
                  (ln) =>
                    `${ln.nome} ${formatDecimalBr(ln.qtde_pedida, 4, { stripTrailingZeros: true })} ${ln.unidade}`,
                )
                .join(' · ')}`
            : ''}
        </p>
      ) : null}

      {caixasVisiveis.map((cx) => {
        const restante = usaRestante && cx.sequencia === ultimaSeq;
        const campoLivre = editavel && !restante;
        return (
          <div
            key={cx.sequencia}
            style={{
              marginBottom: '0.75rem',
              paddingTop: '0.75rem',
              borderTop: '1px solid var(--border)',
            }}
          >
            <strong>
              Caixa {cx.sequencia}
              {!rascunho ? ` · ${cx.codigo}` : ''}
            </strong>
            {restante ? (
              <span className="muted"> · restante</span>
            ) : null}
            {packing.misto ? (
              <div className="form-grid" style={{ marginTop: '0.75rem' }}>
                {modelos.map((m) => (
                  <div className="form-group" key={`${cx.sequencia}-${m.key}`}>
                    <label htmlFor={`rolo-${cx.sequencia}-${m.key}`}>{m.nome} · rolos</label>
                    <NumericInput
                      id={`rolo-${cx.sequencia}-${m.key}`}
                      integer
                      min={restante ? undefined : 0}
                      max={restante ? undefined : m.bobinas.length}
                      allowNegative={restante}
                      value={rolosEfetivos[`${cx.sequencia}:${m.key}`] ?? 0}
                      disabled={!campoLivre}
                      emptyCommit={0}
                      onCommit={(v) =>
                        setRolosCx((prev) => ({
                          ...prev,
                          [`${cx.sequencia}:${m.key}`]: v === '' ? 0 : Math.max(0, Math.trunc(v)),
                        }))
                      }
                    />
                  </div>
                ))}
                {packing.revenda.map((ln) => (
                  <div className="form-group" key={`${cx.sequencia}-${ln.pedido_item_id}`}>
                    <label htmlFor={`rev-${cx.sequencia}-${ln.pedido_item_id}`}>
                      {ln.codigo || ln.nome} ({ln.unidade})
                    </label>
                    <NumericInput
                      id={`rev-${cx.sequencia}-${ln.pedido_item_id}`}
                      integer={qtdePackingInteira(ln)}
                      allowNegative={restante}
                      value={qtdeEfetiva[`${cx.sequencia}:${ln.pedido_item_id}`] ?? 0}
                      disabled={!campoLivre}
                      emptyCommit={0}
                      onCommit={(v) =>
                        setQtdeRev((prev) => ({
                          ...prev,
                          [`${cx.sequencia}:${ln.pedido_item_id}`]:
                            v === '' ? 0 : qtdePackingInteira(ln) ? Math.max(0, Math.trunc(v)) : v,
                        }))
                      }
                    />
                  </div>
                ))}
              </div>
            ) : (
              <div className="form-group" style={{ marginTop: '0.5rem', maxWidth: 180 }}>
                <label htmlFor={`qtde-${cx.sequencia}`}>
                  Quantidade ({cx.unidade || 'UN'})
                </label>
                <NumericInput
                  id={`qtde-${cx.sequencia}`}
                  integer={qtdePackingInteira(packing.revenda[0] ?? { unidade: cx.unidade })}
                  allowNegative={restante}
                  value={qtdeEfetiva[String(cx.sequencia)] ?? 0}
                  disabled={!campoLivre}
                  emptyCommit={0}
                  onCommit={(v) => {
                    const inteira = qtdePackingInteira(packing.revenda[0] ?? { unidade: cx.unidade });
                    setQtdeRev((prev) => ({
                      ...prev,
                      [String(cx.sequencia)]:
                        v === '' ? 0 : inteira ? Math.max(0, Math.trunc(v)) : v,
                    }));
                  }}
                />
              </div>
            )}
          </div>
        );
      })}

      {conferencia ? (
        <p className={pronto ? 'muted' : 'form-hint'} style={{ marginTop: 0 }}>
          Conferência: {conferencia}
        </p>
      ) : null}

      {faltas.length > 0 ? (
        <ul className="form-hint" style={{ marginTop: 0, paddingLeft: '1.1rem' }}>
          {faltas.map((f) => (
            <li key={f}>{f}</li>
          ))}
        </ul>
      ) : null}

      {!rascunho && canWrite && packing.pode_editar ? (
        <div className="btn-row">
          <button
            type="button"
            className="btn btn-primary"
            disabled={busy || !pronto}
            onClick={() => void salvar()}
          >
            Gravar conteúdo das caixas
          </button>
          <Link to={`/pedidos/${pedidoId}/embalagem/etiquetas`} className="btn btn-secondary">
            Imprimir etiquetas das caixas
          </Link>
        </div>
      ) : !rascunho ? (
        <div className="btn-row">
          <Link to={`/pedidos/${pedidoId}/embalagem/etiquetas`} className="btn btn-secondary">
            Imprimir etiquetas das caixas
          </Link>
        </div>
      ) : null}
    </div>
  );
}
