import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import QRCode from 'qrcode'
import { CobrancaPrazoNota } from '../components/CobrancaPrazoNota'
import { TriggerAttribution } from '../components/TriggerAttribution'
import { StatusPill } from '../components/StatusPill'
import { api } from '../lib/api'
import { BRAND } from '../lib/brand'

type FreteOpcao = {
  servico_id: number
  servico_nome?: string
  transportadora?: string
  preco: string
  prazo_dias?: number | null
}

type CheckoutDto = {
  token: string
  modo: 'frete' | 'cobranca'
  venda: {
    codigo: string
    status: string
    tipo_entrega: string
    total: string
    frete_valor?: string
    frete_servico_nome?: string | null
    frete_transportadora?: string | null
  }
  cliente?: { nome?: string | null }
  entrega?: string | null
  frete_opcoes: FreteOpcao[]
  cobranca: {
    status: string
    valor: string
    pix_copia_cola?: string | null
    linha_digitavel?: string | null
    qr_url?: string | null
    paga_em?: string | null
  } | null
  pode_simular_pagamento: boolean
  pode_emitir_cobranca?: boolean
}

function precoNumerico(preco: string): number {
  const n = Number(String(preco).replace(',', '.'))
  return Number.isFinite(n) ? n : Number.POSITIVE_INFINITY
}

/** Destaques só no front — mesmos dados da cotação, sem alterar API. */
function destaqueFrete(
  op: FreteOpcao,
  opcoes: FreteOpcao[],
): 'menor_preco' | 'menor_prazo' | null {
  if (opcoes.length < 2) return null
  const precos = opcoes.map((o) => precoNumerico(o.preco))
  const menorPreco = Math.min(...precos)
  const prazos = opcoes
    .map((o) => o.prazo_dias)
    .filter((d): d is number => d != null && Number.isFinite(d))
  const menorPrazo = prazos.length > 0 ? Math.min(...prazos) : null

  const ehMaisBarato = precoNumerico(op.preco) === menorPreco
  const ehMaisRapido =
    menorPrazo != null && op.prazo_dias != null && op.prazo_dias === menorPrazo

  if (ehMaisBarato) return 'menor_preco'
  if (ehMaisRapido) return 'menor_prazo'
  return null
}

function rotuloDestaque(d: 'menor_preco' | 'menor_prazo' | null): string | null {
  if (d === 'menor_preco') return 'Melhor preço'
  if (d === 'menor_prazo') return 'Menor prazo'
  return null
}

function tituloCheckout(data: CheckoutDto): string {
  const aguardaFrete = data.frete_opcoes.length > 0 && !data.venda.frete_servico_nome
  if (aguardaFrete) return 'Escolha o frete'
  if (data.cobranca?.status === 'PAGA') return 'Pagamento confirmado'
  if (data.cobranca || data.pode_emitir_cobranca) return 'Pagamento'
  if (data.venda.frete_servico_nome) return 'Frete confirmado'
  return 'Pagamento e frete'
}

function toneCobranca(status: string): 'ok' | 'warn' | 'muted' {
  if (status === 'PAGA') return 'ok'
  if (status === 'PENDENTE') return 'warn'
  return 'muted'
}

