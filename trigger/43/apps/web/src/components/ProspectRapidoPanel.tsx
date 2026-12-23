import { useRef, useState } from 'react';
import {
  ApiError,
  api,
  patchEnderecoFromCep,
  type CepConsulta,
  type CnpjConsulta,
  type Parceiro,
} from '../lib/api';
import { formatCepInput, formatCnpjCpf, formatWhatsAppInput, onlyDigits } from '../lib/format';
import { ORIGENS_LEAD } from '../lib/origemLead';

const UFS = [
  'AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG',
  'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO',
];

export type ProspectCandidato = {
  id: number;
  codigo: string;
  razao_social: string;
  is_prospect: boolean;
  papel_cliente: boolean;
  municipio: string | null;
  uf: string | null;
  whatsapp: string | null;
  email: string | null;
  cnpj_cpf: string | null;
};

type Props = {
  open: boolean;
  onClose: () => void;
  onCreated: (parceiro: Parceiro) => void;
  onReuse: (candidato: ProspectCandidato) => void;
  disabled?: boolean;
  /** Modo dedicado do wizard: sem Fechar; ocupa a seção (não drawer auxiliar). */
  embedded?: boolean;
};

type FormState = {
  nome: string;
  whatsapp: string;
  email: string;
  cep: string;
  logradouro: string;
  numero: string;
  complemento: string;
  bairro: string;
  municipio: string;
  uf: string;
  ibge: string;
  cnpj_cpf: string;
  origem_lead: string;
};

const empty: FormState = {
  nome: '',
  whatsapp: '',
  email: '',
  cep: '',
  logradouro: '',
  numero: '',
  complemento: '',
  bairro: '',
  municipio: '',
  uf: 'MG',
  ibge: '',
  cnpj_cpf: '',
  origem_lead: '',
};

function blankToNull(value: string): string | null {
  const t = value.trim();
  return t === '' ? null : t;
}

