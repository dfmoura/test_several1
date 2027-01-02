<?php

use App\Http\Controllers\AuditoriaController;
use App\Http\Controllers\BacklogController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CertificadoA1Controller;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\ClienteController;
use App\Http\Controllers\ConsultaCepController;
use App\Http\Controllers\ConsultaFiscalController;
use App\Http\Controllers\DfeCaixaController;
use App\Http\Controllers\EmpresaController;
use App\Http\Controllers\EntradaController;
use App\Http\Controllers\EstoqueController;
use App\Http\Controllers\FaturamentoController;
use App\Http\Controllers\FinanceiroController;
use App\Http\Controllers\FreteController;
use App\Http\Controllers\FornecedorController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\IntegracaoController;
use App\Http\Controllers\LicencaController;
use App\Http\Controllers\ModeloController;
use App\Http\Controllers\PainelController;
use App\Http\Controllers\PlataformaLicencaController;
use App\Http\Controllers\ProdutoController;
use App\Http\Controllers\SetupFiscalController;
use App\Http\Controllers\UsuarioSessaoController;
use App\Http\Controllers\VendaController;
use App\Http\Controllers\WebhookInterController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', HealthController::class)->middleware('throttle:60,1');

    // Etiqueta PDF lab (driver fake) — sem login; evita abrir o calculador SuperFrete
    Route::get('/public/frete/etiqueta-fake/{id}.pdf', [FreteController::class, 'etiquetaFakePdf'])
        ->where('id', '[A-Za-z0-9._-]+')
        ->middleware('throttle:30,1');

    // Checkout público (tunnel) — sem login (ADR-018); throttle nomeado padrão 43
    Route::get('/public/checkout/{token}', [CheckoutController::class, 'publicoShow'])
        ->where('token', '[A-Za-z0-9]{16,64}')
        ->middleware('throttle:publico-checkout-show');
    Route::post('/public/checkout/{token}/frete', [CheckoutController::class, 'publicoEscolherFrete'])
        ->where('token', '[A-Za-z0-9]{16,64}')
        ->middleware('throttle:publico-checkout-frete');
    Route::post('/public/checkout/{token}/simular-pagamento', [CheckoutController::class, 'publicoSimularPagamento'])
        ->where('token', '[A-Za-z0-9]{16,64}')
        ->middleware('throttle:publico-checkout-simular');
    Route::post('/public/checkout/{token}/sincronizar-pagamento', [CheckoutController::class, 'publicoSincronizarPagamento'])
        ->where('token', '[A-Za-z0-9]{16,64}')
        ->middleware('throttle:publico-checkout-sync');
    Route::post('/public/checkout/{token}/cobranca', [CheckoutController::class, 'publicoEmitirCobranca'])
        ->where('token', '[A-Za-z0-9]{16,64}')
        ->middleware('throttle:publico-checkout-cobranca');

    // Webhook Inter Bolepix (cadastre no Internet Banking → URL pública)
    Route::post('/webhooks/bancarios/inter', WebhookInterController::class)
        ->middleware('throttle:webhook-inter');
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('/auth/mfa/challenge', [AuthController::class, 'mfaChallenge'])->middleware('throttle:10,1');
    // Enrollment obrigatório (AUTH_MFA_REQUIRED) — pending de sessão, sem Sanctum pleno (ADR-019 fase 2)
    Route::post('/auth/mfa/enroll/setup', [AuthController::class, 'mfaEnrollSetup'])->middleware('throttle:5,1');
    Route::post('/auth/mfa/enroll/confirm', [AuthController::class, 'mfaEnrollConfirm'])->middleware('throttle:10,1');
    Route::get('/auth/me', [AuthController::class, 'me'])->middleware('sessao');
    Route::post('/auth/logout', [AuthController::class, 'logout'])->middleware(['auth:sanctum', 'sessao']);
    Route::post('/auth/ping', [AuthController::class, 'ping'])
        ->middleware(['auth:sanctum', 'sessao', 'throttle:30,1']);

    Route::middleware(['auth:sanctum', 'sessao', 'licenca'])->group(function (): void {
        Route::get('/auth/mfa', [AuthController::class, 'mfaStatus']);
        Route::post('/auth/mfa/setup', [AuthController::class, 'mfaSetup'])->middleware('throttle:5,1');
        Route::post('/auth/mfa/confirm', [AuthController::class, 'mfaConfirm'])->middleware('throttle:10,1');
        Route::post('/auth/mfa/disable', [AuthController::class, 'mfaDisable'])->middleware('throttle:5,1');

        // Licença (quitação) — liberada no middleware mesmo com bloqueio
        Route::get('/licenca/status', [LicencaController::class, 'status']);
        Route::get('/licenca/fatura', [LicencaController::class, 'faturaAberta']);
        Route::get('/licenca/boleto.pdf', [LicencaController::class, 'boletoPdf'])->middleware('throttle:10,1');
        Route::post('/licenca/sincronizar', [LicencaController::class, 'sincronizar'])->middleware('throttle:20,1');
        Route::post('/licenca/simular-pagamento', [LicencaController::class, 'simularPagamento'])->middleware('throttle:10,1');

        // Console do dono (TRIGGER) — ADR-021
        Route::prefix('plataforma')->middleware('perm:plataforma.operar')->group(function (): void {
            Route::get('/licenca', [PlataformaLicencaController::class, 'resumo'])
                ->middleware('perm:plataforma.billing.gerir');
            Route::put('/licenca/catalogo', [PlataformaLicencaController::class, 'atualizarCatalogo'])
                ->middleware('perm:plataforma.billing.gerir');
            Route::post('/licenca/verbas', [PlataformaLicencaController::class, 'adicionarVerba'])
                ->middleware('perm:plataforma.billing.gerir');
            Route::delete('/licenca/verbas/{id}', [PlataformaLicencaController::class, 'removerVerba'])
                ->whereNumber('id')
                ->middleware('perm:plataforma.billing.gerir');
            Route::post('/licenca/faturas', [PlataformaLicencaController::class, 'emitirFatura'])
                ->middleware(['perm:plataforma.billing.gerir', 'throttle:10,1']);
            Route::post('/licenca/faturas/{id}/reemitir-pix', [PlataformaLicencaController::class, 'reemitirPix'])
                ->whereNumber('id')
                ->middleware(['perm:plataforma.billing.gerir', 'throttle:10,1']);
            Route::post('/licenca/faturas/{id}/recompor', [PlataformaLicencaController::class, 'recomporFatura'])
                ->whereNumber('id')
                ->middleware(['perm:plataforma.billing.gerir', 'throttle:10,1']);
            Route::get('/licenca/inter', [PlataformaLicencaController::class, 'interStatus'])
                ->middleware('perm:plataforma.integracoes.gerir');
            Route::post('/licenca/inter/testar', [PlataformaLicencaController::class, 'testarInter'])
                ->middleware(['perm:plataforma.integracoes.gerir', 'throttle:10,1']);
            Route::put('/licenca/inter', [PlataformaLicencaController::class, 'salvarInter'])
                ->middleware('perm:plataforma.integracoes.gerir');
        });

        Route::get('/usuarios/sessoes', [UsuarioSessaoController::class, 'index'])
            ->middleware('perm:usuarios.gerir');
        Route::post('/usuarios/{id}/liberar-sessao', [UsuarioSessaoController::class, 'liberar'])
            ->whereNumber('id')
            ->middleware('perm:usuarios.gerir');

        // 1 round-trip para o painel (evita fan-out no Lightsail 2GB)
        Route::get('/painel/resumo', PainelController::class)
            ->middleware('throttle:60,1');

        Route::get('/empresa', [EmpresaController::class, 'show'])->middleware('perm:empresa.gerir,entradas.ler,vendas.ler,estoque.ler');
        Route::put('/empresa', [EmpresaController::class, 'upsert'])->middleware('perm:empresa.gerir');
        Route::post('/empresa/consultar-cnpj', [EmpresaController::class, 'consultarCnpj'])
            ->middleware(['perm:empresa.gerir,parceiros.escrever', 'throttle:consulta-externa']);
        Route::get('/empresa/aptidao', [EmpresaController::class, 'aptidao'])->middleware('perm:empresa.gerir,entradas.ler,vendas.ler');
        Route::get('/empresa/setup-fiscal', [SetupFiscalController::class, 'show'])->middleware('perm:empresa.gerir,vendas.ler,faturamento.escrever');
        Route::get('/empresa/setup-fiscal/ficha', [SetupFiscalController::class, 'ficha'])->middleware('perm:empresa.gerir,vendas.ler,faturamento.escrever');
        Route::get('/empresa/setup-fiscal/historico', [SetupFiscalController::class, 'historico'])->middleware('perm:empresa.gerir,vendas.ler,faturamento.escrever');
        Route::put('/empresa/setup-fiscal', [SetupFiscalController::class, 'upsert'])->middleware('perm:empresa.gerir');
        Route::post('/empresa/setup-fiscal/ativar', [SetupFiscalController::class, 'ativar'])->middleware('perm:empresa.gerir');

        Route::get('/empresa/certificado-a1', [CertificadoA1Controller::class, 'show'])->middleware('perm:a1.gerir,empresa.gerir');
        Route::post('/empresa/certificado-a1', [CertificadoA1Controller::class, 'store'])
            ->middleware(['perm:a1.gerir', 'throttle:5,1']);
        Route::delete('/empresa/certificado-a1', [CertificadoA1Controller::class, 'destroy'])
            ->middleware(['perm:a1.gerir', 'throttle:5,1']);

        // BL-043 — setup Integrações (cofre; GET só metadados)
        Route::get('/empresa/integracoes', [IntegracaoController::class, 'show'])
            ->middleware('perm:empresa.gerir,vendas.ler,faturamento.escrever');
        Route::get('/empresa/integracoes/superfrete/pedidos.txt', [IntegracaoController::class, 'exportarPedidosSuperfrete'])
            ->middleware(['perm:empresa.gerir,vendas.ler', 'throttle:5,1']);
        Route::put('/empresa/integracoes/superfrete', [IntegracaoController::class, 'updateSuperfrete'])
            ->middleware(['perm:empresa.gerir', 'throttle:10,1']);
        Route::put('/empresa/integracoes/cobranca', [IntegracaoController::class, 'updateCobranca'])
            ->middleware(['perm:empresa.gerir', 'throttle:10,1']);

        Route::get('/entradas', [EntradaController::class, 'index'])->middleware('perm:entradas.ler');
        // Ações caras / escrita: LEITURA não dispara SEFAZ nem upload (P1-05).
        Route::post('/entradas/upload', [EntradaController::class, 'upload'])->middleware('perm:entradas.conferir');
        Route::get('/entradas/caixa/status', [DfeCaixaController::class, 'status'])->middleware('perm:entradas.ler');
        Route::post('/entradas/caixa/sync', [DfeCaixaController::class, 'sync'])
            ->middleware(['perm:entradas.conferir', 'throttle:sefaz-acao']);
        Route::get('/entradas/{id}', [EntradaController::class, 'show'])->whereNumber('id')->middleware('perm:entradas.ler');
        Route::get('/entradas/{id}/xml', [EntradaController::class, 'xml'])->whereNumber('id')->middleware('perm:entradas.ler');
        Route::get('/entradas/{id}/danfe', [EntradaController::class, 'danfe'])->whereNumber('id')->middleware('perm:entradas.ler');
        Route::post('/entradas/{id}/buscar-xml', [EntradaController::class, 'buscarXml'])
            ->whereNumber('id')
            ->middleware(['perm:entradas.conferir', 'throttle:sefaz-acao']);
        Route::post('/entradas/{id}/ignorar', [EntradaController::class, 'ignorar'])->whereNumber('id')->middleware('perm:entradas.conferir');
        Route::post('/entradas/{id}/reabrir', [EntradaController::class, 'reabrir'])->whereNumber('id')->middleware('perm:entradas.conferir');
        Route::post('/entradas/{id}/garantir-fornecedor', [EntradaController::class, 'garantirFornecedor'])->whereNumber('id')->middleware('perm:entradas.conferir');
        Route::post('/entradas/{id}/preparar-itens', [EntradaController::class, 'prepararItens'])->whereNumber('id')->middleware('perm:entradas.conferir');
        Route::post('/entradas/{id}/confirmar', [EntradaController::class, 'confirmar'])->whereNumber('id')->middleware('perm:entradas.conferir');

        Route::get('/estoque/saldos', [EstoqueController::class, 'saldos'])->middleware('perm:estoque.ler');
        Route::get('/estoque/volumes', [EstoqueController::class, 'volumes'])->middleware('perm:estoque.ler');
        Route::get('/estoque/movimentos', [EstoqueController::class, 'movimentos'])->middleware('perm:estoque.ler');
        Route::post('/estoque/ajustes', [EstoqueController::class, 'ajuste'])->middleware('perm:estoque.escrever');

        Route::get('/produtos', [ProdutoController::class, 'index'])->middleware('perm:produtos.ler');
        Route::post('/produtos', [ProdutoController::class, 'store'])->middleware('perm:produtos.escrever');
        Route::get('/produtos/{id}', [ProdutoController::class, 'show'])->whereNumber('id')->middleware('perm:produtos.ler');
        Route::put('/produtos/{id}', [ProdutoController::class, 'update'])->whereNumber('id')->middleware('perm:produtos.escrever');

        Route::get('/modelos', [ModeloController::class, 'index'])->middleware('perm:produtos.ler,entradas.ler');
        Route::post('/modelos', [ModeloController::class, 'store'])->middleware('perm:produtos.escrever,entradas.conferir');

        // Catálogos fiscais (seleção inteligente no cadastro de produto)
        Route::prefix('consulta')->middleware('perm:produtos.ler,produtos.escrever,empresa.gerir')->group(function (): void {
            Route::get('/ncm', [ConsultaFiscalController::class, 'ncm']);
            Route::get('/cest', [ConsultaFiscalController::class, 'cest']);
            Route::get('/csosn', [ConsultaFiscalController::class, 'csosn']);
            Route::get('/cfop', [ConsultaFiscalController::class, 'cfop']);
            Route::get('/cst-icms', [ConsultaFiscalController::class, 'cstIcms']);
            Route::get('/cst-pis-cofins', [ConsultaFiscalController::class, 'cstPisCofins']);
            Route::get('/cst-cbs', [ConsultaFiscalController::class, 'cstCbs']);
            Route::get('/cclass-trib', [ConsultaFiscalController::class, 'cClassTrib']);
            Route::get('/cst-ipi', [ConsultaFiscalController::class, 'cstIpi']);
            Route::get('/c-enq', [ConsultaFiscalController::class, 'cEnqIpi']);
            Route::get('/origens-mercadoria', [ConsultaFiscalController::class, 'origens']);
        });

        // CEP — cadastros (empresa/parceiros); ViaCEP + BrasilAPI + OpenCEP
        Route::get('/consulta/cep/{cep}', ConsultaCepController::class)
            ->where('cep', '[0-9.\\-]{8,10}')
            ->middleware('perm:parceiros.escrever,empresa.gerir');

        Route::get('/clientes', [ClienteController::class, 'index'])->middleware('perm:parceiros.ler');
        Route::post('/clientes', [ClienteController::class, 'upsert'])->middleware('perm:parceiros.escrever');
        Route::get('/clientes/{id}', [ClienteController::class, 'show'])->whereNumber('id')->middleware('perm:parceiros.ler');
        Route::put('/clientes/{id}', [ClienteController::class, 'upsert'])->whereNumber('id')->middleware('perm:parceiros.escrever');
        Route::post('/clientes/{id}/enderecos-entrega', [ClienteController::class, 'adicionarEnderecoEntrega'])
            ->whereNumber('id')->middleware('perm:parceiros.escrever');
        Route::post('/clientes/consultar-cnpj', [ClienteController::class, 'consultarCnpj'])
            ->middleware(['perm:parceiros.escrever', 'throttle:consulta-externa']);

        Route::get('/fornecedores', [FornecedorController::class, 'index'])->middleware('perm:parceiros.ler');
        Route::post('/fornecedores', [FornecedorController::class, 'upsert'])->middleware('perm:parceiros.escrever');
        Route::get('/fornecedores/{id}', [FornecedorController::class, 'show'])->whereNumber('id')->middleware('perm:parceiros.ler');
        Route::put('/fornecedores/{id}', [FornecedorController::class, 'upsert'])->whereNumber('id')->middleware('perm:parceiros.escrever');
        Route::post('/fornecedores/consultar-cnpj', [FornecedorController::class, 'consultarCnpj'])
            ->middleware(['perm:parceiros.escrever', 'throttle:consulta-externa']);

        Route::get('/vendas', [VendaController::class, 'index'])->middleware('perm:vendas.ler');
        Route::post('/vendas', [VendaController::class, 'store'])->middleware('perm:vendas.escrever');
        Route::get('/vendas/{id}', [VendaController::class, 'show'])->whereNumber('id')->middleware('perm:vendas.ler');
        Route::put('/vendas/{id}', [VendaController::class, 'update'])->whereNumber('id')->middleware('perm:vendas.escrever');
        Route::post('/vendas/{id}/confirmar', [VendaController::class, 'confirmar'])->whereNumber('id')->middleware('perm:vendas.escrever');
        Route::post('/vendas/{id}/cancelar', [VendaController::class, 'cancelar'])->whereNumber('id')->middleware('perm:vendas.escrever');
        Route::get('/vendas/{id}/recebimento', [VendaController::class, 'recebimentos'])->whereNumber('id')->middleware('perm:financeiro.escrever');
        Route::put('/vendas/{id}/recebimento', [VendaController::class, 'definirRecebimento'])->whereNumber('id')->middleware('perm:financeiro.escrever');
        Route::post('/vendas/{id}/checkout/link-frete', [CheckoutController::class, 'linkFrete'])->whereNumber('id')->middleware('perm:vendas.escrever');
        Route::post('/vendas/{id}/checkout/cobranca', [CheckoutController::class, 'emitirCobranca'])->whereNumber('id')->middleware('perm:vendas.escrever,faturamento.escrever');
        Route::post('/vendas/{id}/checkout/dispensar', [CheckoutController::class, 'dispensarCobranca'])->whereNumber('id')->middleware('perm:vendas.escrever,faturamento.escrever');
        Route::post('/vendas/{id}/checkout/sincronizar-pagamento', [CheckoutController::class, 'sincronizarPagamento'])
            ->whereNumber('id')
            ->middleware(['perm:vendas.escrever,faturamento.escrever', 'throttle:consulta-externa']);
        Route::get('/checkout/status', [CheckoutController::class, 'statusIntegracao'])->middleware('perm:vendas.ler,faturamento.escrever,empresa.gerir');
        Route::post('/vendas/{id}/faturar/preview', [FaturamentoController::class, 'preview'])->whereNumber('id')->middleware('perm:faturamento.escrever');
        Route::post('/vendas/{id}/faturar', [FaturamentoController::class, 'faturar'])->whereNumber('id')->middleware('perm:faturamento.escrever');
        Route::post('/frete/cotar', [FreteController::class, 'cotar'])
            ->middleware(['perm:vendas.escrever', 'throttle:consulta-externa']);
        Route::post('/frete/simular', [FreteController::class, 'simular'])
            ->middleware(['perm:vendas.escrever', 'throttle:consulta-externa']);
        Route::post('/faturamentos/{id}/frete/etiqueta', [FreteController::class, 'emitirEtiqueta'])->whereNumber('id')->middleware('perm:faturamento.escrever');

        Route::get('/faturamentos', [FaturamentoController::class, 'index'])->middleware('perm:faturamento.escrever,financeiro.ler,vendas.ler');
        Route::get('/faturamentos/serie', [FaturamentoController::class, 'serie'])
            ->middleware(['perm:faturamento.escrever,financeiro.ler,vendas.ler', 'throttle:60,1']);
        Route::get('/faturamentos/{id}', [FaturamentoController::class, 'show'])->whereNumber('id')->middleware('perm:faturamento.escrever,financeiro.ler,vendas.ler');
        Route::get('/faturamentos/{id}/xml', [FaturamentoController::class, 'xml'])->whereNumber('id')->middleware('perm:faturamento.escrever,financeiro.ler,vendas.ler');
        Route::get('/faturamentos/{id}/danfe', [FaturamentoController::class, 'danfe'])->whereNumber('id')->middleware('perm:faturamento.escrever,financeiro.ler,vendas.ler');
        Route::post('/faturamentos/{id}/estornar', [FaturamentoController::class, 'estornar'])->whereNumber('id')->middleware('perm:faturamento.escrever');
        Route::post('/faturamentos/{id}/emitir-nf', [FaturamentoController::class, 'emitirNf'])
            ->whereNumber('id')
            ->middleware(['perm:faturamento.escrever', 'throttle:sefaz-acao']);
        Route::post('/faturamentos/{id}/cancelar-nf', [FaturamentoController::class, 'cancelarNf'])
            ->whereNumber('id')
            ->middleware(['perm:faturamento.escrever', 'throttle:sefaz-acao']);
        Route::post('/faturamentos/{id}/carta-correcao', [FaturamentoController::class, 'cartaCorrecao'])
            ->whereNumber('id')
            ->middleware(['perm:faturamento.escrever', 'throttle:sefaz-acao']);
        Route::post('/faturamentos/{id}/consultar-sefaz', [FaturamentoController::class, 'consultarSefaz'])
            ->whereNumber('id')
            ->middleware(['perm:faturamento.escrever', 'throttle:sefaz-acao']);
        Route::get('/fiscal/status', [FaturamentoController::class, 'fiscalStatus'])->middleware('perm:faturamento.escrever,vendas.ler,empresa.gerir');
        Route::get('/titulos', [FaturamentoController::class, 'titulos'])->middleware('perm:financeiro.ler');
        Route::post('/titulos/{id}/baixar', [FaturamentoController::class, 'baixarTitulo'])->whereNumber('id')->middleware('perm:financeiro.escrever');

        Route::get('/financeiro/naturezas', [FinanceiroController::class, 'naturezas'])->middleware('perm:financeiro.ler,entradas.ler');
        Route::post('/financeiro/naturezas', [FinanceiroController::class, 'criarNatureza'])->middleware('perm:financeiro.escrever');
        Route::patch('/financeiro/naturezas/{id}', [FinanceiroController::class, 'atualizarNatureza'])->whereNumber('id')->middleware('perm:financeiro.escrever');
        Route::get('/financeiro/titulos', [FinanceiroController::class, 'titulos'])->middleware('perm:financeiro.ler');
        Route::post('/financeiro/titulos', [FinanceiroController::class, 'criarTitulo'])->middleware('perm:financeiro.escrever');
        Route::post('/financeiro/titulos/{id}/cancelar', [FinanceiroController::class, 'cancelarTitulo'])->whereNumber('id')->middleware('perm:financeiro.escrever');
        Route::post('/financeiro/titulos/{id}/baixar', [FinanceiroController::class, 'baixar'])->whereNumber('id')->middleware('perm:financeiro.escrever');
        Route::get('/financeiro/titulos/{id}/extrato', [FinanceiroController::class, 'extratoDoTitulo'])->whereNumber('id')->middleware('perm:financeiro.ler');
        Route::post('/financeiro/titulos/{id}/vincular', [FinanceiroController::class, 'vincularTitulo'])->whereNumber('id')->middleware('perm:financeiro.escrever');
        Route::get('/financeiro/nfe-pendentes', [FinanceiroController::class, 'nfePendentes'])->middleware('perm:financeiro.ler');
        Route::post('/financeiro/nfe/{id}/pagar', [FinanceiroController::class, 'pagarNfe'])->whereNumber('id')->middleware('perm:financeiro.escrever');
        Route::get('/financeiro/contas', [FinanceiroController::class, 'contas'])->middleware('perm:financeiro.ler');
        Route::post('/financeiro/contas', [FinanceiroController::class, 'criarConta'])->middleware('perm:financeiro.escrever');
        Route::get('/financeiro/movimentos', [FinanceiroController::class, 'movimentos'])->middleware('perm:financeiro.ler');
        Route::post('/financeiro/movimentos', [FinanceiroController::class, 'movimentoManual'])->middleware('perm:financeiro.escrever');
        Route::post('/financeiro/contas/{id}/ofx', [FinanceiroController::class, 'importarOfx'])->whereNumber('id')->middleware('perm:financeiro.escrever');
        Route::post('/financeiro/contas/{id}/extrato-inter', [FinanceiroController::class, 'extratoInter'])->whereNumber('id')->middleware(['perm:financeiro.escrever', 'throttle:consulta-externa']);
        Route::get('/financeiro/movimentos/{id}/sugestoes', [FinanceiroController::class, 'sugestoes'])->whereNumber('id')->middleware('perm:financeiro.ler');
        Route::get('/financeiro/movimentos/{id}/titulos', [FinanceiroController::class, 'candidatosTitulos'])->whereNumber('id')->middleware('perm:financeiro.ler');
        Route::get('/financeiro/movimentos/{id}/recebimento', [FinanceiroController::class, 'recebimento'])->whereNumber('id')->middleware('perm:financeiro.escrever');
        Route::post('/financeiro/movimentos/{id}/conciliar', [FinanceiroController::class, 'conciliar'])->whereNumber('id')->middleware('perm:financeiro.escrever');
        Route::post('/financeiro/movimentos/{id}/ignorar', [FinanceiroController::class, 'ignorarMovimento'])->whereNumber('id')->middleware('perm:financeiro.escrever');
        Route::post('/financeiro/movimentos/{id}/desfazer', [FinanceiroController::class, 'desfazerMovimento'])->whereNumber('id')->middleware('perm:financeiro.escrever');
        Route::get('/financeiro/resultado', [FinanceiroController::class, 'resultado'])->middleware('perm:financeiro.ler');

        Route::get('/nfse-tomadas', [FinanceiroController::class, 'nfseIndex'])->middleware('perm:entradas.ler,financeiro.ler');
        Route::post('/nfse-tomadas/sincronizar', [FinanceiroController::class, 'nfseSincronizar'])->middleware(['perm:entradas.conferir,financeiro.escrever', 'throttle:sefaz-acao']);
        Route::post('/nfse-tomadas/upload', [FinanceiroController::class, 'nfseUpload'])->middleware('perm:entradas.conferir,financeiro.escrever');
        Route::get('/nfse-tomadas/{id}/xml', [FinanceiroController::class, 'nfseXml'])->whereNumber('id')->middleware('perm:entradas.ler,financeiro.ler');
        Route::get('/nfse-tomadas/{id}/danfe', [FinanceiroController::class, 'nfseDanfe'])->whereNumber('id')->middleware('perm:entradas.ler,financeiro.ler');
        Route::post('/nfse-tomadas/{id}/lancar', [FinanceiroController::class, 'nfseLancar'])->whereNumber('id')->middleware('perm:entradas.conferir,financeiro.escrever');
        Route::post('/nfse-tomadas/{id}/ignorar', [FinanceiroController::class, 'nfseIgnorar'])->whereNumber('id')->middleware('perm:entradas.conferir,financeiro.escrever');
        Route::post('/nfse-tomadas/{id}/desfazer', [FinanceiroController::class, 'nfseDesfazer'])->whereNumber('id')->middleware('perm:entradas.conferir,financeiro.escrever');

        Route::get('/auditoria', [AuditoriaController::class, 'index'])->middleware('perm:auditoria.ler');

        // Backlog da instalação — só leitura na API; escrita por comando (ADR-031)
        Route::get('/backlog', [BacklogController::class, 'index'])->middleware('perm:backlog.ler');
        Route::get('/backlog/serie', [BacklogController::class, 'serie'])
            ->middleware(['perm:backlog.ler', 'throttle:60,1']);
    });
});
