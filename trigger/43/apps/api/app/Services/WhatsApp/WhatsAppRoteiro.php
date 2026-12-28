<?php

namespace App\Services\WhatsApp;

use App\Models\Empresa;
use App\Models\Parceiro;
use App\Models\WhatsAppConversa;
use App\Services\Consulta\BrasilApiClient;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Roteiro do atendimento. Cada chamada consome uma mensagem do cliente
 * e devolve a próxima pergunta.
 */
class WhatsAppRoteiro
{
    private const CAMPOS_ENDERECO = ['cep', 'logradouro', 'numero', 'complemento', 'bairro', 'municipio', 'uf', 'ibge'];

    /** @var array<string, mixed> */
    private array $e = [];

    /** @var array<string, mixed> */
    private array $ia = [];

    private string $passo = 'inicio';

    private string $empresaNome = '';

    private Empresa $empresa;

    private WhatsAppConversa $conversa;

    private bool $humano = false;

    public function __construct(
        private readonly WhatsAppParceiroService $parceiros,
        private readonly BrasilApiClient $consulta,
    ) {}

    /**
     * @param  array<string, mixed>  $ia
     * @param  array{path: string, mime: string, nome: string}|null  $arte
     * @return array{passo: string, estado: array<string, mixed>, resposta: string|null, humano: bool, gravar: bool}
     */
    public function avancar(Empresa $empresa, WhatsAppConversa $conversa, string $texto, ?array $arte, array $ia): array
    {
        $this->empresa = $empresa;
        $this->conversa = $conversa;
        $this->empresaNome = (string) ($empresa->nome_fantasia ?: $empresa->razao_social);
        $this->passo = $conversa->passo ?: 'inicio';
        $this->e = is_array($conversa->estado) ? $conversa->estado : [];
        $this->ia = $ia;
        $this->humano = false;
        $texto = trim($texto);

        $gravar = false;
        if ($this->passo !== 'contato' && $this->passo !== 'razao_social'
            && (WhatsAppTexto::querHumano($texto) || ($ia['intencao'] ?? null) === 'humano')) {
            $resposta = $this->chamarEquipe();
        } else {
            if ($arte !== null) {
                $this->e['arte'] = $arte;
                unset($this->e['arte_link'], $this->e['arte_pendente']);
            }
            if (in_array($this->passo, ['inicio', 'intencao', 'uso', 'tamanho', 'arte', 'quantidade'], true)) {
                $this->adiantar($texto);
            }
            $anterior = $this->passo;
            $resposta = $this->responder($texto, $arte !== null);
            if ($this->passo !== $anterior) {
                unset($this->e['falhas']);
            }
            if ($this->passo === 'gravar') {
                $gravar = true;
            }
        }

        return [
            'passo' => $this->passo,
            'estado' => $this->e,
            'resposta' => $resposta,
            'humano' => $this->humano,
            'gravar' => $gravar,
        ];
    }

