import nodemailer from 'nodemailer';
import type { Transporter } from 'nodemailer';
import { eq } from 'drizzle-orm';
import type { AppConfig } from '@nfse/shared';
import { NotFoundError, createLogger, emailValidoConfig, isMailSmtpReady } from '@nfse/shared';
import { parseNfseXml } from '@nfse/xml';
import type { Database } from './db/index.js';
import { schema } from './db/index.js';
import type { AuditLogger } from './repositories.js';
import type { NfseService } from './nfse-service.js';

const log = createLogger('nfse-email');

export type EmailEnvioMotivo =
  | 'desligado'
  | 'mailer_indisponivel'
  | 'sem_email_cadastro'
  | 'sem_xml'
  | 'danfse_indisponivel'
  | 'falha_envio'
  | null;

export interface NfseEmailPreview {
  podeEnviar: boolean;
  destino: string | null;
  motivo: EmailEnvioMotivo;
  fonteDestino: 'xml' | 'cadastro' | null;
  tomadorNome: string | null;
  tomadorCpfCnpj: string | null;
  chaveAcesso: string;
  situacao: string;
  valorServico: number;
  fromAddress: string | null;
  anexos: string[];
}

export interface NfseEmailEnvioResult {
  enviado: boolean;
  destino: string | null;
  motivo: EmailEnvioMotivo;
  fonteDestino: 'xml' | 'cadastro' | null;
  tomadorNome: string | null;
  messageId?: string;
}

/** Identidade TRIGGER (www.triggerti.com) — alinhada ao e-mail do ORC (#1a3568). */
const BRAND = {
  navy: '#1a3568',
  bg: '#f4f4f5',
  card: '#ffffff',
  border: '#e7e5e4',
  text: '#1c1917',
  muted: '#78716c',
  footer: '#a8a29e',
  site: 'https://www.triggerti.com',
  vendor: 'TRIGGER',
  vendorFull: 'TRIGGER Data Intelligence',
} as const;

function formatCurrencyBr(value: number): string {
  return new Intl.NumberFormat('pt-BR', { style: 'currency', currency: 'BRL' }).format(value);
}

function formatChaveBlocos(chave: string): string {
  const d = chave.replace(/\D/g, '');
  if (d.length !== 50) return chave;
  return d.match(/.{1,4}/g)?.join(' ') ?? chave;
}

function labelSituacao(situacao: string): string {
  const map: Record<string, string> = {
    AUTORIZADA: 'Autorizada',
    CANCELADA: 'Cancelada',
    SUBSTITUIDA: 'Substituída',
  };
  return map[situacao] ?? situacao;
}

export function emailValido(email: string | undefined | null): string | null {
  return emailValidoConfig(email);
}

