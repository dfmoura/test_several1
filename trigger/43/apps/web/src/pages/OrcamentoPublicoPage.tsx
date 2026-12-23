import { useCallback, useEffect, useMemo, useState } from 'react';
import { useParams } from 'react-router-dom';
import QRCode from 'qrcode';
import { OrcamentoPropostaView } from '../components/OrcamentoPropostaView';
import { TriggerAttribution } from '../components/TriggerAttribution';
import {
  ApiError,
  api,
  type OrcamentoAdiantamentoPublico,
  type CepConsulta,
  type CnpjConsulta,
  type OrcamentoCadastroAceite,
  type OrcamentoComplementoFiscalPublico,
  type OrcamentoPropostaPublica,
} from '../lib/api';
import { BRAND } from '../lib/brand';
import { contarDecisoesModelos, type AcaoModeloCliente } from '../lib/modeloDecisao';
import { formatCepInput, formatCnpjCpf, formatCurrency, onlyDigits } from '../lib/format';
import { descontoAplicadoNoTotal } from '../lib/orcamentoForm';
import {
  defaultFaixasItens,
  faixaDoItem,
  isPropostaMultiItem,
  rotuloPropostaItem,
  totalDocumentoSelecionado,
} from '../lib/orcamentoPropostaItens';

type Decidido = {
  status: 'APROVADO' | 'REPROVADO';
  mensagem: string;
  statusExibicao?: string | null;
  adiantamento?: OrcamentoAdiantamentoPublico | null;
  complemento?: OrcamentoComplementoFiscalPublico | null;
} | null;

