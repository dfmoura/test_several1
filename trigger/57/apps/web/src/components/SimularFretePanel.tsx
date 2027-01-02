import { useState } from 'react'
import { Link } from 'react-router-dom'
import { ClienteCombobox } from './ClienteCombobox'
import { CepLookupField } from './CepLookupField'
import { api } from '../lib/api'
import { formatCepInput, onlyDigitsCep, type CepConsulta } from '../lib/cepConsulta'

export type SimularFreteCliente = {
  id: number
  nome: string
  documento: string
  codigo?: string | null
  nome_fantasia?: string | null
  aptidao?: { apto: boolean }
  cep?: string | null
  municipio?: string | null
  uf?: string | null
}

type FreteOpcao = {
  servico_id: number
  servico_nome: string
  transportadora: string
  preco: string
  prazo_dias?: number | null
}

type SimularOut = {
  opcoes: FreteOpcao[]
  origem_cep: string
  destino_cep: string
  n_rolos: number
  simulacao: boolean
}

type Props = {
  clientes: SimularFreteCliente[]
  superfreteImplantado: boolean
  onNovaVenda: () => void
}

function precoFreteNumerico(preco: string): number {
  const n = Number(String(preco).replace(',', '.'))
  return Number.isFinite(n) ? n : Number.POSITIVE_INFINITY
}

function destaqueFreteOpcao(
  op: FreteOpcao,
  opcoes: FreteOpcao[],
): 'menor_preco' | 'menor_prazo' | null {
  if (opcoes.length < 2) return null
  const menorPreco = Math.min(...opcoes.map((o) => precoFreteNumerico(o.preco)))
  const prazos = opcoes
    .map((o) => o.prazo_dias)
    .filter((d): d is number => d != null && Number.isFinite(d))
  const menorPrazo = prazos.length > 0 ? Math.min(...prazos) : null
  const ehMaisBarato = precoFreteNumerico(op.preco) === menorPreco
  const ehMaisRapido = menorPrazo != null && op.prazo_dias != null && op.prazo_dias === menorPrazo
  if (ehMaisBarato) return 'menor_preco'
  if (ehMaisRapido) return 'menor_prazo'
  return null
}

function rotuloDestaqueFrete(d: 'menor_preco' | 'menor_prazo' | null): string | null {
  if (d === 'menor_preco') return 'Melhor preço'
  if (d === 'menor_prazo') return 'Menor prazo'
  return null
}

function cubagemNumero(raw: string, fallback: number, min: number): number {
  const n = Number(String(raw).replace(',', '.'))
  return Number.isFinite(n) && n >= min ? n : fallback
}

