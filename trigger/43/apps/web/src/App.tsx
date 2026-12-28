import type { ReactNode } from 'react';
import { Navigate, Route, Routes, useParams } from 'react-router-dom';
import { AppShell } from './components/AppShell';
import { PlatformShell } from './components/PlatformShell';
import { useAuth } from './lib/auth';
import { DashboardPage } from './pages/DashboardPage';
import { DocumentoFiscalFichaPage } from './pages/DocumentoFiscalFichaPage';
import { FacaRemessaDanfePage } from './pages/FacaRemessaDanfePage';
import { DocumentoCobrancaFichaPage } from './pages/DocumentoCobrancaFichaPage';
import { EmpresaFichaPage } from './pages/EmpresaFichaPage';
import { EmpresaFichaFiscalPage } from './pages/EmpresaFichaFiscalPage';
import { EmpresasPage } from './pages/EmpresasPage';
import { FiscalHubsPage } from './pages/FiscalHubsPage';
import { IaProvedoresPage } from './pages/IaProvedoresPage';
import { CadastroEmpresaPage } from './pages/CadastroEmpresaPage';
import { CadastroPagamentoPage } from './pages/CadastroPagamentoPage';
import { MensalidadeContaPage } from './pages/MensalidadeContaPage';
import { LoginPage } from './pages/LoginPage';
import { MapasFacasFichaPage } from './pages/MapasFacasFichaPage';
import { MapasFacasPage } from './pages/MapasFacasPage';
import { NaturezasGerenciaisPage } from './pages/NaturezasGerenciaisPage';
import { BacklogPage } from './pages/BacklogPage';
import { CondicoesPagamentoPage } from './pages/CondicoesPagamentoPage';
import { ComoCadastraPage } from './pages/ComoCadastraPage';
import { DepartamentosPage } from './pages/DepartamentosPage';
import { FeriadosPage } from './pages/FeriadosPage';
import { OrcamentoCatalogoPage } from './pages/OrcamentoCatalogoPage';
import { OrcamentoComoCalculaPage } from './pages/OrcamentoComoCalculaPage';
import { OrcamentoDetailPage } from './pages/OrcamentoDetailPage';
import { OrcamentoFichaPage } from './pages/OrcamentoFichaPage';
import { OrcamentoFichaClientePage } from './pages/OrcamentoFichaClientePage';
import { OrcamentoFormPage } from './pages/OrcamentoFormPage';
import { OrcamentoPublicoPage } from './pages/OrcamentoPublicoPage';
import { OrcamentosPage } from './pages/OrcamentosPage';
import { PreOrcamentoDetailPage } from './pages/PreOrcamentoDetailPage';
import { PreOrcamentosPage } from './pages/PreOrcamentosPage';
import { ParametrosPage } from './pages/ParametrosPage';
import { PatrimonioFichaPage } from './pages/PatrimonioFichaPage';
import { PatrimonioFormPage } from './pages/PatrimonioFormPage';
import { PatrimonioPage } from './pages/PatrimonioPage';
import { ParceiroFichaPage } from './pages/ParceiroFichaPage';
import { ParceiroFormPage } from './pages/ParceiroFormPage';
import { ParceiroImportPage } from './pages/ParceiroImportPage';
import { ParceirosPage } from './pages/ParceirosPage';
import { ProdutoFichaPage } from './pages/ProdutoFichaPage';
import { ProdutoFichaGerencialPage } from './pages/ProdutoFichaGerencialPage';
import { ProdutoFormPage } from './pages/ProdutoFormPage';
import { ProdutoNovoDaNfPage } from './pages/ProdutoNovoDaNfPage';
import { ProdutosPage } from './pages/ProdutosPage';
import { UsuariosPage } from './pages/UsuariosPage';
import { ContasPagarPage } from './pages/ContasPagarPage';
import { ContasReceberPage } from './pages/ContasReceberPage';
import { FaturamentoDetailPage } from './pages/FaturamentoDetailPage';
import { FaturamentosPage } from './pages/FaturamentosPage';
import { ComissoesPage } from './pages/ComissoesPage';
import { ComprasCotacoesPage } from './pages/ComprasCotacoesPage';
import { ComprasNecessidadesPage } from './pages/ComprasNecessidadesPage';
import { ComprasOrdemDetailPage } from './pages/ComprasOrdemDetailPage';
import { ComprasOrdemFormPage } from './pages/ComprasOrdemFormPage';
import { OrdemCompraFichaPage } from './pages/OrdemCompraFichaPage';
import { ComprasOrdensPage } from './pages/ComprasOrdensPage';
import { ComprasNfeDestinadasPage } from './pages/ComprasNfeDestinadasPage';
import { ComprasNfeRecebidaDetailPage } from './pages/ComprasNfeRecebidaDetailPage';
import { ComprasNfeRecebidasPage } from './pages/ComprasNfeRecebidasPage';
import { ComprasNfseCaixaPage } from './pages/ComprasNfseCaixaPage';
import { ComprasNfseTomadaPage } from './pages/ComprasNfseTomadaPage';
import { ComprasNfseVinculadasPage } from './pages/ComprasNfseVinculadasPage';
import { ComprasReposicaoPage } from './pages/ComprasReposicaoPage';
import { EstoqueAjustesPage } from './pages/EstoqueAjustesPage';
import { EstoqueExtratoPage } from './pages/EstoqueExtratoPage';
import { EstoqueInventariosPage } from './pages/EstoqueInventariosPage';
import { EstoquePage } from './pages/EstoquePage';
import { EstoqueLoteEtiquetaPage } from './pages/EstoqueLoteEtiquetaPage';
import { EstoqueMovimentoFichaEntradaPage } from './pages/EstoqueMovimentoFichaEntradaPage';
import { EstoqueEnderecosEtiquetasPage } from './pages/EstoqueEnderecosEtiquetasPage';
import { EstoqueMapaPage } from './pages/EstoqueMapaPage';
import { EstoqueVolumesEtiquetasPage } from './pages/EstoqueVolumesEtiquetasPage';
import { EstoqueGuardarPage } from './pages/EstoqueGuardarPage';
import { EstoqueRetiradasPage } from './pages/EstoqueRetiradasPage';
import { EstoqueRetiradaChaoPage } from './pages/EstoqueRetiradaChaoPage';
import { EstoqueSeparacoesPage } from './pages/EstoqueSeparacoesPage';
import { EstoqueSeparacaoChaoPage } from './pages/EstoqueSeparacaoChaoPage';
import { EstoqueSeparacaoFichaPage } from './pages/EstoqueSeparacaoFichaPage';
import { PedidosPage } from './pages/PedidosPage';
import { PedidoDetailPage } from './pages/PedidoDetailPage';
import { PedidoFichaPage } from './pages/PedidoFichaPage';
import { PedidoFichaPlanilhaPage } from './pages/PedidoFichaPlanilhaPage';
import { OrdensProducaoPage } from './pages/OrdensProducaoPage';
import { OrdemProducaoDetailPage } from './pages/OrdemProducaoDetailPage';
import { OrdemProducaoFecharPage } from './pages/OrdemProducaoFecharPage';
import { OpAFecharPage } from './pages/OpAFecharPage';
import { ProducaoApontamentosPage } from './pages/ProducaoApontamentosPage';
import { ProducaoApontamentoChaoPage } from './pages/ProducaoApontamentoChaoPage';
import { OrdemProducaoFichaPage } from './pages/OrdemProducaoFichaPage';
import { OrdemProducaoFichaChaoPage } from './pages/OrdemProducaoFichaChaoPage';
import { PaEmbalagemEtiquetasPage } from './pages/PaEmbalagemEtiquetasPage';
import { OrdemServicoDetailPage } from './pages/OrdemServicoDetailPage';
import { RastreioInsumosFichaPage } from './pages/RastreioInsumosFichaPage';
import { RastreioInsumosPage } from './pages/RastreioInsumosPage';
import { ExpedicaoPage } from './pages/ExpedicaoPage';
import { ExpedicaoPrepararPage } from './pages/ExpedicaoPrepararPage';
import { EntregaDetailPage } from './pages/EntregaDetailPage';
import { EntregaFichaPage } from './pages/EntregaFichaPage';
import { PlataformaPainelPage } from './pages/PlataformaPainelPage';
import { PlataformaInterIntegracaoPage } from './pages/PlataformaInterIntegracaoPage';
import { PlataformaMensalidadePage } from './pages/PlataformaMensalidadePage';
import { PlataformaContasPage } from './pages/PlataformaContasPage';
import { PlataformaContaDetailPage } from './pages/PlataformaContaDetailPage';
import { PlataformaAuditoriaPage } from './pages/PlataformaAuditoriaPage';

