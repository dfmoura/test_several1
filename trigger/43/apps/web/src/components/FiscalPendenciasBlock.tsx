type Props = {
  pendencias?: string[];
  avisos?: string[];
  /** Quando false e há pendências, usa alerta de aviso. */
  apto?: boolean;
  titlePendencias?: string;
  titleAvisos?: string;
  /** Handoff para Empresas → Perfil fiscal (quando o perfil é a causa). */
  showPerfilFiscalHint?: boolean;
};

/** Pendências/avisos fiscais — mesmo padrão visual da ficha EMP. */
export function FiscalPendenciasBlock({
  pendencias = [],
  avisos = [],
  apto,
  titlePendencias = 'Pendências para emitir',
  titleAvisos = 'Avisos',
  showPerfilFiscalHint = true,
}: Props) {
  const temPend = pendencias.length > 0;
  const temAvisos = avisos.length > 0;
  if (!temPend && !temAvisos) return null;

  const alertaPendente = temPend && apto !== true;
  const mencionaPerfil = [...pendencias, ...avisos].some((t) =>
    /perfil fiscal|regime normal|VENDA_PA|VENDA_REV/i.test(t),
  );

  return (
    <div style={{ marginTop: '0.75rem' }}>
      {temPend ? (
        <div
          className={`alert ${alertaPendente ? 'alert-warning' : 'alert-success'} fiscal-pendencias`}
          style={{ marginBottom: temAvisos ? '0.5rem' : 0 }}
        >
          <strong>{titlePendencias}</strong>
          <ul style={{ margin: '0.35rem 0 0', paddingLeft: '1.1rem' }}>
            {pendencias.map((p) => (
              <li key={p}>{p}</li>
            ))}
          </ul>
          {showPerfilFiscalHint && mencionaPerfil ? (
            <p className="form-hint" style={{ margin: '0.5rem 0 0' }}>
              Ajuste em <strong>Empresas → Perfil fiscal</strong> (parecer do contador).
            </p>
          ) : null}
        </div>
      ) : null}
      {temAvisos ? (
        <div className="alert alert-warning fiscal-pendencias" style={{ marginBottom: 0 }}>
          <strong>{titleAvisos}</strong>
          <ul style={{ margin: '0.35rem 0 0', paddingLeft: '1.1rem' }}>
            {avisos.map((a) => (
              <li key={a}>{a}</li>
            ))}
          </ul>
        </div>
      ) : null}
    </div>
  );
}