export function SimularFretePanel({ clientes, superfreteImplantado, onNovaVenda }: Props) {
  const [clienteId, setClienteId] = useState('')
  const [cep, setCep] = useState('')
  const [destinoLabel, setDestinoLabel] = useState('')
  const [nRolos, setNRolos] = useState('1')
  const [roloAlturaCm, setRoloAlturaCm] = useState('15')
  const [roloLarguraCm, setRoloLarguraCm] = useState('15')
  const [roloComprimentoCm, setRoloComprimentoCm] = useState('15')
  const [roloPesoKg, setRoloPesoKg] = useState('1')
  const [opcoes, setOpcoes] = useState<FreteOpcao[]>([])
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string | null>(null)
  const [msg, setMsg] = useState<string | null>(null)

  function aplicarCepConsulta(d: CepConsulta) {
    const cidade = [d.localidade, d.uf].filter(Boolean).join(' · ')
    setDestinoLabel(cidade)
  }

  function escolherCliente(id: string) {
    setClienteId(id)
    setOpcoes([])
    setMsg(null)
    setError(null)
    const cliente = clientes.find((c) => String(c.id) === id)
    if (!cliente) return
    const digits = onlyDigitsCep(cliente.cep ?? '')
    if (digits.length !== 8) {
      setError('Este cliente ainda não tem CEP. Informe o CEP de destino para simular.')
      return
    }
    setCep(formatCepInput(digits))
    setDestinoLabel([cliente.municipio, cliente.uf].filter(Boolean).join(' · '))
  }

  async function simular() {
    const digits = onlyDigitsCep(cep)
    if (digits.length !== 8) {
      setError('Informe o CEP de destino com 8 dígitos.')
      return
    }
    const rolos = Math.max(0, Math.floor(Number(String(nRolos).replace(',', '.')) || 0))
    if (rolos < 1) {
      setError('Informe ao menos 1 rolo.')
      return
    }
    setBusy(true)
    setError(null)
    setMsg(null)
    try {
      const res = await api<SimularOut>('/api/v1/frete/simular', {
        method: 'POST',
        body: JSON.stringify({
          destino_cep: digits,
          n_rolos: rolos,
          rolo_altura_cm: cubagemNumero(roloAlturaCm, 15, 1),
          rolo_largura_cm: cubagemNumero(roloLarguraCm, 15, 1),
          rolo_comprimento_cm: cubagemNumero(roloComprimentoCm, 15, 1),
          rolo_peso_kg: cubagemNumero(roloPesoKg, 1, 0.1),
        }),
      })
      setOpcoes(res.opcoes)
      setMsg(`${res.opcoes.length} opção(ões) de frete. Estimativa — não gera venda.`)
    } catch (err) {
      setOpcoes([])
      setError(err instanceof Error ? err.message : 'Falha ao simular frete')
    } finally {
      setBusy(false)
    }
  }

  return (
    <section className="panel vendas-nova-form desk-ficha vendas-simular-frete">
      <h2>Simular frete</h2>
      <p className="muted vendas-frete-hint">
        Estimativa com CEP e quantidade de rolos. Não gera venda, não reserva estoque e não vale
        para NF. Depois, cadastre o cliente e cote de novo na venda com o endereço e os rolos reais.
        {!superfreteImplantado ? (
          <>
            {' '}
            <Link to="/integracoes">Integrações</Link>: setup ainda não marcado como implantado.
          </>
        ) : null}
      </p>
      {error ? <p className="err">{error}</p> : null}
      {msg ? <p className="ok">{msg}</p> : null}

      <div className="vendas-section">
        <h3 className="vendas-section-title">Destino</h3>
        <p className="muted vendas-frete-hint">
          Opcional: se o cliente já existir, escolha-o para preencher o CEP.
        </p>
        <ClienteCombobox
          label="Cliente (opcional)"
          clientes={clientes}
          value={clienteId}
          onChange={escolherCliente}
          disabled={busy}
          placeholder="Sem cliente — informe só o CEP"
        />
        <CepLookupField
          value={cep}
          disabled={busy}
          onCepChange={(v) => {
            setCep(v)
            setOpcoes([])
            setMsg(null)
            if (onlyDigitsCep(v).length !== 8) setDestinoLabel('')
          }}
          onConsulta={aplicarCepConsulta}
          onErr={(m) => {
            if (m) setError(m)
          }}
        />
        {destinoLabel ? <p className="muted">{destinoLabel}</p> : null}
      </div>

      <div className="vendas-section">
        <h3 className="vendas-section-title">Volumes</h3>
        <div className="vendas-embalagem-row">
          <label>
            Nº de rolos
            <input
              inputMode="numeric"
              value={nRolos}
              disabled={busy}
              onChange={(e) => {
                setNRolos(e.target.value)
                setOpcoes([])
              }}
            />
          </label>
        </div>
        <p className="muted vendas-frete-hint">
          Cubagem por rolo (padrão 15×15×15 cm · 1 kg). Altere só se esta estimativa precisar.
        </p>
        <div className="vendas-frete-cubagem" aria-label="Cubagem do rolo para simulação">
          <label>
            Altura (cm)
            <input
              inputMode="decimal"
              value={roloAlturaCm}
              disabled={busy}
              onChange={(e) => setRoloAlturaCm(e.target.value)}
            />
          </label>
          <label>
            Largura (cm)
            <input
              inputMode="decimal"
              value={roloLarguraCm}
              disabled={busy}
              onChange={(e) => setRoloLarguraCm(e.target.value)}
            />
          </label>
          <label>
            Comp. (cm)
            <input
              inputMode="decimal"
              value={roloComprimentoCm}
              disabled={busy}
              onChange={(e) => setRoloComprimentoCm(e.target.value)}
            />
          </label>
          <label>
            Peso (kg)
            <input
              inputMode="decimal"
              value={roloPesoKg}
              disabled={busy}
              onChange={(e) => setRoloPesoKg(e.target.value)}
            />
          </label>
        </div>
        <div className="vendas-frete-actions">
          <button type="button" className="btn" disabled={busy} onClick={() => void simular()}>
            {busy ? 'Simulando…' : 'Simular frete'}
          </button>
        </div>
      </div>

      {opcoes.length > 0 ? (
        <div className="vendas-section">
          <h3 className="vendas-section-title">Opções estimadas</h3>
          <ul className="checkout-frete-list vendas-frete-opcoes">
            {opcoes.map((op) => {
              const destaque = destaqueFreteOpcao(op, opcoes)
              const badge = rotuloDestaqueFrete(destaque)
              const prazoLabel =
                op.prazo_dias != null
                  ? `${op.prazo_dias} dia${op.prazo_dias === 1 ? '' : 's'} úteis`
                  : 'Prazo a confirmar'
              return (
                <li key={op.servico_id}>
                  <div
                    className={`checkout-frete-card${destaque ? ` is-${destaque}` : ''}`}
                  >
                    <div className="checkout-frete-card-top">
                      <span className="checkout-frete-carrier">
                        {op.transportadora || 'Transportadora'}
                      </span>
                      {badge ? (
                        <span className={`checkout-frete-badge checkout-frete-badge--${destaque}`}>
                          {badge}
                        </span>
                      ) : null}
                    </div>
                    <span className="checkout-frete-service">
                      {op.servico_nome || `Serviço ${op.servico_id}`}
                    </span>
                    <div className="checkout-frete-meta">
                      <span className="checkout-frete-price">R$ {op.preco}</span>
                      <span className="checkout-frete-prazo">{prazoLabel}</span>
                    </div>
                  </div>
                </li>
              )
            })}
          </ul>
          <p className="muted vendas-frete-hint">
            Na venda, cote de novo. O valor da NF nasce da cotação daquela VEN, não desta estimativa.
          </p>
          <div className="vendas-frete-actions">
            <Link className="btn secondary" to="/clientes">
              Cadastrar cliente
            </Link>
            <button type="button" className="btn" onClick={onNovaVenda}>
              Nova venda
            </button>
          </div>
        </div>
      ) : null}
    </section>
  )
}
