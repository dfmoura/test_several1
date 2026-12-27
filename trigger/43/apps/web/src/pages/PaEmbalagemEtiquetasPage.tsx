import { useEffect, useState } from 'react';
import { useParams } from 'react-router-dom';
import QRCode from 'qrcode';
import { PageHeader } from '../components/PageHeader';
import { VoltarLink } from '../components/VoltarLink';
import { api } from '../lib/api';
import { formatDecimalBr } from '../lib/format';
import {
  VOLUME_ETIQUETA_PRINT_HINT,
  enableVolumeEtiquetaPrintMode,
  volumeEtiquetaQrImgSize,
  volumeEtiquetaQrOptions,
} from '../lib/volumeEtiquetaPrint';

type ConteudoCaixa = {
  modelo: string;
  modelo_ordem?: number | null;
  bobinas: number;
  etiquetas: string;
};

type FaceItem = {
  ordem?: number | null;
  descricao?: string | null;
  total_itens?: number | null;
};

type Face = {
  id: number;
  tipo: 'BOBINA' | 'CAIXA';
  familia?: 'PA' | 'ENVIO';
  codigo: string;
  sequencia: number;
  qtde_etiquetas: string;
  qtde_bobinas?: number;
  qtde_rotulo?: string | null;
  tubete?: string | null;
  qr_payload: string;
  pedido?: string | null;
  op?: string | null;
  descricao?: string | null;
  /** Arte do volume (bobina / caixa pura). */
  modelo?: string | null;
  modelo_nome?: string | null;
  modelo_ordem?: number | null;
  modelos_item?: string | null;
  /** Medida · papel · cores · acab. */
  produto?: string | null;
  /** Caixa: título sugerido (mista / pura). */
  hero?: string | null;
  caixa_medida?: string | null;
  caixa_seq?: number | null;
  total_caixas?: number | null;
  total_bobinas?: number | null;
  conteudo?: ConteudoCaixa[];
  conteudo_envio?: Array<{
    tipo: string;
    nome: string;
    codigo?: string | null;
    modelo?: string | null;
    bobinas?: number | null;
    etiquetas?: string | null;
    qtde?: string | null;
    unidade?: string | null;
  }>;
  mista?: boolean;
  item?: FaceItem | null;
};

type EtiquetasPayload = {
  embalagem?: { codigo?: string } | null;
  embalagens?: Array<{ codigo?: string }>;
  pedido?: { id: number; codigo: string } | null;
  bobinas: Face[];
  caixas: Face[];
  faces?: Face[];
};

function identidadeLinha(ln: LinhaFaceConteudo): string {
  const codigo = ln.codigo?.trim() || '';
  const nome = ln.nome.trim();
  if (codigo && nome && nome !== codigo && !nome.startsWith(codigo)) {
    return `${codigo} · ${nome}`;
  }
  return codigo || nome;
}

function formatConteudoEnvio(
  conteudo: Face['conteudo_envio'],
): string | null {
  const linhas = linhasConteudoEnvio(conteudo);
  if (linhas.length === 0) return null;
  return linhas.map((ln) => `${ln.qtde} ${identidadeLinha(ln)}`.trim()).join(' · ');
}

type LinhaFaceConteudo = { qtde: string; nome: string; codigo?: string | null };

function qtdeFaceRevenda(c: NonNullable<Face['conteudo_envio']>[number]): string {
  if (c.qtde == null || String(c.qtde).trim() === '') return '';
  const q = formatDecimalBr(c.qtde, 4, { stripTrailingZeros: true });
  return c.unidade ? `${q} ${c.unidade}` : q;
}

/** Uma linha por item da caixa: quantidade à esquerda, identidade à direita. */
function linhasConteudoEnvio(conteudo: Face['conteudo_envio']): LinhaFaceConteudo[] {
  if (!conteudo || conteudo.length === 0) return [];
  const max = 3;
  const linhas = conteudo.slice(0, max).map((c) => {
    if (c.tipo === 'PA' && (c.modelo || c.nome) && c.bobinas != null) {
      const etiq =
        c.etiquetas != null && String(c.etiquetas).trim() !== '' && Number(c.etiquetas) > 0
          ? `×${formatDecimalBr(c.etiquetas, 0)}`
          : '';
      return {
        qtde: etiq ? `${c.bobinas}${etiq}` : `${c.bobinas} rl`,
        nome: (c.modelo || c.nome).trim(),
      };
    }
    const codigo = c.codigo?.trim() || '';
    const nome = c.nome.trim();
    return {
      qtde: qtdeFaceRevenda(c),
      codigo: codigo && nome && codigo !== nome ? codigo : null,
      nome: nome || codigo,
    };
  });
  const extra = conteudo.length - Math.min(conteudo.length, max);
  if (extra > 0) linhas.push({ qtde: `+${extra}`, nome: extra === 1 ? 'item' : 'itens' });
  return linhas;
}

