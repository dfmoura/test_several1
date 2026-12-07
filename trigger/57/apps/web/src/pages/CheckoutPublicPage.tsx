import { useEffect, useState } from 'react'
import { useParams } from 'react-router-dom'
import { TriggerAttribution } from '../components/TriggerAttribution'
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

  // Preferência de badge: preço quando empatar nos dois.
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
  if (data.cobranca || data.pode_emitir_cobranca) return 'Pagamento'
  if (data.venda.frete_servico_nome) return 'Frete confirmado'
  return 'Pagamento e frete'
}

export function CheckoutPublicPage() {
  const { token = '' } = useParams()
  const [data, setData] = useState<CheckoutDto | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [msg, setMsg] = useState<string | null>(null)
  const [busy, setBusy] = useState(false)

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
        setMsg('Frete escolhido. Gerando Pix…')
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
      const res = await api<CheckoutDto>(
        `/api/v1/public/checkout/${token}/simular-pagamento`,
        { method: 'POST' },
      )
      setData(res)
      setMsg('Pagamento confirmado (lab). O LITERP já pode faturar.')
    } catch (err) {
      setError(err instanceof Error ? err.message : 'Falha ao simular')
    } finally {
      setBusy(false)
    }
  }

  async function copiar(texto: string) {
    try {
      await navigator.clipboard.writeText(texto)
      setMsg('Copiado.')
    } catch {
      setMsg('Selecione e copie manualmente.')
    }
  }

  const aguardaEscolhaFrete =
    Boolean(data) && data!.frete_opcoes.length > 0 && !data!.venda.frete_servico_nome

  return (
    <div className="login-wrap">
      <div className="login-stack checkout-stack">
        <div
          className={`panel checkout-panel${aguardaEscolhaFrete ? ' checkout-panel--frete' : ''}`}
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
              {' · '}total R$ {data.venda.total}
            </p>

            {aguardaEscolhaFrete && (
              <section className="checkout-frete" aria-labelledby="checkout-frete-heading">
                <header className="checkout-frete-head">
                  <h2 id="checkout-frete-heading" className="checkout-frete-heading">
                    Opções de entrega
                  </h2>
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
                              <span className={`checkout-frete-badge checkout-frete-badge--${destaque}`}>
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
              <section className="checkout-cobranca">
                <h2 className="subhead">API Cobrança (Boleto com Pix)</h2>
                <p className="muted">Status: {data.cobranca.status} · R$ {data.cobranca.valor}</p>
                {data.cobranca.status === 'PAGA' ? (
                  <p className="ok">Pagamento recebido. Obrigado.</p>
                ) : (
                  <>
                    {data.cobranca.pix_copia_cola && (
                      <div className="checkout-field">
                        <label className="muted">Pix copia e cola</label>
                        <textarea
                          readOnly
                          rows={3}
                          value={data.cobranca.pix_copia_cola}
                          className="checkout-textarea"
                        />
                        <button
                          type="button"
                          className="btn secondary"
                          onClick={() => copiar(data.cobranca!.pix_copia_cola || '')}
                        >
                          Copiar Pix
                        </button>
                      </div>
                    )}
                    {data.cobranca.linha_digitavel && (
                      <div className="checkout-field">
                        <label className="muted">Linha digitável (boleto)</label>
                        <input
                          readOnly
                          value={data.cobranca.linha_digitavel}
                          className="checkout-input"
                        />
                        <button
                          type="button"
                          className="btn secondary"
                          onClick={() => copiar(data.cobranca!.linha_digitavel || '')}
                        >
                          Copiar boleto
                        </button>
                      </div>
                    )}
                    <div className="row checkout-actions">
                      {data.pode_simular_pagamento && (
                        <button
                          type="button"
                          className="btn"
                          disabled={busy}
                          onClick={() => simularPagamento()}
                        >
                          Simular pagamento (lab)
                        </button>
                      )}
                      <button
                        type="button"
                        className="btn secondary"
                        disabled={busy}
                        onClick={async () => {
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
                                ? 'Pagamento confirmado.'
                                : 'Ainda pendente no Inter — tente de novo em instantes.',
                            )
                          } catch (err) {
                            setError(err instanceof Error ? err.message : 'Falha ao sincronizar')
                          } finally {
                            setBusy(false)
                          }
                        }}
                      >
                        Já paguei — atualizar
                      </button>
                    </div>
                  </>
                )}
              </section>
            )}

            {!data.cobranca && data.pode_emitir_cobranca && (
              <section className="checkout-cobranca">
                <h2 className="subhead">Pagamento</h2>
                <p className="muted">Total R$ {data.venda.total}. Gere o Bolepix para pagar.</p>
                <button type="button" className="btn" disabled={busy} onClick={() => gerarCobranca()}>
                  Gerar cobrança (Pix / Boleto)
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
