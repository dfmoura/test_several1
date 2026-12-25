import assert from 'node:assert/strict';
import { describe, it } from 'node:test';
import type { OrdemProducao, Pedido, PedidoItem } from '../src/lib/api.ts';
import {
  linhasConferenciaImpressaoChao,
  linhasConferenciaRebobChao,
  textoVoltaPrevistaChao,
  totaisConferenciaImpressaoChao,
  totaisConferenciaRebobChao,
} from '../src/lib/opFichaChaoConferencia.ts';

function opFecho01(patch: Partial<OrdemProducao> = {}): OrdemProducao {
  return {
    id: 36,
    codigo: 'OP-2026-FECHO01',
    status: 'EM_ANDAMENTO',
    qtde_planejada: '10000.0000',
    qtde_boa: null,
    qtde_refugo: '0',
    fora_tolerancia: false,
    motivo_fora_tolerancia: null,
    custo_materiais: null,
    pedido_item: {
      id: 49,
      descricao: '100X50 · BOPP BRILHO · 3 modelos · Q 10000',
      necessidade: 'PRODUCAO',
      qtde_pedida: '10000',
      largura_mm: '200',
    },
    fecho_modelos: [
      { ordem: 1, nome: 'Maçã verde', qtde_planejada: '5000.0000' },
      { ordem: 2, nome: 'Abacate', qtde_planejada: '3000.0000' },
      { ordem: 3, nome: 'Limão', qtde_planejada: '2000.0000' },
    ],
    materiais: [
      {
        id: 54,
        componente: 'PAPEL',
        origem_texto: 'BOPP BRILHO',
        produto: {
          id: 982,
          codigo: 'MP-FLM-003',
          descricao_fiscal: 'BOPP BRILHO AUTOADESIVO RITRAMA',
          unidade_interna: 'M2',
          familia: 'MP',
          controla_lote: true,
        },
        qtde_planejada: '50.0000',
        qtde_requisitada: '210.0000',
        qtde_consumida: '0',
        qtde_retorno: '0',
        qtde_perda: '0',
        unidade: 'M2',
        pendente: false,
        saida_movimento_id: 155,
        retorno_movimento_id: null,
        retirada: {
          controla_lote: true,
          politica: 'FEFO',
          qtde: '210',
          unidade: 'M2',
          suficiente: true,
          qtde_faltante: '0',
          volumes: [],
          candidatos: [],
          volumes_baixados: [
            {
              lote_id: 312,
              codigo: 'VOL-FECHO-FLM003',
              qtde_volume: '210.0000',
              qtde_retirar: '210.0000',
              unidade: 'M2',
              data_entrada: '2026-12-21',
              data_validade: null,
              status: 'SEM_VALIDADE',
              status_label: 'Sem validade',
              largura_mm: '210.00',
              comprimento_m: '1000.00',
              endereco: { id: 1, codigo: 'L0001' },
              sugerido: false,
              motivo: 'BAIXADO',
              ordem_politica: 1,
              avariado: false,
            },
          ],
        },
        partida_prevista: [
          {
            tipo: 'partida',
            lote_pai_id: 312,
            L_p: '210.00',
            C_p: '1000.00',
            L_n: '200.00',
            C_n: '250.00',
            C_u_previsto: '250.00',
            C_u_real: '240.00',
            consumo_confirmado: true,
            status: 'pendente',
            bobinas: [
              {
                chave: '312-refile',
                lote_pai_id: 312,
                tipo: 'refile',
                largura_mm: '10.00',
                comprimento_m: '1000.00',
                area_m2: '10.0000',
                qtde: '10.0000',
                status: 'pendente',
              },
              {
                chave: '312-sobra',
                lote_pai_id: 312,
                tipo: 'sobra',
                largura_mm: '200.00',
                comprimento_m: '750.00',
                area_m2: '150.0000',
                qtde: '150.0000',
                status: 'pendente',
              },
            ],
          },
        ],
      },
      {
        id: 55,
        componente: 'TINTA',
        origem_texto: 'Tinta',
        produto: {
          id: 1,
          codigo: 'MP-TIN-001',
          descricao_fiscal: 'Tinta',
          unidade_interna: 'KG',
          familia: 'MP',
          controla_lote: false,
        },
        qtde_requisitada: '1',
        qtde_consumida: '0',
        qtde_retorno: '0',
        qtde_perda: '0',
        unidade: 'KG',
        pendente: false,
        saida_movimento_id: 156,
        retorno_movimento_id: null,
      },
    ],
    iniciada_em: null,
    concluida_em: null,
    created_at: null,
    ...patch,
  };
}

