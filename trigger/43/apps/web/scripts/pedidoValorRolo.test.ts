import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import type { Pedido, PedidoItem } from '../src/lib/api.ts';
import { valorRoloDoItem } from '../src/lib/pedidoFichaContrato.ts';

function item(patch: Partial<PedidoItem> & Pick<PedidoItem, 'necessidade'>): PedidoItem {
  return {
    id: 1,
    ordem: 1,
    familia_fiscal: null,
    descricao: 'Etiqueta',
    qtde_pedida: '10000',
    qtde_produzida: '0',
    qtde_faturavel: '0',
    unidade: 'UN',
    preco_unitario: '0.35',
    valor_total: '3500',
    status: 'PENDENTE',
    especificacao: { etiq_por_rolo: 1000 },
    ...patch,
  };
}

const pedidoVazio = { id: 1, codigo: 'PED-1', status: 'LIBERADO', itens: [] } as Pedido;

describe('valorRoloDoItem · apresentação PED', () => {
  it('PA: unitário × etiq/rolo', () => {
    assert.equal(valorRoloDoItem(pedidoVazio, item({ necessidade: 'PRODUCAO' })), 350);
  });

  it('REVENDA e SERVICO: null', () => {
    assert.equal(valorRoloDoItem(pedidoVazio, item({ necessidade: 'REVENDA' })), null);
    assert.equal(valorRoloDoItem(pedidoVazio, item({ necessidade: 'SERVICO' })), null);
  });

  it('sem etiq/rolo: null', () => {
    assert.equal(
      valorRoloDoItem(
        pedidoVazio,
        item({ necessidade: 'PRODUCAO', especificacao: {} }),
      ),
      null,
    );
  });
});
