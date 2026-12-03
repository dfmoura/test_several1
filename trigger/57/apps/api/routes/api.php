<?php

use App\Http\Controllers\AuditoriaController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\CertificadoA1Controller;
use App\Http\Controllers\ClienteController;
use App\Http\Controllers\ConsultaCepController;
use App\Http\Controllers\ConsultaFiscalController;
use App\Http\Controllers\DfeCaixaController;
use App\Http\Controllers\EmpresaController;
use App\Http\Controllers\EntradaController;
use App\Http\Controllers\EstoqueController;
use App\Http\Controllers\FaturamentoController;
use App\Http\Controllers\FornecedorController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\ProdutoController;
use App\Http\Controllers\VendaController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::get('/health', HealthController::class);

    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::get('/auth/me', [AuthController::class, 'me']);
    Route::post('/auth/logout', [AuthController::class, 'logout'])->middleware('auth:sanctum');

    Route::middleware('auth:sanctum')->group(function (): void {
        Route::get('/empresa', [EmpresaController::class, 'show'])->middleware('perm:empresa.gerir,entradas.ler,vendas.ler,estoque.ler');
        Route::put('/empresa', [EmpresaController::class, 'upsert'])->middleware('perm:empresa.gerir');
        Route::post('/empresa/consultar-cnpj', [EmpresaController::class, 'consultarCnpj'])->middleware('perm:empresa.gerir,parceiros.escrever');
        Route::get('/empresa/aptidao', [EmpresaController::class, 'aptidao'])->middleware('perm:empresa.gerir,entradas.ler,vendas.ler');

        Route::get('/empresa/certificado-a1', [CertificadoA1Controller::class, 'show'])->middleware('perm:a1.gerir,empresa.gerir');
        Route::post('/empresa/certificado-a1', [CertificadoA1Controller::class, 'store'])->middleware('perm:a1.gerir');
        Route::delete('/empresa/certificado-a1', [CertificadoA1Controller::class, 'destroy'])->middleware('perm:a1.gerir');

        Route::get('/entradas', [EntradaController::class, 'index'])->middleware('perm:entradas.ler');
        Route::post('/entradas/upload', [EntradaController::class, 'upload'])->middleware('perm:entradas.ler');
        Route::get('/entradas/caixa/status', [DfeCaixaController::class, 'status'])->middleware('perm:entradas.ler');
        Route::post('/entradas/caixa/sync', [DfeCaixaController::class, 'sync'])->middleware('perm:entradas.ler');
        Route::get('/entradas/{id}', [EntradaController::class, 'show'])->whereNumber('id')->middleware('perm:entradas.ler');
        Route::get('/entradas/{id}/xml', [EntradaController::class, 'xml'])->whereNumber('id')->middleware('perm:entradas.ler');
        Route::post('/entradas/{id}/buscar-xml', [EntradaController::class, 'buscarXml'])->whereNumber('id')->middleware('perm:entradas.ler');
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

        // Catálogos fiscais (seleção inteligente no cadastro de produto)
        Route::prefix('consulta')->middleware('perm:produtos.ler,produtos.escrever')->group(function (): void {
            Route::get('/ncm', [ConsultaFiscalController::class, 'ncm']);
            Route::get('/cest', [ConsultaFiscalController::class, 'cest']);
            Route::get('/csosn', [ConsultaFiscalController::class, 'csosn']);
            Route::get('/cfop', [ConsultaFiscalController::class, 'cfop']);
            Route::get('/cst-icms', [ConsultaFiscalController::class, 'cstIcms']);
            Route::get('/cst-pis-cofins', [ConsultaFiscalController::class, 'cstPisCofins']);
            Route::get('/cst-cbs', [ConsultaFiscalController::class, 'cstCbs']);
            Route::get('/cclass-trib', [ConsultaFiscalController::class, 'cClassTrib']);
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
        Route::post('/clientes/consultar-cnpj', [ClienteController::class, 'consultarCnpj'])->middleware('perm:parceiros.escrever');

        Route::get('/fornecedores', [FornecedorController::class, 'index'])->middleware('perm:parceiros.ler');
        Route::post('/fornecedores', [FornecedorController::class, 'upsert'])->middleware('perm:parceiros.escrever');
        Route::get('/fornecedores/{id}', [FornecedorController::class, 'show'])->whereNumber('id')->middleware('perm:parceiros.ler');
        Route::put('/fornecedores/{id}', [FornecedorController::class, 'upsert'])->whereNumber('id')->middleware('perm:parceiros.escrever');
        Route::post('/fornecedores/consultar-cnpj', [FornecedorController::class, 'consultarCnpj'])->middleware('perm:parceiros.escrever');

        Route::get('/vendas', [VendaController::class, 'index'])->middleware('perm:vendas.ler');
        Route::post('/vendas', [VendaController::class, 'store'])->middleware('perm:vendas.escrever');
        Route::get('/vendas/{id}', [VendaController::class, 'show'])->whereNumber('id')->middleware('perm:vendas.ler');
        Route::put('/vendas/{id}', [VendaController::class, 'update'])->whereNumber('id')->middleware('perm:vendas.escrever');
        Route::post('/vendas/{id}/confirmar', [VendaController::class, 'confirmar'])->whereNumber('id')->middleware('perm:vendas.escrever');
        Route::post('/vendas/{id}/cancelar', [VendaController::class, 'cancelar'])->whereNumber('id')->middleware('perm:vendas.escrever');
        Route::post('/vendas/{id}/faturar/preview', [FaturamentoController::class, 'preview'])->whereNumber('id')->middleware('perm:faturamento.escrever');
        Route::post('/vendas/{id}/faturar', [FaturamentoController::class, 'faturar'])->whereNumber('id')->middleware('perm:faturamento.escrever');

        Route::get('/faturamentos', [FaturamentoController::class, 'index'])->middleware('perm:faturamento.escrever,financeiro.ler,vendas.ler');
        Route::get('/faturamentos/{id}', [FaturamentoController::class, 'show'])->whereNumber('id')->middleware('perm:faturamento.escrever,financeiro.ler,vendas.ler');
        Route::get('/faturamentos/{id}/xml', [FaturamentoController::class, 'xml'])->whereNumber('id')->middleware('perm:faturamento.escrever,financeiro.ler,vendas.ler');
        Route::get('/faturamentos/{id}/danfe', [FaturamentoController::class, 'danfe'])->whereNumber('id')->middleware('perm:faturamento.escrever,financeiro.ler,vendas.ler');
        Route::post('/faturamentos/{id}/estornar', [FaturamentoController::class, 'estornar'])->whereNumber('id')->middleware('perm:faturamento.escrever');
        Route::post('/faturamentos/{id}/emitir-nf', [FaturamentoController::class, 'emitirNf'])->whereNumber('id')->middleware('perm:faturamento.escrever');
        Route::post('/faturamentos/{id}/cancelar-nf', [FaturamentoController::class, 'cancelarNf'])->whereNumber('id')->middleware('perm:faturamento.escrever');
        Route::post('/faturamentos/{id}/carta-correcao', [FaturamentoController::class, 'cartaCorrecao'])->whereNumber('id')->middleware('perm:faturamento.escrever');
        Route::post('/faturamentos/{id}/consultar-sefaz', [FaturamentoController::class, 'consultarSefaz'])->whereNumber('id')->middleware('perm:faturamento.escrever,financeiro.ler,vendas.ler');
        Route::get('/fiscal/status', [FaturamentoController::class, 'fiscalStatus'])->middleware('perm:faturamento.escrever,vendas.ler,empresa.gerir');
        Route::get('/titulos', [FaturamentoController::class, 'titulos'])->middleware('perm:financeiro.ler');
        Route::post('/titulos/{id}/baixar', [FaturamentoController::class, 'baixarTitulo'])->whereNumber('id')->middleware('perm:financeiro.escrever');

        Route::get('/auditoria', [AuditoriaController::class, 'index'])->middleware('perm:auditoria.ler');
    });
});
