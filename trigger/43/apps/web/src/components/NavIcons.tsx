import type { ReactNode } from 'react';

type IconProps = { className?: string };

function IconBase({ className, children }: IconProps & { children: ReactNode }) {
  return (
    <svg
      className={className}
      width="18"
      height="18"
      viewBox="0 0 24 24"
      fill="none"
      stroke="currentColor"
      strokeWidth="1.75"
      strokeLinecap="round"
      strokeLinejoin="round"
      aria-hidden
    >
      {children}
    </svg>
  );
}

export function IconDashboard({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <rect x="3" y="3" width="7" height="9" rx="1" />
      <rect x="14" y="3" width="7" height="5" rx="1" />
      <rect x="14" y="12" width="7" height="9" rx="1" />
      <rect x="3" y="16" width="7" height="5" rx="1" />
    </IconBase>
  );
}

export function IconBuilding({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M3 21h18" />
      <path d="M5 21V7l7-4 7 4v14" />
      <path d="M9 21v-4h6v4" />
      <path d="M9 10h.01M15 10h.01M9 14h.01M15 14h.01" />
    </IconBase>
  );
}

export function IconPartners({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2" />
      <circle cx="9" cy="7" r="4" />
      <path d="M22 21v-2a4 4 0 0 0-3-3.87" />
      <path d="M16 3.13a4 4 0 0 1 0 7.75" />
    </IconBase>
  );
}

export function IconPatrimonio({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <rect x="3" y="10" width="18" height="11" rx="1" />
      <path d="M7 10V7a5 5 0 0 1 10 0v3" />
      <path d="M12 14v3" />
    </IconBase>
  );
}

export function IconDepartamentos({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <rect x="3" y="3" width="7" height="7" rx="1" />
      <rect x="14" y="3" width="7" height="7" rx="1" />
      <rect x="3" y="14" width="7" height="7" rx="1" />
      <rect x="14" y="14" width="7" height="7" rx="1" />
    </IconBase>
  );
}

/** Feriados operacionais da EMP. */
export function IconCalendario({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <rect x="3" y="4" width="18" height="18" rx="2" />
      <path d="M16 2v4" />
      <path d="M8 2v4" />
      <path d="M3 10h18" />
    </IconBase>
  );
}

/** Filtro de listagem (período / facets). */
export function IconFiltro({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M4 5h16l-6 7.5V19l-4 2v-8.5L4 5z" />
    </IconBase>
  );
}

/** Backlog operacional (BLG-). */
export function IconBacklog({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M9 11l3 3L22 4" />
      <path d="M21 12v7a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h11" />
    </IconBase>
  );
}

export function IconProduct({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z" />
      <path d="M3.27 6.96 12 12.01l8.73-5.05" />
      <path d="M12 22.08V12" />
    </IconBase>
  );
}

export function IconOrcamento({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z" />
      <path d="M14 2v6h6" />
      <path d="M8 13h8" />
      <path d="M8 17h5" />
    </IconBase>
  );
}

export function IconUsers({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <circle cx="12" cy="8" r="4" />
      <path d="M4 20a8 8 0 0 1 16 0" />
    </IconBase>
  );
}

export function IconSettings({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <circle cx="12" cy="12" r="3" />
      <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 1 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06A1.65 1.65 0 0 0 4.68 15a1.65 1.65 0 0 0-1.51-1H3a2 2 0 1 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06A1.65 1.65 0 0 0 9 4.68a1.65 1.65 0 0 0 1-1.51V3a2 2 0 1 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06A1.65 1.65 0 0 0 19.4 9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 1 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z" />
    </IconBase>
  );
}

export function IconArrow({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M5 12h14" />
      <path d="m13 6 6 6-6 6" />
    </IconBase>
  );
}

export function IconCatalog({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M4 19.5A2.5 2.5 0 0 1 6.5 17H20" />
      <path d="M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z" />
      <path d="M8 7h8" />
      <path d="M8 11h6" />
    </IconBase>
  );
}

export function IconAi({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M12 3v3" />
      <path d="M12 18v3" />
      <path d="M3 12h3" />
      <path d="M18 12h3" />
      <circle cx="12" cy="12" r="4" />
      <path d="m5.6 5.6 2.1 2.1" />
      <path d="m16.3 16.3 2.1 2.1" />
      <path d="m16.3 7.7-2.1 2.1" />
      <path d="m7.7 16.3-2.1 2.1" />
    </IconBase>
  );
}