/** Assunto + corpos (texto/HTML) — tom fiscal limpo, identidade TRIGGER. */
export function montarMensagemNfseEmail(params: {
  emitenteRazaoSocial: string;
  chaveAcesso: string;
  valorServico: number;
  situacao: string;
}): { subject: string; text: string; html: string } {
  const emitente = params.emitenteRazaoSocial.trim() || BRAND.vendorFull;
  const chaveFmt = formatChaveBlocos(params.chaveAcesso);
  const valorFmt = formatCurrencyBr(params.valorServico);
  const situacaoLabel = labelSituacao(params.situacao);

  const subject = `NFS-e · ${emitente} · ${valorFmt}`;

  const text = [
    'Prezados,',
    '',
    'Encaminhamos a Nota Fiscal de Serviços eletrônica (NFS-e) referente ao serviço prestado, com os documentos em anexo:',
    '• DANFSe (PDF)',
    '• XML da NFS-e',
    '',
    `Chave de acesso: ${chaveFmt}`,
    `Valor do serviço: ${valorFmt}`,
    `Situação: ${situacaoLabel}`,
    '',
    'Em caso de dúvidas sobre esta nota, responda este e-mail.',
    '',
    'Atenciosamente,',
    emitente,
    '',
    `—`,
    `${emitente} · Powered by ${BRAND.vendor}`,
    BRAND.site,
  ].join('\n');

  const html = `<!DOCTYPE html>
<html lang="pt-BR">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>${escapeHtml(subject)}</title>
</head>
<body style="margin:0;padding:0;background:${BRAND.bg};font-family:Segoe UI,Roboto,Helvetica,Arial,sans-serif;color:${BRAND.text};">
  <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:${BRAND.bg};padding:28px 12px;">
    <tr>
      <td align="center">
        <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:560px;background:${BRAND.card};border-radius:4px;overflow:hidden;border:1px solid ${BRAND.border};">
          <tr>
            <td style="height:4px;background:${BRAND.navy};font-size:0;line-height:0;">&nbsp;</td>
          </tr>
          <tr>
            <td style="padding:32px 32px 8px;font-size:15px;line-height:1.55;">
              <p style="margin:0 0 18px;">Prezados,</p>
              <p style="margin:0 0 18px;">
                Encaminhamos a <strong>Nota Fiscal de Serviços eletrônica (NFS-e)</strong>
                referente ao serviço prestado, com os documentos em anexo:
              </p>
              <ul style="margin:0 0 18px;padding-left:20px;color:${BRAND.text};">
                <li style="margin:0 0 6px;"><strong>DANFSe</strong> (PDF)</li>
                <li style="margin:0;"><strong>XML</strong> da NFS-e</li>
              </ul>
              <table role="presentation" cellspacing="0" cellpadding="0" style="width:100%;border-collapse:collapse;font-size:14px;margin:0 0 8px;">
                <tr>
                  <td style="padding:6px 12px 6px 0;color:${BRAND.muted};width:140px;vertical-align:top;">Chave de acesso</td>
                  <td style="padding:6px 0;font-family:ui-monospace,Consolas,monospace;font-size:12px;word-break:break-all;">${escapeHtml(chaveFmt)}</td>
                </tr>
                <tr>
                  <td style="padding:6px 12px 6px 0;color:${BRAND.muted};vertical-align:top;">Valor do serviço</td>
                  <td style="padding:6px 0;"><strong>${escapeHtml(valorFmt)}</strong></td>
                </tr>
                <tr>
                  <td style="padding:6px 12px 6px 0;color:${BRAND.muted};vertical-align:top;">Situação</td>
                  <td style="padding:6px 0;">${escapeHtml(situacaoLabel)}</td>
                </tr>
              </table>
              <p style="margin:20px 0 0;font-size:14px;color:#44403c;">
                Em caso de dúvidas sobre esta nota, responda este e-mail.
              </p>
              <p style="margin:20px 0 0;font-size:14px;color:#44403c;">
                Atenciosamente,<br>
                <strong>${escapeHtml(emitente)}</strong>
              </p>
            </td>
          </tr>
          <tr>
            <td style="padding:16px 32px 24px;font-size:11px;color:${BRAND.footer};border-top:1px solid #f5f5f4;">
              ${escapeHtml(emitente)} · Powered by ${BRAND.vendor}
              · <a href="${BRAND.site}" style="color:${BRAND.navy};text-decoration:none;">${BRAND.site.replace(/^https:\/\//, '')}</a>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>`;

  return { subject, text, html };
}

/**
 * Resolve destino oficial: e-mail da NFS-e (XML) → cadastro do tomador (CPF/CNPJ).
 * Sem endereço avulso — mesma disciplina do ORC (destino = cadastro).
 */
export async function resolverDestinoTomador(
  db: Database,
  xml: string,
  chave: string,
): Promise<{
  destino: string | null;
  fonte: 'xml' | 'cadastro' | null;
  tomadorNome: string | null;
  tomadorCpfCnpj: string | null;
}> {
  const doc = parseNfseXml(xml, chave);
  const cpfCnpj = (doc.tomador.cnpj ?? doc.tomador.cpf ?? '').replace(/\D/g, '') || null;
  const tomadorNome = doc.tomador.razaoSocial?.trim() || null;

  const viaXml = emailValido(doc.tomador.email);
  if (viaXml) {
    return { destino: viaXml, fonte: 'xml', tomadorNome, tomadorCpfCnpj: cpfCnpj };
  }

  if (cpfCnpj) {
    const rows = await db
      .select({ email: schema.tomadorCadastro.email, razaoSocial: schema.tomadorCadastro.razaoSocial })
      .from(schema.tomadorCadastro)
      .where(eq(schema.tomadorCadastro.cpfCnpj, cpfCnpj))
      .limit(1);
    const viaCadastro = emailValido(rows[0]?.email);
    if (viaCadastro) {
      return {
        destino: viaCadastro,
        fonte: 'cadastro',
        tomadorNome: tomadorNome ?? rows[0]?.razaoSocial?.trim() ?? null,
        tomadorCpfCnpj: cpfCnpj,
      };
    }
  }

  return { destino: null, fonte: null, tomadorNome, tomadorCpfCnpj: cpfCnpj };
}