function CadastroAceiteFields({
  cadastro,
  pending,
  onChange,
  onErro,
}: {
  cadastro: OrcamentoCadastroAceite;
  pending: boolean;
  onChange: (next: OrcamentoCadastroAceite) => void;
  onErro: (msg: string | null) => void;
}) {
  const set = (patch: Partial<OrcamentoCadastroAceite>) => onChange({ ...cadastro, ...patch, precisa: true });

  const consultarCnpj = async () => {
    const digits = onlyDigits(cadastro.cnpj_cpf ?? '');
    if (digits.length !== 14) {
      onErro('Informe o CNPJ com 14 dígitos para consultar.');
      return;
    }
    onErro(null);
    try {
      const res = await api.publicGet<{ data: CnpjConsulta }>(`/publico/consulta/cnpj/${digits}`);
      const d = res.data;
      set({
        tipo_pessoa: 'PJ',
        razao_social: d.razao_social || cadastro.razao_social,
        cep: d.cep ? onlyDigits(d.cep).slice(0, 8) : cadastro.cep,
        logradouro: d.logradouro || cadastro.logradouro,
        numero: d.numero || cadastro.numero,
        complemento: d.complemento || cadastro.complemento,
        bairro: d.bairro || cadastro.bairro,
        municipio: d.municipio || cadastro.municipio,
        uf: d.uf ? d.uf.toUpperCase().slice(0, 2) : cadastro.uf,
      });
    } catch (e) {
      onErro(e instanceof ApiError ? e.message : 'Consulta indisponível. Preencha os dados manualmente.');
    }
  };

  const consultarCep = async () => {
    const digits = onlyDigits(cadastro.cep ?? '');
    if (digits.length !== 8) {
      onErro('Informe o CEP com 8 dígitos.');
      return;
    }
    onErro(null);
    try {
      const res = await api.publicGet<{ data: CepConsulta }>(`/publico/consulta/cep/${digits}`);
      const d = res.data;
      set({
        logradouro: d.logradouro || cadastro.logradouro,
        bairro: d.bairro || cadastro.bairro,
        municipio: d.localidade || cadastro.municipio,
        uf: d.uf ? d.uf.toUpperCase().slice(0, 2) : cadastro.uf,
      });
    } catch (e) {
      onErro(e instanceof ApiError ? e.message : 'CEP não encontrado. Preencha o endereço.');
    }
  };

  const doc = onlyDigits(cadastro.cnpj_cpf ?? '');

  return (
    <div className="orc-pub-complemento">
      <h3>Dados para aprovar</h3>
      <p className="orc-pub-muted">
        Para confirmar o pedido, informe CNPJ ou CPF e o endereço. A nota fiscal pode ser
        completada depois.
      </p>
      <div className="form-group">
        <label htmlFor="orc-pub-doc">CNPJ ou CPF</label>
        <div className="input-action">
          <input
            id="orc-pub-doc"
            inputMode="numeric"
            value={formatCnpjCpf(doc)}
            disabled={pending}
            onChange={(e) => set({ cnpj_cpf: onlyDigits(e.target.value).slice(0, 14) })}
          />
          {doc.length === 14 ? (
            <button type="button" className="btn btn-secondary btn-sm" disabled={pending} onClick={() => void consultarCnpj()}>
              Consultar
            </button>
          ) : null}
        </div>
      </div>
      <div className="form-group">
        <label htmlFor="orc-pub-razao">Razão social ou nome</label>
        <input
          id="orc-pub-razao"
          value={cadastro.razao_social ?? ''}
          disabled={pending}
          onChange={(e) => set({ razao_social: e.target.value })}
        />
      </div>
      <div className="form-group">
        <label htmlFor="orc-pub-cep">CEP</label>
        <div className="input-action">
          <input
            id="orc-pub-cep"
            inputMode="numeric"
            value={formatCepInput(cadastro.cep ?? '')}
            disabled={pending}
            onChange={(e) => set({ cep: onlyDigits(e.target.value).slice(0, 8) })}
          />
          <button type="button" className="btn btn-secondary btn-sm" disabled={pending} onClick={() => void consultarCep()}>
            Buscar
          </button>
        </div>
      </div>
      <div className="form-group">
        <label htmlFor="orc-pub-logradouro">Logradouro</label>
        <input
          id="orc-pub-logradouro"
          value={cadastro.logradouro ?? ''}
          disabled={pending}
          onChange={(e) => set({ logradouro: e.target.value })}
        />
      </div>
      <div className="form-group">
        <label htmlFor="orc-pub-numero">Número</label>
        <input
          id="orc-pub-numero"
          value={cadastro.numero ?? ''}
          disabled={pending}
          onChange={(e) => set({ numero: e.target.value })}
        />
      </div>
      <div className="form-group">
        <label htmlFor="orc-pub-complemento">Complemento</label>
        <input
          id="orc-pub-complemento"
          value={cadastro.complemento ?? ''}
          disabled={pending}
          onChange={(e) => set({ complemento: e.target.value })}
        />
      </div>
      <div className="form-group">
        <label htmlFor="orc-pub-bairro">Bairro</label>
        <input
          id="orc-pub-bairro"
          value={cadastro.bairro ?? ''}
          disabled={pending}
          onChange={(e) => set({ bairro: e.target.value })}
        />
      </div>
      <div className="form-group">
        <label htmlFor="orc-pub-cidade">Cidade</label>
        <input
          id="orc-pub-cidade"
          value={cadastro.municipio ?? ''}
          disabled={pending}
          onChange={(e) => set({ municipio: e.target.value })}
        />
      </div>
      <div className="form-group">
        <label htmlFor="orc-pub-uf">UF</label>
        <input
          id="orc-pub-uf"
          value={cadastro.uf ?? ''}
          maxLength={2}
          disabled={pending}
          onChange={(e) => set({ uf: e.target.value.toUpperCase().slice(0, 2) })}
        />
      </div>
    </div>
  );
}