function LoadingScreen() {
  return (
    <div className="loading" style={{ minHeight: '100vh' }}>
      Carregando…
    </div>
  );
}

function ProtectedRoute({ children }: { children: ReactNode }) {
  const { user, initialized } = useAuth();
  if (!initialized) return <LoadingScreen />;
  if (!user) return <Navigate to="/login" replace />;
  return <>{children}</>;
}

function FlexorcRoute({ children }: { children: ReactNode }) {
  const { consolePlataforma, initialized, user } = useAuth();
  if (!initialized) return <LoadingScreen />;
  if (!user) return <Navigate to="/login" replace />;
  if (consolePlataforma) return <Navigate to="/plataforma" replace />;
  return <>{children}</>;
}

function PlatformRoute({ children }: { children: ReactNode }) {
  const { hasPermission, consolePlataforma, initialized, user } = useAuth();
  if (!initialized) return <LoadingScreen />;
  if (!user) return <Navigate to="/login" replace />;
  if (!(consolePlataforma || hasPermission('plataforma.operar'))) {
    return <Navigate to="/" replace />;
  }
  return <>{children}</>;
}

function PermissionRoute({
  permission,
  exact = false,
  children,
}: {
  permission: string | string[];
  /** Sem bypass ADMIN — só permissão explícita do `/me`. */
  exact?: boolean;
  children: ReactNode;
}) {
  const { hasPermission, hasGrantedPermission, initialized, user } = useAuth();
  if (!initialized) return <LoadingScreen />;
  if (!user) return <Navigate to="/login" replace />;
  const check = exact ? hasGrantedPermission : hasPermission;
  const ok = Array.isArray(permission)
    ? permission.some((p) => check(p))
    : check(permission);
  if (!ok) return <Navigate to="/" replace />;
  return <>{children}</>;
}

