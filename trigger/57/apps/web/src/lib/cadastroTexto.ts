import { useState, type Dispatch, type SetStateAction } from 'react'

const CAMPOS_MAIUSCULAS = [
  'nome',
  'nome_fantasia',
  'ie',
  'im',
  'suframa',
  'logradouro',
  'numero',
  'complemento',
  'bairro',
  'municipio',
  'uf',
  'cnae_descricao',
] as const

type Campo = (typeof CAMPOS_MAIUSCULAS)[number]
export type CadastroTexto = Record<Campo, string>
type Snapshot = Partial<Record<Campo, string>>

function maiusculas(v: string): string {
  return v.toLocaleUpperCase('pt-BR')
}

/** Campos extras de um cadastro específico que também entram nas maiúsculas. */
export type MaiusculasExtras<T> = {
  pendente: (form: T) => boolean
  converter: (form: T) => Partial<T>
  capturar: (form: T) => Partial<T>
}

/** Nome fantasia acompanha a razão social até ser editado; maiúsculas com desfazer. */
export function useCadastroTexto<T extends CadastroTexto>(
  form: T,
  setForm: Dispatch<SetStateAction<T>>,
  extras?: MaiusculasExtras<T>,
) {
  const [acompanha, setAcompanha] = useState(true)
  const [anterior, setAnterior] = useState<Snapshot | null>(null)
  const [extrasAnteriores, setExtrasAnteriores] = useState<{ antes: Partial<T>; depois: Partial<T> } | null>(null)

  const podeDesfazer =
    anterior !== null &&
    (Object.keys(anterior) as Campo[]).every((k) => form[k] === maiusculas(anterior[k] ?? '')) &&
    (!extrasAnteriores ||
      (Object.keys(extrasAnteriores.depois) as (keyof T)[]).every((k) => form[k] === extrasAnteriores.depois[k]))
  const podeConverter =
    CAMPOS_MAIUSCULAS.some((k) => form[k] !== maiusculas(form[k])) || Boolean(extras?.pendente(form))

  function alterarCampo(key: string, value: unknown) {
    if (key === 'nome_fantasia') {
      setAcompanha(false)
    } else if (key === 'nome' && acompanha && typeof value === 'string') {
      setForm((prev) => ({ ...prev, nome_fantasia: value }))
    }
  }

  function nomesDaConsulta(prev: T, d: { nome?: string | null; nome_fantasia?: string | null }) {
    const nome = d.nome || prev.nome
    if (d.nome_fantasia) return { nome, nome_fantasia: d.nome_fantasia }
    if (acompanha || !prev.nome_fantasia.trim()) return { nome, nome_fantasia: nome }
    return { nome, nome_fantasia: prev.nome_fantasia }
  }

  function registrarConsulta(d: { nome_fantasia?: string | null }) {
    setAnterior(null)
    if (d.nome_fantasia) setAcompanha(false)
    else if (!form.nome_fantasia.trim()) setAcompanha(true)
  }

  function abrir(cadastro: T): T {
    setAnterior(null)
    const vazio = !cadastro.nome_fantasia.trim()
    setAcompanha(vazio)
    return vazio ? { ...cadastro, nome_fantasia: cadastro.nome } : cadastro
  }

  function salvo(cadastro: T): T {
    setAnterior(null)
    setAcompanha(false)
    return cadastro
  }

  function novo() {
    setAnterior(null)
    setAcompanha(true)
  }

  function alternarMaiusculas() {
    if (podeDesfazer && anterior) {
      const volta = extrasAnteriores?.antes ?? {}
      setForm((prev) => ({ ...prev, ...anterior, ...volta }))
      setAnterior(null)
      setExtrasAnteriores(null)
      return
    }
    const antes: Snapshot = {}
    const depois: Snapshot = {}
    for (const k of CAMPOS_MAIUSCULAS) {
      const v = maiusculas(form[k])
      if (v !== form[k]) {
        antes[k] = form[k]
        depois[k] = v
      }
    }
    const extra = extras?.pendente(form) ? { antes: extras.capturar(form), depois: extras.converter(form) } : null
    if (Object.keys(antes).length === 0 && !extra) return
    setForm((prev) => ({ ...prev, ...depois, ...(extra?.depois ?? {}) }))
    setAnterior(antes)
    setExtrasAnteriores(extra)
  }

  return {
    alterarCampo,
    nomesDaConsulta,
    registrarConsulta,
    abrir,
    salvo,
    novo,
    maiusculas: {
      desfazer: podeDesfazer,
      disponivel: podeDesfazer || podeConverter,
      alternar: alternarMaiusculas,
    },
  }
}