export function CheckoutPublicPage() {
  const { token = '' } = useParams()
  const [data, setData] = useState<CheckoutDto | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [msg, setMsg] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)
  const [qrUrl, setQrUrl] = useState<string | null>(null)
  const [copiadoPix, setCopiadoPix] = useState(false)
  const [copiadoBoleto, setCopiadoBoleto] = useState(false)

  async function load() {
    setError(null)
    try {
      const res = await api<CheckoutDto>(`/api/v1/public/checkout/${token}`)
      setData(res)
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Link inválido')
      setData(null)
    }
  }

  useEffect(() => {
    if (token) void load()
  }, [token])

  // Pull Inter: se pendente e não-fake, consulta a cada 8s (webhook pode atrasar no lab).
  useEffect(() => {
    if (!token || !data?.cobranca || data.cobranca.status === 'PAGA') return
    if (data.pode_simular_pagamento) return
    const id = window.setInterval(() => {
      void api<CheckoutDto>(`/api/v1/public/checkout/${token}/sincronizar-pagamento`, {
        method: 'POST',
      })
        .then((res) => setData(res))
        .catch(() => undefined)
    }, 8000)
    return () => window.clearInterval(id)
  }, [token, data?.cobranca?.status, data?.pode_simular_pagamento])

  const pix = (data?.cobranca?.pix_copia_cola ?? '').trim()
  const qrFromApi = data?.cobranca?.qr_url

  useEffect(() => {
    let cancelled = false
    ;(async () => {
      if (!pix) {
        setQrUrl(null)
        return
      }
      if (qrFromApi && qrFromApi.length > 8) {
        setQrUrl(qrFromApi)
        return
      }
      try {
        const url = await QRCode.toDataURL(pix, {
          errorCorrectionLevel: 'M',
          margin: 2,
          width: 220,
          color: { dark: '#111111', light: '#ffffff' },
        })
        if (!cancelled) setQrUrl(url)
      } catch {
        if (!cancelled) setQrUrl(null)
      }
    })()
    return () => {
      cancelled = true
    }
  }, [pix, qrFromApi])

  async function escolherFrete(servicoId: number) {
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<CheckoutDto>(`/api/v1/public/checkout/${token}/frete`, {
        method: 'POST',
        body: JSON.stringify({ servico_id: servicoId }),
      })
      setData(res)
      // Sequência frete → Pix na hora (BL-036): emite Bolepix sem passo extra.
      if (res.pode_emitir_cobranca) {
        setMsg('Frete escolhido. Gerando cobrança…')
        const cob = await api<CheckoutDto>(`/api/v1/public/checkout/${token}/cobranca`, {
          method: 'POST',
        })
        setData(cob)
        setMsg('Cobrança gerada. Pague com Pix ou boleto.')
      } else {
        setMsg('Frete escolhido.')
      }
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao escolher frete')
    } finally {
      setBusy(false)
    }
  }

  async function gerarCobranca() {
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<CheckoutDto>(`/api/v1/public/checkout/${token}/cobranca`, {
        method: 'POST',
      })
      setData(res)
      setMsg('Cobrança gerada. Pague com Pix ou boleto.')
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao gerar cobrança')
    } finally {
      setBusy(false)
    }
  }

  async function simularPagamento() {
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<CheckoutDto>(`/api/v1/public/checkout/${token}/simular-pagamento`, {
        method: 'POST',
      })
      setData(res)
      setMsg('Pagamento confirmado. O pedido seguirá no LITERP.')
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao simular')
    } finally {
      setBusy(false)
    }
  }

  async function sincronizarPagamento() {
    setBusy(true)
    setError(null)
    try {
      const res = await api<CheckoutDto>(
        `/api/v1/public/checkout/${token}/sincronizar-pagamento`,
        { method: 'POST' },
      )
      setData(res)
      setMsg(
        res.cobranca?.status === 'PAGA'
          ? 'Pagamento confirmado. Obrigado.'
          : 'Ainda pendente — tente de novo em instantes após pagar.',
      )
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao verificar pagamento')
    } finally {
      setBusy(false)
    }
  }

  async function copiarPix() {
    if (!pix) return
    try {
      await navigator.clipboard.writeText(pix)
      setCopiadoPix(true)
      setMsg('Pix copia e cola copiado.')
      window.setTimeout(() => setCopiadoPix(false), 2000)
    } catch {
      setMsg('Selecione o código Pix e copie (Ctrl+C).')
    }
  }

  async function copiarBoleto() {
    const linha = (data?.cobranca?.linha_digitavel ?? '').trim()
    if (!linha) return
    try {
      await navigator.clipboard.writeText(linha)
      setCopiadoBoleto(true)
      setMsg('Linha digitável copiada.')
      window.setTimeout(() => setCopiadoBoleto(false), 2000)
    } catch {
      setMsg('Selecione a linha digitável e copie (Ctrl+C).')
    }
  }

  const aguardaEscolhaFrete =
    Boolean(data) && data!.frete_opcoes.length > 0 && !data!.venda.frete_servico_nome
  const cobrancaPaga = data?.cobranca?.status === 'PAGA'
  const cobrancaPendente = Boolean(data?.cobranca) && !cobrancaPaga

  return (
    <div className="login-wrap">
      <div className="login-stack checkout-stack">
        <div
          className={`panel checkout-panel${aguardaEscolhaFrete ? ' checkout-panel--frete' : ''}${
            cobrancaPendente || cobrancaPaga ? ' checkout-panel--cobranca' : ''
          }`}
        >
          <p className="eyebrow">{BRAND.product.name} · Checkout</p>
          <h1 className="checkout-title">
            {data ? tituloCheckout(data) : 'Pagamento e frete'}
          </h1>
          {error && <p className="err">{error}</p>}
          {msg && <p className="ok">{msg}</p>}
          {!data && !error && <p className="muted">Carregando…</p>}
          {data && (
            <>
              <p className="muted checkout-pedido">
                Pedido <strong>{data.venda.codigo}</strong>
                {data.cliente?.nome ? ` · ${data.cliente.nome}` : ''}
              </p>

              {aguardaEscolhaFrete && (
                <section className="checkout-frete" aria-labelledby="checkout-frete-heading">
                  <header className="checkout-frete-head">
                    <h2 id="checkout-frete-heading" className="checkout-frete-heading">
                      Opções de entrega
                    </h2>
                    {data.entrega ? (
                      <p className="checkout-frete-hint">
                        Entrega em <strong>{data.entrega}</strong>. Se o destino estiver errado, fale com a loja.
                      </p>
                    ) : null}
                    <p className="muted checkout-frete-hint">
                      Compare preço e prazo. Ao escolher, seguimos para o pagamento.
                    </p>
                  </header>
                  <ul className="checkout-frete-list">
                    {data.frete_opcoes.map((op) => {
                      const destaque = destaqueFrete(op, data.frete_opcoes)
                      const badge = rotuloDestaque(destaque)
                      const prazoLabel =
                        op.prazo_dias != null
                          ? `${op.prazo_dias} dia${op.prazo_dias === 1 ? '' : 's'} úteis`
                          : 'Prazo a confirmar'
                      return (
                        <li key={op.servico_id}>
                          <button
                            type="button"
                            className={`checkout-frete-card${destaque ? ` is-${destaque}` : ''}`}
                            disabled={busy}
                            onClick={() => escolherFrete(op.servico_id)}
                          >
                            <div className="checkout-frete-card-top">
                              <span className="checkout-frete-carrier">
                                {op.transportadora || 'Transportadora'}
                              </span>
                              {badge && (
                                <span
                                  className={`checkout-frete-badge checkout-frete-badge--${destaque}`}
                                >
                                  {badge}
                                </span>
                              )}
                            </div>
                            <span className="checkout-frete-service">
                              {op.servico_nome || `Serviço ${op.servico_id}`}
                            </span>
                            <div className="checkout-frete-meta">
                              <span className="checkout-frete-price">R$ {op.preco}</span>
                              <span className="checkout-frete-prazo">{prazoLabel}</span>
                            </div>
                            <span className="checkout-frete-cta">
                              {busy ? 'Confirmando…' : 'Escolher este frete'}
                            </span>
                          </button>
                        </li>
                      )
                    })}
                  </ul>
                </section>
              )}

              {data.venda.frete_servico_nome && (
                <div className="checkout-frete-escolhido" role="status">
                  <p className="checkout-frete-escolhido-label">Frete confirmado</p>
                  <p className="checkout-frete-escolhido-body">
                    <strong>
                      {data.venda.frete_transportadora
                        ? `${data.venda.frete_transportadora} · `
                        : ''}
                      {data.venda.frete_servico_nome}
                    </strong>
                    {data.venda.frete_valor ? (
                      <span className="checkout-frete-escolhido-valor">
                        {' '}
                        · R$ {data.venda.frete_valor}
                      </span>
                    ) : null}
                  </p>
                </div>
              )}

              {data.cobranca && (
                <section
                  className="checkout-cobranca licenca-pay-panel"
                  aria-labelledby="checkout-cobranca-heading"
                >
                  <div className="licenca-pay-head">
                    <div>
                      <h2 id="checkout-cobranca-heading" className="checkout-frete-heading">
                        Cobrança do pedido
                      </h2>
                      <p className="licenca-pay-total">R$ {data.cobranca.valor}</p>
                      <p className="muted checkout-frete-hint">
                        Bolepix (Pix ou boleto). O pedido segue no {BRAND.product.name} após a
                        confirmação do pagamento.
                      </p>
                    </div>
                    <StatusPill
                      status={data.cobranca.status}
                      tone={toneCobranca(data.cobranca.status)}
                    />
                  </div>

                  <table className="itens licenca-itens">
                    <thead>
                      <tr>
                        <th>Discriminação</th>
                        <th>Valor</th>
                      </tr>
                    </thead>
                    <tbody>
                      {data.venda.frete_servico_nome ? (
                        <tr>
                          <td>
                            Frete
                            <span className="muted tiny">
                              {' '}
                              · {data.venda.frete_transportadora
                                ? `${data.venda.frete_transportadora} · `
                                : ''}
                              {data.venda.frete_servico_nome}
                            </span>
                          </td>
                          <td>R$ {data.venda.frete_valor || '0.00'}</td>
                        </tr>
                      ) : null}
                      <tr>
                        <td>
                          Total do pedido
                          <span className="muted tiny"> · {data.venda.codigo}</span>
                        </td>
                        <td>R$ {data.cobranca.valor}</td>
                      </tr>
                    </tbody>
                  </table>

                  {cobrancaPaga ? (
                    <div className="checkout-frete-escolhido" role="status">
                      <p className="checkout-frete-escolhido-label">Pagamento recebido</p>
                      <p className="checkout-frete-escolhido-body">
                        Obrigado. O {BRAND.product.name} já pode seguir com o faturamento.
                        {data.cobranca.paga_em ? (
                          <span className="muted tiny">
                            {' '}
                            · {new Date(data.cobranca.paga_em).toLocaleString('pt-BR')}
                          </span>
                        ) : null}
                      </p>
                    </div>
                  ) : (
                    <>
                      {pix ? (
                        <div className="licenca-pix" role="region" aria-label="Pagamento Pix">
                          <div className="licenca-pix-grid">
                            <div className="licenca-qr">
                              {qrUrl ? (
                                <img
                                  src={qrUrl}
                                  alt="QR Code Pix do pedido"
                                  width={200}
                                  height={200}
                                />
                              ) : (
                                <p className="muted tiny">Gerando QR…</p>
                              )}
                              <p
                                className="muted tiny"
                                style={{ textAlign: 'center', marginTop: '0.4rem' }}
                              >
                                Escaneie no app do banco
                              </p>
                            </div>
                            <div className="licenca-pix-copy">
                              <p className="subhead" style={{ marginTop: 0 }}>
                                Pix copia e cola
                              </p>
                              <textarea
                                className="licenca-pix-emv"
                                readOnly
                                value={pix}
                                rows={4}
                                spellCheck={false}
                                aria-label="Código Pix copia e cola"
                                onFocus={(e) => e.currentTarget.select()}
                              />
                              <div className="licenca-pix-actions">
                                <button
                                  type="button"
                                  className="secondary"
                                  onClick={() => void copiarPix()}
                                >
                                  {copiadoPix ? 'Copiado' : 'Copiar Pix'}
                                </button>
                                <button
                                  type="button"
                                  disabled={busy}
                                  onClick={() => void sincronizarPagamento()}
                                >
                                  {busy ? 'Verificando…' : 'Já paguei — verificar'}
                                </button>
                              </div>
                              {data.cobranca.linha_digitavel ? (
                                <div className="checkout-boleto-linha">
                                  <p className="muted tiny" style={{ marginBottom: '0.35rem' }}>
                                    Linha digitável (boleto)
                                  </p>
                                  <input
                                    className="checkout-input mono"
                                    readOnly
                                    value={data.cobranca.linha_digitavel}
                                    aria-label="Linha digitável do boleto"
                                    onFocus={(e) => e.currentTarget.select()}
                                  />
                                  <button
                                    type="button"
                                    className="secondary"
                                    style={{ marginTop: '0.4rem' }}
                                    onClick={() => void copiarBoleto()}
                                  >
                                    {copiadoBoleto ? 'Copiado' : 'Copiar boleto'}
                                  </button>
                                </div>
                              ) : null}
                            </div>
                          </div>
                        </div>
                      ) : (
                        <p className="muted">Aguardando emissão do Pix…</p>
                      )}

                      {pix || data.cobranca.linha_digitavel ? (
                        <CobrancaPrazoNota
                          showBoleto={Boolean(data.cobranca.linha_digitavel)}
                        />
                      ) : null}

                      <div className="licenca-pay-foot">
                        {data.pode_simular_pagamento ? (
                          <button
                            type="button"
                            className="linkish"
                            disabled={busy}
                            onClick={() => void simularPagamento()}
                          >
                            Simular pagamento (lab)
                          </button>
                        ) : (
                          <p className="muted tiny" style={{ margin: 0 }}>
                            Após pagar, use “Já paguei — verificar”. Pix costuma liberar na hora;
                            boleto só após a compensação.
                          </p>
                        )}
                      </div>
                    </>
                  )}
                </section>
              )}

              {!data.cobranca && data.pode_emitir_cobranca && (
                <section className="checkout-cobranca" aria-labelledby="checkout-gerar-heading">
                  <h2 id="checkout-gerar-heading" className="checkout-frete-heading">
                    Pagamento
                  </h2>
                  <p className="muted checkout-frete-hint">
                    Total R$ {data.venda.total}. Gere o Bolepix (Pix ou boleto) para pagar.
                  </p>
                  <button
                    type="button"
                    className="btn"
                    disabled={busy}
                    onClick={() => void gerarCobranca()}
                  >
                    {busy ? 'Gerando…' : 'Gerar cobrança (Pix / Boleto)'}
                  </button>
                </section>
              )}
            </>
          )}
        </div>
        <TriggerAttribution variant="interactive" className="login-trigger-footer" />
      </div>
    </div>
  )
}