function ComplementoFiscalPanel({
  token,
  complemento,
  onAtualizado,
}: {
  token: string;
  complemento: OrcamentoComplementoFiscalPublico;
  onAtualizado: (next: OrcamentoComplementoFiscalPublico, mensagem: string) => void;
}) {
  const [ie, setIe] = useState('');
  const [finalidade, setFinalidade] = useState('');
  const [emailXml, setEmailXml] = useState(complemento.sugestao_email ?? '');
  const [pending, setPending] = useState(false);
  const [erro, setErro] = useState<string | null>(null);
  const [oculto, setOculto] = useState(false);
  const [okMsg, setOkMsg] = useState<string | null>(null);

  if (!complemento.precisa || oculto) {
    return okMsg ? <p className="orc-pub-muted">{okMsg}</p> : null;
  }

  const salvar = async () => {
    setPending(true);
    setErro(null);
    try {
      const body: Record<string, string> = {};
      if (complemento.campos.ie && ie.trim()) body.ie = ie.trim();
      if (complemento.campos.finalidade && finalidade) body.finalidade = finalidade;
      if (complemento.campos.email_xml && emailXml.trim()) body.email_xml = emailXml.trim();
      const res = await api.publicPost<{
        data: { mensagem: string; complemento_fiscal: OrcamentoComplementoFiscalPublico };
      }>(`/publico/orcamentos/${token}/complemento-fiscal`, body);
      setOkMsg(res.data.mensagem);
      onAtualizado(res.data.complemento_fiscal, res.data.mensagem);
    } catch (e) {
      if (e instanceof ApiError && e.status === 429) {
        setErro('Muitas tentativas. Aguarde alguns segundos e tente novamente.');
      } else if (e instanceof ApiError) {
        const detalhe = e.details ? Object.values(e.details).flat().find(Boolean) : undefined;
        setErro(detalhe || e.message);
      } else {
        setErro('Não foi possível salvar os dados.');
      }
    } finally {
      setPending(false);
    }
  };

  return (
    <div className="orc-pub-complemento">
      <h2>Dados para a nota fiscal</h2>
      <p className="orc-pub-muted">
        Para emitirmos a nota depois da produção, confirme só o que ainda falta. Pode pular e
        informar depois ao comercial.
      </p>
      {complemento.campos.ie ? (
        <div className="form-group">
          <label htmlFor="orc-pub-ie">Inscrição estadual</label>
          <input
            id="orc-pub-ie"
            value={ie}
            onChange={(e) => setIe(e.target.value)}
            placeholder="Número, ISENTO, ou deixe em branco se não houver"
          />
        </div>
      ) : null}
      {complemento.campos.finalidade ? (
        <div className="form-group">
          <label htmlFor="orc-pub-finalidade">Como a mercadoria será usada</label>
          <select
            id="orc-pub-finalidade"
            value={finalidade}
            onChange={(e) => setFinalidade(e.target.value)}
          >
            <option value="">Selecione</option>
            <option value="REVENDA">Revenda</option>
            <option value="INDUSTRIALIZACAO">Industrialização / insumo</option>
            <option value="USO_CONSUMO">Uso e consumo</option>
          </select>
        </div>
      ) : null}
      {complemento.campos.email_xml ? (
        <div className="form-group">
          <label htmlFor="orc-pub-email-xml">E-mail para envio da nota fiscal</label>
          <input
            id="orc-pub-email-xml"
            type="email"
            value={emailXml}
            onChange={(e) => setEmailXml(e.target.value)}
            placeholder="nfe@suaempresa.com.br"
          />
        </div>
      ) : null}
      {erro ? <p className="form-error">{erro}</p> : null}
      <div className="btn-row orc-pub-btns">
        <button type="button" className="btn btn-primary" disabled={pending} onClick={() => void salvar()}>
          Salvar dados
        </button>
        <button
          type="button"
          className="btn btn-secondary"
          disabled={pending}
          onClick={() => setOculto(true)}
        >
          Agora não
        </button>
      </div>
    </div>
  );
}