    private function responder(string $texto, bool $temArte): ?string
    {
        $t = WhatsAppTexto::normalizar($texto);

        switch ($this->passo) {
            case 'inicio':
                return $this->iniciar($texto);

            case 'escolher_parceiro':
                $opcoes = $this->e['opcoes'] ?? [];
                $i = $this->escolha($texto, count($opcoes));
                if ($i === null) {
                    return $this->falha('Me diga o número da empresa na lista, por favor.');
                }
                $this->definirParceiro($opcoes[$i]);

                return $this->menuExistente();

            case 'menu_existente':
                if (str_contains($t, 'repet') || str_contains($t, 'de novo') || $t === '1' || ($this->ia['intencao'] ?? null) === 'repetir') {
                    return $this->listarRecentes();
                }
                if ($t === '2' || str_contains($t, 'nov') || str_contains($t, 'orc') || ($this->ia['intencao'] ?? null) === 'orcamento') {
                    return 'Combinado! '.$this->proximo();
                }
                if ($t === '3' || WhatsAppTexto::outroAssunto($texto) || ($this->ia['intencao'] ?? null) === 'outro') {
                    return $this->chamarEquipe();
                }

                return $this->falha('Pode responder com o número: 1 para repetir um pedido, 2 para uma etiqueta nova ou 3 para falar com a equipe.');

            case 'escolher_repeticao':
                $recentes = $this->e['recentes'] ?? [];
                $i = $this->escolha($texto, count($recentes));
                if ($i === null) {
                    return $this->falha('Me diga o número do pedido na lista, por favor.');
                }
                $item = $recentes[$i];
                $this->e['repeticao'] = $item;
                $this->e['uso_etiqueta'] = 'Repetição de '.$item['codigo'];
                $this->e['tamanho_texto'] = $item['medida'];
                $this->e['arte_pendente'] = 'mesma do pedido anterior';
                $this->passo = 'confirma_repeticao';

                return "Vamos repetir o {$item['codigo']} ({$item['medida']}). Mantém a mesma etiqueta e a mesma quantidade? Se algo mudou, é só me contar.";

            case 'confirma_repeticao':
                $item = $this->e['repeticao'] ?? [];
                if ($temArte) {
                    $this->e['uso_etiqueta'] = 'Repetição de '.$item['codigo'].' com arte nova';

                    return 'Recebi a arte nova. '.$this->proximo();
                }
                $qtd = $this->lerQuantidade($texto, false);
                if ($qtd !== null) {
                    return $this->aplicarQuantidade($qtd);
                }
                if ($this->sim($texto)) {
                    $unidades = (int) ($item['quantidade'] ?? 0);
                    if ($unidades <= 0) {
                        return $this->proximo();
                    }

                    return $this->aplicarQuantidade(WhatsAppTexto::unidades($unidades), false);
                }
                if ($this->nao($texto) && mb_strlen($texto) < 12) {
                    $this->passo = 'mudanca_repeticao';

                    return 'O que mudou? Pode mandar a nova quantidade ou a nova arte.';
                }
                $this->e['uso_etiqueta'] = mb_substr('Repetição de '.$item['codigo'].'. Mudança: '.$texto, 0, 500);

                return 'Anotei a mudança. '.$this->proximo();

            case 'mudanca_repeticao':
                $item = $this->e['repeticao'] ?? [];
                if ($temArte) {
                    $this->e['uso_etiqueta'] = 'Repetição de '.$item['codigo'].' com arte nova';
                    $unidades = (int) ($item['quantidade'] ?? 0);

                    return 'Recebi a arte nova. '.($unidades > 0 ? $this->aplicarQuantidade(WhatsAppTexto::unidades($unidades), false) : $this->proximo());
                }
                $qtd = $this->lerQuantidade($texto, true);
                if ($qtd !== null) {
                    return $this->aplicarQuantidade($qtd);
                }
                if (mb_strlen($texto) < 3) {
                    return $this->falha('Me conta o que mudou nesse pedido.');
                }
                $this->e['uso_etiqueta'] = mb_substr('Repetição de '.$item['codigo'].'. Mudança: '.$texto, 0, 500);

                return 'Anotei a mudança. '.$this->proximo();

            case 'intencao':
                if ($this->nao($texto) || WhatsAppTexto::outroAssunto($texto) || ($this->ia['intencao'] ?? null) === 'outro') {
                    return $this->chamarEquipe();
                }
                if ($this->sim($texto) || $temArte || str_contains($t, 'orc') || str_contains($t, 'etiqueta')
                    || ($this->ia['intencao'] ?? null) === 'orcamento' || ! empty($this->e['tamanho_texto'])) {
                    return 'Ótimo! '.$this->proximo();
                }

                return $this->falha('Você gostaria de um orçamento de etiquetas? Responda sim ou não.');

            case 'uso':
                if (mb_strlen($texto) < 3) {
                    return $this->falha('Me conta um pouco sobre onde essa etiqueta vai ser usada.');
                }
                $uso = $this->ia['uso'] ?? null;
                $this->e['uso_etiqueta'] = mb_substr(is_string($uso) && mb_strlen($uso) >= 3 ? $uso : $texto, 0, 500);

                return $this->proximo();

            case 'tamanho':
                $tam = WhatsAppTexto::tamanho($texto) ?? WhatsAppTexto::tamanho((string) ($this->ia['tamanho'] ?? ''));
                if ($tam === null) {
                    return $this->falha('Não consegui entender a medida. Pode mandar largura x altura, por exemplo 10x12 cm?');
                }
                $this->e = array_merge($this->e, $tam);

                return $this->proximo();

            case 'arte':
                if ($temArte) {
                    return 'Recebi a arte. '.$this->proximo();
                }
                $link = WhatsAppTexto::link($texto);
                if ($link !== null) {
                    $this->e['arte_link'] = $link;

                    return 'Anotei o link. '.$this->proximo();
                }
                if ($this->nao($texto) || preg_match('/\b(depois|nao tenho|sem arte|ainda nao|pular)\b/', $t)) {
                    $this->e['arte_pendente'] = 'pendente';

                    return 'Sem problema, a arte pode vir depois. '.$this->proximo();
                }

                return $this->falha('Envie a arte como foto ou PDF aqui na conversa. Se ainda não tiver, responda "depois".');

            case 'quantidade':
                $qtd = $this->lerQuantidade($texto, true);
                if ($qtd === null) {
                    return $this->falha('Quantos rolos você precisa? Cada rolo tem 1.000 etiquetas.');
                }

                return $this->aplicarQuantidade($qtd);

            case 'confirma_quantidade':
                if ($this->sim($texto)) {
                    $this->e['quantidade_rolos'] = (int) $this->e['quantidade_sugerida'];
                    unset($this->e['quantidade_sugerida']);

                    return $this->proximo();
                }
                $qtd = $this->lerQuantidade($texto, true);
                unset($this->e['quantidade_sugerida']);
                if ($qtd !== null) {
                    return $this->aplicarQuantidade($qtd);
                }
                $this->passo = 'quantidade';

                return 'Tudo bem. Quantos rolos você prefere? O mínimo é '.PreOrcamentoService::MIN_ROLOS.'.';

            case 'tipo_pessoa':
                $doc = WhatsAppTexto::documento($texto);
                if ($doc !== null) {
                    return $this->aplicarDocumento($doc);
                }
                $tipo = WhatsAppTexto::tipoPessoa($texto) ?? $this->iaOpcao('tipo_pessoa', ['PF', 'PJ']);
                if ($tipo === null) {
                    return $this->falha('O cadastro é de pessoa física (CPF) ou de empresa (CNPJ)?');
                }
                $this->e['tipo_pessoa'] = $tipo;
                $this->passo = 'documento';

                return $tipo === 'PF' ? 'Qual é o CPF?' : 'Qual é o CNPJ?';

            case 'documento':
                $doc = WhatsAppTexto::documento($texto);
                if ($doc === null) {
                    $rotulo = ($this->e['tipo_pessoa'] ?? '') === 'PF' ? 'CPF' : 'CNPJ';

                    return $this->falha("Esse {$rotulo} não parece válido. Pode conferir e enviar de novo?");
                }

                return $this->aplicarDocumento($doc);

            case 'confirma_cnpj':
                if (! $this->sim($texto) && ! $this->nao($texto)) {
                    return $this->falha('Os dados estão certos? Responda sim ou não.');
                }
                $dados = $this->e['consulta'] ?? [];
                unset($this->e['consulta']);
                $this->e['razao_social'] = $dados['razao_social'] ?? null;
                if ($this->sim($texto)) {
                    $this->copiarEndereco($dados);

                    return $this->proximo();
                }
                $this->passo = 'cep';

                return 'Certo. Qual é o CEP do endereço correto?';

            case 'razao_social':
                if (mb_strlen($texto) < 2) {
                    return $this->falha('Qual é o nome da empresa?');
                }
                $this->e['razao_social'] = mb_substr($texto, 0, 255);

                return $this->proximo();

            case 'cep':
                $cep = WhatsAppTexto::cep($texto);
                if ($cep === null) {
                    return $this->falha('O CEP tem 8 números. Pode enviar de novo?');
                }
                $dados = $this->consultarCep($cep);
                if ($dados === null) {
                    return $this->falha('Não encontrei esse CEP. Pode conferir e enviar de novo?');
                }
                $this->e['consulta'] = $dados;
                $this->passo = 'confirma_cep';
                $rua = trim(($dados['logradouro'] ?? '').' '.($dados['bairro'] ? '- '.$dados['bairro'] : ''));

                return 'Encontrei: '.($rua !== '' ? $rua.', ' : '').$dados['municipio'].'/'.$dados['uf'].'. Está certo?';

            case 'confirma_cep':
                if (! $this->sim($texto) && ! $this->nao($texto)) {
                    return $this->falha('O endereço está certo? Responda sim ou não.');
                }
                $dados = $this->e['consulta'] ?? [];
                unset($this->e['consulta']);
                if (! $this->sim($texto)) {
                    $this->passo = 'cep';

                    return 'Pode me enviar o CEP correto?';
                }
                $this->copiarEndereco($dados);

                return $this->proximo();

            case 'logradouro':
                if (mb_strlen($texto) < 3) {
                    return $this->falha('Qual é o nome da rua?');
                }
                $this->e['logradouro'] = mb_substr($texto, 0, 255);

                return $this->proximo();

            case 'numero':
                if ($texto === '') {
                    return $this->falha('Qual é o número do endereço?');
                }
                $this->e['numero'] = mb_substr($texto, 0, 32);

                return $this->proximo();

            case 'complemento':
                $this->e['complemento'] = $this->nao($texto) || $texto === '' ? '' : mb_substr($texto, 0, 255);
                $this->e['complemento_ok'] = true;

                return $this->proximo();

            case 'contato':
                $nome = is_string($this->ia['nome'] ?? null) ? $this->ia['nome'] : $texto;
                if (mb_strlen($nome) < 2 || preg_match('/^\d+$/', $nome)) {
                    return $this->falha('Qual é o nome do responsável pelo contato?');
                }
                $this->e['contato_nome'] = mb_substr($nome, 0, 180);

                return $this->proximo();

            case 'email':
                $email = WhatsAppTexto::email($texto);
                if ($email === null) {
                    return $this->falha('Esse e-mail não parece válido. Pode enviar de novo?');
                }
                $this->e['email'] = $email;

                return $this->proximo();

            case 'confirmar':
                if ($this->sim($texto)) {
                    $this->passo = 'gravar';

                    return null;
                }
                if ($this->nao($texto)) {
                    foreach (['uso_etiqueta', 'tamanho_texto', 'largura_mm', 'altura_mm', 'quantidade_rolos', 'repeticao'] as $campo) {
                        unset($this->e[$campo]);
                    }
                    if (($this->e['arte_pendente'] ?? null) === 'mesma do pedido anterior') {
                        unset($this->e['arte_pendente']);
                    }

                    return 'Vamos refazer os dados da etiqueta. '.$this->proximo();
                }

                return $this->falha('Posso registrar? Responda sim para confirmar ou não para corrigir.');
        }

        return $this->chamarEquipe();
    }

