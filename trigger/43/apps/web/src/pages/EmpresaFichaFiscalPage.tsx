import { useEffect, useMemo, useState } from 'react';
import { useNavigate, useParams } from 'react-router-dom';
import {
  EmpresaFichaFiscalSheet,
  type FichaFiscalSnapshot,
} from '../components/EmpresaFichaFiscalSheet';
import { api } from '../lib/api';
import { useAuth } from '../lib/auth';
import { voltarDaFicha } from '../lib/fichaNav';
import { brandDocumentTitle } from '../lib/brand';

export function EmpresaFichaFiscalPage() {
  const { id } = useParams<{ id: string }>();
  const navigate = useNavigate();
  const { user } = useAuth();
  const [ficha, setFicha] = useState<FichaFiscalSnapshot | null>(null);
  const [error, setError] = useState('');
  const [loading, setLoading] = useState(true);
  const emitidoEm = useMemo(() => new Date(), []);
  const empresaId = Number(id);

  useEffect(() => {
    if (!id || !Number.isFinite(empresaId) || empresaId <= 0) {
      setError('Empresa inválida para ficha fiscal.');
      setLoading(false);
      return;
    }
    let cancelled = false;
    void (async () => {
      try {
        const res = await api.get<{ data: FichaFiscalSnapshot }>(
          '/perfis-fiscais/ficha',
          empresaId,
        );
        if (cancelled) return;
        if (res.data.emitente.id !== empresaId) {
          setError('A ficha fiscal não corresponde à empresa pedida.');
          setFicha(null);
          return;
        }
        setFicha(res.data);
      } catch {
        if (cancelled) return;
        setError('Não foi possível carregar a ficha fiscal desta empresa.');
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [id, empresaId]);

  useEffect(() => {
    document.body.classList.add('ficha-print-mode');
    return () => {
      document.body.classList.remove('ficha-print-mode');
    };
  }, []);

  useEffect(() => {
    if (!ficha) return;
    document.title = `Setup fiscal ${ficha.emitente.codigo} · ${ficha.emitente.razao_social}`;
    return () => {
      document.title = brandDocumentTitle();
    };
  }, [ficha]);

  return (
    <div className="ficha-page">
      <div className="ficha-toolbar no-print">
        <div className="ficha-toolbar-left">
          <button
            type="button"
            className="btn btn-secondary"
            onClick={() =>
              voltarDaFicha(
                navigate,
                ficha
                  ? `/empresas?tab=perfil-fiscal&emp=${ficha.emitente.id}`
                  : '/empresas?tab=perfil-fiscal',
              )
            }
          >
            Voltar ao cadastro
          </button>
          <span className="ficha-toolbar-hint">
            Retrato A4 · use Imprimir ou Salvar como PDF no navegador
          </span>
        </div>
        <button
          type="button"
          className="btn btn-primary"
          disabled={!ficha}
          onClick={() => window.print()}
        >
          Imprimir ficha
        </button>
      </div>

      {loading && <div className="loading ficha-loading">Carregando ficha fiscal…</div>}
      {error && !loading && <div className="alert alert-error ficha-error">{error}</div>}

      {ficha && !loading && (
        <EmpresaFichaFiscalSheet
          ficha={ficha}
          emitidoPor={user?.name ?? user?.email ?? 'usuário'}
          emitidoEm={emitidoEm}
        />
      )}
    </div>
  );
}
