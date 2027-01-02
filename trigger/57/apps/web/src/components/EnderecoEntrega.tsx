import { useEffect, useRef, useState, type FormEvent } from 'react'
import { api } from '../lib/api'
import { patchEnderecoFromCep } from '../lib/cepConsulta'
import {
  faltaNoEnderecoEntrega,
  novoEnderecoEntrega,
  payloadEnderecoEntrega,
  resumoEndereco,
  type EnderecoEntrega,
  type EnderecoEntregaForm,
  type EnderecoResumo,
} from '../lib/enderecoEntrega'
import { CepLookupField } from './CepLookupField'

type Campo = Exclude<keyof EnderecoEntregaForm, 'chave' | 'id' | 'preferido'>

export function CamposEnderecoEntrega({
  valor,
  disabled,
  onChange,
  onErr,
}: {
  valor: EnderecoEntregaForm
  disabled?: boolean
  onChange: (patch: (atual: EnderecoEntregaForm) => Partial<EnderecoEntregaForm>) => void
  onErr?: (msg: string) => void
}) {
  const campo = (k: Campo, rotulo: string, extra: { max?: number; placeholder?: string; obrig?: boolean } = {}) => (
    <label>
      {rotulo}
      {extra.obrig ? ' *' : ''}
      <input
        value={valor[k]}
        disabled={disabled}
        maxLength={extra.max ?? 255}
        placeholder={extra.placeholder}
        onChange={(e) => {
          const v = k === 'uf' ? e.target.value.toUpperCase() : e.target.value
          onChange(() => ({ [k]: v }))
        }}
      />
    </label>
  )

  return (
    <div className="form-grid">
      {campo('apelido', 'Apelido', { max: 60, placeholder: 'Ex.: Loja Centro', obrig: true })}
      {campo('recebedor', 'Quem recebe', { max: 60, placeholder: 'Se vazio, o próprio cliente' })}
      {campo('telefone', 'Telefone de quem recebe', { max: 30, placeholder: 'Se vazio, o do cliente' })}
      <CepLookupField
        value={valor.cep}
        disabled={disabled}
        onCepChange={(cep) => onChange(() => ({ cep }))}
        onConsulta={(d) => onChange((atual) => patchEnderecoFromCep(d, atual))}
        onErr={onErr}
      />
      {campo('logradouro', 'Logradouro', { obrig: true })}
      {campo('numero', 'Número', { max: 20, obrig: true })}
      {campo('complemento', 'Complemento')}
      {campo('bairro', 'Bairro', { obrig: true })}
      {campo('municipio', 'Município', { obrig: true })}
      {campo('municipio_ibge', 'IBGE', { max: 7, obrig: true })}
      {campo('uf', 'UF', { max: 2, obrig: true })}
    </div>
  )
}

export function EnderecosEntregaPanel({
  principal,
  lista,
  disabled,
  onChange,
  onErr,
}: {
  principal: EnderecoResumo
  lista: EnderecoEntregaForm[]
  disabled?: boolean
  onChange: (fn: (atual: EnderecoEntregaForm[]) => EnderecoEntregaForm[]) => void
  onErr?: (msg: string) => void
}) {
  const preferido = lista.find((e) => e.preferido)?.chave ?? ''
  const marcar = (chave: string) => onChange((l) => l.map((e) => ({ ...e, preferido: e.chave === chave })))

  return (
    <div className="entrega-panel">
      <p className="muted">
        Cadastre só os endereços diferentes do principal. Nas vendas, o endereço preferido já vem selecionado.
      </p>
      <label className="entrega-radio entrega-principal">
        <input
          type="radio"
          name="entrega-preferido"
          checked={preferido === ''}
          disabled={disabled}
          onChange={() => marcar('')}
        />
        <span>
          <strong>Endereço principal</strong>
          <span className="muted"> {resumoEndereco(principal) || 'Preencha na aba Identificação.'}</span>
        </span>
      </label>

      {lista.map((e) => (
        <fieldset key={e.chave} className="entrega-card">
          <legend>{e.apelido.trim() || 'Novo endereço de entrega'}</legend>
          <CamposEnderecoEntrega
            valor={e}
            disabled={disabled}
            onErr={onErr}
            onChange={(patch) => onChange((l) => l.map((x) => (x.chave === e.chave ? { ...x, ...patch(x) } : x)))}
          />
          <div className="row entrega-acoes">
            <label className="entrega-radio">
              <input
                type="radio"
                name="entrega-preferido"
                checked={e.preferido}
                disabled={disabled}
                onChange={() => marcar(e.chave)}
              />
              Preferido nas vendas
            </label>
            <button
              type="button"
              className="btn secondary"
              disabled={disabled}
              onClick={() => onChange((l) => l.filter((x) => x.chave !== e.chave))}
            >
              Remover
            </button>
          </div>
        </fieldset>
      ))}

      <button
        type="button"
        className="btn secondary"
        disabled={disabled || lista.length >= 20}
        onClick={() => onChange((l) => [...l, novoEnderecoEntrega(principal.uf ?? '')])}
      >
        + Endereço de entrega
      </button>
    </div>
  )
}