    private function iniciar(string $texto): ?string
    {
        $busca = $this->parceiros->buscarPorWhatsApp($this->empresa, $this->conversa->whatsapp);
        $lista = $busca['parceiros'];

        if ($lista !== []) {
            $comerciais = array_values(array_filter($lista, fn (array $p) => $p['comercial']));
            if ($comerciais === []) {
                // Fornecedor, colaborador etc.: fica com a equipe, sem resposta automática.
                $this->humano = true;
                $this->e['silencioso'] = true;

                return null;
            }
            if (count($comerciais) > 1) {
                $this->e['opcoes'] = array_slice($comerciais, 0, 5);
                $this->passo = 'escolher_parceiro';
                $linhas = [];
                foreach ($this->e['opcoes'] as $i => $p) {
                    $linhas[] = ($i + 1).') '.($p['nome_fantasia'] ?: $p['nome']);
                }

                return "Olá! Aqui é o atendimento automático da {$this->empresaNome}. Sobre qual empresa você quer falar?\n".implode("\n", $linhas);
            }
            $this->definirParceiro($comerciais[0]);
            if (WhatsAppTexto::outroAssunto($texto) || ($this->ia['intencao'] ?? null) === 'outro') {
                return $this->chamarEquipe();
            }
            if (($this->ia['intencao'] ?? null) === 'repetir' || str_contains(WhatsAppTexto::normalizar($texto), 'repet')) {
                return $this->saudacao().' '.$this->listarRecentes();
            }

            return $this->menuExistente();
        }

        if (WhatsAppTexto::outroAssunto($texto) || ($this->ia['intencao'] ?? null) === 'outro') {
            return $this->chamarEquipe();
        }
        $abertura = "Olá! Aqui é o atendimento automático da {$this->empresaNome}. Fazemos etiquetas sob medida.";
        $t = WhatsAppTexto::normalizar($texto);
        if (($this->ia['intencao'] ?? null) === 'orcamento' || str_contains($t, 'orcamento') || ! empty($this->e['tamanho_texto'])) {
            return $abertura.' '.$this->proximo();
        }
        $this->passo = 'intencao';

        return $abertura.' Você quer fazer um orçamento?';
    }