function PixPanel({
  token,
  adiantamento,
  onCopied,
  onSimulado,
}: {
  token: string;
  adiantamento: OrcamentoAdiantamentoPublico;
  onCopied: (ok: boolean) => void;
  onSimulado: (adi: OrcamentoAdiantamentoPublico) => void;
}) {
  const copia = adiantamento.pix_copia_cola ?? '';
  const [qrUrl, setQrUrl] = useState<string | null>(null);
  const [simulando, setSimulando] = useState(false);
  const [simErro, setSimErro] = useState<string | null>(null);

  useEffect(() => {
    let cancelled = false;
    (async () => {
      if (adiantamento.pago || !copia) {
        setQrUrl(null);
        return;
      }
      // Preferência: QR do banco; senão gera a partir do EMV (copia e cola).
      const fromBank = adiantamento.pix_qr_base64;
      if (fromBank && fromBank.length > 200) {
        setQrUrl(fromBank.startsWith('data:') ? fromBank : `data:image/png;base64,${fromBank}`);
        return;
      }
      try {
        const url = await QRCode.toDataURL(copia, {
          errorCorrectionLevel: 'M',
          margin: 2,
          width: 240,
          color: { dark: '#111111', light: '#ffffff' },
        });
        if (!cancelled) setQrUrl(url);
      } catch {
        if (!cancelled) setQrUrl(null);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [copia, adiantamento.pago, adiantamento.pix_qr_base64]);

  const copy = async () => {
    if (!copia) return;
    try {
      await navigator.clipboard.writeText(copia);
      onCopied(true);
    } catch {
      onCopied(false);
    }
  };

  const simular = async () => {
    setSimulando(true);
    setSimErro(null);
    try {
      const res = await api.publicPost<{
        data: {
          mensagem: string;
          adiantamento: OrcamentoAdiantamentoPublico | null;
        };
      }>(`/publico/orcamentos/${token}/simular-pagamento-pix`, {});
      if (res.data.adiantamento) {
        onSimulado(res.data.adiantamento);
      }
    } catch (e) {
      if (e instanceof ApiError && e.status === 429) {
        setSimErro('Muitas tentativas. Aguarde alguns segundos e tente novamente.');
      } else {
        setSimErro(e instanceof ApiError ? e.message : 'Não foi possível confirmar o pagamento.');
      }
    } finally {
      setSimulando(false);
    }
  };

  if (adiantamento.pago) {
    return (
      <div className="orc-pub-pix orc-pub-pix--pago">
        <h2>Pagamento confirmado</h2>
        <p>Orçamento aprovado. Obrigado!</p>
      </div>
    );
  }

  return (
    <div className="orc-pub-pix">
      <h2>Pague com PIX</h2>
      <p className="orc-pub-pix-valor">
        {formatCurrency(adiantamento.valor)}
        {adiantamento.percentual ? ` (${adiantamento.percentual}%)` : ''}
      </p>
      <p className="orc-pub-muted">
        Escaneie o QR Code ou use o Pix copia e cola. O orçamento fica em{' '}
        <strong>aguardando pagamento</strong> até a confirmação.
      </p>
      {qrUrl ? (
        <img className="orc-pub-pix-qr" src={qrUrl} alt="QR Code PIX" width={240} height={240} />
      ) : null}
      {copia ? (
        <>
          <label className="orc-pub-pix-label" htmlFor="pix-copia">
            Pix copia e cola
          </label>
          <textarea id="pix-copia" className="orc-pub-pix-emv" readOnly rows={4} value={copia} />
          <div className="orc-pub-pix-actions">
            <button type="button" className="btn btn-primary" onClick={() => void copy()}>
              Copiar código PIX
            </button>
            {adiantamento.pode_simular_pagamento ? (
              <button
                type="button"
                className="btn btn-secondary"
                disabled={simulando}
                onClick={() => void simular()}
              >
                {simulando ? 'Confirmando…' : 'Já paguei (simular)'}
              </button>
            ) : null}
          </div>
          {adiantamento.pode_simular_pagamento ? (
            <p className="orc-pub-muted" style={{ marginTop: '0.65rem' }}>
              Demo: o botão dispara a baixa financeira real (mesmo caminho do webhook bancário).
            </p>
          ) : null}
          {simErro ? <p className="form-error">{simErro}</p> : null}
        </>
      ) : (
        <p className="form-error">Código PIX indisponível — contate o comercial.</p>
      )}
    </div>
  );
}

export function OrcamentoPublicoPage() {
  const { token } = useParams();
  const [proposta, setProposta] = useState<OrcamentoPropostaPublica | null>(null);
  const [loading, setLoading] = useState(true);
  const [erro, setErro] = useState<string | null>(null);
  const [indisponivel, setIndisponivel] = useState(false);
  const [faixaIndex, setFaixaIndex] = useState(0);
  const [faixasItens, setFaixasItens] = useState<Record<number, number>>({});
  const [nome, setNome] = useState('');
  const [motivo, setMotivo] = useState('');
  const [cadastro, setCadastro] = useState<OrcamentoCadastroAceite>({ precisa: false });
  const [pending, setPending] = useState(false);
  const [modeloDecidindo, setModeloDecidindo] = useState<{
    itemOrdem: number;
    modeloOrdem: number;
  } | null>(null);
  const [decidido, setDecidido] = useState<Decidido>(null);
  const [copyMsg, setCopyMsg] = useState<string | null>(null);
  const [adiantamentoLive, setAdiantamentoLive] = useState<OrcamentoAdiantamentoPublico | null>(
    null,
  );

  useEffect(() => {
    if (!token) return;
    let cancelled = false;
    (async () => {
      setLoading(true);
      setErro(null);
      setIndisponivel(false);
      try {
        const res = await api.publicGet<{ data: OrcamentoPropostaPublica }>(
          `/publico/orcamentos/${token}`,
        );
        if (!cancelled) {
          const data = res.data;
          setProposta(data);
          if (data.cadastro_aceite?.precisa) {
            setCadastro({ ...data.cadastro_aceite });
          }
          if (data.modo === 'pagamento' && data.adiantamento) {
            setDecidido({
              status: 'APROVADO',
              mensagem: data.mensagem || 'Proposta aceita.',
              statusExibicao: data.status_exibicao ?? data.adiantamento.status_exibicao,
              adiantamento: data.adiantamento,
              complemento: data.complemento_fiscal ?? null,
            });
            setAdiantamentoLive(data.adiantamento);
          } else if (data.modo === 'complemento') {
            setDecidido({
              status: 'APROVADO',
              mensagem: data.mensagem || 'Proposta aprovada.',
              statusExibicao: data.status_exibicao ?? 'APROVADO',
              complemento: data.complemento_fiscal ?? null,
            });
            setProposta(data);
          } else if (isPropostaMultiItem(data)) {
            const mapa = defaultFaixasItens(data);
            setFaixasItens(mapa);
            const primeiro = data.itens?.[0];
            setFaixaIndex(primeiro ? (mapa[primeiro.ordem] ?? 0) : 0);
          } else if (data.faixas?.length) {
            setFaixaIndex(data.faixas[0]?.index ?? 0);
          }
          document.title = `Proposta ${data.codigo} · ${data.empresa.nome_fantasia || 'ORC'}`;
        }
      } catch (e) {
        if (!cancelled) {
          if (e instanceof ApiError && (e.status === 410 || e.status === 404)) {
            setIndisponivel(true);
            setErro(e.message);
          } else if (e instanceof ApiError && e.status === 429) {
            setErro('Muitas tentativas. Aguarde alguns segundos e atualize a página.');
          } else {
            setErro(e instanceof Error ? e.message : 'Falha ao carregar a proposta');
          }
        }
      } finally {
        if (!cancelled) setLoading(false);
      }
    })();
    return () => {
      cancelled = true;
    };
  }, [token]);

  useEffect(() => {
    if (!token || !decidido || decidido.status !== 'APROVADO') return;
    const adi = adiantamentoLive ?? decidido.adiantamento;
    if (!adi || adi.pago) return;

    let cancelled = false;
    let delayMs = 8000;
    let timer: number | undefined;

    const poll = () => {
      if (cancelled) return;
      timer = window.setTimeout(() => {
        void (async () => {
          if (cancelled) return;
          if (document.visibilityState === 'hidden') {
            poll();
            return;
          }
          try {
            const res = await api.publicGet<{
              data: { adiantamento: OrcamentoAdiantamentoPublico | null };
            }>(`/publico/orcamentos/${token}/adiantamento`);
            if (cancelled) return;
            if (res.data.adiantamento) {
              setAdiantamentoLive(res.data.adiantamento);
              if (res.data.adiantamento.pago) return;
            }
            delayMs = 8000;
          } catch (e) {
            if (e instanceof ApiError && e.status === 429) {
              delayMs = Math.min(delayMs * 2, 60000);
            }
          }
          poll();
        })();
      }, delayMs);
    };

    const onVis = () => {
      if (document.visibilityState === 'visible' && timer !== undefined) {
        window.clearTimeout(timer);
        timer = undefined;
        delayMs = Math.min(delayMs, 8000);
        poll();
      }
    };

    document.addEventListener('visibilitychange', onVis);
    poll();

    return () => {
      cancelled = true;
      if (timer !== undefined) window.clearTimeout(timer);
      document.removeEventListener('visibilitychange', onVis);
    };
  }, [token, decidido, adiantamentoLive]);

  const empresaNome = useMemo(() => {
    if (!proposta) return BRAND.licensee.logoAlt;
    return proposta.empresa.nome_fantasia || proposta.empresa.razao_social || BRAND.licensee.logoAlt;
  }, [proposta]);

  const bloquearAcoes =
    !proposta ||
    proposta.modo === 'pagamento' ||
    proposta.vencido ||
    !proposta.disponivel ||
    decidido !== null;

  const modelosCliente = useMemo(() => {
    if (!proposta) return contarDecisoesModelos([]);
    const listas =
      proposta.itens && proposta.itens.length > 0
        ? proposta.itens.map((it) => it.descricao?.modelos_composicao)
        : [proposta.descricao?.modelos_composicao];
    return contarDecisoesModelos(listas);
  }, [proposta]);

  const travaModelos = modelosCliente.total > 0 && modelosCliente.pendentes > 0;
  const travaAprovar =
    modelosCliente.total > 0 && (modelosCliente.pendentes > 0 || modelosCliente.reprovados > 0);

  const mensagemFalha = (e: unknown, fallback: string) => {
    if (e instanceof ApiError) {
      if (e.status === 429) {
        return 'Muitas tentativas. Aguarde alguns segundos e tente novamente.';
      }
      const detalhe = e.details ? Object.values(e.details).flat().find(Boolean) : undefined;
      return detalhe || e.message || fallback;
    }
    return e instanceof Error ? e.message : fallback;
  };

  const handleDecidirModelo = async (
    itemOrdem: number,
    modeloOrdem: number,
    acao: AcaoModeloCliente,
  ) => {
    if (!token || bloquearAcoes) return;
    setModeloDecidindo({ itemOrdem, modeloOrdem });
    setErro(null);
    try {
      const res = await api.publicPost<{
        data: { proposta: OrcamentoPropostaPublica };
      }>(`/publico/orcamentos/${token}/modelos/decidir`, {
        item_ordem: itemOrdem,
        modelo_ordem: modeloOrdem,
        acao,
      });
      setProposta(res.data.proposta);
    } catch (e) {
      setErro(mensagemFalha(e, 'Não foi possível registrar a decisão do modelo'));
    } finally {
      setModeloDecidindo(null);
    }
  };

  const onCopied = useCallback((ok: boolean) => {
    setCopyMsg(ok ? 'Código PIX copiado.' : 'Não foi possível copiar — selecione o texto manualmente.');
  }, []);

  const handleAprovar = async () => {
    if (!token || !proposta || bloquearAcoes) return;
    if (nome.trim().length < 2) {
      setErro('Informe seu nome para confirmar o aceite.');
      return;
    }
    if (proposta.cadastro_aceite?.precisa) {
      const doc = onlyDigits(cadastro.cnpj_cpf ?? '');
      if (doc.length !== 11 && doc.length !== 14) {
        setErro('Informe o CNPJ ou o CPF para aprovar.');
        return;
      }
      if (
        !cadastro.razao_social?.trim() ||
        onlyDigits(cadastro.cep ?? '').length !== 8 ||
        !cadastro.logradouro?.trim() ||
        !cadastro.numero?.trim() ||
        !cadastro.bairro?.trim() ||
        !cadastro.municipio?.trim() ||
        (cadastro.uf ?? '').trim().length !== 2
      ) {
        setErro('Complete o endereço para aprovar.');
        return;
      }
    }
    setPending(true);
    setErro(null);
    try {
      const res = await api.publicPost<{
        data: {
          status: string;
          mensagem: string;
          status_exibicao?: string | null;
          adiantamento?: OrcamentoAdiantamentoPublico | null;
          complemento_fiscal?: OrcamentoComplementoFiscalPublico | null;
        };
      }>(`/publico/orcamentos/${token}/decidir`, {
        acao: 'APROVAR',
        faixa_index: isPropostaMultiItem(proposta)
          ? (faixasItens[proposta.itens?.[0]?.ordem ?? 1] ?? faixaIndex)
          : faixaIndex,
        ...(isPropostaMultiItem(proposta)
          ? {
              faixas_itens: Object.entries(faixasItens).map(([ordem, idx]) => ({
                ordem: Number(ordem),
                faixa_index: idx,
              })),
            }
          : {}),
        nome_cliente: nome.trim(),
        motivo: motivo.trim() || null,
        ...(proposta.cadastro_aceite?.precisa
          ? {
              cadastro: {
                tipo_pessoa: onlyDigits(cadastro.cnpj_cpf ?? '').length === 11 ? 'PF' : 'PJ',
                cnpj_cpf: onlyDigits(cadastro.cnpj_cpf ?? ''),
                razao_social: cadastro.razao_social?.trim(),
                cep: onlyDigits(cadastro.cep ?? ''),
                logradouro: cadastro.logradouro?.trim(),
                numero: cadastro.numero?.trim(),
                complemento: cadastro.complemento?.trim() || null,
                bairro: cadastro.bairro?.trim(),
                municipio: cadastro.municipio?.trim(),
                uf: (cadastro.uf ?? '').trim().toUpperCase(),
              },
            }
          : {}),
      });
      setDecidido({
        status: 'APROVADO',
        mensagem: res.data.mensagem,
        statusExibicao: res.data.status_exibicao ?? res.data.adiantamento?.status_exibicao,
        adiantamento: res.data.adiantamento ?? null,
        complemento: res.data.complemento_fiscal ?? null,
      });
      setAdiantamentoLive(res.data.adiantamento ?? null);
      if (!res.data.adiantamento) {
        setProposta(null);
      }
    } catch (e) {
      setErro(mensagemFalha(e, 'Não foi possível aprovar'));
    } finally {
      setPending(false);
    }
  };

  const handleRecusar = async () => {
    if (!token || bloquearAcoes) return;
    if (!window.confirm('Confirma a recusa desta proposta?')) return;
    setPending(true);
    setErro(null);
    try {
      const res = await api.publicPost<{
        data: { status: string; mensagem: string };
      }>(`/publico/orcamentos/${token}/decidir`, {
        acao: 'RECUSAR',
        motivo: motivo.trim() || null,
      });
      setDecidido({
        status: 'REPROVADO',
        mensagem: res.data.mensagem,
      });
      setProposta(null);
    } catch (e) {
      setErro(mensagemFalha(e, 'Não foi possível recusar'));
    } finally {
      setPending(false);
    }
  };

  if (loading) {
    return (
      <div className="orc-pub">
        <p className="loading">Carregando proposta…</p>
      </div>
    );
  }

  if (decidido) {
    const adi = adiantamentoLive ?? decidido.adiantamento ?? null;
    const aguardaPagamento =
      decidido.status === 'APROVADO' &&
      !!adi &&
      !adi.pago &&
      (decidido.statusExibicao === 'AGUARDANDO_PAGAMENTO' ||
        adi.status_exibicao === 'AGUARDANDO_PAGAMENTO' ||
        adi.financeiro_status === 'AGUARDA_ADIANTAMENTO');
    const aprovadoFinal = decidido.status === 'APROVADO' && (!adi || adi.pago);

    return (
      <div className="orc-pub">
        <div className="orc-pub-shell">
          <header className="orc-pub-hero orc-pub-hero--status">
            <div className="orc-pub-letterhead">
              <div className="orc-pub-letterhead-brand">
                <img src={BRAND.licensee.logo} alt={BRAND.licensee.logoAlt} className="orc-pub-logo" />
                <div className="orc-pub-hero-body">
                  <p className="orc-pub-hero-product">{BRAND.licensee.shortName}</p>
                </div>
              </div>
            </div>
            <div className="orc-pub-title-block">
              <p className="orc-pub-kicker">Proposta comercial</p>
            </div>
          </header>
          <div
            className={`orc-pub-result orc-pub-result--${
              decidido.status === 'REPROVADO'
                ? 'reprovado'
                : aguardaPagamento
                  ? 'aguardando'
                  : 'aprovado'
            }`}
          >
            <h1>
              {decidido.status === 'REPROVADO'
                ? 'Proposta recusada'
                : aguardaPagamento
                  ? 'Aguardando pagamento'
                  : 'Proposta aprovada'}
            </h1>
            <p>{decidido.mensagem}</p>
            {decidido.status === 'APROVADO' && adi ? (
              <>
                {copyMsg ? <p className="orc-pub-muted">{copyMsg}</p> : null}
                {token ? (
                  <PixPanel
                    token={token}
                    adiantamento={adi}
                    onCopied={onCopied}
                    onSimulado={(next) => {
                      setAdiantamentoLive(next);
                      setDecidido((prev) =>
                        prev
                          ? {
                              ...prev,
                              statusExibicao: next.pago ? 'APROVADO' : 'AGUARDANDO_PAGAMENTO',
                              mensagem: next.pago
                                ? 'Pagamento confirmado. Orçamento aprovado.'
                                : prev.mensagem,
                              adiantamento: next,
                            }
                          : prev,
                      );
                    }}
                  />
                ) : null}
                {aprovadoFinal && !decidido.complemento?.precisa ? (
                  <p className="orc-pub-muted">Este link não está mais disponível.</p>
                ) : null}
              </>
            ) : decidido.status === 'APROVADO' && decidido.complemento?.precisa ? null : (
              <p className="orc-pub-muted">Este link não está mais disponível.</p>
            )}
            {decidido.status === 'APROVADO' && token && decidido.complemento?.precisa ? (
              <ComplementoFiscalPanel
                token={token}
                complemento={decidido.complemento}
                onAtualizado={(next, mensagem) => {
                  setDecidido((prev) =>
                    prev
                      ? {
                          ...prev,
                          complemento: next,
                          mensagem: next.precisa ? prev.mensagem : mensagem,
                        }
                      : prev,
                  );
                }}
              />
            ) : null}
            {decidido.status === 'APROVADO' &&
            decidido.complemento &&
            !decidido.complemento.precisa &&
            !aguardaPagamento ? (
              <p className="orc-pub-muted">Dados para a nota fiscal registrados.</p>
            ) : null}
          </div>
          <footer className="orc-pub-foot">
            <TriggerAttribution variant="print" />
          </footer>
        </div>
      </div>
    );
  }

  if (indisponivel || !proposta) {
    return (
      <div className="orc-pub">
        <div className="orc-pub-shell">
          <header className="orc-pub-hero orc-pub-hero--status">
            <div className="orc-pub-letterhead">
              <div className="orc-pub-letterhead-brand">
                <img src={BRAND.licensee.logo} alt={BRAND.licensee.logoAlt} className="orc-pub-logo" />
                <div className="orc-pub-hero-body">
                  <p className="orc-pub-hero-product">{BRAND.licensee.shortName}</p>
                </div>
              </div>
            </div>
          </header>
          <div className="orc-pub-result orc-pub-result--gone">
            <h1>Proposta indisponível</h1>
            <p>{erro || 'Este link expirou, foi revogado ou já foi respondido.'}</p>
            <p className="orc-pub-muted">Solicite uma atualização ao seu contato comercial.</p>
          </div>
          <footer className="orc-pub-foot">
            <TriggerAttribution variant="print" />
          </footer>
        </div>
      </div>
    );
  }

  const aceiteDoc = isPropostaMultiItem(proposta)
    ? descontoAplicadoNoTotal(
        proposta.valor_desconto,
        totalDocumentoSelecionado(proposta, faixasItens),
      )
    : null;

  return (
    <OrcamentoPropostaView
      proposta={proposta}
      empresaNome={empresaNome}
      somenteLeitura={bloquearAcoes}
      faixaIndex={faixaIndex}
      onFaixaChange={setFaixaIndex}
      faixasItens={faixasItens}
      onFaixaItemChange={(ordem, index) =>
        setFaixasItens((prev) => ({ ...prev, [ordem]: index }))
      }
      erro={erro}
      onDecidirModelo={bloquearAcoes ? undefined : handleDecidirModelo}
      modeloDecidindo={modeloDecidindo}
      acoes={
        !bloquearAcoes ? (
          <section className="orc-pub-card orc-pub-actions">
            <h2>Sua decisão</h2>
            {isPropostaMultiItem(proposta) ? (
              <div className="orc-pub-aceite-resumo">
                <h3>Resumo desta aprovação</h3>
                <ul>
                  {(proposta.itens ?? []).map((it) => {
                    const idx = faixasItens[it.ordem] ?? it.faixas?.[0]?.index ?? 0;
                    const fx = faixaDoItem(it, idx);
                    return (
                      <li key={it.ordem}>
                        <span>{rotuloPropostaItem(it.ordem, it.rotulo)}</span>
                        <span>
                          {fx
                            ? `${fx.quantidade.toLocaleString('pt-BR')} un. · ${formatCurrency(fx.valor_total)}`
                            : '—'}
                        </span>
                      </li>
                    );
                  })}
                  {aceiteDoc && aceiteDoc.desconto > 0 ? (
                    <li>
                      <span>Desconto no documento</span>
                      <span>{formatCurrency(aceiteDoc.desconto)}</span>
                    </li>
                  ) : null}
                  <li className="orc-pub-aceite-resumo-total">
                    <span>Total do orçamento</span>
                    <span>{formatCurrency(aceiteDoc?.total ?? 0)}</span>
                  </li>
                </ul>
              </div>
            ) : null}
            {proposta.cadastro_aceite?.precisa ? (
              <CadastroAceiteFields
                cadastro={cadastro}
                pending={pending}
                onChange={setCadastro}
                onErro={setErro}
              />
            ) : null}
            <div className="form-group">
              <label htmlFor="orc-pub-nome">Seu nome (obrigatório para aprovar)</label>
              <input
                id="orc-pub-nome"
                value={nome}
                onChange={(e) => setNome(e.target.value)}
                placeholder="Nome de quem aprova"
                autoComplete="name"
              />
            </div>
            <div className="form-group">
              <label htmlFor="orc-pub-obs">Observação (opcional)</label>
              <textarea
                id="orc-pub-obs"
                value={motivo}
                onChange={(e) => setMotivo(e.target.value)}
                rows={3}
                placeholder="Comentário para o comercial"
              />
            </div>
            {travaModelos ? (
              <p className="form-hint">
                Aprove ou reprove cada modelo — abra a arte na composição — antes de decidir a
                proposta.
              </p>
            ) : modelosCliente.reprovados > 0 ? (
              <p className="form-hint">
                Há modelo reprovado. Recuse a proposta para o comercial ajustar a arte.
              </p>
            ) : null}
            <div className="btn-row orc-pub-btns">
              <button
                type="button"
                className="btn btn-primary"
                disabled={pending || travaAprovar}
                onClick={() => void handleAprovar()}
              >
                Aprovar proposta
              </button>
              <button
                type="button"
                className="btn btn-secondary"
                disabled={pending || travaModelos}
                onClick={() => void handleRecusar()}
              >
                Recusar
              </button>
            </div>
          </section>
        ) : null
      }
    />
  );
}
