import { useEffect, useRef, useState } from 'react'

type Ponto = {
  rotulo: string
  valor: number
}

type Props = {
  pontos: Ponto[]
  tipo: 'colunas' | 'linhas'
  formato: (n: number) => string
  formatoEixo?: (n: number) => string
  rotuloEixo: string
}

const ANGULO = 42
const FONTE = 10

function eixoPadrao(n: number): string {
  const abs = Math.abs(n)
  if (abs >= 1_000_000) {
    return `${(n / 1_000_000).toLocaleString('pt-BR', { maximumFractionDigits: 1 })} mi`
  }
  if (abs >= 1000) {
    return `${(n / 1000).toLocaleString('pt-BR', { maximumFractionDigits: 1 })} mil`
  }
  return n.toLocaleString('pt-BR', { maximumFractionDigits: 2 })
}

function larguraTexto(texto: string): number {
  return Math.max(16, texto.length * 5.8)
}

function indicesVisiveis(n: number, xDe: (i: number) => number, folga: number): number[] {
  if (n <= 0) return []
  if (n === 1) return [0]
  const ids: number[] = [0]
  let ultimo = xDe(0)
  for (let i = 1; i < n - 1; i++) {
    const x = xDe(i)
    if (x - ultimo >= folga) {
      ids.push(i)
      ultimo = x
    }
  }
  const ultimoIdx = ids[ids.length - 1]
  if (n - 1 !== ultimoIdx) {
    if (xDe(n - 1) - xDe(ultimoIdx) < folga && ids.length > 1) {
      ids[ids.length - 1] = n - 1
    } else {
      ids.push(n - 1)
    }
  }
  return ids
}

export function GraficoFaturamento({ pontos, tipo, formato, formatoEixo, rotuloEixo }: Props) {
  const wrapRef = useRef<HTMLDivElement>(null)
  const [box, setBox] = useState({ w: 640, h: 196 })

  useEffect(() => {
    const el = wrapRef.current
    if (!el) return
    const sync = () => {
      const w = Math.max(260, Math.floor(el.clientWidth))
      const h = Math.max(160, Math.floor(el.clientHeight))
      setBox((cur) => (cur.w === w && cur.h === h ? cur : { w, h }))
    }
    sync()
    const ro = new ResizeObserver(sync)
    ro.observe(el)
    return () => ro.disconnect()
  }, [])

  const W = box.w
  const H = box.h
  const eixo = formatoEixo ?? eixoPadrao
  const max = Math.max(0, ...pontos.map((p) => p.valor))
  const teto = max <= 0 ? 1 : max * 1.08
  const ticks = [0, 0.5, 1].map((f) => teto * f)
  const rotulosEixo = ticks.map(eixo)
  const maiorRotuloY = Math.max(3, ...rotulosEixo.map((s) => s.length))
  const n = Math.max(pontos.length, 1)
  const maiorPeriodo = pontos.reduce((acc, p) => (p.rotulo.length > acc.length ? p.rotulo : acc), '')
  const larguraPeriodo = larguraTexto(maiorPeriodo || '0000')
  const padEixoY = Math.min(72, Math.max(42, 10 + maiorRotuloY * 6.1))
  const passoGuess = Math.max(8, (W - padEixoY - 12) / n)
  const girar = n > 1 && passoGuess < larguraPeriodo + 8
  const rad = (ANGULO * Math.PI) / 180
  const PAD = {
    t: 10,
    r: girar ? 16 : Math.max(12, Math.ceil(larguraPeriodo / 2) + 4),
    b: girar
      ? Math.min(82, Math.max(44, Math.ceil(14 + larguraPeriodo * Math.sin(rad) + FONTE * Math.cos(rad))))
      : 26,
    l: girar ? padEixoY : Math.max(padEixoY, Math.ceil(larguraPeriodo / 2) + 4),
  }
  const innerW = Math.max(40, W - PAD.l - PAD.r)
  const innerH = Math.max(40, H - PAD.t - PAD.b)
  const passo = innerW / n
  const folga = girar ? 16 : larguraPeriodo + 6

  function xCentro(i: number): number {
    return PAD.l + passo * i + passo / 2
  }

  function yDe(v: number): number {
    return PAD.t + innerH - (v / teto) * innerH
  }

  const linha = pontos
    .map((p, i) => `${i === 0 ? 'M' : 'L'} ${xCentro(i).toFixed(1)} ${yDe(p.valor).toFixed(1)}`)
    .join(' ')
  const visiveis = new Set(indicesVisiveis(pontos.length, xCentro, folga))

  return (
    <div ref={wrapRef} className="fat-grafico-canvas">
      <svg
        className="fat-grafico"
        width={W}
        height={H}
        viewBox={`0 0 ${W} ${H}`}
        role="img"
        aria-label={`Gráfico de ${rotuloEixo}`}
      >
        {ticks.map((t, i) => {
          const y = yDe(t)
          return (
            <g key={t}>
              <line x1={PAD.l} x2={W - PAD.r} y1={y} y2={y} className="fat-grafico-grade" />
              <text x={PAD.l - 6} y={y + 3} textAnchor="end" className="fat-grafico-eixo">
                {rotulosEixo[i]}
              </text>
            </g>
          )
        })}
        {tipo === 'colunas'
          ? pontos.map((p, i) => {
              const largura = Math.max(5, Math.min(28, passo * 0.58))
              const x = xCentro(i) - largura / 2
              const y = yDe(p.valor)
              const h = Math.max(0, PAD.t + innerH - y)
              return (
                <rect
                  key={p.rotulo + i}
                  x={x}
                  y={y}
                  width={largura}
                  height={h}
                  className="fat-grafico-barra"
                  rx="2"
                >
                  <title>{`${p.rotulo}: ${formato(p.valor)}`}</title>
                </rect>
              )
            })
          : (
            <>
              <path d={linha} className="fat-grafico-linha" fill="none" />
              {pontos.map((p, i) => (
                <circle
                  key={p.rotulo + i}
                  cx={xCentro(i)}
                  cy={yDe(p.valor)}
                  r="3"
                  className="fat-grafico-ponto"
                >
                  <title>{`${p.rotulo}: ${formato(p.valor)}`}</title>
                </circle>
              ))}
            </>
          )}
        {pontos.map((p, i) => {
          if (!visiveis.has(i)) return null
          const x = xCentro(i)
          const y = girar ? PAD.t + innerH + 12 : H - 8
          return (
            <text
              key={`r-${p.rotulo}-${i}`}
              x={x}
              y={y}
              textAnchor={girar ? 'end' : 'middle'}
              className="fat-grafico-rotulo"
              transform={girar ? `rotate(-${ANGULO} ${x} ${y})` : undefined}
            >
              {p.rotulo}
            </text>
          )
        })}
      </svg>
    </div>
  )
}