    /**
     * @param  array<string, mixed>  $parceiro
     */
    private function definirParceiro(array $parceiro): void
    {
        unset($this->e['opcoes']);
        $this->e['parceiro'] = $parceiro;
        $this->conversa->parceiro_id = $parceiro['id'];
    }

    private function saudacao(): string
    {
        $p = $this->e['parceiro'] ?? [];
        $nome = trim((string) ($p['contato_nome'] ?? '')) ?: trim((string) $this->conversa->nome_perfil);
        $primeiro = $nome !== '' ? explode(' ', $nome)[0] : '';

        return 'Olá'.($primeiro !== '' ? ', '.$primeiro : '')."! Aqui é o atendimento automático da {$this->empresaNome}.";
    }

    private function menuExistente(): string
    {
        $this->passo = 'menu_existente';

        return $this->saudacao()." Como posso ajudar?\n1) Repetir um pedido\n2) Orçar uma etiqueta nova\n3) Falar com a equipe";
    }

    private function listarRecentes(): string
    {
        $parceiro = Parceiro::query()->where('empresa_id', $this->empresa->id)->find($this->e['parceiro']['id'] ?? 0);
        $recentes = $parceiro ? $this->parceiros->orcamentosRecentes($this->empresa, $parceiro) : [];
        if ($recentes === []) {
            return 'Não encontrei um pedido anterior para repetir, mas posso montar um novo. '.$this->proximo();
        }
        $this->e['recentes'] = $recentes;
        $this->passo = 'escolher_repeticao';
        $linhas = [];
        foreach ($recentes as $i => $r) {
            $qtd = $r['quantidade'] ? ' · '.number_format($r['quantidade'], 0, ',', '.').' etiquetas' : '';
            $linhas[] = ($i + 1).") {$r['codigo']} · {$r['medida']}{$qtd} · {$r['data']}";
        }

        return "Estes são os seus pedidos mais recentes:\n".implode("\n", $linhas)."\nQual você quer repetir?";
    }

