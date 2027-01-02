export type NavChild = {
  label: string;
  href: string;
};

export type NavItem = {
  label: string;
  href: string;
  children?: NavChild[];
};

export const navigation: NavItem[] = [
  { label: 'Início', href: '/' },
  {
    label: 'Etiquetas',
    href: '/etiquetas-adesivas',
    children: [
      { label: 'Etiquetas Adesivas', href: '/etiquetas-adesivas' },
      { label: 'Etiqueta BOPP', href: '/etiqueta-bopp' },
      { label: 'Etiqueta Couchê', href: '/etiqueta-couche' },
      { label: 'Etiqueta Poliéster', href: '/etiqueta-poliester' },
      { label: 'Etiqueta Térmica', href: '/etiqueta-termica' },
      { label: 'Etiqueta para Congelados', href: '/etiqueta-congelados' },
      { label: 'Etiquetas de Tecido', href: '/etiquetas-de-tecido' },
      { label: 'Etiqueta Argox', href: '/etiqueta-argox' },
      { label: 'Etiqueta Datamax', href: '/etiqueta-datamax' },
      { label: 'Etiqueta Elgin', href: '/etiqueta-elgin' },
      { label: 'Etiqueta Zebra', href: '/etiqueta-zebra' },
    ],
  },
  {
    label: 'Ribbons',
    href: '/ribbons',
    children: [
      { label: 'Todos os Ribbons', href: '/ribbons' },
      { label: 'Ribbon Cera', href: '/ribbon-cera' },
      { label: 'Ribbon Misto', href: '/ribbon-misto' },
      { label: 'Ribbon Resina', href: '/ribbon-resina' },
      { label: 'Ribbon Argox', href: '/ribbon-argox' },
      { label: 'Ribbon Zebra', href: '/ribbon-zebra' },
    ],
  },
  { label: 'Rótulos Adesivos', href: '/rotulos-adesivos' },
  { label: 'Sobre Nós', href: '/sobre-nos' },
  { label: 'Contato', href: '/contato' },
];

export const footerProducts: NavChild[] = [
  { label: 'Etiquetas Adesivas', href: '/etiquetas-adesivas' },
  { label: 'Etiqueta BOPP', href: '/etiqueta-bopp' },
  { label: 'Etiqueta Couchê', href: '/etiqueta-couche' },
  { label: 'Rótulos Adesivos', href: '/rotulos-adesivos' },
  { label: 'Ribbons', href: '/ribbons' },
  { label: 'Etiquetas de Tecido', href: '/etiquetas-de-tecido' },
];

export const groupHref: Record<'Etiquetas' | 'Ribbons' | 'Rótulos', string> = {
  Etiquetas: '/etiquetas-adesivas',
  Ribbons: '/ribbons',
  Rótulos: '/rotulos-adesivos',
};
