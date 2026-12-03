import type { CnaeSecundario } from '../lib/api'
import { formatCnaeCodigo } from '../lib/cnpjConsulta'

type Props = {
  cnae: string
  cnaeDescricao: string
  cnaesSecundarios: CnaeSecundario[]
  onCnaeChange?: (codigo: string) => void
  onCnaeDescricaoChange?: (descricao: string) => void
  editable?: boolean
}

export function CnaesAtividadesPanel({
  cnae,
  cnaeDescricao,
  cnaesSecundarios,
  onCnaeChange,
  onCnaeDescricaoChange,
  editable = true,
}: Props) {
  return (
    <div className="form-section">
      <div className="panel-title">
        <h3>Atividades — CNAE</h3>
        <span className="form-hint">Principal gravado · secundários persistidos · origem API free</span>
      </div>

      <div className="form-grid cnae-principal">
        <label>
          CNAE principal
          <input
            value={cnae}
            onChange={(e) => onCnaeChange?.(e.target.value)}
            readOnly={!editable}
            placeholder="0000000"
          />
        </label>
        <label className="span-2">
          Descrição
          <input
            value={cnaeDescricao}
            onChange={(e) => onCnaeDescricaoChange?.(e.target.value)}
            readOnly={!editable}
            placeholder="Descrição do CNAE principal"
          />
        </label>
      </div>

      <h4 className="subhead">CNAEs secundários</h4>
      {cnaesSecundarios.length === 0 ? (
        <div className="empty-panel">
          Nenhum CNAE secundário. Consulte o CNPJ na API free para preencher.
        </div>
      ) : (
        <div className="table-wrap">
          <table className="data-table">
            <thead>
              <tr>
                <th>Código</th>
                <th>Descrição</th>
              </tr>
            </thead>
            <tbody>
              {cnaesSecundarios.map((c) => (
                <tr key={c.codigo}>
                  <td>
                    <code>{formatCnaeCodigo(c.codigo)}</code>
                  </td>
                  <td>{c.descricao || '—'}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      )}
    </div>
  )
}