/** Caminho legado /financeiro/faturamentos → superfície Faturamento. */
function RedirectFaturamentoLegado() {
  const { id, docId, tituloId } = useParams();
  if (id && docId) return <Navigate to={`/faturamentos/${id}/nf/${docId}/ficha`} replace />;
  if (id && tituloId) return <Navigate to={`/faturamentos/${id}/cobranca/${tituloId}/ficha`} replace />;
  if (id) return <Navigate to={`/faturamentos/${id}`} replace />;
  return <Navigate to="/faturamentos" replace />;
}

/** Rotas legadas (impressão, acabamento, materiais, retirada) → ficha-chao unificada. */
function RedirectOpFichaChaoLegado() {
  const { id } = useParams<{ id: string }>();
  if (id) return <Navigate to={`/ordens-producao/${id}/ficha-chao`} replace />;
  return <Navigate to="/ordens-producao" replace />;
}

export default function App() {
  return (
    <Routes>
      <Route path="/login" element={<LoginPage />} />
      <Route path="/cadastro" element={<Navigate to="/login" replace />} />
      <Route path="/cadastro/conta" element={<Navigate to="/login" replace />} />
      <Route path="/cadastro/empresa" element={<Navigate to="/empresas/nova" replace />} />
      <Route path="/cadastro/pagamento" element={<CadastroPagamentoPage />} />
      <Route path="/p/:token" element={<OrcamentoPublicoPage />} />

      <Route
        path="/plataforma"
        element={
          <ProtectedRoute>
            <PlatformRoute>
              <PlatformShell />
            </PlatformRoute>
          </ProtectedRoute>
        }
      >
        <Route index element={<PlataformaPainelPage />} />
        <Route path="contas" element={<PlataformaContasPage />} />
        <Route path="contas/:id" element={<PlataformaContaDetailPage />} />
        <Route path="integracoes/inter" element={<PlataformaInterIntegracaoPage />} />
        <Route path="configuracao/mensalidade" element={<PlataformaMensalidadePage />} />
        <Route path="auditoria" element={<PlataformaAuditoriaPage />} />
      </Route>

      <Route
        element={
          <ProtectedRoute>
            <FlexorcRoute>
              <AppShell />
            </FlexorcRoute>
          </ProtectedRoute>
        }
      >
        <Route index element={<DashboardPage />} />
        <Route path="empresas" element={<EmpresasPage />} />
        <Route path="conta/mensalidade" element={<MensalidadeContaPage />} />
        <Route
          path="empresas/nova"
          element={
            <PermissionRoute permission="empresas.gerir">
              <CadastroEmpresaPage />
            </PermissionRoute>
          }
        />

        <Route
          path="como-cadastra"
          element={
            <PermissionRoute permission={['produto.ler', 'parceiro.ler']}>
              <ComoCadastraPage />
            </PermissionRoute>
          }
        />
        <Route
          path="parceiros"
          element={
            <PermissionRoute permission="parceiro.ler">
              <ParceirosPage />
            </PermissionRoute>
          }
        />
        <Route
          path="parceiros/como-cadastra"
          element={<Navigate to="/como-cadastra#parceiro" replace />}
        />
        <Route
          path="parceiros/importar"
          element={
            <PermissionRoute permission="parceiro.escrever">
              <ParceiroImportPage />
            </PermissionRoute>
          }
        />
        <Route
          path="parceiros/:id"
          element={
            <PermissionRoute permission="parceiro.ler">
              <ParceiroFormPage />
            </PermissionRoute>
          }
        />

        <Route
          path="produtos"
          element={
            <PermissionRoute permission="produto.ler">
              <ProdutosPage />
            </PermissionRoute>
          }
        />
        <Route
          path="produtos/como-cadastra"
          element={<Navigate to="/como-cadastra#produto" replace />}
        />
        <Route
          path="produtos/importar"
          element={<Navigate to="/produtos" replace />}
        />
        <Route
          path="produtos/do-xml"
          element={
            <PermissionRoute permission="produto.escrever">
              <ProdutoNovoDaNfPage />
            </PermissionRoute>
          }
        />
        <Route
          path="produtos/novo-da-nf"
          element={<Navigate to="/produtos/do-xml" replace />}
        />
        <Route
          path="produtos/:id"
          element={
            <PermissionRoute permission="produto.ler">
              <ProdutoFormPage />
            </PermissionRoute>
          }
        />

        <Route
          path="patrimonio"
          element={
            <PermissionRoute permission="patrimonio.ler">
              <PatrimonioPage />
            </PermissionRoute>
          }
        />
        <Route
          path="patrimonio/:id"
          element={
            <PermissionRoute permission="patrimonio.ler">
              <PatrimonioFormPage />
            </PermissionRoute>
          }
        />

        <Route
          path="departamentos"
          element={
            <PermissionRoute permission="departamento.ler">
              <DepartamentosPage />
            </PermissionRoute>
          }
        />

        <Route
          path="feriados"
          element={
            <PermissionRoute permission="feriado.ler">
              <FeriadosPage />
            </PermissionRoute>
          }
        />

        <Route
          path="condicoes-pagamento"
          element={
            <PermissionRoute
              permission={[
                'condicao_pagamento.ler',
                'parceiro.ler',
                'compras.ler',
                'orcamento.ler',
              ]}
            >
              <CondicoesPagamentoPage />
            </PermissionRoute>
          }
        />

        <Route
          path="backlog"
          element={
            <PermissionRoute permission="backlog.ler">
              <BacklogPage />
            </PermissionRoute>
          }
        />

        <Route
          path="naturezas-gerenciais"
          element={
            <PermissionRoute permission="natureza_gerencial.ler">
              <NaturezasGerenciaisPage />
            </PermissionRoute>
          }
        />

        <Route
          path="compras/ordens"
          element={
            <PermissionRoute permission="compras.ler">
              <ComprasOrdensPage />
            </PermissionRoute>
          }
        />
        <Route
          path="compras/nfe-destinadas"
          element={
            <PermissionRoute permission="compras.ler">
              <ComprasNfeDestinadasPage />
            </PermissionRoute>
          }
        />
        <Route
          path="compras/nfe-recebidas"
          element={
            <PermissionRoute permission="compras.ler">
              <ComprasNfeRecebidasPage />
            </PermissionRoute>
          }
        />
        <Route
          path="compras/nfse-tomadas"
          element={
            <PermissionRoute permission="compras.ler">
              <ComprasNfseCaixaPage />
            </PermissionRoute>
          }
        />
        <Route
          path="compras/nfse-tomadas/:id"
          element={
            <PermissionRoute permission="compras.ler">
              <ComprasNfseTomadaPage />
            </PermissionRoute>
          }
        />
        <Route
          path="compras/nfse-vinculadas"
          element={
            <PermissionRoute permission="compras.ler">
              <ComprasNfseVinculadasPage />
            </PermissionRoute>
          }
        />
        <Route
          path="compras/nfe-recebidas/:id"
          element={
            <PermissionRoute permission="compras.ler">
              <ComprasNfeRecebidaDetailPage />
            </PermissionRoute>
          }
        />
        <Route
          path="compras/ordens/nova"
          element={
            <PermissionRoute permission="compras.escrever">
              <ComprasOrdemFormPage />
            </PermissionRoute>
          }
        />
        <Route
          path="compras/ordens/:id/editar"
          element={
            <PermissionRoute permission="compras.escrever">
              <ComprasOrdemFormPage />
            </PermissionRoute>
          }
        />
        <Route
          path="compras/ordens/:id"
          element={
            <PermissionRoute permission="compras.ler">
              <ComprasOrdemDetailPage />
            </PermissionRoute>
          }
        />
        <Route
          path="compras/reposicao"
          element={
            <PermissionRoute permission="compras.ler">
              <ComprasReposicaoPage />
            </PermissionRoute>
          }
        />
        <Route
          path="compras/cotacoes"
          element={
            <PermissionRoute permission="compras.ler">
              <ComprasCotacoesPage />
            </PermissionRoute>
          }
        />
        <Route
          path="compras/necessidades"
          element={
            <PermissionRoute permission="compras.ler">
              <ComprasNecessidadesPage />
            </PermissionRoute>
          }
        />
        <Route
          path="estoque"
          element={
            <PermissionRoute permission="estoque.ler">
              <EstoquePage />
            </PermissionRoute>
          }
        />
        <Route
          path="estoque/lotes/:loteId/etiqueta"
          element={
            <PermissionRoute permission="estoque.ler">
              <EstoqueLoteEtiquetaPage />
            </PermissionRoute>
          }
        />
        <Route
          path="estoque/lotes/etiquetas"
          element={
            <PermissionRoute permission="estoque.ler">
              <EstoqueVolumesEtiquetasPage />
            </PermissionRoute>
          }
        />
        <Route
          path="estoque/mapa"
          element={
            <PermissionRoute permission="estoque.ler">
              <EstoqueMapaPage />
            </PermissionRoute>
          }
        />
        <Route
          path="estoque/enderecos/etiquetas"
          element={
            <PermissionRoute permission="estoque.ler">
              <EstoqueEnderecosEtiquetasPage />
            </PermissionRoute>
          }
        />
        <Route
          path="estoque/guardar"
          element={
            <PermissionRoute permission="estoque.ler">
              <EstoqueGuardarPage />
            </PermissionRoute>
          }
        />
        <Route
          path="estoque/retiradas"
          element={
            <PermissionRoute permission="estoque.ler">
              <EstoqueRetiradasPage />
            </PermissionRoute>
          }
        />
        <Route
          path="estoque/retiradas/:id"
          element={
            <PermissionRoute permission="estoque.ler">
              <EstoqueRetiradaChaoPage />
            </PermissionRoute>
          }
        />
        <Route
          path="estoque/separacoes"
          element={
            <PermissionRoute permission={['estoque.ler', 'producao.ler']}>
              <EstoqueSeparacoesPage />
            </PermissionRoute>
          }
        />
        <Route
          path="estoque/separacoes/:id"
          element={
            <PermissionRoute permission={['estoque.ler', 'producao.ler']}>
              <EstoqueSeparacaoChaoPage />
            </PermissionRoute>
          }
        />
        <Route
          path="estoque/movimentos/:movimentoId/ficha-entrada"
          element={
            <PermissionRoute permission="estoque.ler">
              <EstoqueMovimentoFichaEntradaPage />
            </PermissionRoute>
          }
        />
        <Route
          path="estoque/ajustes"
          element={
            <PermissionRoute permission="estoque.ler">
              <EstoqueAjustesPage />
            </PermissionRoute>
          }
        />
        <Route
          path="estoque/inventarios"
          element={
            <PermissionRoute permission="estoque.ler">
              <EstoqueInventariosPage />
            </PermissionRoute>
          }
        />
        <Route
          path="estoque/inventarios/:id"
          element={
            <PermissionRoute permission="estoque.ler">
              <EstoqueInventariosPage />
            </PermissionRoute>
          }
        />
        <Route
          path="estoque/extrato/:produtoId"
          element={
            <PermissionRoute permission="estoque.ler">
              <EstoqueExtratoPage />
            </PermissionRoute>
          }
        />
        <Route
          path="financeiro/contas-a-pagar"
          element={
            <PermissionRoute permission="financeiro.ler">
              <ContasPagarPage />
            </PermissionRoute>
          }
        />
        <Route
          path="financeiro/contas-a-receber"
          element={
            <PermissionRoute permission="financeiro.ler">
              <ContasReceberPage />
            </PermissionRoute>
          }
        />
        <Route
          path="faturamentos"
          element={
            <PermissionRoute permission="faturamento.ler">
              <FaturamentosPage />
            </PermissionRoute>
          }
        />
        <Route
          path="faturamentos/:id"
          element={
            <PermissionRoute permission="faturamento.ler">
              <FaturamentoDetailPage />
            </PermissionRoute>
          }
        />
        <Route path="financeiro/faturamentos" element={<RedirectFaturamentoLegado />} />
        <Route path="financeiro/faturamentos/:id" element={<RedirectFaturamentoLegado />} />
        <Route
          path="financeiro/comissoes"
          element={
            <PermissionRoute permission={['comissao.ler', 'financeiro.ler']}>
              <ComissoesPage />
            </PermissionRoute>
          }
        />

        <Route
          path="pre-orcamentos"
          element={
            <PermissionRoute permission="orcamento.ler">
              <PreOrcamentosPage />
            </PermissionRoute>
          }
        />
        <Route
          path="pre-orcamentos/:id"
          element={
            <PermissionRoute permission="orcamento.ler">
              <PreOrcamentoDetailPage />
            </PermissionRoute>
          }
        />
        <Route
          path="orcamentos"
          element={
            <PermissionRoute permission="orcamento.ler">
              <OrcamentosPage />
            </PermissionRoute>
          }
        />
        <Route
          path="mapa-facas"
          element={
            <PermissionRoute permission="orcamento.ler">
              <MapasFacasPage />
            </PermissionRoute>
          }
        />
        <Route
          path="orcamentos/novo"
          element={
            <PermissionRoute permission="orcamento.escrever">
              <OrcamentoFormPage />
            </PermissionRoute>
          }
        />
        <Route
          path="orcamentos/como-calcula"
          element={
            <PermissionRoute permission="orcamento.ler">
              <OrcamentoComoCalculaPage />
            </PermissionRoute>
          }
        />
        <Route
          path="orcamentos/:id/editar"
          element={
            <PermissionRoute permission="orcamento.escrever">
              <OrcamentoFormPage />
            </PermissionRoute>
          }
        />
        <Route
          path="orcamentos/:id"
          element={
            <PermissionRoute permission="orcamento.ler">
              <OrcamentoDetailPage />
            </PermissionRoute>
          }
        />

        <Route
          path="pedidos"
          element={
            <PermissionRoute permission="producao.ler">
              <PedidosPage />
            </PermissionRoute>
          }
        />
        <Route
          path="pedidos/:id"
          element={
            <PermissionRoute permission="producao.ler">
              <PedidoDetailPage />
            </PermissionRoute>
          }
        />
        <Route
          path="ordens-producao"
          element={
            <PermissionRoute permission="producao.ler">
              <OrdensProducaoPage />
            </PermissionRoute>
          }
        />
        <Route
          path="ordens-producao/a-fechar"
          element={
            <PermissionRoute permission="producao.ler">
              <OpAFecharPage />
            </PermissionRoute>
          }
        />
        <Route
          path="ordens-producao/apontamentos"
          element={
            <PermissionRoute permission="producao.ler">
              <ProducaoApontamentosPage />
            </PermissionRoute>
          }
        />
        <Route
          path="ordens-producao/apontamentos/:id"
          element={
            <PermissionRoute permission="producao.ler">
              <ProducaoApontamentoChaoPage />
            </PermissionRoute>
          }
        />
        <Route
          path="ordens-producao/:id/fechar"
          element={
            <PermissionRoute permission="producao.ler">
              <OrdemProducaoFecharPage />
            </PermissionRoute>
          }
        />
        <Route
          path="ordens-producao/:id"
          element={
            <PermissionRoute permission="producao.ler">
              <OrdemProducaoDetailPage />
            </PermissionRoute>
          }
        />
        <Route
          path="rastreio"
          element={
            <PermissionRoute permission={['producao.ler', 'estoque.ler']}>
              <RastreioInsumosPage />
            </PermissionRoute>
          }
        />
        <Route
          path="ordens-servico/:id"
          element={
            <PermissionRoute permission="producao.ler">
              <OrdemServicoDetailPage />
            </PermissionRoute>
          }
        />
        <Route
          path="expedicao"
          element={
            <PermissionRoute permission="expedicao.ler">
              <ExpedicaoPage />
            </PermissionRoute>
          }
        />
        <Route
          path="expedicao/pedido/:pedidoId"
          element={
            <PermissionRoute permission="expedicao.ler">
              <ExpedicaoPrepararPage />
            </PermissionRoute>
          }
        />
        <Route
          path="expedicao/:id"
          element={
            <PermissionRoute permission="expedicao.ler">
              <EntregaDetailPage />
            </PermissionRoute>
          }
        />

        <Route
          path="orcamento-catalogo"
          element={
            <PermissionRoute permission="orcamento.catalogo.gerir">
              <OrcamentoCatalogoPage />
            </PermissionRoute>
          }
        />

        <Route
          path="usuarios"
          element={
            <PermissionRoute permission="usuarios.gerir">
              <UsuariosPage />
            </PermissionRoute>
          }
        />
        <Route
          path="parametros"
          element={
            <PermissionRoute permission="parametros.gerir">
              <ParametrosPage />
            </PermissionRoute>
          }
        />
        <Route
          path="ia-provedores"
          element={
            <PermissionRoute permission="ia.provedores.gerir">
              <IaProvedoresPage />
            </PermissionRoute>
          }
        />
        <Route
          path="fiscal-hubs"
          element={
            <PermissionRoute permission="fiscal.hubs.gerir">
              <FiscalHubsPage />
            </PermissionRoute>
          }
        />
      </Route>

      <Route
        path="/parceiros/:id/ficha"
        element={
          <ProtectedRoute>
            <PermissionRoute permission="parceiro.ler">
              <ParceiroFichaPage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/produtos/ficha-gerencial"
        element={
          <ProtectedRoute>
            <PermissionRoute permission="produto.ler">
              <ProdutoFichaGerencialPage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/produtos/:id/ficha"
        element={
          <ProtectedRoute>
            <PermissionRoute permission="produto.ler">
              <ProdutoFichaPage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/mapa-facas/ficha"
        element={
          <ProtectedRoute>
            <PermissionRoute permission="orcamento.ler">
              <MapasFacasFichaPage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/mapa-facas/amolacoes/:id/remessa/danfe"
        element={
          <ProtectedRoute>
            <PermissionRoute permission="orcamento.ler">
              <FacaRemessaDanfePage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/empresas/:id/ficha"
        element={
          <ProtectedRoute>
            <EmpresaFichaPage />
          </ProtectedRoute>
        }
      />

      <Route
        path="/empresas/:id/ficha-fiscal"
        element={
          <ProtectedRoute>
            <PermissionRoute permission={['empresas.gerir', 'faturamento.ler']}>
              <EmpresaFichaFiscalPage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/patrimonio/:id/ficha"
        element={
          <ProtectedRoute>
            <PermissionRoute permission="patrimonio.ler">
              <PatrimonioFichaPage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/orcamentos/:id/ficha"
        element={
          <ProtectedRoute>
            <PermissionRoute permission="orcamento.ler">
              <OrcamentoFichaPage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/orcamentos/:id/ficha-cliente"
        element={
          <ProtectedRoute>
            <PermissionRoute permission="orcamento.ler">
              <OrcamentoFichaClientePage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/orcamentos/:id/proposta"
        element={
          <ProtectedRoute>
            <PermissionRoute permission="orcamento.ler">
              <OrcamentoFichaClientePage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/pedidos/:id/ficha"
        element={
          <ProtectedRoute>
            <PermissionRoute permission="producao.ler">
              <PedidoFichaPage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/pedidos/:id/ficha-planilha"
        element={
          <ProtectedRoute>
            <PermissionRoute permission="producao.ler">
              <PedidoFichaPlanilhaPage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/compras/ordens/:id/ficha"
        element={
          <ProtectedRoute>
            <PermissionRoute permission="compras.ler">
              <OrdemCompraFichaPage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/ordens-producao/:id/ficha"
        element={
          <ProtectedRoute>
            <PermissionRoute permission="producao.ler">
              <OrdemProducaoFichaPage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/ordens-producao/:id/ficha-chao"
        element={
          <ProtectedRoute>
            <PermissionRoute permission={['producao.ler', 'estoque.ler']}>
              <OrdemProducaoFichaChaoPage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/ordens-producao/:id/ficha-materiais"
        element={
          <ProtectedRoute>
            <PermissionRoute permission={['producao.ler', 'estoque.ler']}>
              <RedirectOpFichaChaoLegado />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/ordens-producao/:id/ficha-impressao"
        element={
          <ProtectedRoute>
            <PermissionRoute permission={['producao.ler', 'estoque.ler']}>
              <RedirectOpFichaChaoLegado />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/ordens-producao/:id/ficha-acabamento"
        element={
          <ProtectedRoute>
            <PermissionRoute permission={['producao.ler', 'estoque.ler']}>
              <RedirectOpFichaChaoLegado />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/estoque/retiradas/:id/ficha"
        element={
          <ProtectedRoute>
            <PermissionRoute permission={['estoque.ler', 'producao.ler']}>
              <RedirectOpFichaChaoLegado />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/estoque/separacoes/:id/ficha"
        element={
          <ProtectedRoute>
            <PermissionRoute permission={['estoque.ler', 'producao.ler']}>
              <EstoqueSeparacaoFichaPage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/ordens-producao/:id/rastreio"
        element={
          <ProtectedRoute>
            <PermissionRoute permission={['producao.ler', 'estoque.ler']}>
              <RastreioInsumosFichaPage kind="op" />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/ordens-producao/:id/embalagem/etiquetas"
        element={
          <ProtectedRoute>
            <PermissionRoute permission={['producao.ler', 'expedicao.ler', 'estoque.ler']}>
              <PaEmbalagemEtiquetasPage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/pa-embalagens/:embId/etiquetas"
        element={
          <ProtectedRoute>
            <PermissionRoute permission={['producao.ler', 'expedicao.ler', 'estoque.ler']}>
              <PaEmbalagemEtiquetasPage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/pedidos/:pedidoId/embalagem/etiquetas"
        element={
          <ProtectedRoute>
            <PermissionRoute permission={['producao.ler', 'expedicao.ler', 'estoque.ler']}>
              <PaEmbalagemEtiquetasPage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/pedidos/:id/rastreio"
        element={
          <ProtectedRoute>
            <PermissionRoute permission={['producao.ler', 'estoque.ler']}>
              <RastreioInsumosFichaPage kind="pedido" />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/rastreio/lotes/:id/ficha"
        element={
          <ProtectedRoute>
            <PermissionRoute permission={['producao.ler', 'estoque.ler']}>
              <RastreioInsumosFichaPage kind="lote" />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/faturamentos/:id/nf/:docId/ficha"
        element={
          <ProtectedRoute>
            <PermissionRoute permission={['faturamento.ler', 'expedicao.ler']}>
              <DocumentoFiscalFichaPage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route
        path="/faturamentos/:id/cobranca/:tituloId/ficha"
        element={
          <ProtectedRoute>
            <PermissionRoute permission={['faturamento.ler', 'expedicao.ler']}>
              <DocumentoCobrancaFichaPage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route path="/financeiro/faturamentos/:id/nf/:docId/ficha" element={<RedirectFaturamentoLegado />} />
      <Route
        path="/financeiro/faturamentos/:id/cobranca/:tituloId/ficha"
        element={<RedirectFaturamentoLegado />}
      />

      <Route
        path="/expedicao/:id/ficha"
        element={
          <ProtectedRoute>
            <PermissionRoute permission="expedicao.ler">
              <EntregaFichaPage />
            </PermissionRoute>
          </ProtectedRoute>
        }
      />

      <Route path="*" element={<Navigate to="/" replace />} />
    </Routes>
  );
}
