import { useEffect, useMemo, useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import { DocumentoFiscalFichaSheet } from '../components/DocumentoFiscalFichaSheet';
import { IconDownload, IconPrint } from '../components/NavIcons';
import { api, type DocumentoFiscalSaida, type Faturamento } from '../lib/api';
import { useAuth } from '../lib/auth';
import {
  apiPathXmlNfe,
  hrefFaturamento,
  hrefFaturamentos,
  nomeArquivoXmlNfe,
} from '../lib/cobrancaUi';
import { nfeXmlDisponivel } from '../lib/fiscalUi';
import { voltarDaFicha } from '../lib/fichaNav';
import { brandDocumentTitle } from '../lib/brand';

function toolbarHintFiscal(doc: DocumentoFiscalSaida | undefined): string {
  if (doc?.tipo === 'NFSE') {
    if (doc.status === 'CANCELADO' || doc.previa?.cancelada || doc.previa?.danfse?.cancelada) {
      return 'DANFSe · NFS-e cancelada · A4';
    }
    if (doc.previa?.danfse?.layout_oficial) {
      return 'DANFSe · A4 · Imprimir ou salvar como PDF';
    }
    return 'DANFSe · A4 · sem valor fiscal neste ambiente';
  }
  return 'DANFE · A4 · Imprimir ou salvar como PDF';
}

export function DocumentoFiscalFichaPage() {
  const { id, docId } = useParams<{ id: string; docId: string }>();
  const navigate = useNavigate();
  const { user, empresas, empresaId } = useAuth();
  const [fat, setFat] = useState<Faturamento | null>(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(true);
  const [baixandoXml, setBaixandoXml] = useState(false);
  const emitidoEm = useMemo(() => new Date(), []);

  const empresaNome = useMemo(() => {
    const emp = empresas.find((e) => e.id === empresaId);
    return emp?.razao_social ?? emp?.nome_fantasia ?? 'RLP Etiquetas';
  }, [empresas, empresaId]);

  const doc: DocumentoFiscalSaida | undefined = useMemo(() => {
    if (!fat || !docId) return undefined;
    return (fat.documentos_fiscais ?? []).find((d) => String(d.id) === String(docId));
  }, [fat, docId]);

  useEffect(() => {
    if (!id) {
      setError('Faturamento inválido para ficha.');
      setLoading(false);
      return;
    }
    let cancelled = false;
    void (async () => {
      try {
        const res = await api.get<{ data: Faturamento }>(`/faturamentos/${id}`);
        if (cancelled) return;
        setFat(res.data);
      } catch {
        if (cancelled) return;
        setError('Faturamento não encontrado.');
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [id]);

  useEffect(() => {
    document.body.classList.add('ficha-print-mode');
    return () => {
      document.body.classList.remove('ficha-print-mode');
    };
  }, []);

  useEffect(() => {
    if (!fat || !doc) return;
    const tipo = doc.tipo === 'NFSE' ? 'NFS-e' : 'NF-e';
    const cancelada =
      doc.status === 'CANCELADO' || doc.previa?.cancelada === true || doc.previa?.danfse?.cancelada === true;
    document.title = `${cancelada ? 'Cancelada' : 'Prévia'} ${tipo} ${doc.codigo} · ${fat.codigo}`;
    return () => {
      document.title = brandDocumentTitle();
    };
  }, [fat, doc]);

  const voltarPath = id ? hrefFaturamento(id) : hrefFaturamentos();
  const podeXml = Boolean(fat && doc && nfeXmlDisponivel(doc));

  const baixarXml = async () => {
    if (!fat || !doc || !podeXml || baixandoXml) return;
    setBaixandoXml(true);
    setError('');
    try {
      await api.download(apiPathXmlNfe(fat.id, doc.id), nomeArquivoXmlNfe(doc));
    } catch (e) {
      setError(e instanceof Error ? e.message : 'Não foi possível baixar o XML.');
    } finally {
      setBaixandoXml(false);
    }
  };

  return (
    <div className="ficha-page">
      <div className="ficha-toolbar no-print">
        <div className="ficha-toolbar-left">
          <button
            type="button"
            className="btn btn-secondary"
            onClick={() => voltarDaFicha(navigate, voltarPath)}
          >
            Voltar ao faturamento
          </button>
          <span className="ficha-toolbar-hint">{toolbarHintFiscal(doc)}</span>
        </div>
        <div className="ficha-toolbar-actions">
          {podeXml ? (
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
            disabled={!doc}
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
      {!loading && !error && fat && !doc ? (
        <div className="alert alert-error ficha-error">
          Documento fiscal não encontrado neste faturamento.
        </div>
      ) : null}

      {fat && doc && !loading ? (
        <DocumentoFiscalFichaSheet
          fat={fat}
          doc={doc}
          empresaNome={empresaNome}
          emitidoPor={user?.name ?? user?.email ?? 'usuário'}
          emitidoEm={emitidoEm}
        />
      ) : null}
    </div>
  );
}