function pedidoFecho01(): { pedido: Pedido; item: PedidoItem } {
  const item = {
    id: 49,
    ordem: 1,
    descricao: '100X50 · BOPP BRILHO · 3 modelos · Q 10000',
    necessidade: 'PRODUCAO',
    qtde_pedida: '10000',
    especificacao: {
      etiq_por_rolo: 1000,
      modelos_composicao: [
        { ordem: 1, nome: 'Maçã verde' },
        { ordem: 2, nome: 'Abacate' },
        { ordem: 3, nome: 'Limão' },
      ],
    },
  } as PedidoItem;
  const pedido = {
    id: 45,
    codigo: 'PED-2026-FECHO01',
    itens: [item],
  } as Pedido;
  return { pedido, item };
}

describe('conferência da Ficha da OP', () => {
  it('impressão lê o plano do volume e ignora C_u_real', () => {
    const linhas = linhasConferenciaImpressaoChao(opFecho01());
    assert.equal(linhas.length, 1);
    const ln = linhas[0]!;
    assert.equal(ln.volume, 'VOL-FECHO-FLM003');
    assert.equal(ln.saiu, '1.000 m');
    assert.equal(ln.consumoPrev, '250 m');
    assert.equal(ln.voltaPrev, 'Refile 10 mm × 1.000 m · Sobra 200 mm × 750 m');
    assert.equal(ln.consumoPrevM, 250);
    const totais = totaisConferenciaImpressaoChao(linhas);
    assert.equal(totais.saiu, '1.000 m');
    assert.equal(totais.consumoPrev, '250 m');
  });

  it('antes da saída não inventa consumo nem volta', () => {
    const op = opFecho01();
    const papel = op.materiais![0]!;
    papel.pendente = true;
    papel.qtde_requisitada = '0';
    papel.saida_movimento_id = null;
    papel.partida_prevista = [];
    papel.retirada = {
      ...papel.retirada!,
      volumes_baixados: [],
      volumes: [
        {
          ...papel.retirada!.volumes_baixados![0]!,
          sugerido: true,
          motivo: 'FEFO',
        },
      ],
    };
    const ln = linhasConferenciaImpressaoChao(op)[0]!;
    assert.equal(ln.saiu, '1.000 m');
    assert.equal(ln.consumoPrev, '—');
    assert.equal(ln.voltaPrev, '—');
    assert.equal(ln.situacao, 'levar');
  });

  it('volume em perda não pede consumo de produção', () => {
    const op = opFecho01();
    op.materiais![0]!.retirada!.volumes_baixados![0]!.avariado = true;
    const ln = linhasConferenciaImpressaoChao(op)[0]!;
    assert.equal(ln.situacao, 'perda');
    assert.equal(ln.saiu, 'PERDA');
    assert.equal(ln.consumoPrev, '—');
    assert.equal(ln.voltaPrev, '—');
  });

  it('rebobinação usa fecho_modelos e rolos físicos', () => {
    const { pedido, item } = pedidoFecho01();
    const linhas = linhasConferenciaRebobChao(opFecho01(), pedido, item);
    assert.deepEqual(
      linhas.map((ln) => [ln.modelo, ln.etiqPrev, ln.etiqPorRoloPrev, ln.rolosPrev, ln.rolosPrevHint]),
      [
        ['Maçã verde', '5.000', '1.000', '5', ''],
        ['Abacate', '3.000', '1.000', '3', ''],
        ['Limão', '2.000', '1.000', '2', ''],
      ],
    );
    const totais = totaisConferenciaRebobChao(linhas);
    assert.equal(totais.etiqPrev, '10.000');
    assert.equal(totais.rolosPrev, '10');
  });

  it('resto de etiq/rolo aparece no previsto de rolos', () => {
    const { pedido, item } = pedidoFecho01();
    const op = opFecho01({
      fecho_modelos: [{ ordem: 1, nome: 'Único', qtde_planejada: '2500' }],
    });
    const ln = linhasConferenciaRebobChao(op, pedido, item)[0]!;
    assert.equal(ln.rolosPrev, '3');
    assert.equal(ln.rolosPrevHint, '2×1.000 + 1×500');
  });

  it('volta prevista sem plano fica em branco de dado', () => {
    assert.equal(textoVoltaPrevistaChao(null), '—');
  });
});