function linhasConteudoPa(conteudo: ConteudoCaixa[] | undefined): LinhaFaceConteudo[] {
  if (!conteudo || conteudo.length === 0) return [];
  const max = 3;
  const linhas = conteudo.slice(0, max).map((c) => ({
    qtde: `${c.bobinas}×${formatDecimalBr(Number(c.etiquetas), 0)}`,
    nome: c.modelo.trim(),
  }));
  const extra = conteudo.length - linhas.length;
  if (extra > 0) linhas.push({ qtde: `+${extra}`, nome: extra === 1 ? 'modelo' : 'modelos' });
  return linhas;
}

function skuRevendaFace(conteudo: Face['conteudo_envio']): string | null {
  const rev = (conteudo ?? []).filter((c) => c.tipo === 'REVENDA');
  if (rev.length !== 1) return null;
  const codigo = rev[0].codigo?.trim();
  return codigo || null;
}

/** Só índice do item no PED multi — descrição completa já está em produto/modelo. */
function itemCurto(item: FaceItem | null | undefined): string | null {
  if (!item) return null;
  const total = item.total_itens ?? null;
  const ordem = item.ordem ?? null;
  if (ordem == null) return null;
  if (total != null && total > 1) return `${ordem}/${total}`;
  if (total == null || total > 1) return String(ordem);
  return null;
}

/**
 * Etiquetas de identificação BOB/CX — mídia Elgin 50×40.
 * Layout: QR compacto no topo · modelo/produto + meta em largura total.
 */
