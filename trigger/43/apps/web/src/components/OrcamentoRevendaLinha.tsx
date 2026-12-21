import { IconDuplicate, IconTrash } from './NavIcons';
import { NumericInput } from './NumericInput';
import { RevendaSkuCombobox, type RevendaSkuOpcao } from './RevendaSkuCombobox';
import { formatCurrency } from '../lib/format';
import {
  aplicarSkuRevenda,
  faixaRevendaPrincipal,
  type OrcForm,
} from '../lib/orcamentoForm';

type Props = {
  item: OrcForm;
  rotulo: string | null;
  canWrite: boolean;
  produtoLabel?: string;
  showRemove?: boolean;
  showDuplicate?: boolean;
  onChange: (next: OrcForm) => void;
  onRotulo: (rotulo: string) => void;
  onRemover?: () => void;
  onDuplicar?: () => void;
};

function skuDaLinha(item: OrcForm): RevendaSkuOpcao | null {
  if (item.produto_revenda_id === '') return null;
  return {
    id: item.produto_revenda_id,
    codigo: item.produto_revenda_codigo,
    descricao: item.produto_revenda_descricao,
    unidade: item.unidade_revenda,
    preco_tabela: null,
  };
}

function totalFaixa(quantidade: number, unitario: number, comissaoPct: number): number {
  const bruto = quantidade * unitario;
  const comissao = bruto * (comissaoPct / 100);
  return Math.round((bruto + comissao + Number.EPSILON) * 100) / 100;
}

function patchFaixa(
  item: OrcForm,
  index: number,
  patch: Partial<{ quantidade: number; valor_unitario: number; comissao_pct: number }>,
): OrcForm {
  return {
    ...item,
    faixas: item.faixas.map((f, i) => (i === index ? { ...f, ...patch } : f)),
  };
}

