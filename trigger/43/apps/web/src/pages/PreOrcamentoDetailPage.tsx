import { useEffect, useState } from 'react';
import { Link, useNavigate, useParams } from 'react-router-dom';
import { PageHeader } from '../components/PageHeader';
import { api, ApiError } from '../lib/api';
import { useAuth } from '../lib/auth';
import { formatCnpjCpf, formatPhone } from '../lib/format';
import { PRE_ORCAMENTO_STATUS, type PreOrcamento } from './PreOrcamentosPage';

type OrcamentoOpcao = { id: number; codigo: string; status: string };

const PENDENCIA: Record<string, string> = {
  faca: 'faca',
  papel: 'papel',
  cores: 'cores',
  acabamento: 'acabamento',
  tubete: 'tubete',
  maquina: 'máquina',
  colunas: 'colunas',
  saida_etiqueta: 'saída da etiqueta',
};

export function PreOrcamentoDetailPage() {
  const { id } = useParams();
  const navigate = useNavigate();
  const { hasPermission } = useAuth();
  const canWrite = hasPermission('orcamento.escrever');
  const [item, setItem] = useState<PreOrcamento | null>(null);
  const [erro, setErro] = useState<string | null>(null);
  const [orcamentos, setOrcamentos] = useState<OrcamentoOpcao[]>([]);
  const [orcamentoId, setOrcamentoId] = useState('');
  const [pending, setPending] = useState(false);

  const carregar = () => {
    if (!id) return;
    api
      .get<{ data: PreOrcamento }>(`/pre-orcamentos/${id}`)
      .then((res) => setItem(res.data))
      .catch((e) => setErro(e instanceof ApiError ? e.message : 'Falha ao carregar'));
  };

  useEffect(() => {
    carregar();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [id]);

  const agir = async (acao: 'assumir' | 'encerrar' | 'cancelar') => {
    if (!id || !canWrite) return;
    setPending(true);
    setErro(null);
    try {
      const res = await api.post<{ data: PreOrcamento }>(`/pre-orcamentos/${id}/${acao}`, {});
      setItem(res.data);
    } catch (e) {
      setErro(e instanceof ApiError ? e.message : 'Não foi possível atualizar');
    } finally {
      setPending(false);
    }
  };

  useEffect(() => {
    if (!item?.parceiro?.id || item.status === 'CONVERTIDO' || item.status === 'CANCELADO') {
      setOrcamentos([]);
      return;
    }
    api
      .get<{ data: OrcamentoOpcao[] }>(`/orcamentos?parceiro_id=${item.parceiro.id}`)
      .then((res) => setOrcamentos(res.data.filter((orc) => orc.status !== 'CANCELADO')))
      .catch(() => setOrcamentos([]));
  }, [item?.parceiro?.id, item?.status]);

  const vincular = async () => {
    if (!id || !orcamentoId) return;
    setPending(true);
    setErro(null);
    try {
      const res = await api.post<{ data: PreOrcamento }>(`/pre-orcamentos/${id}/vincular`, {
        orcamento_id: Number(orcamentoId),
      });
      setItem(res.data);
    } catch (e) {
      setErro(e instanceof ApiError ? e.message : 'Não foi possível vincular');
    } finally {
      setPending(false);
    }
  };

  if (!item && !erro) return <p className="loading">Carregando…</p>;
  if (!item) return <p className="form-error">{erro}</p>;

  const novoOrcamento = `/orcamentos/novo?pre_orcamento_id=${item.id}`;
  const cadastro = item.cadastro_snapshot ?? {};
  const textoCadastro = (campo: string) => {
    const valor = cadastro[campo];
    return typeof valor === 'string' ? valor : '';
  };

  return (
    <div>
      <PageHeader
        title={item.codigo}
        description="Pré-orçamento do WhatsApp. Complete a especificação de fábrica no orçamento."
        actions={
          <Link to="/pre-orcamentos" className="btn btn-secondary">
            Voltar
          </Link>
        }
      />
      {erro ? <p className="form-error">{erro}</p> : null}
      <div className="card">
        <div className="card-body">
          <p>
            <strong>Situação:</strong> {PRE_ORCAMENTO_STATUS[item.status] ?? item.status}
          </p>
          <p>
            <strong>Cliente:</strong>{' '}
            {item.parceiro ? (
              <Link to={`/parceiros/${item.parceiro.id}`}>
                {item.parceiro.codigo} — {item.parceiro.nome}
              </Link>
            ) : (
              <>
                {item.contato_nome || 'Sem cadastro'}
                {item.parceiro === null ? ' · cadastro a conferir' : ''}
              </>
            )}
          </p>
          <p>
            <strong>WhatsApp:</strong> {formatPhone(item.whatsapp)}
          </p>
          {(item.itens && item.itens.length > 0
            ? item.itens
            : [
                {
                  ordem: 1,
                  uso_etiqueta: item.uso_etiqueta,
                  tamanho_texto: item.tamanho_texto,
                  largura_mm: null,
                  altura_mm: null,
                  material: item.material,
                  cores: item.cores,
                  acabamento: item.acabamento,
                  acabamento_texto: item.acabamento_texto,
                  quantidade_rotulo: item.quantidade_rotulo,
                  quantidade_etiquetas: item.quantidade_etiquetas,
                  modelos: [],
                },
              ]
          ).map((etiqueta) => (
            <div key={etiqueta.ordem} style={{ marginBottom: '1rem' }}>
              <p>
                <strong>Etiqueta {etiqueta.ordem}:</strong> {etiqueta.uso_etiqueta || '—'}
              </p>
              <p>
                <strong>Tamanho informado:</strong> {etiqueta.tamanho_texto || '—'}
              </p>
              <p>
                <strong>Material:</strong>{' '}
                {etiqueta.material === 'plastico' ? 'Plástico' : etiqueta.material === 'papel' ? 'Papel' : 'A confirmar'}
              </p>
              <p>
                <strong>Cores:</strong> {etiqueta.cores ?? 'A confirmar'}
              </p>
              <p>
                <strong>Acabamento:</strong>{' '}
                {etiqueta.acabamento === null || etiqueta.acabamento === undefined
                  ? 'A confirmar'
                  : etiqueta.acabamento
                    ? etiqueta.acabamento_texto || 'Sim'
                    : 'Não'}
              </p>
              <p>
                <strong>Quantidade:</strong> {etiqueta.quantidade_rotulo || '—'}
              </p>
              {(etiqueta.modelos || []).map((modelo, indice) => (
                <p key={modelo.ordem}>
                  <strong>{modelo.nome || `Arte ${modelo.ordem}`}:</strong> {modelo.quantidade_rotulo || '—'}
                  {' · '}
                  {modelo.tem_arte ? (
                    <button
                      type="button"
                      className="btn btn-secondary"
                      onClick={() => {
                        api
                          .fetchBlobUrl(
                            `/pre-orcamentos/${item.id}/arte?item=${etiqueta.ordem - 1}&modelo=${indice}`,
                          )
                          .then((url) => window.open(url, '_blank', 'noopener'))
                          .catch(() => setErro('Não foi possível abrir a arte'));
                      }}
                    >
                      {modelo.arte_nome || 'Abrir arte'}
                    </button>
                  ) : (
                    modelo.arte_link || modelo.arte_pendente || '—'
                  )}
                </p>
              ))}
            </div>
          ))}
          {item.orcamento ? (
            <p>
              <strong>Orçamento:</strong>{' '}
              <Link to={`/orcamentos/${item.orcamento.id}`}>{item.orcamento.codigo}</Link>
            </p>
          ) : null}
          {Object.keys(cadastro).length > 0 ? (
            <p>
              <strong>Dados informados:</strong>{' '}
              {[
                textoCadastro('nome'),
                textoCadastro('cnpj_cpf') ? formatCnpjCpf(textoCadastro('cnpj_cpf')) : '',
                textoCadastro('contato_nome'),
                textoCadastro('email'),
                [textoCadastro('logradouro'), textoCadastro('numero'), textoCadastro('complemento')]
                  .filter(Boolean)
                  .join(', '),
                [textoCadastro('bairro'), textoCadastro('municipio'), textoCadastro('uf')].filter(Boolean).join(' · '),
                textoCadastro('cep'),
              ]
                .filter((v) => v !== '')
                .join(' · ')}
            </p>
          ) : null}
          <p>
            <strong>Ainda falta no orçamento:</strong>{' '}
            {(item.pendencias || []).map((p) => PENDENCIA[p] ?? p).join(', ') || '—'}
          </p>
        </div>
      </div>

      {item.conversa_snapshot && item.conversa_snapshot.length > 0 ? (
        <div className="card">
          <div className="card-body">
            <h2>Conversa</h2>
            {item.conversa_snapshot.map((msg, idx) => (
              <p key={idx}>
                <strong>{msg.papel === 'cliente' ? 'Cliente' : msg.papel === 'equipe' ? 'Equipe' : 'Atendimento'}:</strong>{' '}
                <span style={{ whiteSpace: 'pre-line' }}>{msg.texto}</span>
              </p>
            ))}
          </div>
        </div>
      ) : null}

      {canWrite && item.status !== 'CONVERTIDO' && item.status !== 'CANCELADO' ? (
        <div className="card">
          <div className="card-body" style={{ display: 'flex', gap: '0.75rem', flexWrap: 'wrap' }}>
            <button
              type="button"
              className="btn btn-primary"
              disabled={pending || !item.parceiro}
              onClick={() => navigate(novoOrcamento)}
            >
              Montar orçamento
            </button>
            {item.status !== 'EM_ATENDIMENTO' ? (
              <button type="button" className="btn btn-secondary" disabled={pending} onClick={() => agir('assumir')}>
                Assumir conversa
              </button>
            ) : (
              <button type="button" className="btn btn-secondary" disabled={pending} onClick={() => agir('encerrar')}>
                Devolver ao atendimento automático
              </button>
            )}
            <button
              type="button"
              className="btn btn-secondary"
              disabled={pending}
              onClick={() => {
                if (window.confirm('Cancelar este pré-orçamento?')) void agir('cancelar');
              }}
            >
              Cancelar
            </button>
          </div>
          {!item.parceiro ? (
            <div className="card-body">
              <p>Confira o cadastro do cliente em Parceiros antes de montar o orçamento.</p>
            </div>
          ) : orcamentos.length > 0 ? (
            <div className="card-body">
              <label htmlFor="vincular-orc">Vincular um orçamento já gravado deste cliente</label>
              <div style={{ display: 'flex', gap: '0.5rem', flexWrap: 'wrap' }}>
                <select id="vincular-orc" value={orcamentoId} onChange={(e) => setOrcamentoId(e.target.value)}>
                  <option value="">Selecione o orçamento</option>
                  {orcamentos.map((orc) => (
                    <option key={orc.id} value={orc.id}>
                      {orc.codigo}
                    </option>
                  ))}
                </select>
                <button type="button" className="btn btn-secondary" disabled={pending || !orcamentoId} onClick={vincular}>
                  Vincular
                </button>
              </div>
            </div>
          ) : null}
        </div>
      ) : null}
    </div>
  );
}