export function IconHub({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <circle cx="12" cy="12" r="3" />
      <path d="M12 2v4" />
      <path d="M12 18v4" />
      <path d="m4.9 4.9 2.8 2.8" />
      <path d="m16.3 16.3 2.8 2.8" />
      <path d="M2 12h4" />
      <path d="M18 12h4" />
      <path d="m4.9 19.1 2.8-2.8" />
      <path d="m16.3 7.7 2.8-2.8" />
    </IconBase>
  );
}

export function IconAsset({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <rect x="3" y="4" width="18" height="14" rx="1" />
      <path d="M7 18v2" />
      <path d="M17 18v2" />
      <path d="M7 8h4" />
      <path d="M7 12h10" />
    </IconBase>
  );
}

/** Mapa de facas — silhueta + grade. */
export function IconFaca({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <rect x="4" y="5" width="10" height="14" rx="1.5" />
      <circle cx="17.5" cy="9" r="2.5" />
      <path d="M15 16h5" />
      <path d="M15 19h3.5" />
    </IconBase>
  );
}

/** Ações de listagem — visualizar. */
export function IconEye({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7-10-7-10-7Z" />
      <circle cx="12" cy="12" r="3" />
    </IconBase>
  );
}

/** Expandir / recolher (lista densa). */
export function IconChevronDown({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="m6 9 6 6 6-6" />
    </IconBase>
  );
}

/** Ações de listagem — editar. */
export function IconPencil({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M12 20h9" />
      <path d="M16.5 3.5a2.1 2.1 0 0 1 3 3L7 19l-4 1 1-4Z" />
    </IconBase>
  );
}

/** Ações de listagem — novo a partir deste (mesmo perfil técnico). */
export function IconDuplicate({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <rect x="8" y="8" width="12" height="12" rx="1.5" />
      <path d="M16 8V5.5A1.5 1.5 0 0 0 14.5 4h-9A1.5 1.5 0 0 0 4 5.5v9A1.5 1.5 0 0 0 5.5 16H8" />
    </IconBase>
  );
}

/** Remover linha / item — pares com IconDuplicate nas grades densas. */
export function IconTrash({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M3 6h18" />
      <path d="M8 6V4.5A1.5 1.5 0 0 1 9.5 3h5A1.5 1.5 0 0 1 16 4.5V6" />
      <path d="M19 6l-1 14a2 2 0 0 1-2 2H8a2 2 0 0 1-2-2L5 6" />
      <path d="M10 11v6" />
      <path d="M14 11v6" />
    </IconBase>
  );
}

/** Lista PAR — posição / distância de carro. */
export function IconMapPin({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M12 21s7-4.5 7-11a7 7 0 1 0-14 0c0 6.5 7 11 7 11Z" />
      <circle cx="12" cy="10" r="2.25" />
    </IconBase>
  );
}

/** Estoque — etiqueta / impressão de volume. */
export function IconTag({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M12 2H2v10l9.29 9.29a1 1 0 0 0 1.42 0l8.58-8.58a1 1 0 0 0 0-1.42Z" />
      <circle cx="7" cy="7" r="1.25" />
    </IconBase>
  );
}

/** Estoque — rastreio do lote / volume. */
export function IconRastreio({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <circle cx="6" cy="19" r="2.25" />
      <path d="M6 17V9a4 4 0 0 1 4-4h4" />
      <circle cx="18" cy="5" r="2.25" />
      <path d="M18 7v8a4 4 0 0 1-4 4H10" />
    </IconBase>
  );
}

/** Ações de listagem — baixar arquivo (ex.: XML). */
export function IconDownload({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M12 3v12" />
      <path d="m7 10 5 5 5-5" />
      <path d="M5 21h14" />
    </IconBase>
  );
}

/** Ações de ficha — imprimir / salvar PDF no navegador. */
export function IconPrint({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M6 9V3h12v6" />
      <path d="M6 18H4a2 2 0 0 1-2-2v-5a2 2 0 0 1 2-2h16a2 2 0 0 1 2 2v5a2 2 0 0 1-2 2h-2" />
      <path d="M6 14h12v8H6z" />
    </IconBase>
  );
}

/** Ações de listagem — buscar / obter do remoto (ex.: XML no fisco). */
export function IconCloudDownload({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M4 14.9A7 7 0 1 1 15.71 8h1.79a4.5 4.5 0 0 1 2.5 8.242" />
      <path d="M12 12v9" />
      <path d="m8 17 4 4 4-4" />
    </IconBase>
  );
}

/** Ações de listagem — amarrar / vincular. */
export function IconLink({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M10 13a5 5 0 0 0 7.54.54l3-3a5 5 0 0 0-7.07-7.07l-1.72 1.71" />
      <path d="M14 11a5 5 0 0 0-7.54-.54l-3 3a5 5 0 0 0 7.07 7.07l1.71-1.71" />
    </IconBase>
  );
}

