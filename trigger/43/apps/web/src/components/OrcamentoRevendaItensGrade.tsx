import { FormHelp } from './FormHelp';
import { OrcamentoRevendaLinha } from './OrcamentoRevendaLinha';
import type { OrcForm } from '../lib/orcamentoForm';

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

/**
 * Grade comercial de posições REV. Cada linha = 1 item do ORC (ADR_ORC_ITEM_REVENDA).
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
              comercial. Sem motor de etiqueta e sem ordem de produção. O preço de tabela só
              sugere o unitário.
            </p>
          </FormHelp>
        </h3>
      </div>
      <p className="form-hint" style={{ marginTop: 0 }}>
        Um produto por linha. Para outro SKU, use Adicionar produto.
      </p>

      <div className="orc-revenda-grade">
        {itens.map((item, index) => (
          <OrcamentoRevendaLinha
            key={index}
            item={item}
            rotulo={rotulos[index] ?? null}
            canWrite={canWrite}
            produtoLabel={itens.length > 1 ? `Produto ${index + 1}` : 'Produto'}
            showRemove={itens.length > 1}
            onChange={(next) => onChangeItem(index, next)}
            onRotulo={(rotulo) => onRotulo(index, rotulo)}
            onRemover={() => onRemover(index)}
          />
        ))}
      </div>

      {canWrite ? (
        <div className="btn-row" style={{ marginTop: '0.85rem' }}>
          <button
            type="button"
            className="btn btn-secondary btn-sm"
            disabled={itens.length >= 20}
            onClick={onAdicionarRevenda}
          >
            Adicionar produto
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