export class NfseEmailService {
  private transporter: Transporter | null = null;

  constructor(
    private readonly db: Database,
    private readonly nfseService: NfseService,
    private readonly audit: AuditLogger,
    private readonly config: AppConfig,
  ) {}

  mailStatus(): { mailer: string; smtpPronto: boolean; envioTomadorHabilitado: boolean } {
    return {
      mailer: this.config.mailMailer,
      smtpPronto: isMailSmtpReady(this.config) || this.config.mailMailer === 'log',
      envioTomadorHabilitado: this.config.emailTomadorEnabled,
    };
  }

  async preview(chave: string): Promise<NfseEmailPreview> {
    const nfse = await this.nfseService.consultar(chave);
    const anexos = [`DANFSe_${chave}.pdf`, `NFSe_${chave}.xml`];
    const fromAddress = emailValido(this.config.mailFromAddress);

    const base = {
      chaveAcesso: chave,
      situacao: nfse.situacao,
      valorServico: nfse.valorServico,
      fromAddress,
      anexos,
    };

    if (!this.config.emailTomadorEnabled) {
      return {
        ...base,
        podeEnviar: false,
        destino: null,
        motivo: 'desligado',
        fonteDestino: null,
        tomadorNome: null,
        tomadorCpfCnpj: null,
      };
    }

    if (this.config.mailMailer === 'off' || (this.config.mailMailer === 'smtp' && !isMailSmtpReady(this.config))) {
      return {
        ...base,
        podeEnviar: false,
        destino: null,
        motivo: 'mailer_indisponivel',
        fonteDestino: null,
        tomadorNome: null,
        tomadorCpfCnpj: null,
      };
    }

    if (!nfse.xml) {
      return {
        ...base,
        podeEnviar: false,
        destino: null,
        motivo: 'sem_xml',
        fonteDestino: null,
        tomadorNome: null,
        tomadorCpfCnpj: null,
      };
    }

    const resolved = await resolverDestinoTomador(this.db, nfse.xml, chave);
    if (!resolved.destino) {
      return {
        ...base,
        podeEnviar: false,
        destino: null,
        motivo: 'sem_email_cadastro',
        fonteDestino: null,
        tomadorNome: resolved.tomadorNome,
        tomadorCpfCnpj: resolved.tomadorCpfCnpj,
      };
    }

    return {
      ...base,
      podeEnviar: true,
      destino: resolved.destino,
      motivo: null,
      fonteDestino: resolved.fonte,
      tomadorNome: resolved.tomadorNome,
      tomadorCpfCnpj: resolved.tomadorCpfCnpj,
    };
  }