export function ProspectRapidoPanel({
  open,
  onClose,
  onCreated,
  onReuse,
  disabled,
  embedded = false,
}: Props) {
  const [form, setForm] = useState<FormState>(empty);
  const [pending, setPending] = useState(false);
  const [consultingCep, setConsultingCep] = useState(false);
  const [consultingCnpj, setConsultingCnpj] = useState(false);
  const [erro, setErro] = useState<string | null>(null);
  const [cepOk, setCepOk] = useState<string | null>(null);
  const [cnpjOk, setCnpjOk] = useState<string | null>(null);
  const [candidatos, setCandidatos] = useState<ProspectCandidato[]>([]);
  const lastCepConsultado = useRef('');
  const cepSeq = useRef(0);
  const cnpjSeq = useRef(0);

  if (!open) return null;

  const set = <K extends keyof FormState>(key: K, value: FormState[K]) => {
    setForm((prev) => ({ ...prev, [key]: value }));
    setCandidatos([]);
    setErro(null);
    if (key === 'cep') setCepOk(null);
    if (key === 'cnpj_cpf') setCnpjOk(null);
  };

  const aplicarCep = (d: CepConsulta) => {
    setForm((prev) => ({
      ...prev,
      ...patchEnderecoFromCep(d, prev),
    }));
    setCandidatos([]);
    const temLogradouro = Boolean(d.logradouro?.trim());
    setCepOk(
      temLogradouro
        ? 'Endereço encontrado — complete o número (e o complemento, se houver).'
        : 'CEP encontrado (sem logradouro) — complete rua, número e bairro.',
    );
  };

  const consultarCep = async (digitsArg?: string) => {
    if (disabled || pending) return;
    const cep = digitsArg ?? onlyDigits(form.cep);
    if (cep.length !== 8) {
      setErro('Informe um CEP com 8 dígitos para buscar o endereço.');
      setCepOk(null);
      return;
    }
    if (consultingCep && lastCepConsultado.current === cep) return;

    const seq = ++cepSeq.current;
    lastCepConsultado.current = cep;
    setConsultingCep(true);
    setErro(null);
    setCepOk(null);
    try {
      const res = await api.get<{ data: CepConsulta }>(`/consulta/cep/${cep}`);
      if (seq !== cepSeq.current) return;
      aplicarCep(res.data);
    } catch (e) {
      if (seq !== cepSeq.current) return;
      lastCepConsultado.current = '';
      setCepOk(null);
      setErro(e instanceof ApiError ? e.message : 'CEP não encontrado.');
    } finally {
      if (seq === cepSeq.current) setConsultingCep(false);
    }
  };

  const onCepChange = (raw: string) => {
    const digits = onlyDigits(raw).slice(0, 8);
    set('cep', digits);
    if (digits.length !== 8) {
      lastCepConsultado.current = '';
      return;
    }
    if (digits !== lastCepConsultado.current) {
      void consultarCep(digits);
    }
  };

  /** Preenche só o mínimo do prospect (nome + endereço + e-mail se vazio) — sem fiscal/CNAE. */
  const aplicarCnpj = (d: CnpjConsulta, digits: string) => {
    setForm((prev) => {
      const cep = d.cep ? onlyDigits(d.cep).slice(0, 8) : prev.cep;
      if (cep.length === 8) {
        lastCepConsultado.current = cep;
      }
      const uf = (d.uf ?? prev.uf).toUpperCase().slice(0, 2);
      return {
        ...prev,
        cnpj_cpf: digits,
        nome: (d.razao_social?.trim() || prev.nome),
        logradouro: d.logradouro ?? prev.logradouro,
        numero: d.numero ?? prev.numero,
        complemento: d.complemento ?? prev.complemento,
        bairro: d.bairro ?? prev.bairro,
        municipio: d.municipio ?? prev.municipio,
        uf: uf.length === 2 ? uf : prev.uf,
        cep,
        ibge:
          d.ibge ??
          (d.codigo_municipio_ibge != null ? String(d.codigo_municipio_ibge) : prev.ibge),
        email: prev.email.trim() ? prev.email : (d.email ?? prev.email),
      };
    });
    setCandidatos([]);
    setCepOk(null);
    setCnpjOk('Dados da Receita aplicados — confira nome e endereço.');
  };

  const consultarCnpj = async () => {
    if (disabled || pending || consultingCnpj) return;
    const digits = onlyDigits(form.cnpj_cpf).slice(0, 14);
    if (digits.length === 11) {
      setErro('CPF registrado no cadastro; consulta automática vale só para CNPJ (14 dígitos).');
      setCnpjOk(null);
      return;
    }
    if (digits.length !== 14) {
      setErro('Informe um CNPJ com 14 dígitos para consultar.');
      setCnpjOk(null);
      return;
    }

    const seq = ++cnpjSeq.current;
    setConsultingCnpj(true);
    setErro(null);
    setCnpjOk(null);
    try {
      const res = await api.get<{ data: CnpjConsulta }>(`/consulta/cnpj/${digits}`);
      if (seq !== cnpjSeq.current) return;
      aplicarCnpj(res.data, digits);
    } catch (e) {
      if (seq !== cnpjSeq.current) return;
      setCnpjOk(null);
      setErro(e instanceof ApiError ? e.message : 'Consulta CNPJ indisponível.');
    } finally {
      if (seq === cnpjSeq.current) setConsultingCnpj(false);
    }
  };

  const criar = async (forcar: boolean) => {
    if (disabled) return;
    const nome = form.nome.trim();
    if (!nome) {
      setErro('Informe o nome do cliente.');
      return;
    }
    if (!form.whatsapp.trim() && !form.email.trim()) {
      setErro('Informe WhatsApp ou e-mail (ao menos um).');
      return;
    }
    if (!form.municipio.trim() || form.uf.length !== 2) {
      setErro('Informe cidade e UF (busque pelo CEP ou preencha).');
      return;
    }

    setPending(true);
    setErro(null);
    try {
      const res = await api.post<{ data: Parceiro }>('/parceiros/prospect-rapido', {
        nome,
        whatsapp: form.whatsapp.trim() || null,
        email: form.email.trim() || null,
        cep: form.cep.trim() || null,
        logradouro: blankToNull(form.logradouro),
        numero: blankToNull(form.numero),
        complemento: blankToNull(form.complemento),
        bairro: blankToNull(form.bairro),
        municipio: form.municipio.trim(),
        uf: form.uf.toUpperCase(),
        ibge: form.ibge.trim() || null,
        cnpj_cpf: onlyDigits(form.cnpj_cpf) || null,
        origem_lead: form.origem_lead.trim() || null,
        forcar,
      });
      setForm(empty);
      setCandidatos([]);
      setCepOk(null);
      setCnpjOk(null);
      lastCepConsultado.current = '';
      onCreated(res.data);
      onClose();
    } catch (e) {
      if (e instanceof ApiError && e.status === 409) {
        const list = (e.payload?.candidatos as ProspectCandidato[]) ?? [];
        setCandidatos(list);
        setErro(e.message);
      } else {
        setErro(e instanceof ApiError ? e.message : 'Não foi possível criar o cliente novo.');
      }
    } finally {
      setPending(false);
    }
  };

  const busy = disabled || pending;

  return (
    <div className={`prospect-rapido${embedded ? ' prospect-rapido--embedded' : ''}`}>
      <div className="prospect-rapido-head">
        <div>
          <strong>{embedded ? 'Cadastro mínimo do cliente novo' : 'Cliente novo (cadastro mínimo)'}</strong>
          <p className="form-hint" style={{ margin: '0.25rem 0 0' }}>
            Nome + (WhatsApp ou e-mail) + cidade/UF (~30s). CNPJ consulta razão e endereço; CEP
            também busca o endereço. Se CNPJ e endereço já estiverem completos, o cadastro nasce
            como cliente. Senão, o cliente informa esses dados ao aprovar.
          </p>
        </div>
        {!embedded ? (
          <button type="button" className="btn btn-secondary btn-sm" onClick={onClose} disabled={pending}>
            Fechar
          </button>
        ) : null}
      </div>

      {erro ? <p className="form-error">{erro}</p> : null}

      <div className="form-grid">
        <div className="form-group">
          <label>
            CNPJ/CPF <span className="field-note">opc. · CNPJ consulta</span>
          </label>
          <div className="input-action">
            <input
              inputMode="numeric"
              autoComplete="off"
              value={formatCnpjCpf(form.cnpj_cpf)}
              onChange={(e) => set('cnpj_cpf', onlyDigits(e.target.value).slice(0, 14))}
              placeholder="CPF ou CNPJ"
              disabled={busy}
            />
            <button
              type="button"
              className="btn btn-secondary btn-sm"
              disabled={busy || consultingCnpj}
              onClick={() => void consultarCnpj()}
              title="Consulta razão social e endereço (somente CNPJ)"
            >
              {consultingCnpj ? '…' : 'Consultar'}
            </button>
          </div>
          {cnpjOk ? <p className="form-hint" style={{ margin: 0 }}>{cnpjOk}</p> : null}
        </div>
        <div className="form-group">
          <label>Origem do lead (opc.)</label>
          <select
            value={form.origem_lead}
            onChange={(e) => set('origem_lead', e.target.value)}
            disabled={busy}
          >
            <option value="">Não informado</option>
            {ORIGENS_LEAD.map((o) => (
              <option key={o.value} value={o.value}>
                {o.label}
              </option>
            ))}
          </select>
        </div>
        <div className="form-group span-full">
          <label>Nome *</label>
          <input
            value={form.nome}
            onChange={(e) => set('nome', e.target.value)}
            placeholder="Como o contato se apresentou"
            disabled={busy}
            autoFocus
          />
        </div>
        <div className="form-group">
          <label>WhatsApp</label>
          <input
            type="tel"
            inputMode="tel"
            autoComplete="tel"
            value={formatWhatsAppInput(form.whatsapp)}
            onChange={(e) => set('whatsapp', onlyDigits(e.target.value).slice(0, 11))}
            placeholder="(31) 99999-9999"
            disabled={busy}
          />
        </div>
        <div className="form-group">
          <label>E-mail</label>
          <input
            type="email"
            value={form.email}
            onChange={(e) => set('email', e.target.value)}
            placeholder="opcional se tiver WhatsApp"
            disabled={busy}
          />
        </div>
        <div className="form-group">
          <label>
            CEP <span className="field-note">busca endereço</span>
          </label>
          <div className="input-action">
            <input
              inputMode="numeric"
              autoComplete="postal-code"
              value={formatCepInput(form.cep)}
              onChange={(e) => onCepChange(e.target.value)}
              onBlur={(e) => {
                const digits = onlyDigits(e.target.value);
                if (digits.length === 8 && lastCepConsultado.current !== digits) {
                  void consultarCep(digits);
                }
              }}
              placeholder="00000-000"
              disabled={busy}
            />
            <button
              type="button"
              className="btn btn-secondary btn-sm"
              disabled={busy || consultingCep}
              onClick={() => void consultarCep()}
            >
              {consultingCep ? '…' : 'Buscar'}
            </button>
          </div>
          {cepOk ? <p className="form-hint" style={{ margin: 0 }}>{cepOk}</p> : null}
        </div>
        <div className="form-group span-2">
          <label>Logradouro</label>
          <input
            value={form.logradouro}
            onChange={(e) => set('logradouro', e.target.value)}
            placeholder="preenchido pelo CEP — ajuste se preciso"
            disabled={busy}
          />
        </div>
        <div className="form-group">
          <label>Número</label>
          <input
            value={form.numero}
            onChange={(e) => set('numero', e.target.value)}
            placeholder="s/n se não houver"
            disabled={busy}
          />
        </div>
        <div className="form-group">
          <label>Complemento</label>
          <input
            value={form.complemento}
            onChange={(e) => set('complemento', e.target.value)}
            placeholder="sala, loja…"
            disabled={busy}
          />
        </div>
        <div className="form-group">
          <label>Bairro</label>
          <input
            value={form.bairro}
            onChange={(e) => set('bairro', e.target.value)}
            disabled={busy}
          />
        </div>
        <div className="form-group">
          <label>Cidade *</label>
          <input
            value={form.municipio}
            onChange={(e) => set('municipio', e.target.value)}
            placeholder="pelo CEP ou manual"
            disabled={busy}
          />
        </div>
        <div className="form-group">
          <label>UF *</label>
          <select
            value={form.uf}
            onChange={(e) => set('uf', e.target.value)}
            disabled={busy}
          >
            {UFS.map((u) => (
              <option key={u} value={u}>
                {u}
              </option>
            ))}
          </select>
        </div>
      </div>

      {candidatos.length > 0 ? (
        <div className="prospect-dup-box">
          <p className="form-hint" style={{ marginTop: 0 }}>
            Achamos cadastros parecidos — reutilize (nunca duplicar) ou confirme criação nova:
          </p>
          <ul className="prospect-dup-list">
            {candidatos.map((c) => (
              <li key={c.id}>
                <div>
                  <strong>
                    {c.codigo} — {c.razao_social}
                  </strong>
                  <span className="muted">
                    {' '}
                    · {[c.is_prospect ? 'cliente novo' : null, c.papel_cliente ? 'cliente' : null]
                      .filter(Boolean)
                      .join(', ') || 'parceiro'}
                    {c.municipio ? ` · ${c.municipio}/${c.uf ?? ''}` : ''}
                    {c.whatsapp ? ` · ${c.whatsapp}` : ''}
                    {c.email ? ` · ${c.email}` : ''}
                  </span>
                </div>
                <button
                  type="button"
                  className="btn btn-primary btn-sm"
                  disabled={pending}
                  onClick={() => {
                    onReuse(c);
                    setForm(empty);
                    setCandidatos([]);
                    setCepOk(null);
                    setCnpjOk(null);
                    lastCepConsultado.current = '';
                    onClose();
                  }}
                >
                  Usar este
                </button>
              </li>
            ))}
          </ul>
          <button
            type="button"
            className="btn btn-secondary btn-sm"
            disabled={pending}
            onClick={() => void criar(true)}
          >
            Criar mesmo assim (não é duplicado)
          </button>
        </div>
      ) : (
        <div className="btn-row" style={{ marginTop: '0.85rem' }}>
          <button
            type="button"
            className="btn btn-primary"
            disabled={busy}
            onClick={() => void criar(false)}
          >
            {pending ? 'Salvando…' : 'Criar e usar no orçamento'}
          </button>
        </div>
      )}
    </div>
  );
}
