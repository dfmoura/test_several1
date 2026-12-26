import { useState } from 'react';
import {
  applyIcmsModo,
  applyIpiModo,
  applyPisCofinsModo,
  cstIcmsBeneficio,
  defaultPerfilFiscalPayload,
  impostosRemessaEmBranco,
  inferIcmsModo,
  inferIpiModo,
  inferPisCofinsModo,
  PIS_COFINS_PRESETS,
  resumoPerfilFiscal,
  validarPerfilFiscalAssistente,
  type IcmsModo,
  type IpiModo,
  type PerfilFiscalOperacaoOpcao,
  type PerfilFiscalRegimePayload,
  type PisCofinsModo,
} from '../lib/perfilFiscalUi';

type Props = {
  operacoes: PerfilFiscalOperacaoOpcao[];
  regime?: string | null;
  saving: boolean;
  onSave: (payload: PerfilFiscalRegimePayload) => void | Promise<void>;
  onLocalError: (message: string) => void;
};

export function PerfilFiscalAssistente({
  operacoes,
  regime,
  saving,
  onSave,
  onLocalError,
}: Props) {
  const pa = operacoes.find((o) => o.finalidade === 'VENDA_PA');
  const [form, setForm] = useState<PerfilFiscalRegimePayload>(() =>
    defaultPerfilFiscalPayload(pa, regime),
  );

  const icmsModo = inferIcmsModo(form.cst_icms, form.finalidade);
  const pisCofinsModo = inferPisCofinsModo(form.p_pis, form.p_cofins, form.cst_pis, form.finalidade);
  const ipiModo = inferIpiModo(form.cst_ipi, form.finalidade);
  const exigeIpi = form.finalidade === 'VENDA_PA' || form.finalidade === 'REMESSA_CONSERTO';

  return (
    <>
      <p className="form-hint" style={{ marginBottom: '0.75rem' }}>
        Preencha conforme o parecer do contador da EMP. Os códigos SEFAZ são derivados das
        escolhas — ajuste fino só em Avançado.
      </p>

      <div className="produto-orientacao" style={{ marginBottom: '0.85rem' }}>
        <p className="produto-orientacao-lead">
          <strong>1. Operação</strong> — produção, revenda ou remessa para conserto?
        </p>
        <div className="form-grid">
          <div className="form-group span-2">
            <label>Finalidade da operação</label>
            <select
              value={form.finalidade}
              onChange={(e) => {
                const finalidade = e.target.value;
                const op = operacoes.find((o) => o.finalidade === finalidade);
                setForm(() => {
                  if (finalidade === 'REMESSA_CONSERTO') {
                    return {
                      ...defaultPerfilFiscalPayload(op, regime),
                      finalidade,
                      cfop_interno: op?.cfop_interno ?? '5915',
                      cfop_interestadual: op?.cfop_interestadual ?? '6915',
                      nat_op: op?.nat_op ?? 'Remessa para conserto ou reparo',
                      ...impostosRemessaEmBranco(),
                    };
                  }
                  return {
                    ...defaultPerfilFiscalPayload(op, regime),
                    finalidade,
                    cfop_interno: op?.cfop_interno ?? '5101',
                    cfop_interestadual: op?.cfop_interestadual ?? '6101',
                    nat_op: op?.nat_op ?? 'VENDA DE PRODUCAO DO ESTABELECIMENTO',
                  };
                });
              }}
            >
              <option value="VENDA_PA">Venda de produção (PA)</option>
              <option value="VENDA_REV">Venda de revenda (REV)</option>
              <option value="REMESSA_CONSERTO">Remessa para conserto ou reparo</option>
            </select>
          </div>
        </div>
      </div>

      <div className="produto-orientacao" style={{ marginBottom: '0.85rem' }}>
        <p className="produto-orientacao-lead">
          <strong>2. ICMS</strong> — a saída é tributada ou tem benefício?
        </p>
        <div className="form-grid">
          <div className="form-group span-2">
            <label>Situação do ICMS</label>
            <select
              value={icmsModo}
              onChange={(e) => {
                const modo = e.target.value as IcmsModo;
                setForm((f) => ({
                  ...f,
                  ...applyIcmsModo(
                    modo,
                    modo === 'tributado' ? f.p_icms : f.p_icms || '0',
                    modo === 'beneficio' ? cstIcmsBeneficio(f.cst_icms) : '00',
                    f.base_legal_icms,
                  ),
                }));
              }}
            >
              {form.finalidade === 'REMESSA_CONSERTO' ? (
                <option value="indefinido">Informe conforme o contador</option>
              ) : null}
              <option value="tributado">Tributado (CST 00 + alíquota)</option>
              <option value="beneficio">
                Benefício / isento (CST 40, 41 ou 50 + base legal)
              </option>
            </select>
          </div>
          {icmsModo === 'indefinido' ? (
            <p className="form-hint span-2" style={{ margin: 0 }}>
              O ERP não copia o CST da venda. Escolha tributado ou benefício só depois do parecer.
            </p>
          ) : icmsModo === 'tributado' ? (
            <div className="form-group">
              <label>Alíquota ICMS (%)</label>
              <input
                value={form.p_icms}
                onChange={(e) =>
                  setForm((f) => ({
                    ...f,
                    ...applyIcmsModo('tributado', e.target.value, '00', ''),
                  }))
                }
                inputMode="decimal"
                placeholder="Ex.: 18"
              />
            </div>
          ) : (
            <>
              <div className="form-group">
                <label>CST do benefício</label>
                <select
                  value={cstIcmsBeneficio(form.cst_icms)}
                  onChange={(e) =>
                    setForm((f) => ({
                      ...f,
                      ...applyIcmsModo(
                        'beneficio',
                        f.p_icms || '0',
                        e.target.value,
                        f.base_legal_icms,
                      ),
                    }))
                  }
                >
                  <option value="40">40 — Isenta</option>
                  <option value="41">41 — Não tributada</option>
                  <option value="50">50 — Suspensão</option>
                </select>
              </div>
              <div className="form-group span-2">
                <label>Base legal (dispositivo RICMS)</label>
                <input
                  value={form.base_legal_icms}
                  onChange={(e) =>
                    setForm((f) => ({
                      ...f,
                      ...applyIcmsModo(
                        'beneficio',
                        f.p_icms || '0',
                        f.cst_icms,
                        e.target.value,
                      ),
                    }))
                  }
                  placeholder="Dispositivo RICMS/MG…"
                  maxLength={500}
                />
              </div>
            </>
          )}
        </div>
      </div>

      <div className="produto-orientacao" style={{ marginBottom: '0.85rem' }}>
        <p className="produto-orientacao-lead">
          <strong>3. PIS / COFINS</strong> — regime da contribuição?
        </p>
        <div className="form-grid">
          <div className="form-group span-2">
            <label>Regime PIS/COFINS</label>
            <select
              value={pisCofinsModo}
              onChange={(e) => {
                const modo = e.target.value as PisCofinsModo;
                setForm((f) => ({ ...f, ...applyPisCofinsModo(modo) }));
              }}
            >
              {form.finalidade === 'REMESSA_CONSERTO' ? (
                <option value="indefinido">Informe conforme o contador</option>
              ) : null}
              <option value="cumulativo">{PIS_COFINS_PRESETS.cumulativo.label}</option>
              <option value="nao_cumulativo">{PIS_COFINS_PRESETS.nao_cumulativo.label}</option>
            </select>
          </div>
          <p className="form-hint span-2" style={{ margin: 0 }}>
            {pisCofinsModo === 'indefinido'
              ? 'Remessa exige CST PIS/COFINS próprio. O ERP não copia o da venda.'
              : 'Grava CST 01 nos dois, com as alíquotas do regime escolhido.'}
            {pisCofinsModo !== 'indefinido' && regime === 'LUCRO_REAL'
              ? ' Sugestão inicial: não cumulativo (Lucro Real).'
              : pisCofinsModo !== 'indefinido' && regime === 'LUCRO_PRESUMIDO'
                ? ' Sugestão inicial: cumulativo (Lucro Presumido).'
                : ''}
          </p>
        </div>
      </div>

      {exigeIpi ? (
        <div className="produto-orientacao" style={{ marginBottom: '0.85rem' }}>
          <p className="produto-orientacao-lead">
            <strong>4. IPI</strong> — a saída de produto acabado paga IPI?
          </p>
          <div className="form-grid">
            <div className="form-group span-2">
              <label>Situação do IPI</label>
              <select
                value={ipiModo}
                onChange={(e) => {
                  const modo = e.target.value as IpiModo;
                  setForm((f) => ({
                    ...f,
                    ...applyIpiModo(
                      modo,
                      f.c_enq,
                      modo === 'tributado' ? f.p_ipi || '' : '0',
                    ),
                  }));
                }}
              >
                {form.finalidade === 'REMESSA_CONSERTO' ? (
                  <option value="indefinido">Informe conforme o contador</option>
                ) : null}
                <option value="nao_tributado">Não tributado (CST 53 · alíquota 0)</option>
                <option value="tributado">Tributado (CST 50 · alíquota TIPI)</option>
              </select>
            </div>
            {ipiModo === 'indefinido' ? (
              <p className="form-hint span-2" style={{ margin: 0 }}>
                Remessa não herda o IPI da venda. Informe CST e cEnq depois do parecer.
              </p>
            ) : (
            <>
            <div className="form-group">
              <label>Código de enquadramento IPI (cEnq)</label>
              <input
                value={form.c_enq}
                onChange={(e) =>
                  setForm((f) => ({
                    ...f,
                    ...applyIpiModo(ipiModo, e.target.value, f.p_ipi),
                  }))
                }
                placeholder="3 dígitos"
                maxLength={3}
              />
            </div>
            {ipiModo === 'tributado' ? (
              <div className="form-group">
                <label>Alíquota IPI TIPI (%)</label>
                <input
                  value={form.p_ipi}
                  onChange={(e) =>
                    setForm((f) => ({
                      ...f,
                      ...applyIpiModo('tributado', f.c_enq, e.target.value),
                    }))
                  }
                  inputMode="decimal"
                />
              </div>
            ) : null}
            <p className="form-hint span-2" style={{ margin: 0 }}>
              cEnq é obrigatório no XML. Use 999 (Outros) só se o contador confirmar esse
              genérico.
            </p>
            </>
            )}
          </div>
        </div>
      ) : (
        <p className="form-hint" style={{ marginBottom: '0.85rem' }}>
          IPI do assistente aplica-se à venda de PA. Em revenda, ajuste no Avançado se
          necessário.
        </p>
      )}

      <div className="produto-orientacao" style={{ marginBottom: '0.85rem' }}>
        <p className="produto-orientacao-lead">
          <strong>{exigeIpi ? '5' : '4'}. Resumo</strong> — o que será gravado no perfil
        </p>
        <ul className="form-hint" style={{ margin: 0, paddingLeft: '1.1rem' }}>
          {resumoPerfilFiscal(form).map((line) => (
            <li key={line}>{line}</li>
          ))}
        </ul>
      </div>

      <details className="produto-avancado">
        <summary>Avançado — códigos SEFAZ e operação</summary>
        <div className="form-grid produto-avancado-grid">
          <div className="form-group">
            <label>CST ICMS</label>
            <input
              value={form.cst_icms}
              onChange={(e) => setForm((f) => ({ ...f, cst_icms: e.target.value }))}
              maxLength={3}
            />
          </div>
          <div className="form-group">
            <label>Alíquota ICMS (%)</label>
            <input
              value={form.p_icms}
              onChange={(e) => setForm((f) => ({ ...f, p_icms: e.target.value }))}
              inputMode="decimal"
            />
          </div>
          <div className="form-group span-2">
            <label>Base legal ICMS</label>
            <input
              value={form.base_legal_icms}
              onChange={(e) => setForm((f) => ({ ...f, base_legal_icms: e.target.value }))}
              maxLength={500}
            />
          </div>
          <div className="form-group">
            <label>CST PIS</label>
            <input
              value={form.cst_pis}
              onChange={(e) => setForm((f) => ({ ...f, cst_pis: e.target.value }))}
              maxLength={2}
            />
          </div>
          <div className="form-group">
            <label>Alíquota PIS (%)</label>
            <input
              value={form.p_pis}
              onChange={(e) => setForm((f) => ({ ...f, p_pis: e.target.value }))}
              inputMode="decimal"
            />
          </div>
          <div className="form-group">
            <label>CST COFINS</label>
            <input
              value={form.cst_cofins}
              onChange={(e) => setForm((f) => ({ ...f, cst_cofins: e.target.value }))}
              maxLength={2}
            />
          </div>
          <div className="form-group">
            <label>Alíquota COFINS (%)</label>
            <input
              value={form.p_cofins}
              onChange={(e) => setForm((f) => ({ ...f, p_cofins: e.target.value }))}
              inputMode="decimal"
            />
          </div>
          <div className="form-group">
            <label>CST IPI</label>
            <input
              value={form.cst_ipi}
              onChange={(e) => setForm((f) => ({ ...f, cst_ipi: e.target.value }))}
              maxLength={2}
            />
          </div>
          <div className="form-group">
            <label>cEnq IPI</label>
            <input
              value={form.c_enq}
              onChange={(e) => setForm((f) => ({ ...f, c_enq: e.target.value }))}
              maxLength={3}
            />
          </div>
          <div className="form-group">
            <label>Alíquota IPI (%)</label>
            <input
              value={form.p_ipi}
              onChange={(e) => setForm((f) => ({ ...f, p_ipi: e.target.value }))}
              inputMode="decimal"
            />
          </div>
          <div className="form-group">
            <label>CFOP interno</label>
            <input
              value={form.cfop_interno}
              onChange={(e) => setForm((f) => ({ ...f, cfop_interno: e.target.value }))}
              maxLength={4}
            />
          </div>
          <div className="form-group">
            <label>CFOP interestadual</label>
            <input
              value={form.cfop_interestadual}
              onChange={(e) => setForm((f) => ({ ...f, cfop_interestadual: e.target.value }))}
              maxLength={4}
            />
          </div>
          <div className="form-group span-2">
            <label>Natureza da operação</label>
            <input
              value={form.nat_op}
              onChange={(e) => setForm((f) => ({ ...f, nat_op: e.target.value }))}
              maxLength={60}
            />
          </div>
          {operacoes.length > 0 ? (
            <div className="form-group span-2">
              <label>Operações canônicas</label>
              <ul className="form-hint" style={{ margin: 0, paddingLeft: '1.1rem' }}>
                {operacoes.map((o) => (
                  <li key={o.id}>
                    {o.codigo} · {o.finalidade} · CFOP {o.cfop_interno}/{o.cfop_interestadual}
                  </li>
                ))}
              </ul>
            </div>
          ) : null}
        </div>
      </details>

      <div style={{ marginTop: '0.75rem', display: 'flex', gap: '0.5rem' }}>
        <button
          type="button"
          className="btn btn-primary"
          disabled={saving}
          onClick={() => {
            const err = validarPerfilFiscalAssistente(form);
            if (err) {
              onLocalError(err);
              return;
            }
            void onSave(form);
          }}
        >
          {saving ? 'Salvando…' : 'Ativar perfil regime normal'}
        </button>
      </div>
    </>
  );
}
