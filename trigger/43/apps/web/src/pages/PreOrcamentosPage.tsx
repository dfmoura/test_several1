import { useEffect, useState } from 'react';
import { Link } from 'react-router-dom';
import { PageHeader } from '../components/PageHeader';
import { WhatsAppAtendimentoPainel } from '../components/WhatsAppAtendimentoPainel';
import { api, ApiError } from '../lib/api';
import { formatDateTime } from '../lib/format';

export type PreOrcamentoModelo = {
  ordem: number;
  nome: string;
  quantidade: number | null;
  quantidade_unidade: 'etiquetas' | 'rolos' | null;
  quantidade_rotulo: string | null;
  quantidade_etiquetas: number | null;
  tem_arte: boolean;
  arte_nome: string | null;
  arte_link: string | null;
  arte_pendente: string | null;
};

export type PreOrcamentoItem = {
  ordem: number;
  uso_etiqueta: string | null;
  tamanho_texto: string | null;
  largura_mm: number | null;
  altura_mm: number | null;
  material: 'plastico' | 'papel' | null;
  cores: number | null;
  acabamento: boolean | null;
  acabamento_texto: string | null;
  quantidade_rotulo: string | null;
  quantidade_etiquetas: number | null;
  modelos: PreOrcamentoModelo[];
};

export type PreOrcamento = {
  id: number;
  codigo: string;
  status: string;
  whatsapp: string;
  contato_nome: string | null;
  uso_etiqueta: string | null;
  tamanho_texto: string | null;
  quantidade: number | null;
  quantidade_unidade: 'etiquetas' | 'rolos' | null;
  quantidade_texto: string | null;
  quantidade_rotulo: string | null;
  quantidade_etiquetas: number | null;
  material: 'plastico' | 'papel' | null;
  cores: number | null;
  acabamento: boolean | null;
  acabamento_texto: string | null;
  itens: PreOrcamentoItem[] | null;
  quantidade_rolos: number | null;
  etiq_por_rolo: number;
  tem_arte: boolean;
  arte_link: string | null;
  arte_nome: string | null;
  texto_original: string | null;
  pendencias: string[] | null;
  conversa_snapshot: { papel?: string; texto?: string }[] | null;
  cadastro_snapshot: Record<string, unknown> | null;
  parceiro: { id: number; codigo: string; nome: string; is_prospect: boolean } | null;
  orcamento: { id: number; codigo: string; status: string } | null;
  created_at: string | null;
};

export const PRE_ORCAMENTO_STATUS: Record<string, string> = {
  ABERTO: 'Aberto',
  EM_ATENDIMENTO: 'Em atendimento',
  CONVERTIDO: 'Convertido',
  CANCELADO: 'Cancelado',
};

export function PreOrcamentosPage() {
  const [lista, setLista] = useState<PreOrcamento[]>([]);
  const [status, setStatus] = useState('');
  const [loading, setLoading] = useState(true);
  const [erro, setErro] = useState<string | null>(null);

  useEffect(() => {
    let cancelled = false;
    setLoading(true);
    const qs = status ? `?status=${encodeURIComponent(status)}` : '';
    api
      .get<{ data: PreOrcamento[] }>(`/pre-orcamentos${qs}`)
      .then((res) => {
        if (!cancelled) setLista(res.data);
      })
      .catch((e) => {
        if (!cancelled) setErro(e instanceof ApiError ? e.message : 'Falha ao carregar');
      })
      .finally(() => {
        if (!cancelled) setLoading(false);
      });
    return () => {
      cancelled = true;
    };
  }, [status]);

  return (
    <div>
      <PageHeader
        variant="list"
        title="Pré-orçamentos"
        description="Pedidos que chegaram pelo WhatsApp. Sem preço: o orçamento nasce depois, no fluxo atual."
      />
      <div className="card">
        <div className="card-body">
          <label htmlFor="pre-status">Situação</label>
          <select id="pre-status" value={status} onChange={(e) => setStatus(e.target.value)}>
            <option value="">Todas</option>
            <option value="ABERTO">{PRE_ORCAMENTO_STATUS.ABERTO}</option>
            <option value="EM_ATENDIMENTO">{PRE_ORCAMENTO_STATUS.EM_ATENDIMENTO}</option>
            <option value="CONVERTIDO">{PRE_ORCAMENTO_STATUS.CONVERTIDO}</option>
            <option value="CANCELADO">{PRE_ORCAMENTO_STATUS.CANCELADO}</option>
          </select>
        </div>
        <div className="card-body" style={{ padding: 0 }}>
          {loading ? (
            <p className="loading" style={{ padding: '1.5rem' }}>
              Carregando…
            </p>
          ) : erro ? (
            <p className="form-error" style={{ padding: '1.5rem' }}>
              {erro}
            </p>
          ) : lista.length === 0 ? (
            <div className="empty-state">
              <p>Nenhum pré-orçamento nesta empresa.</p>
            </div>
          ) : (
            <div className="table-wrap">
              <table className="data-table">
                <thead>
                  <tr>
                    <th>Código</th>
                    <th>Cliente</th>
                    <th>Pedido</th>
                    <th>Situação</th>
                    <th>Chegou</th>
                  </tr>
                </thead>
                <tbody>
                  {lista.map((item) => (
                    <tr key={item.id}>
                      <td>
                        <Link to={`/pre-orcamentos/${item.id}`}>{item.codigo}</Link>
                      </td>
                      <td>{item.parceiro?.nome || item.contato_nome || item.whatsapp}</td>
                      <td>
                        {[
                          (item.itens?.length ?? 0) > 1 ? `${item.itens?.length} etiquetas` : item.tamanho_texto,
                          item.quantidade_rotulo,
                          item.material === 'plastico' ? 'plástico' : item.material === 'papel' ? 'papel' : null,
                        ]
                          .filter(Boolean)
                          .join(' · ') || '—'}
                      </td>
                      <td>{PRE_ORCAMENTO_STATUS[item.status] ?? item.status}</td>
                      <td>{item.created_at ? formatDateTime(item.created_at) : '—'}</td>
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          )}
        </div>
      </div>
      <WhatsAppAtendimentoPainel />
    </div>
  );
}
