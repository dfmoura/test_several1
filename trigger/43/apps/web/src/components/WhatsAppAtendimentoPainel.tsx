import { useEffect, useState } from 'react';
import { api, ApiError } from '../lib/api';
import { useAuth } from '../lib/auth';
import { formatDateTime } from '../lib/format';

type Conversa = {
  id: number;
  whatsapp: string;
  nome: string | null;
  passo: string;
  pausada: boolean;
  pausa_motivo: string | null;
  pausado_ate: string | null;
  ultima_mensagem_em: string | null;
};

type Painel = {
  modo: 'desligado' | 'teste' | 'ativo';
  conexao: string | null;
  pode_conectar: boolean;
  conversas: Conversa[];
};

const MOTIVO: Record<string, string> = {
  equipe: 'Equipe respondeu',
  comercial: 'Assumida pelo comercial',
  cliente_pediu: 'Cliente pediu atendimento',
  contato_interno: 'Contato interno ou fornecedor',
  pos_pedido: 'Mensagem após o pedido',
  limite: 'Limite de mensagens',
  erro: 'Falha no atendimento',
};

export function WhatsAppAtendimentoPainel() {
  const { hasPermission } = useAuth();
  const canWrite = hasPermission('orcamento.escrever');
  const [painel, setPainel] = useState<Painel | null>(null);
  const [qrcode, setQrcode] = useState<string | null>(null);
  const [erro, setErro] = useState<string | null>(null);
  const [pending, setPending] = useState(false);

  const carregar = () =>
    api
      .get<{ data: Painel }>('/whatsapp-atendimento')
      .then((res) => {
        setPainel(res.data);
        if (res.data.conexao === 'open') setQrcode(null);
      })
      .catch(() => setPainel(null));

  useEffect(() => {
    carregar();
  }, []);

  if (!painel || painel.modo === 'desligado') return null;

  const executar = async (acao: () => Promise<unknown>) => {
    setPending(true);
    setErro(null);
    try {
      await acao();
      await carregar();
    } catch (e) {
      setErro(e instanceof ApiError ? e.message : 'Não foi possível concluir');
    } finally {
      setPending(false);
    }
  };

  const conectar = () =>
    executar(async () => {
      const res = await api.post<{ data: { conexao: string | null; qrcode: string | null } }>(
        '/whatsapp-atendimento/conectar',
        {},
      );
      setQrcode(res.data.qrcode);
    });

  const conectado = painel.conexao === 'open';

  return (
    <div className="card" style={{ marginTop: '1rem' }}>
      <div className="card-body">
        <h2>Atendimento no WhatsApp</h2>
        <p>
          {painel.modo === 'teste' ? 'Em teste, só para os números liberados.' : 'Ativo.'}{' '}
          {conectado ? 'WhatsApp conectado.' : 'WhatsApp desconectado.'}
        </p>
        {erro ? <p className="form-error">{erro}</p> : null}
        <div style={{ display: 'flex', gap: '0.5rem', flexWrap: 'wrap' }}>
          <button type="button" className="btn btn-secondary" disabled={pending} onClick={() => executar(async () => {})}>
            Atualizar
          </button>
          {painel.pode_conectar && !conectado ? (
            <button type="button" className="btn btn-primary" disabled={pending} onClick={conectar}>
              Conectar WhatsApp
            </button>
          ) : null}
        </div>
        {qrcode ? (
          <div style={{ marginTop: '1rem' }}>
            <img src={qrcode} alt="QR Code para conectar o WhatsApp" width={240} height={240} />
            <p>No celular, abra WhatsApp, Aparelhos conectados e leia o código. Depois clique em Atualizar.</p>
          </div>
        ) : null}
      </div>
      {painel.conversas.length > 0 ? (
        <div className="table-wrap">
          <table className="data-table">
            <thead>
              <tr>
                <th>Contato</th>
                <th>Situação</th>
                <th>Última mensagem</th>
                {canWrite ? <th /> : null}
              </tr>
            </thead>
            <tbody>
              {painel.conversas.map((c) => (
                <tr key={c.id}>
                  <td>
                    {c.nome || c.whatsapp}
                    {c.nome ? <div className="muted">{c.whatsapp}</div> : null}
                  </td>
                  <td>
                    {c.pausada
                      ? `Com a equipe: ${MOTIVO[c.pausa_motivo ?? ''] ?? 'pausado'}`
                      : c.passo === 'concluido'
                        ? 'Pré-orçamento registrado'
                        : 'Atendimento automático'}
                  </td>
                  <td>{c.ultima_mensagem_em ? formatDateTime(c.ultima_mensagem_em) : '—'}</td>
                  {canWrite ? (
                    <td>
                      <button
                        type="button"
                        className="btn btn-secondary"
                        disabled={pending}
                        onClick={() =>
                          executar(() =>
                            api.post(`/whatsapp-atendimento/conversas/${c.id}/${c.pausada ? 'retomar' : 'pausar'}`, {}),
                          )
                        }
                      >
                        {c.pausada ? 'Devolver ao automático' : 'Assumir'}
                      </button>
                    </td>
                  ) : null}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      ) : null}
    </div>
  );
}
