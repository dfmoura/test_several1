<?php

namespace App\Support;

/**
 * Catálogo canônico ADR-012 (matriz papel × permissão).
 */
final class RbacCatalog
{
    /** @return list<array{codigo: string, descricao: string}> */
    public static function permissions(): array
    {
        return [
            ['codigo' => 'empresa.gerir', 'descricao' => 'Ficha e parâmetros da empresa'],
            ['codigo' => 'a1.gerir', 'descricao' => 'Upload/delete certificado A1'],
            ['codigo' => 'parceiros.ler', 'descricao' => 'Ler parceiros/clientes'],
            ['codigo' => 'parceiros.escrever', 'descricao' => 'Escrever parceiros/clientes'],
            ['codigo' => 'produtos.ler', 'descricao' => 'Ler produtos'],
            ['codigo' => 'produtos.escrever', 'descricao' => 'Escrever produtos'],
            ['codigo' => 'entradas.ler', 'descricao' => 'Ler caixa/XML entrada'],
            ['codigo' => 'entradas.conferir', 'descricao' => 'Confirmar entrada → estoque'],
            ['codigo' => 'estoque.ler', 'descricao' => 'Saldos e movimentos'],
            ['codigo' => 'estoque.escrever', 'descricao' => 'Entrada/saída manual (AJUSTE)'],
            ['codigo' => 'vendas.ler', 'descricao' => 'Ler vendas'],
            ['codigo' => 'vendas.escrever', 'descricao' => 'Criar/confirmar/cancelar vendas'],
            ['codigo' => 'faturamento.escrever', 'descricao' => 'Faturar / emitir / estornar'],
            ['codigo' => 'financeiro.ler', 'descricao' => 'Ler títulos'],
            ['codigo' => 'financeiro.escrever', 'descricao' => 'Baixar títulos'],
            ['codigo' => 'usuarios.gerir', 'descricao' => 'Administrar usuários'],
            ['codigo' => 'auditoria.ler', 'descricao' => 'Ler trilha de auditoria'],
            ['codigo' => 'backlog.ler', 'descricao' => 'Consultar backlog de demandas'],
            // ADR-021 — só papel PLATAFORMA (dono); ADMIN não herda
            ['codigo' => 'plataforma.operar', 'descricao' => 'Console do dono (licença)'],
            ['codigo' => 'plataforma.billing.gerir', 'descricao' => 'Catálogo, verbas e faturas da licença'],
            ['codigo' => 'plataforma.integracoes.gerir', 'descricao' => 'Setup Inter da mensalidade (TRIGGER)'],
        ];
    }

    /** @return list<string> */
    public static function plataformaPermissions(): array
    {
        return array_values(array_filter(
            array_column(self::permissions(), 'codigo'),
            fn (string $c) => str_starts_with($c, 'plataforma.'),
        ));
    }

    /**
     * @return array<string, array{nome: string, is_admin: bool, perms: list<string>}>
     */
    public static function roles(): array
    {
        $erp = array_values(array_filter(
            array_column(self::permissions(), 'codigo'),
            fn (string $c) => ! str_starts_with($c, 'plataforma.'),
        ));
        $plat = self::plataformaPermissions();

        return [
            'ADMIN' => [
                'nome' => 'Administrador',
                'is_admin' => true,
                'perms' => $erp,
            ],
            'PLATAFORMA' => [
                'nome' => 'Dono / plataforma TRIGGER',
                'is_admin' => false,
                'perms' => $plat,
            ],
            'COMPRAS' => [
                'nome' => 'Compras',
                'is_admin' => false,
                'perms' => [
                    'parceiros.ler', 'parceiros.escrever',
                    'produtos.ler', 'produtos.escrever',
                    'entradas.ler', 'entradas.conferir',
                    'estoque.ler', 'estoque.escrever',
                ],
            ],
            'COMERCIAL' => [
                'nome' => 'Comercial',
                'is_admin' => false,
                'perms' => [
                    'parceiros.ler', 'parceiros.escrever',
                    'produtos.ler',
                    'estoque.ler',
                    'vendas.ler', 'vendas.escrever',
                ],
            ],
            'FINANCEIRO' => [
                'nome' => 'Financeiro',
                'is_admin' => false,
                'perms' => [
                    'parceiros.ler',
                    'vendas.ler',
                    'financeiro.ler', 'financeiro.escrever',
                ],
            ],
            'FATURAMENTO' => [
                'nome' => 'Faturamento',
                'is_admin' => false,
                'perms' => [
                    'parceiros.ler',
                    'estoque.ler',
                    'vendas.ler',
                    'faturamento.escrever',
                    'financeiro.ler',
                ],
            ],
            'LEITURA' => [
                'nome' => 'Somente leitura',
                'is_admin' => false,
                'perms' => [
                    'parceiros.ler', 'produtos.ler', 'entradas.ler',
                    'estoque.ler', 'vendas.ler', 'financeiro.ler',
                ],
            ],
            /** Lab: viola SoD de propósito para teste de 403. */
            'SOD_TEST' => [
                'nome' => 'SoD conflito (lab)',
                'is_admin' => false,
                'perms' => [
                    'entradas.ler', 'entradas.conferir',
                    'financeiro.ler', 'financeiro.escrever',
                    'estoque.ler',
                ],
            ],
        ];
    }

    /** @return list<array{0: string, 1: string}> */
    public static function sodPairs(): array
    {
        return [
            ['entradas.conferir', 'financeiro.escrever'],
        ];
    }
}