    /**
     * Aproveita informações que o cliente mandou antes de serem perguntadas.
     */
    private function adiantar(string $texto): void
    {
        if ($this->passo !== 'tamanho' && empty($this->e['tamanho_texto'])) {
            $tam = WhatsAppTexto::tamanho($texto) ?? WhatsAppTexto::tamanho((string) ($this->ia['tamanho'] ?? ''));
            if ($tam !== null) {
                $this->e = array_merge($this->e, $tam);
            }
        }
        if ($this->passo !== 'quantidade' && empty($this->e['quantidade_rolos'])) {
            $qtd = $this->lerQuantidade($texto, false);
            if ($qtd !== null && $qtd['rolos'] >= PreOrcamentoService::MIN_ROLOS) {
                $this->e['quantidade_rolos'] = $qtd['rolos'];
            }
        }
        if ($this->passo !== 'uso' && empty($this->e['uso_etiqueta']) && is_string($this->ia['uso'] ?? null) && mb_strlen($this->ia['uso']) >= 3) {
            $this->e['uso_etiqueta'] = mb_substr($this->ia['uso'], 0, 500);
        }
        if ($this->passo !== 'arte' && empty($this->e['arte']) && empty($this->e['arte_link'])) {
            $link = WhatsAppTexto::link($texto);
            if ($link !== null) {
                $this->e['arte_link'] = $link;
            }
        }
    }