/** Ações de listagem — desamarrar / desvincular. */
export function IconUnlink({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M18.84 12.25 20.5 10.6a5 5 0 0 0-7.07-7.07l-1.72 1.71" />
      <path d="m5.16 11.75-1.66 1.66a5 5 0 0 0 7.07 7.07l1.71-1.71" />
      <path d="M8 8h.01" />
      <path d="M12 12h.01" />
      <path d="M16 16h.01" />
      <path d="m2 2 20 20" />
    </IconBase>
  );
}

/** Ações de listagem — descartar / sem interesse. */
export function IconBan({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <circle cx="12" cy="12" r="9" />
      <path d="m5.5 5.5 13 13" />
    </IconBase>
  );
}

/** Departamentos organizacionais (DEP-). */
export function IconDepartamento({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M3 21h18" />
      <path d="M5 21V7l7-4 7 4v14" />
      <path d="M9 21v-6h6v6" />
      <path d="M9 10h.01" />
      <path d="M15 10h.01" />
      <path d="M12 10h.01" />
    </IconBase>
  );
}

/** Naturezas gerenciais — árvore / classificação. */
export function IconNatureza({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M12 3v18" />
      <path d="M12 8h7" />
      <path d="M12 14h5" />
      <path d="M12 20h3" />
      <circle cx="12" cy="5" r="2" />
      <circle cx="19" cy="8" r="1.5" />
      <circle cx="17" cy="14" r="1.5" />
      <circle cx="15" cy="20" r="1.5" />
    </IconBase>
  );
}

/** Compras — carrinho / OC. */
export function IconCompras({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <circle cx="9" cy="20" r="1" />
      <circle cx="18" cy="20" r="1" />
      <path d="M3 4h2l2.4 11.2a2 2 0 0 0 2 1.6h7.8a2 2 0 0 0 2-1.6L21 8H7" />
    </IconBase>
  );
}

/** Estoque — caixas. */
export function IconEstoque({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z" />
      <path d="M3.27 6.96 12 12.01l8.73-5.05" />
      <path d="M12 22.08V12" />
    </IconBase>
  );
}

/** Mensalidade da conta FLEXOERP (você → TRIGGER). */
export function IconMensalidade({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <rect x="2" y="5" width="20" height="14" rx="2" />
      <path d="M2 10h20" />
      <path d="M6 15h2" />
      <circle cx="17" cy="15" r="1.5" />
    </IconBase>
  );
}

/** Check compacto — cadastro OK. */
export function IconCheck({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M20 6L9 17l-5-5" />
    </IconBase>
  );
}

/** Alerta / pendência de cadastro. */
export function IconAlertCircle({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <circle cx="12" cy="12" r="9" />
      <path d="M12 8v4" />
      <path d="M12 16h.01" />
    </IconBase>
  );
}

/** OP kit — apontar perda do volume (ação densa na grade). */
export function IconPerda({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M12 3 21 19H3L12 3Z" />
      <path d="M12 9v5" />
      <path d="M12 16.5h.01" />
    </IconBase>
  );
}

/** Ajuda de campo — abre o texto ao clicar. */
export function IconHelp({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <circle cx="12" cy="12" r="9" />
      <path d="M9.1 9a3 3 0 0 1 5.8 1c0 2-3 2.4-3 4" />
      <path d="M12 17h.01" />
    </IconBase>
  );
}

/** Traço — ausente / N/A. */
export function IconMinus({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M5 12h14" />
    </IconBase>
  );
}

/** Financeiro — contas a pagar. */
export function IconFinanceiro({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <rect x="3" y="5" width="18" height="14" rx="2" />
      <path d="M3 10h18" />
      <path d="M7 15h4" />
    </IconBase>
  );
}

/** Fechar overlay / dispensar painel. */
export function IconClose({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M18 6 6 18" />
      <path d="m6 6 12 12" />
    </IconBase>
  );
}

/** Voltar um passo no overlay. */
export function IconArrowLeft({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M19 12H5" />
      <path d="m11 18-6-6 6-6" />
    </IconBase>
  );
}

/** Copiar texto (ex.: PIX copia e cola). */
export function IconCopy({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <rect x="9" y="9" width="11" height="11" rx="1.5" />
      <path d="M5 15H4.5A1.5 1.5 0 0 1 3 13.5v-9A1.5 1.5 0 0 1 4.5 3h9A1.5 1.5 0 0 1 15 4.5V5" />
    </IconBase>
  );
}

/** Novo lançamento / incluir linha. */
export function IconPlus({ className }: IconProps) {
  return (
    <IconBase className={className}>
      <path d="M12 5v14" />
      <path d="M5 12h14" />
    </IconBase>
  );
}