  async enviar(chave: string, ip?: string): Promise<NfseEmailEnvioResult> {
    const preview = await this.preview(chave);
    if (!preview.podeEnviar || !preview.destino) {
      return {
        enviado: false,
        destino: preview.destino,
        motivo: preview.motivo,
        fonteDestino: preview.fonteDestino,
        tomadorNome: preview.tomadorNome,
      };
    }

    let xml: string;
    try {
      xml = await this.nfseService.getXml(chave);
    } catch {
      return {
        enviado: false,
        destino: preview.destino,
        motivo: 'sem_xml',
        fonteDestino: preview.fonteDestino,
        tomadorNome: preview.tomadorNome,
      };
    }

    let pdf: Buffer;
    try {
      pdf = await this.fetchDanfsePdf(chave);
    } catch (err) {
      log.warn({ chave, err }, 'danfse indisponível para envio');
      return {
        enviado: false,
        destino: preview.destino,
        motivo: 'danfse_indisponivel',
        fonteDestino: preview.fonteDestino,
        tomadorNome: preview.tomadorNome,
      };
    }

    const emitente = this.nfseService.emitenteInfo();
    const mensagem = montarMensagemNfseEmail({
      emitenteRazaoSocial: emitente.razaoSocial,
      chaveAcesso: chave,
      valorServico: preview.valorServico,
      situacao: preview.situacao,
    });

    try {
      const messageId = await this.dispatchMail({
        to: preview.destino,
        subject: mensagem.subject,
        text: mensagem.text,
        html: mensagem.html,
        attachments: [
          { filename: `DANFSe_${chave}.pdf`, content: pdf, contentType: 'application/pdf' },
          { filename: `NFSe_${chave}.xml`, content: Buffer.from(xml, 'utf8'), contentType: 'application/xml' },
        ],
      });

      await this.audit.log({
        action: 'NFSE_EMAIL_TOMADOR',
        entity: 'nfse',
        entityId: chave,
        metadata: {
          destino: preview.destino,
          fonteDestino: preview.fonteDestino,
          enviado: true,
          messageId,
        },
        ip,
      });

      return {
        enviado: true,
        destino: preview.destino,
        motivo: null,
        fonteDestino: preview.fonteDestino,
        tomadorNome: preview.tomadorNome,
        messageId,
      };
    } catch (err) {
      log.warn({ chave, destino: preview.destino, err }, 'falha envio e-mail tomador');
      await this.audit.log({
        action: 'NFSE_EMAIL_TOMADOR',
        entity: 'nfse',
        entityId: chave,
        metadata: {
          destino: preview.destino,
          fonteDestino: preview.fonteDestino,
          enviado: false,
          motivo: 'falha_envio',
          erro: err instanceof Error ? err.message : 'unknown',
        },
        ip,
      });

      return {
        enviado: false,
        destino: preview.destino,
        motivo: 'falha_envio',
        fonteDestino: preview.fonteDestino,
        tomadorNome: preview.tomadorNome,
      };
    }
  }

  private async fetchDanfsePdf(chave: string): Promise<Buffer> {
    const base = this.config.danfseUrl.replace(/\/$/, '');
    const response = await fetch(`${base}/generate/${chave}`);
    if (!response.ok) {
      throw new NotFoundError('DANFSe', chave);
    }
    return Buffer.from(await response.arrayBuffer());
  }

  private getTransporter(): Transporter {
    if (this.transporter) return this.transporter;

    if (this.config.mailMailer === 'log') {
      this.transporter = nodemailer.createTransport({ jsonTransport: true });
      return this.transporter;
    }

    this.transporter = nodemailer.createTransport({
      host: this.config.mailHost,
      port: this.config.mailPort,
      secure: this.config.mailPort === 465,
      auth: {
        user: this.config.mailUsername,
        pass: this.config.mailPassword,
      },
    });
    return this.transporter;
  }

  private async dispatchMail(params: {
    to: string;
    subject: string;
    text: string;
    html: string;
    attachments: { filename: string; content: Buffer; contentType: string }[];
  }): Promise<string | undefined> {
    const fromAddress = emailValido(this.config.mailFromAddress);
    if (!fromAddress && this.config.mailMailer === 'smtp') {
      throw new Error('MAIL_FROM_ADDRESS inválido');
    }

    const info = await this.getTransporter().sendMail({
      from: {
        name: this.config.mailFromName || BRAND.vendorFull,
        address: fromAddress ?? this.config.mailUsername ?? 'noreply@localhost',
      },
      to: params.to,
      subject: params.subject,
      text: params.text,
      html: params.html,
      attachments: params.attachments,
    });

    if (this.config.mailMailer === 'log') {
      log.info({ to: params.to, subject: params.subject, messageId: info.messageId }, 'e-mail (log transport)');
    }

    return info.messageId;
  }
}

function escapeHtml(value: string): string {
  return value
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}