    private function proximo(): string
    {
        unset($this->e['falhas']);

        if (empty($this->e['uso_etiqueta'])) {
            $this->passo = 'uso';

            return 'Para que você vai usar a etiqueta? Por exemplo, em qual produto ela vai.';
        }
        if (empty($this->e['tamanho_texto'])) {
            $this->passo = 'tamanho';

            return 'Qual é o tamanho da etiqueta? Pode mandar assim: 10x12 cm.';
        }
        if (empty($this->e['arte']) && empty($this->e['arte_link']) && empty($this->e['arte_pendente'])) {
            $this->passo = 'arte';

            return 'Tem a arte da etiqueta? Pode enviar a foto ou o PDF aqui. Se ainda não tiver, responda "depois".';
        }
        if (empty($this->e['quantidade_rolos'])) {
            $this->passo = 'quantidade';

            return 'Quantos rolos você precisa? Cada rolo tem 1.000 etiquetas e o mínimo é '.PreOrcamentoService::MIN_ROLOS.' rolos.';
        }

        $p = $this->e['parceiro'] ?? [];
        $falta = fn (string $campo): bool => empty($this->e[$campo]) && empty($p[$campo]);

        if ($falta('cnpj_cpf')) {
            $this->passo = 'tipo_pessoa';

            return 'Agora vou precisar de alguns dados para o cadastro. É pessoa física (CPF) ou empresa (CNPJ)?';
        }
        if (($this->e['tipo_pessoa'] ?? null) === 'PJ' && empty($this->e['razao_social']) && $p === []) {
            $this->passo = 'razao_social';

            return 'Qual é o nome da empresa?';
        }
        if ($falta('municipio') || $falta('uf')) {
            $this->passo = 'cep';

            return 'Qual é o CEP?';
        }
        if ($falta('logradouro')) {
            $this->passo = 'logradouro';

            return 'Qual é o nome da rua?';
        }
        if ($falta('numero')) {
            $this->passo = 'numero';

            return 'Qual é o número do endereço?';
        }
        if (! empty($this->e['numero']) && empty($this->e['complemento_ok']) && empty($this->e['complemento'])) {
            $this->passo = 'complemento';

            return 'Tem complemento? Se não tiver, responda não.';
        }
        if ($falta('contato_nome') && ($p === [] || ! empty($this->e['cnpj_cpf']))) {
            $this->passo = 'contato';

            return 'Qual é o nome do responsável pelo contato?';
        }
        if ($falta('email')) {
            $this->passo = 'email';

            return 'Qual é o seu e-mail?';
        }

        $this->passo = 'confirmar';

        return $this->resumo();
    }

    /**
     * @param  array{rolos: int, unidades: int|null}|null  $qtd
     */
    private function aplicarQuantidade(?array $qtd, bool $confirmarConversao = true): string
    {
        if ($qtd === null) {
            return $this->proximo();
        }
        $min = PreOrcamentoService::MIN_ROLOS;
        if ($qtd['rolos'] < $min) {
            $this->e['quantidade_sugerida'] = $min;
            $this->passo = 'confirma_quantidade';

            return "O pedido mínimo é de {$min} rolos (10.000 etiquetas). Posso considerar {$min} rolos?";
        }
        if ($confirmarConversao && $qtd['unidades'] !== null) {
            $this->e['quantidade_sugerida'] = $qtd['rolos'];
            $this->passo = 'confirma_quantidade';
            $un = number_format($qtd['unidades'], 0, ',', '.');

            return "{$un} etiquetas dão {$qtd['rolos']} rolos de 1.000. Posso considerar {$qtd['rolos']} rolos?";
        }
        $this->e['quantidade_rolos'] = $qtd['rolos'];

        return $this->proximo();
    }

