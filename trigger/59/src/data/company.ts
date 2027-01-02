import { currentYear, yearsSince } from '../lib/calendar';

export const company = {
  name: 'Reta Etiquetas',
  legalName: 'RLP ETIQUETAS AUTO ADESIVOS LTDA',
  cnpj: '01.423.183/0001-10',
  foundedOn: '1996-09-11',
  city: 'Uberlândia',
  region: 'MG',
  email: 'retaetiquetas@retaetiquetas.com.br',
  hours: 'Seg a Sex: 08h às 18h',
  address: {
    street: 'Av. Marcos de Freitas Costa, 717 A',
    district: 'Daniel Fonseca',
    city: 'Uberlândia',
    region: 'MG',
    postalCode: '38400-328',
    full: 'Av. Marcos de Freitas Costa, 717 A, Daniel Fonseca, Uberlândia/MG, 38400-328',
  },
  phones: {
    landline: {
      display: '(34) 3238-3955',
      tel: '+553432383955',
    },
    landlineAlt: {
      display: '(34) 3219-8987',
      tel: '+553432198987',
    },
    whatsapp: {
      display: '(34) 99180-7742',
      tel: '+5534991807742',
      wa: '5534991807742',
    },
  },
} as const;

export const defaultQuoteMessage = 'Olá! Gostaria de solicitar um orçamento.';

export function yearsInMarket(now = new Date()): number {
  return yearsSince(company.foundedOn, now);
}

export function copyrightYear(now = new Date()): number {
  return currentYear(now);
}

export function whatsappUrl(message = defaultQuoteMessage): string {
  return `https://api.whatsapp.com/send?phone=${company.phones.whatsapp.wa}&text=${encodeURIComponent(message)}`;
}

export function productQuoteMessage(productTitle: string): string {
  return `Olá! Gostaria de um orçamento de ${productTitle}.`;
}