export function PaEmbalagemEtiquetasPage() {
  const qrImg = volumeEtiquetaQrImgSize();
  const { id, embId, pedidoId } = useParams();
  const [faces, setFaces] = useState<Face[]>([]);
  const [qrs, setQrs] = useState<Record<string, string>>({});
  const [embCodigo, setEmbCodigo] = useState('');
  const [err, setErr] = useState<string | null>(null);
  const [loading, setLoading] = useState(true);

  const voltarTo = pedidoId
    ? `/pedidos/${pedidoId}`
    : id
      ? `/ordens-producao/${id}`
      : '/expedicao';
  const voltarLabel = id && !pedidoId ? 'Voltar à OP' : pedidoId ? 'Voltar ao pedido' : 'Voltar à expedição';

  useEffect(() => enableVolumeEtiquetaPrintMode(), []);

  useEffect(() => {
    void (async () => {
      setLoading(true);
      setErr(null);
      try {
        let resData: EtiquetasPayload | null = null;

        if (pedidoId) {
          if (!/^\d+$/.test(pedidoId)) {
            setErr('Pedido inválido.');
            setFaces([]);
            return;
          }
          const res = await api.get<{ data: EtiquetasPayload }>(
            `/pedidos/${pedidoId}/embalagem/etiquetas`,
          );
          resData = res.data;
          const n = resData.embalagens?.length ?? 0;
          if (n > 1) {
            setEmbCodigo(
              `${resData.pedido?.codigo ?? 'PED'} · ${n} embalagens`,
            );
          } else if (resData.embalagem?.codigo) {
            setEmbCodigo(resData.embalagem.codigo);
          } else if (resData.embalagens?.[0]?.codigo) {
            setEmbCodigo(resData.embalagens[0].codigo);
          } else if (resData.pedido?.codigo) {
            setEmbCodigo(resData.pedido.codigo);
          }
        } else {
          let targetId = embId;
          if (targetId && !/^\d+$/.test(targetId)) {
            setErr('Embalagem inválida. Abra as etiquetas pelo kit da expedição ou pela OP.');
            setFaces([]);
            return;
          }
          if (!targetId && id) {
            const op = await api.get<{
              data: { embalagem?: { id: number; codigo: string } | null };
            }>(`/ordens-producao/${id}`);
            const emb = op.data.embalagem;
            if (!emb?.id) {
              setErr('Confirme a embalagem na OP antes de imprimir.');
              setFaces([]);
              return;
            }
            setEmbCodigo(emb.codigo);
            targetId = String(emb.id);
          }
          if (!targetId || !/^\d+$/.test(targetId)) {
            setErr('Embalagem inválida.');
            setFaces([]);
            return;
          }
          const res = await api.get<{ data: EtiquetasPayload }>(
            `/pa-embalagens/${targetId}/etiquetas`,
          );
          resData = res.data;
          if (resData.embalagem?.codigo) {
            setEmbCodigo(resData.embalagem.codigo);
          }
        }

        if (!resData) {
          setErr('Embalagem inválida.');
          setFaces([]);
          return;
        }

        const all: Face[] =
          resData.faces && resData.faces.length > 0
            ? resData.faces.map((f) => ({
                ...f,
                tipo: f.tipo ?? ('CAIXA' as const),
              }))
            : [
                ...(resData.caixas ?? []).map((c) => ({ ...c, tipo: 'CAIXA' as const })),
                ...(resData.bobinas ?? []).map((b) => ({ ...b, tipo: 'BOBINA' as const })),
              ];
        if (all.length === 0) {
          setErr('Ainda não há etiquetas para imprimir neste pedido. Confirme a embalagem da OP ou as caixas do envio.');
          setFaces([]);
          return;
        }
        setFaces(all);
        const map: Record<string, string> = {};
        await Promise.all(
          all.map(async (f) => {
            map[f.qr_payload] = await QRCode.toDataURL(
              f.qr_payload,
              volumeEtiquetaQrOptions(),
            );
          }),
        );
        setQrs(map);
      } catch (e) {
        setErr(e instanceof Error ? e.message : 'Falha ao carregar etiquetas.');
      } finally {
        setLoading(false);
      }
    })();
  }, [id, embId, pedidoId]);

  return (
    <div className="page">
      <PageHeader
        title="Etiquetas de embalagem"
        description={embCodigo ? `${embCodigo} · ${VOLUME_ETIQUETA_PRINT_HINT}` : VOLUME_ETIQUETA_PRINT_HINT}
        actions={
          <div className="btn-row no-print">
            <VoltarLink fallback={voltarTo} fallbackLabel={voltarLabel} />
            <button
              type="button"
              className="btn btn-primary"
              onClick={() => window.print()}
              disabled={!faces.length}
            >
              Imprimir
            </button>
          </div>
        }
      />
      {loading ? <p className="muted no-print">Carregando…</p> : null}
      {err ? (
        <p className="form-error no-print" role="alert">
          {err}
        </p>
      ) : null}
      <div className="vol-etiquetas-print-grid">
        {faces.map((f) => {
          const modeloNome =
            f.modelo_nome?.trim() || f.modelo?.trim() || null;
          const produto = f.produto?.trim() || null;
          const desc = f.descricao?.trim() || null;
          // Bobina: produto no hero · arte na linha Mod. (não misturar).
          // Caixa: hero API (mista/pura) · Mod. só se pura · mista = uma linha por item.
          const modeloLinha =
            f.tipo === 'BOBINA'
              ? modeloNome
              : f.tipo === 'CAIXA' && !f.mista
                ? modeloNome ||
                  (f.conteudo?.length === 1 ? f.conteudo[0].modelo.trim() : null)
                : null;
          const envio = f.familia === 'ENVIO';
          const mistaFace =
            Boolean(f.mista) ||
            (envio && (f.conteudo_envio?.length ?? 0) > 1);
          const titulo =
            f.tipo === 'CAIXA' && mistaFace
              ? f.hero?.trim() ||
                (f.conteudo && f.conteudo.length > 0
                  ? `${f.conteudo.length} modelos`
                  : null) ||
                produto ||
                desc
              : produto || desc || modeloLinha;
          // Produto já é hero em bobina/caixa pura; em mista pode repetir abaixo do hero.
          const produtoLinha =
            f.tipo === 'CAIXA' && mistaFace && produto && produto !== titulo
              ? produto
              : null;
          const conteudoLinhas =
            f.tipo === 'CAIXA' && mistaFace
              ? envio
                ? linhasConteudoEnvio(f.conteudo_envio)
                : linhasConteudoPa(f.conteudo)
              : [];
          const conteudoArejado = conteudoLinhas.length > 0 && conteudoLinhas.length <= 2;
          const skuProduto =
            envio && !mistaFace ? skuRevendaFace(f.conteudo_envio) : null;
          const skuProdutoLinha =
            skuProduto && skuProduto !== titulo ? skuProduto : null;
          const itemTxt = itemCurto(f.item);
          const totalBob = f.total_bobinas ?? null;
          const totalCx = f.total_caixas ?? null;
          const sku =
            f.tipo === 'CAIXA'
              ? `CX ${f.sequencia}${totalCx ? `/${totalCx}` : ''}${mistaFace ? ' MISTA' : ''}`
              : `BOB ${f.sequencia}${totalBob ? `/${totalBob}` : ''}${
                  f.caixa_seq != null
                    ? ` · CX ${f.caixa_seq}${totalCx ? `/${totalCx}` : ''}`
                    : ''
                }`;
          const qtdeTxt = envio
            ? (f.qtde_rotulo?.trim() ||
                formatConteudoEnvio(f.conteudo_envio) ||
                `CX ${f.sequencia}${totalCx ? `/${totalCx}` : ''}`)
            : [
                `${formatDecimalBr(Number(f.qtde_etiquetas), 0)} etiq.`,
                f.tipo === 'CAIXA' && f.qtde_bobinas != null
                  ? `${f.qtde_bobinas} bob.`
                  : null,
              ]
                .filter(Boolean)
                .join(' · ');
          const embTxt = [f.tubete, f.caixa_medida].filter(Boolean).join(' · ');
          const qtdeEmb = embTxt ? `${qtdeTxt} · ${embTxt}` : qtdeTxt;
          const pedOp = [f.pedido, f.op].filter(Boolean).join(' · ') || '—';

          return (
            <article
              key={f.qr_payload}
              className="vol-etiqueta-sheet"
              aria-label={`Etiqueta ${f.tipo} ${f.codigo}`}
            >
              <div className="vol-etiqueta-face vol-etiqueta-face--pa">
                {titulo ? (
                  <div className="vol-etiqueta-titulo" title={titulo}>
                    {titulo}
                  </div>
                ) : null}
                <div className="vol-etiqueta-qr">
                  {qrs[f.qr_payload] ? (
                    <img
                      src={qrs[f.qr_payload]}
                      alt=""
                      width={qrImg.width}
                      height={qrImg.height}
                    />
                  ) : (
                    <div className="vol-etiqueta-qr-ph" aria-hidden />
                  )}
                </div>
                <div className="vol-etiqueta-meta">
                  <div className="vol-etiqueta-sku" title={sku}>
                    {sku}
                  </div>
                  {modeloLinha ? (
                    <div
                      className="vol-etiqueta-row vol-etiqueta-row--wrap vol-etiqueta-modelo"
                      title={modeloLinha}
                    >
                      <span className="vol-etiqueta-k">Mod.</span> {modeloLinha}
                    </div>
                  ) : null}
                  {produtoLinha ? (
                    <div className="vol-etiqueta-desc" title={produtoLinha}>
                      {produtoLinha}
                    </div>
                  ) : null}
                  {skuProdutoLinha ? (
                    <div className="vol-etiqueta-row" title={skuProdutoLinha}>
                      <span className="vol-etiqueta-k">SKU</span> {skuProdutoLinha}
                    </div>
                  ) : null}
                  {conteudoLinhas.length > 0 ? (
                    <div
                      className={`vol-etiqueta-itens${conteudoArejado ? ' vol-etiqueta-itens--arejado' : ''}`}
                      title={conteudoLinhas
                        .map((ln) => `${ln.qtde} ${identidadeLinha(ln)}`.trim())
                        .join(' | ')}
                    >
                      {conteudoLinhas.map((ln) => {
                        const codigo = ln.codigo?.trim() || '';
                        const empilhar = conteudoArejado && Boolean(codigo);
                        return (
                          <div
                            className="vol-etiqueta-item"
                            key={`${ln.qtde}-${codigo}-${ln.nome}`}
                          >
                            {ln.qtde ? <span className="vol-etiqueta-item-q">{ln.qtde}</span> : null}
                            <span className="vol-etiqueta-item-id">
                              {empilhar ? (
                                <span className="vol-etiqueta-item-sku">{codigo}</span>
                              ) : null}
                              <span className="vol-etiqueta-item-n">
                                {empilhar ? ln.nome : identidadeLinha(ln)}
                              </span>
                            </span>
                          </div>
                        );
                      })}
                    </div>
                  ) : null}
                  {itemTxt ? (
                    <div
                      className="vol-etiqueta-row"
                      title={`Item ${itemTxt}${f.item?.descricao ? ` · ${f.item.descricao}` : ''}`}
                    >
                      <span className="vol-etiqueta-k">Item</span> {itemTxt}
                    </div>
                  ) : null}
                  <div className="vol-etiqueta-row vol-etiqueta-row--wrap" title={f.codigo}>
                    <span className="vol-etiqueta-k">Cód.</span> {f.codigo}
                  </div>
                  <div className="vol-etiqueta-row vol-etiqueta-row--wrap" title={qtdeEmb}>
                    <span className="vol-etiqueta-k">Qtde</span> {qtdeEmb}
                  </div>
                  <div className="vol-etiqueta-row vol-etiqueta-row--muted" title={pedOp}>
                    {pedOp}
                  </div>
                </div>
                <div className="vol-etiqueta-hri" title={f.qr_payload}>
                  {f.qr_payload}
                </div>
              </div>
            </article>
          );
        })}
      </div>
    </div>
  );
}