    private function aplicarDocumento(string $doc): string
    {
        $this->e['cnpj_cpf'] = $doc;
        $this->e['tipo_pessoa'] = strlen($doc) === 11 ? 'PF' : 'PJ';
        $p = $this->e['parceiro'] ?? [];

        $dono = $this->parceiros->buscarPorDocumento($this->empresa, $doc);
        if ($dono !== null && ($dono['id'] ?? null) !== ($p['id'] ?? null)) {
            $this->e['documento_conflito'] = $dono['codigo'];
        }

        if ($this->e['tipo_pessoa'] === 'PJ' && (empty($p['municipio']) || empty($p['logradouro']))) {
            $dados = $this->consultarCnpj($doc);
            if ($dados !== null) {
                $this->e['consulta'] = $dados;
                $this->passo = 'confirma_cnpj';
                $end = trim(($dados['logradouro'] ?? '').', '.($dados['numero'] ?? 's/n'), ', ');

                return "Encontrei estes dados:\n{$dados['razao_social']}\n{$end} - {$dados['municipio']}/{$dados['uf']}\nEstá certo?";
            }
        }

        return $this->proximo();
    }

    /**
     * @return array<string, string|null>|null
     */
    private function consultarCnpj(string $cnpj): ?array
    {
        try {
            $d = $this->consulta->getCnpj($cnpj);
        } catch (Throwable $e) {
            Log::notice('whatsapp.cnpj_falhou', ['erro' => $e->getMessage()]);

            return null;
        }
        $dados = $this->endereco($d);
        $dados['razao_social'] = $this->campo($d['razao_social'] ?? null, 255);
        if (! $dados['razao_social'] || ! $dados['municipio'] || ! $dados['uf']) {
            return null;
        }

        return $dados;
    }

    /**
     * @return array<string, string|null>|null
     */
    private function consultarCep(string $cep): ?array
    {
        try {
            $d = $this->consulta->getCep($cep);
        } catch (Throwable $e) {
            Log::notice('whatsapp.cep_falhou', ['erro' => $e->getMessage()]);

            return null;
        }
        $dados = $this->endereco(['cep' => $cep, 'complemento' => null, 'numero' => null] + $d);
        $dados['complemento'] = null;
        $dados['numero'] = null;

        return $dados['municipio'] && $dados['uf'] ? $dados : null;
    }