export function NovoEnderecoEntregaDialog({
  clienteId,
  uf,
  onFechar,
  onSalvo,
}: {
  clienteId: number
  uf: string
  onFechar: () => void
  onSalvo: (e: EnderecoEntrega) => void
}) {
  const ref = useRef<HTMLDialogElement>(null)
  const [valor, setValor] = useState(() => novoEnderecoEntrega(uf))
  const [erro, setErro] = useState<string | null>(null)
  const [salvando, setSalvando] = useState(false)

  useEffect(() => {
    const d = ref.current
    if (d && !d.open) d.showModal()
    return () => d?.close()
  }, [])

  async function salvar(ev: FormEvent) {
    ev.preventDefault()
    ev.stopPropagation()
    const falta = faltaNoEnderecoEntrega(valor, uf)
    if (falta) {
      setErro(falta)
      return
    }
    setSalvando(true)
    setErro(null)
    try {
      const salvo = await api<EnderecoEntrega>(`/api/v1/clientes/${clienteId}/enderecos-entrega`, {
        method: 'POST',
        body: JSON.stringify(payloadEnderecoEntrega(valor)),
      })
      onSalvo(salvo)
    } catch (err) {
      setErro(err instanceof Error ? err.message : 'Falha ao salvar o endereço.')
      setSalvando(false)
    }
  }

  return (
    <dialog
      ref={ref}
      className="vinc-dialog"
      aria-label="Novo endereço de entrega"
      onCancel={(e) => {
        e.preventDefault()
        onFechar()
      }}
    >
      <div className="vinc-head">
        <h2>Novo endereço de entrega</h2>
        <button type="button" className="btn secondary" onClick={onFechar}>
          Fechar
        </button>
      </div>
      <form className="entrega-dialog" onSubmit={salvar}>
        <p className="muted">O endereço fica salvo no cadastro do cliente.</p>
        <CamposEnderecoEntrega
          valor={valor}
          disabled={salvando}
          onChange={(patch) => setValor((atual) => ({ ...atual, ...patch(atual) }))}
          onErr={(m) => setErro(m || null)}
        />
        {erro && <p className="err">{erro}</p>}
        <button type="submit" className="btn" disabled={salvando}>
          {salvando ? 'Salvando…' : 'Salvar e usar'}
        </button>
      </form>
    </dialog>
  )
}

export function EscolherEntrega({
  cliente,
  valor,
  disabled,
  onChange,
  onNovo,
}: {
  cliente: EnderecoResumo & { enderecos_entrega?: EnderecoEntrega[] }
  valor: number | null
  disabled?: boolean
  onChange: (id: number | null) => void
  onNovo?: () => void
}) {
  const lista = cliente.enderecos_entrega ?? []
  const atual = lista.find((e) => e.id === valor)
  return (
    <div className="entrega-escolha">
      <label>
        Entregar em
        <select
          value={atual?.id ?? ''}
          disabled={disabled}
          onChange={(e) => onChange(e.target.value ? Number(e.target.value) : null)}
        >
          <option value="">Endereço principal do cliente</option>
          {lista.map((e) => (
            <option key={e.id} value={e.id ?? ''}>
              {e.apelido}
              {e.preferido ? ' (preferido)' : ''}
            </option>
          ))}
        </select>
      </label>
      {onNovo && (
        <button type="button" className="btn secondary" disabled={disabled} onClick={onNovo}>
          + Novo endereço
        </button>
      )}
      <p className="muted entrega-resumo">
        {resumoEndereco(atual ?? cliente) || 'Cliente sem endereço cadastrado.'}
        {atual?.recebedor ? ` · recebe ${atual.recebedor}` : ''}
      </p>
    </div>
  )
}