/** Uma posição REV: SKU, quantidade e preço comercial na mesma linha. */
export function OrcamentoRevendaLinha({
  item,
  rotulo,
  canWrite,
  produtoLabel = 'Produto',
  showRemove = false,
  showDuplicate = false,
  onChange,
  onRotulo,
  onRemover,
  onDuplicar,
}: Props) {
  const fx = faixaRevendaPrincipal(item);
  const unidade = item.unidade_revenda || 'UN';
  const extras = item.faixas.slice(1);

  return (
    <div className="orc-revenda-grade-item">
      <div
        className={`orc-revenda-grade-row${showRemove || showDuplicate ? ' has-remove' : ''}`}
      >
        <RevendaSkuCombobox
          compact
          label={produtoLabel}
          disabled={!canWrite}
          value={skuDaLinha(item)}
          onChange={(sku) => onChange(aplicarSkuRevenda(item, sku))}
        />
        <div className="form-group">
          <label>Qtde ({unidade})</label>
          <NumericInput
            integer
            min={0}
            value={fx.quantidade}
            emptyCommit={0}
            blankZero
            disabled={!canWrite}
            onCommit={(v) => onChange(patchFaixa(item, 0, { quantidade: v === '' ? 0 : v }))}
          />
        </div>
        <div className="form-group">
          <label>Unitário (R$)</label>
          <NumericInput
            min={0}
            step="0.01"
            value={fx.valor_unitario}
            emptyCommit={0}
            blankZero
            disabled={!canWrite}
            onCommit={(v) => onChange(patchFaixa(item, 0, { valor_unitario: v === '' ? 0 : v }))}
          />
        </div>
        <div className="form-group">
          <label>Comissão %</label>
          <NumericInput
            step="0.1"
            min={0}
            value={fx.comissao_pct}
            emptyCommit={0}
            blankZero
            disabled={!canWrite}
            onCommit={(v) => onChange(patchFaixa(item, 0, { comissao_pct: v === '' ? 0 : v }))}
          />
        </div>
        <div className="form-group orc-revenda-grade-total">
          <label>Total</label>
          <div>{formatCurrency(totalFaixa(fx.quantidade, fx.valor_unitario, fx.comissao_pct))}</div>
        </div>
        {showDuplicate || showRemove ? (
          <div className="form-group orc-revenda-grade-remove">
            <label>&nbsp;</label>
            <div className="orc-revenda-grade-acoes-linha">
              {showDuplicate ? (
                <button
                  type="button"
                  className="btn-icon"
                  disabled={!canWrite}
                  onClick={onDuplicar}
                  title="Duplicar este produto"
                  aria-label="Duplicar este produto de revenda"
                >
                  <IconDuplicate />
                </button>
              ) : null}
              {showRemove ? (
                <button
                  type="button"
                  className="btn-icon"
                  disabled={!canWrite}
                  onClick={onRemover}
                  title="Remover este produto"
                  aria-label="Remover este produto de revenda"
                >
                  <IconTrash />
                </button>
              ) : null}
            </div>
          </div>
        ) : null}
      </div>

      {extras.length > 0 ? (
        <div className="orc-revenda-grade-faixas">
          <p className="form-hint" style={{ margin: '0.55rem 0 0.35rem' }}>
            Outras quantidades deste produto
          </p>
          {extras.map((f, i) => {
            const idx = i + 1;
            return (
              <div key={idx} className="orc-revenda-grade-row orc-revenda-grade-row--faixa">
                <div className="form-group">
                  <label>Qtde ({unidade})</label>
                  <NumericInput
                    integer
                    min={0}
                    value={f.quantidade}
                    emptyCommit={0}
                    blankZero
                    disabled={!canWrite}
                    onCommit={(v) =>
                      onChange(patchFaixa(item, idx, { quantidade: v === '' ? 0 : v }))
                    }
                  />
                </div>
                <div className="form-group">
                  <label>Unitário (R$)</label>
                  <NumericInput
                    min={0}
                    step="0.01"
                    value={f.valor_unitario ?? 0}
                    emptyCommit={0}
                    blankZero
                    disabled={!canWrite}
                    onCommit={(v) =>
                      onChange(patchFaixa(item, idx, { valor_unitario: v === '' ? 0 : v }))
                    }
                  />
                </div>
                <div className="form-group">
                  <label>Comissão %</label>
                  <NumericInput
                    step="0.1"
                    min={0}
                    value={f.comissao_pct}
                    emptyCommit={0}
                    blankZero
                    disabled={!canWrite}
                    onCommit={(v) =>
                      onChange(patchFaixa(item, idx, { comissao_pct: v === '' ? 0 : v }))
                    }
                  />
                </div>
                <div className="form-group orc-revenda-grade-total">
                  <label>Total</label>
                  <div>
                    {formatCurrency(
                      totalFaixa(
                        Number(f.quantidade) || 0,
                        Number(f.valor_unitario) || 0,
                        Number(f.comissao_pct) || 0,
                      ),
                    )}
                  </div>
                </div>
                {canWrite ? (
                  <div className="form-group orc-revenda-grade-remove">
                    <label>&nbsp;</label>
                    <button
                      type="button"
                      className="btn btn-secondary btn-sm"
                      onClick={() =>
                        onChange({
                          ...item,
                          faixas: item.faixas.filter((_, fi) => fi !== idx),
                        })
                      }
                    >
                      Remover
                    </button>
                  </div>
                ) : null}
              </div>
            );
          })}
        </div>
      ) : null}

      <details className="orc-revenda-grade-mais">
        <summary>Ajustes desta linha</summary>
        <div className="form-grid orc-revenda-grade-extra">
          <div className="form-group">
            <label>Unidade</label>
            <input
              value={item.unidade_revenda}
              maxLength={8}
              disabled={!canWrite}
              onChange={(e) =>
                onChange({
                  ...item,
                  unidade_revenda: e.target.value.toUpperCase(),
                })
              }
            />
          </div>
          <div className="form-group">
            <label>Nome deste item (opcional)</label>
            <input
              value={rotulo ?? ''}
              maxLength={120}
              disabled={!canWrite}
              autoComplete="off"
              placeholder="ex.: Ribbon cera 110×300"
              onChange={(e) => onRotulo(e.target.value)}
            />
          </div>
          <div className="form-group span-full">
            <label>Descrição comercial</label>
            <input
              value={item.produto_revenda_descricao}
              maxLength={255}
              disabled={!canWrite}
              onChange={(e) =>
                onChange({
                  ...item,
                  produto_revenda_descricao: e.target.value,
                })
              }
            />
          </div>
          <div className="form-group">
            <label>
              Gordura <span className="field-note">interno — cliente não vê</span>
            </label>
            <NumericInput
              step="0.01"
              min={0}
              value={item.valor_gordura}
              emptyCommit={0}
              blankZero
              disabled={!canWrite}
              placeholder="0,00"
              onCommit={(v) =>
                onChange({
                  ...item,
                  valor_gordura: v === '' ? 0 : Math.max(0, v),
                })
              }
            />
          </div>
          <div className="form-group">
            <label>
              Redução <span className="field-note">interno — cliente não vê</span>
            </label>
            <NumericInput
              step="0.01"
              min={0}
              value={item.valor_reducao}
              emptyCommit={0}
              blankZero
              disabled={!canWrite}
              placeholder="0,00"
              onCommit={(v) =>
                onChange({
                  ...item,
                  valor_reducao: v === '' ? 0 : Math.max(0, v),
                })
              }
            />
          </div>
        </div>
      </details>
    </div>
  );
}