    /**
     * @param  array<string, mixed>  $d
     * @return array<string, string|null>
     */
    private function endereco(array $d): array
    {
        $cep = WhatsAppTexto::digitos((string) ($d['cep'] ?? ''));
        $ibge = WhatsAppTexto::digitos((string) ($d['ibge'] ?? ''));
        $uf = strtoupper(trim((string) ($d['uf'] ?? '')));

        return [
            'cep' => strlen($cep) === 8 ? $cep : null,
            'logradouro' => $this->campo($d['logradouro'] ?? null, 255),
            'numero' => $this->campo($d['numero'] ?? null, 32),
            'complemento' => $this->campo($d['complemento'] ?? null, 255),
            'bairro' => $this->campo($d['bairro'] ?? null, 255),
            'municipio' => $this->campo($d['municipio'] ?? $d['localidade'] ?? null, 120),
            'uf' => strlen($uf) === 2 ? $uf : null,
            'ibge' => strlen($ibge) === 7 ? $ibge : null,
        ];
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function copiarEndereco(array $dados): void
    {
        foreach (self::CAMPOS_ENDERECO as $campo) {
            if (! empty($dados[$campo])) {
                $this->e[$campo] = $dados[$campo];
            }
        }
        if (! empty($dados['numero'])) {
            $this->e['complemento_ok'] = true;
        }
    }

    private function campo(mixed $valor, int $max): ?string
    {
        $v = is_scalar($valor) ? trim((string) $valor) : '';

        return $v === '' ? null : mb_substr($v, 0, $max);
    }

    private function resumo(): string
    {
        $p = $this->e['parceiro'] ?? [];
        $rolos = (int) $this->e['quantidade_rolos'];
        $arte = ! empty($this->e['arte']) ? 'recebida' : ($this->e['arte_link'] ?? $this->e['arte_pendente'] ?? 'pendente');
        $linhas = [
            'Confira o seu pedido:',
            'Uso: '.$this->e['uso_etiqueta'],
            'Tamanho: '.$this->e['tamanho_texto'],
            'Quantidade: '.$rolos.' rolos ('.number_format($rolos * PreOrcamentoService::ETIQ_POR_ROLO, 0, ',', '.').' etiquetas)',
            'Arte: '.$arte,
            'Cadastro: '.($p['nome'] ?? $this->e['razao_social'] ?? $this->e['contato_nome'] ?? ''),
        ];
        if (! empty($this->e['cnpj_cpf'])) {
            $linhas[] = (strlen($this->e['cnpj_cpf']) === 11 ? 'CPF: ' : 'CNPJ: ').$this->e['cnpj_cpf'];
        }
        if (! empty($this->e['municipio'])) {
            $linhas[] = 'Endereço: '.($this->e['logradouro'] ?? '').', '.($this->e['numero'] ?? '')
                .(! empty($this->e['complemento']) ? ' '.$this->e['complemento'] : '')
                .' - '.$this->e['municipio'].'/'.$this->e['uf'];
        }
        if (! empty($this->e['contato_nome'])) {
            $linhas[] = 'Contato: '.$this->e['contato_nome'];
        }
        if (! empty($this->e['email'])) {
            $linhas[] = 'E-mail: '.$this->e['email'];
        }
        $linhas[] = '';
        $linhas[] = 'Posso registrar? Responda sim ou não.';

        return implode("\n", $linhas);
    }

    /**
     * @return array{rolos: int, unidades: int|null}|null
     */
    private function lerQuantidade(string $texto, bool $solto): ?array
    {
        $qtd = WhatsAppTexto::quantidade($texto, $solto);
        if ($qtd !== null) {
            return $qtd;
        }
        if (is_numeric($this->ia['rolos'] ?? null)) {
            return WhatsAppTexto::rolos((int) $this->ia['rolos'], null);
        }
        if (is_numeric($this->ia['unidades'] ?? null)) {
            return WhatsAppTexto::unidades((int) $this->ia['unidades']);
        }

        return null;
    }

    private function escolha(string $texto, int $total): ?int
    {
        $n = preg_match('/^\D*(\d{1,2})\D*$/', $texto, $m) ? (int) $m[1] : (int) ($this->ia['escolha'] ?? 0);

        return $n >= 1 && $n <= $total ? $n - 1 : null;
    }

    private function sim(string $texto): bool
    {
        if (WhatsAppTexto::nao($texto)) {
            return false;
        }

        return WhatsAppTexto::sim($texto) || ($this->ia['confirmacao'] ?? null) === 'sim';
    }

    private function nao(string $texto): bool
    {
        if (WhatsAppTexto::sim($texto)) {
            return false;
        }

        return WhatsAppTexto::nao($texto) || in_array($this->ia['confirmacao'] ?? null, ['nao', 'não'], true);
    }

    /**
     * @param  list<string>  $validos
     */
    private function iaOpcao(string $chave, array $validos): ?string
    {
        $v = $this->ia[$chave] ?? null;

        return in_array($v, $validos, true) ? $v : null;
    }

    private function falha(string $mensagem): string
    {
        $this->e['falhas'] = (int) ($this->e['falhas'] ?? 0) + 1;
        if ($this->e['falhas'] >= 3) {
            return $this->chamarEquipe('Não consegui entender direito. ');
        }

        return $mensagem;
    }

    private function chamarEquipe(string $prefixo = ''): string
    {
        $this->humano = true;

        return $prefixo."Vou passar a sua conversa para alguém da equipe da {$this->empresaNome}.";
    }
}
