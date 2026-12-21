import { FormHelp } from './FormHelp';
import { NumericInput } from './NumericInput';
import { RevendaSkuCombobox, type RevendaSkuOpcao } from './RevendaSkuCombobox';
import { formatCurrency } from '../lib/format';
import {
  aplicarSkuRevenda,
  faixaRevendaPrincipal,
  type OrcForm,
} from '../lib/orcamentoForm';

type Props = {
  itens: OrcForm[];
  rotulos: (string | null)[];
  canWrite: boolean;
  onChangeItem: (index: number, next: OrcForm) => void;
  onRotulo: (index: number, rotulo: string) => void;
  onRemover: (index: number) => void;
  onAdicionarRevenda: () => void;
  onAdicionarEtiqueta: () => void;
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

function totalLinha(item: OrcForm): number {
  const fx = faixaRevendaPrincipal(item);
  const bruto = fx.quantidade * fx.valor_unitario;
  const comissao = bruto * fx.comissao_pct / 100;
  return Math.round((bruto + comissao + Number.EPSILON) * 100) / 100;
}

/**
 * Grade comercial de N posições REV. Cada linha = 1 item do ORC (ADR_ORC_ITEM_REVENDA).
 */
export function OrcamentoRevendaItensGrade({
  itens,
  rotulos,
  canWrite,
  onChangeItem,
  onRotulo,
  onRemover,
  onAdicionarRevenda,
  onAdicionarEtiqueta,
}: Props) {
  return (
    <section className="orc-section">
      <div className="orc-section-head">
        <h3 className="orc-section-title form-group__label-row">
          <span>2. Produtos de revenda</span>
          <FormHelp label="Sobre produtos de revenda">
            <p>
              Cada linha é um SKU de revenda com saldo nesta empresa, quantidade e preço
              comercial. Sem motor de etiqueta e sem ordem de produção.
            </p>
          </FormHelp>
        </h3>
      </div>
      <p className="form-hint" style={{ marginTop: 0 }}>
        Família REV, ativa, desta empresa, com saldo. O preço de tabela só sugere o unitário.
      </p>

      <div className="orc-revenda-grade">
        <div className="orc-revenda-grade-head" aria-hidden="true">
          <span>Produto</span>
          <span>Qtde</span>
          <span>Unitário</span>
          <span>Comissão %</span>
          <span>Total</span>
          <span />
        </div>
        {itens.map((item, index) => {
          const fx = faixaRevendaPrincipal(item);
          return (
            <div key={index} className="orc-revenda-grade-item">
              <div className="orc-revenda-grade-row">
                <RevendaSkuCombobox
                  compact
                  label={`Produto ${index + 1} *`}
                  disabled={!canWrite}
                  value={skuDaLinha(item)}
                  onChange={(sku) => onChangeItem(index, aplicarSkuRevenda(item, sku))}
                />
                <div className="form-group">
                  <label>Qtde ({item.unidade_revenda || 'UN'})</label>
                  <NumericInput
                    integer
                    min={0}
                    value={fx.quantidade}
                    emptyCommit={0}
                    blankZero
                    disabled={!canWrite}
                    onCommit={(v) =>
                      onChangeItem(index, {
                        ...item,
                        faixas: item.faixas.map((f, i) =>
                          i === 0 ? { ...f, quantidade: v === '' ? 0 : v } : f,
                        ),
                      })
                    }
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
                    onCommit={(v) =>
                      onChangeItem(index, {
                        ...item,
                        faixas: item.faixas.map((f, i) =>
                          i === 0 ? { ...f, valor_unitario: v === '' ? 0 : v } : f,
                        ),
                      })
                    }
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
                    onCommit={(v) =>
                      onChangeItem(index, {
                        ...item,
                        faixas: item.faixas.map((f, i) =>
                          i === 0 ? { ...f, comissao_pct: v === '' ? 0 : v } : f,
                        ),
                      })
                    }
                  />
                </div>
                <div className="form-group orc-revenda-grade-total">
                  <label>Total</label>
                  <div>{formatCurrency(totalLinha(item))}</div>
                </div>
                <div className="form-group orc-revenda-grade-remove">
                  <label>&nbsp;</label>
                  <button
                    type="button"
                    className="btn btn-secondary btn-sm"
                    disabled={!canWrite || itens.length <= 1}
                    onClick={() => onRemover(index)}
                  >
                    Remover
                  </button>
                </div>
              </div>
              <div className="form-grid orc-revenda-grade-extra">
                <div className="form-group">
                  <label>Unidade</label>
                  <input
                    value={item.unidade_revenda}
                    maxLength={8}
                    disabled={!canWrite}
                    onChange={(e) =>
                      onChangeItem(index, {
                        ...item,
                        unidade_revenda: e.target.value.toUpperCase(),
                      })
                    }
                  />
                </div>
                <div className="form-group">
                  <label>Nome deste item (opcional)</label>
                  <input
                    value={rotulos[index] ?? ''}
                    maxLength={120}
                    disabled={!canWrite}
                    autoComplete="off"
                    placeholder="ex.: Ribbon cera 110×300"
                    onChange={(e) => onRotulo(index, e.target.value)}
                  />
                </div>
                <div className="form-group span-full">
                  <label>Descrição comercial</label>
                  <input
                    value={item.produto_revenda_descricao}
                    maxLength={255}
                    disabled={!canWrite}
                    onChange={(e) =>
                      onChangeItem(index, {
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
                      onChangeItem(index, {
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
                      onChangeItem(index, {
                        ...item,
                        valor_reducao: v === '' ? 0 : Math.max(0, v),
                      })
                    }
                  />
                </div>
              </div>
            </div>
          );
        })}
      </div>

      {canWrite ? (
        <div className="btn-row" style={{ marginTop: '0.75rem' }}>
          <button
            type="button"
            className="btn btn-secondary btn-sm"
            disabled={itens.length >= 20}
            onClick={onAdicionarRevenda}
          >
            Adicionar produto de revenda
          </button>
          <button
            type="button"
            className="btn btn-secondary btn-sm"
            disabled={itens.length >= 20}
            onClick={onAdicionarEtiqueta}
          >
            Adicionar etiqueta sob medida
          </button>
        </div>
      ) : null}
    </section>
  );
}
