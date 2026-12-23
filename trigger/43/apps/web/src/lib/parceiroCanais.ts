/**
 * Canais gerais do parceiro como padrão dos campos de mesma finalidade.
 *
 * E-mail → e-mail XML/DANFE e e-mail do contato principal.
 * Telefone → telefone do contato principal. WhatsApp → WhatsApp do contato principal.
 *
 * O destino acompanha a digitação só se, ao entrar no canal geral, estava vazio ou
 * igual a ele. Valor diferente é escolha do usuário e nunca é trocado.
 * Telefone não vira WhatsApp: número fixo ali desviaria o envio da proposta.
 */

export type CanalGeral = 'telefone' | 'whatsapp' | 'email';

type Canais = Record<CanalGeral, string>;

export type ContatoCanais = Canais & { key: string; principal: boolean };

export type FichaCanais<C extends ContatoCanais = ContatoCanais> = Canais & {
  email_xml: string;
  contatos: C[];
};

/** Destinos que acompanham o canal durante uma edição. */
export type VinculoCanal = {
  canal: CanalGeral;
  emailXml: boolean;
  contatoKey: string | null;
};

function normalizar(canal: CanalGeral, valor: string | null | undefined): string {
  const texto = (valor ?? '').trim();
  return canal === 'email' ? texto.toLowerCase() : texto.replace(/\D/g, '');
}

function acompanha(canal: CanalGeral, destino: string, origem: string): boolean {
  const atual = normalizar(canal, destino);
  return atual === '' || atual === normalizar(canal, origem);
}

/**
 * Calculado uma vez, ao entrar no campo. Recalcular a cada tecla sobrescreveria um
 * valor próprio que coincidisse com um trecho digitado (a@x.com → a@x.com.br).
 */
export function vincularCanal(ficha: FichaCanais, canal: CanalGeral): VinculoCanal {
  const origem = ficha[canal];
  const principal = ficha.contatos.find((c) => c.principal) ?? ficha.contatos[0];
  return {
    canal,
    emailXml: canal === 'email' && acompanha(canal, ficha.email_xml, origem),
    contatoKey: principal && acompanha(canal, principal[canal], origem) ? principal.key : null,
  };
}

export function aplicarCanalGeral<C extends ContatoCanais, T extends FichaCanais<C>>(
  ficha: T & { contatos: C[] },
  vinculo: VinculoCanal,
  valor: string,
): T {
  return {
    ...ficha,
    [vinculo.canal]: valor,
    ...(vinculo.emailXml ? { email_xml: valor } : {}),
    contatos: ficha.contatos.map((c) =>
      c.key === vinculo.contatoKey ? { ...c, [vinculo.canal]: valor } : c,
    ),
  };
}

type ContatoGravavel = {
  nome: string;
  funcao: string;
  autorizado_aprovar: boolean;
} & Canais;

/**
 * Contato único, sem nome nem função, que só repete os canais gerais não é uma pessoa.
 * Gravá-lo criaria "Contato 1" e a proposta sairia como "Olá, Contato!"; sem ele, o
 * envio usa os canais gerais e a razão social. Canal geral vazio herda o do contato
 * ao salvar, por isso não conta como diferença.
 */
export function contatoSoRepeteCanais(contatos: ContatoGravavel[], gerais: Canais): boolean {
  if (contatos.length !== 1) return false;
  const [contato] = contatos;
  if (contato.nome.trim() || contato.funcao.trim() || !contato.autorizado_aprovar) return false;
  return (['telefone', 'whatsapp', 'email'] as const).every(
    (canal) =>
      normalizar(canal, gerais[canal]) === '' || acompanha(canal, contato[canal], gerais[canal]),
  );
}
