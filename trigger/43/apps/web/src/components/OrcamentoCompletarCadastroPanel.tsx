import { useState } from 'react';
import {
  ApiError,
  api,
  type CepConsulta,
  type CnpjConsulta,
  type OrcamentoCadastroAceite,
} from '../lib/api';
import { formatCepInput, formatCnpjCpf, onlyDigits } from '../lib/format';

const UFS = [
  'AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG',
  'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO',
];

type Props = {
  orcamentoId: number;
  inicial?: OrcamentoCadastroAceite | null;
  disabled?: boolean;
  onConcluido: () => void;
};

export function OrcamentoCompletarCadastroPanel({
  orcamentoId,
  inicial,
  disabled,
  onConcluido,
}: Props) {
  const docInicial = onlyDigits(inicial?.cnpj_cpf ?? '');
  const [tipo, setTipo] = useState(docInicial.length === 11 ? 'PF' : 'PJ');
  const [doc, setDoc] = useState(docInicial);
  const [razao, setRazao] = useState(inicial?.razao_social ?? '');
  const [cep, setCep] = useState(onlyDigits(inicial?.cep ?? ''));
  const [logradouro, setLogradouro] = useState(inicial?.logradouro ?? '');
  const [numero, setNumero] = useState(inicial?.numero ?? '');
  const [complemento, setComplemento] = useState(inicial?.complemento ?? '');
  const [bairro, setBairro] = useState(inicial?.bairro ?? '');
  const [municipio, setMunicipio] = useState(inicial?.municipio ?? '');
  const [uf, setUf] = useState((inicial?.uf ?? '').toUpperCase());
  const [pending, setPending] = useState(false);
  const [erro, setErro] = useState<string | null>(null);

  const consultarCnpj = async () => {
    const digits = onlyDigits(doc);
    if (digits.length !== 14) {
      setErro('Informe o CNPJ com 14 dígitos para consultar.');
      return;
    }
    setPending(true);
    setErro(null);
    try {
      const res = await api.get<{ data: CnpjConsulta }>(`/consulta/cnpj/${digits}`);
      const d = res.data;
      setTipo('PJ');
      if (d.razao_social) setRazao(d.razao_social);
      if (d.cep) setCep(onlyDigits(d.cep).slice(0, 8));
      if (d.logradouro) setLogradouro(d.logradouro);
      if (d.numero) setNumero(d.numero);
      if (d.complemento) setComplemento(d.complemento);
      if (d.bairro) setBairro(d.bairro);
      if (d.municipio) setMunicipio(d.municipio);
      if (d.uf) setUf(d.uf.toUpperCase().slice(0, 2));
    } catch (e) {
      setErro(e instanceof ApiError ? e.message : 'Consulta de CNPJ indisponível. Preencha manualmente.');
    } finally {
      setPending(false);
    }
  };

  const consultarCep = async () => {
    const digits = onlyDigits(cep);
    if (digits.length !== 8) {
      setErro('Informe o CEP com 8 dígitos.');
      return;
    }
    setPending(true);
    setErro(null);
    try {
      const res = await api.get<{ data: CepConsulta }>(`/consulta/cep/${digits}`);
      const d = res.data;
      if (d.logradouro) setLogradouro(d.logradouro);
      if (d.bairro) setBairro(d.bairro);
      if (d.localidade) setMunicipio(d.localidade);
      if (d.uf) setUf(d.uf.toUpperCase().slice(0, 2));
    } catch (e) {
      setErro(e instanceof ApiError ? e.message : 'CEP não encontrado. Preencha o endereço.');
    } finally {
      setPending(false);
    }
  };

  const salvar = async () => {
    setPending(true);
    setErro(null);
    try {
      await api.post(`/orcamentos/${orcamentoId}/completar-cadastro-cliente`, {
        tipo_pessoa: tipo,
        cnpj_cpf: onlyDigits(doc),
        razao_social: razao.trim(),
        cep: onlyDigits(cep),
        logradouro: logradouro.trim(),
        numero: numero.trim(),
        complemento: complemento.trim() || null,
        bairro: bairro.trim(),
        municipio: municipio.trim(),
        uf,
      });
      onConcluido();
    } catch (e) {
      if (e instanceof ApiError) {
        const first = e.details ? Object.values(e.details).flat().find(Boolean) : undefined;
        setErro(first || e.message);
      } else {
        setErro('Não foi possível salvar o cadastro.');
      }
    } finally {
      setPending(false);
    }
  };

  const busy = disabled || pending;

  return (
    <div className="orc-completar-cadastro">
      <p className="orc-share-hint">
        Se já tiver CNPJ ou CPF e o endereço, complete aqui. O mesmo cadastro vira cliente e o
        envio segue nesta tela.
      </p>
      {erro ? <p className="form-error">{erro}</p> : null}
      <div className="form-grid">
        <div className="form-group">
          <label>Tipo</label>
          <select value={tipo} disabled={busy} onChange={(e) => setTipo(e.target.value)}>
            <option value="PJ">Empresa (CNPJ)</option>
            <option value="PF">Pessoa (CPF)</option>
          </select>
        </div>
        <div className="form-group">
          <label>{tipo === 'PF' ? 'CPF' : 'CNPJ'}</label>
          <div className="input-action">
            <input
              inputMode="numeric"
              value={formatCnpjCpf(doc)}
              disabled={busy}
              onChange={(e) => setDoc(onlyDigits(e.target.value).slice(0, 14))}
            />
            {tipo === 'PJ' ? (
              <button type="button" className="btn btn-secondary btn-sm" disabled={busy} onClick={() => void consultarCnpj()}>
                Consultar
              </button>
            ) : null}
          </div>
        </div>
        <div className="form-group span-full">
          <label>Razão social / nome</label>
          <input value={razao} disabled={busy} onChange={(e) => setRazao(e.target.value)} />
        </div>
        <div className="form-group">
          <label>CEP</label>
          <div className="input-action">
            <input
              inputMode="numeric"
              value={formatCepInput(cep)}
              disabled={busy}
              onChange={(e) => setCep(onlyDigits(e.target.value).slice(0, 8))}
            />
            <button type="button" className="btn btn-secondary btn-sm" disabled={busy} onClick={() => void consultarCep()}>
              Buscar
            </button>
          </div>
        </div>
        <div className="form-group span-2">
          <label>Logradouro</label>
          <input value={logradouro} disabled={busy} onChange={(e) => setLogradouro(e.target.value)} />
        </div>
        <div className="form-group">
          <label>Número</label>
          <input value={numero} disabled={busy} onChange={(e) => setNumero(e.target.value)} />
        </div>
        <div className="form-group">
          <label>Complemento</label>
          <input value={complemento} disabled={busy} onChange={(e) => setComplemento(e.target.value)} />
        </div>
        <div className="form-group">
          <label>Bairro</label>
          <input value={bairro} disabled={busy} onChange={(e) => setBairro(e.target.value)} />
        </div>
        <div className="form-group">
          <label>Cidade</label>
          <input value={municipio} disabled={busy} onChange={(e) => setMunicipio(e.target.value)} />
        </div>
        <div className="form-group">
          <label>UF</label>
          <select value={uf} disabled={busy} onChange={(e) => setUf(e.target.value)}>
            <option value="">UF</option>
            {UFS.map((item) => (
              <option key={item} value={item}>{item}</option>
            ))}
          </select>
        </div>
      </div>
      <div className="btn-row" style={{ marginTop: '0.75rem' }}>
        <button type="button" className="btn btn-secondary" disabled={busy} onClick={() => void salvar()}>
          {pending ? 'Salvando…' : 'Salvar como cliente'}
        </button>
      </div>
    </div>
  );
}
