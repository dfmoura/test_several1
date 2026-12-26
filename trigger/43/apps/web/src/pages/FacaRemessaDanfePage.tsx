import { useEffect, useMemo, useState } from 'react';
import { useNavigate, useParams, useSearchParams } from 'react-router-dom';
import { DocumentoFiscalFichaSheet } from '../components/DocumentoFiscalFichaSheet';
import { IconDownload, IconPrint } from '../components/NavIcons';
import { ApiError, api, type DocumentoFiscalSaida } from '../lib/api';
import { useAuth } from '../lib/auth';
import { voltarDaFicha } from '../lib/fichaNav';
import { brandDocumentTitle } from '../lib/brand';

type DanfeRemessa = {
  amolacao_id: number;
  codigo: string;
  xml_disponivel: boolean;
  previa?: boolean;
  documento: DocumentoFiscalSaida;
};

function mensagemApi(e: unknown, fallback: string): string {
  if (e instanceof ApiError && e.details) {
    const detalhes = Object.values(e.details).flat().filter(Boolean);
    if (detalhes.length) return detalhes.join(' ');
  }
  return e instanceof Error ? e.message : fallback;
}

export function FacaRemessaDanfePage() {
  const { id } = useParams<{ id: string }>();
  const [params] = useSearchParams();
  const navigate = useNavigate();
  const { user, empresas, empresaId } = useAuth();
  const [danfe, setDanfe] = useState<DanfeRemessa | null>(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(true);
  const [baixandoXml, setBaixandoXml] = useState(false);
  const emitidoEm = useMemo(() => new Date(), []);
  const ehPrevia = params.get('previa') === '1';

  const empresaNome = useMemo(() => {
    const emp = empresas.find((e) => e.id === empresaId);
    return emp?.razao_social ?? emp?.nome_fantasia ?? 'RLP Etiquetas';
  }, [empresas, empresaId]);

  useEffect(() => {
    if (!id) {
      setError('Envio de amolação inválido para o DANFE.');
      setLoading(false);
      return;
    }
    let cancelled = false;
    void (async () => {
      try {
        const ncm = params.get('ncm') ?? '';
        const valor = params.get('valor') ?? '';
        const qs = new URLSearchParams();
        if (ncm) qs.set('ncm', ncm);
        if (valor) qs.set('valor', valor);
        const path = ehPrevia
          ? `/facas/amolacoes/${id}/remessa/previa-danfe${qs.toString() ? `?${qs}` : ''}`
          : `/facas/amolacoes/${id}/remessa/danfe`;
        const res = await api.get<{ data: DanfeRemessa }>(path);
        if (cancelled) return;
        setDanfe(res.data);
      } catch (e) {
        if (cancelled) return;
        setError(mensagemApi(e, ehPrevia ? 'Prévia do DANFE indisponível.' : 'DANFE da remessa indisponível.'));
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [id, ehPrevia, params]);

  useEffect(() => {
    document.body.classList.add('ficha-print-mode');
    return () => {
      document.body.classList.remove('ficha-print-mode');
    };
  }, []);

  useEffect(() => {
    if (!danfe) return;
    const cancelada = danfe.documento.status === 'CANCELADO' || danfe.documento.previa?.cancelada === true;
    const titulo = danfe.previa || ehPrevia
      ? `Prévia DANFE remessa ${danfe.codigo}`
      : `${cancelada ? 'Cancelada' : 'DANFE'} remessa ${danfe.codigo}`;
    document.title = titulo;
    return () => {
      document.title = brandDocumentTitle();
    };
  }, [danfe, ehPrevia]);

  const baixarXml = async () => {
    if (!danfe || baixandoXml || !danfe.xml_disponivel) return;
    setBaixandoXml(true);
    setError('');
    try {
      const chave = danfe.documento.chave || danfe.codigo;
      await api.download(`/facas/amolacoes/${danfe.amolacao_id}/remessa/xml`, `NFe-${chave}.xml`);
    } catch (e) {
      setError(mensagemApi(e, 'Não foi possível baixar o XML.'));
    } finally {
      setBaixandoXml(false);
    }
  };

  const hint = ehPrevia || danfe?.previa
    ? 'Prévia DANFE · remessa de conserto · sem valor fiscal'
    : danfe?.documento.status === 'CANCELADO' || danfe?.documento.previa?.cancelada
      ? 'DANFE · NF-e cancelada · A4'
      : 'DANFE · remessa de conserto · A4 · Imprimir ou salvar como PDF';

  return (
    <div className="ficha-page">
      <div className="ficha-toolbar no-print">
        <div className="ficha-toolbar-left">
          <button
            type="button"
            className="btn btn-secondary"
            onClick={() => voltarDaFicha(navigate, '/mapa-facas?amolacao=1')}
          >
            Voltar ao mapa
          </button>
          <span className="ficha-toolbar-hint">{hint}</span>
        </div>
        <div className="ficha-toolbar-actions">
          {danfe?.xml_disponivel ? (
            <button
              type="button"
              className="btn btn-secondary"
              disabled={baixandoXml}
              onClick={() => void baixarXml()}
              title="Baixar XML oficial (nfeProc)"
            >
              <IconDownload />
              {baixandoXml ? 'Baixando…' : 'Baixar XML'}
            </button>
          ) : null}
          <button
            type="button"
            className="btn btn-primary"
            disabled={!danfe}
            onClick={() => window.print()}
            title="Imprimir ou salvar como PDF"
          >
            <IconPrint />
            Imprimir nota
          </button>
        </div>
      </div>

      {loading && <div className="loading ficha-loading">Carregando nota…</div>}
      {error && !loading && <div className="alert alert-error ficha-error">{error}</div>}

      {danfe && !loading ? (
        <DocumentoFiscalFichaSheet
          referencia={danfe.codigo}
          doc={danfe.documento}
          empresaNome={empresaNome}
          emitidoPor={user?.name ?? user?.email ?? 'usuário'}
          emitidoEm={emitidoEm}
        />
      ) : null}
    </div>
  );
}
