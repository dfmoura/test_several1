(() => {
  const $ = (id) => document.getElementById(id);

  const state = {
    me: null,
    orgId: null,
    unidades: [],
    usuarios: [],
    /** @type {{ unidade_id: number, usuario_id: number, username?: string, unidade_nome?: string } | null} */
    vinculoEdit: null,
    /** @type {{ id: number, username: string, papel: string, ativo: boolean } | null} */
    usuarioEdit: null,
  };

  const PAPEIS_UNIDADE_LABEL = {
    admin_matriz: "Admin matriz",
    gestor_matriz: "Gestor matriz",
    gestor_filial: "Gestor filial",
    analista_filial: "Analista filial",
    auditor: "Auditor",
  };

  /** Papéis válidos por tipo de unidade (espelha validação do servidor). */
  const PAPEIS_POR_TIPO_UNIDADE = {
    matriz: ["admin_matriz", "gestor_matriz", "auditor"],
    filial: ["gestor_filial", "analista_filial", "auditor"],
  };

  /** Telas de Análise que só existem em visão de filial (escopo ≠ papel). */
  const NAV_SOMENTE_FILIAL = new Set(["compras", "propostas", "vencedores"]);

  /** Telas de Análise que só existem em visão matriz/rede (não filial). */
  const NAV_SOMENTE_REDE = new Set(["consolidado"]);

  /** Páginas admin-only se /me vier sem mapa completo (fallback seguro). */
  const NAV_ADMIN_FALLBACK = new Set([
    "alertas",
    "coleta",
    "enriquecimento",
    "operacao",
    "organizacao",
    "territorio",
    "configuracao",
    "usuarios",
    "backlog",
  ]);

  async function api(path, opts = {}) {
    const res = await fetch(path, {
      credentials: "same-origin",
      headers: { "Content-Type": "application/json", ...(opts.headers || {}) },
      ...opts,
    });
    let body = null;
    const ct = res.headers.get("content-type") || "";
    if (ct.includes("application/json")) body = await res.json();
    return { res, body };
  }

  function setAuthMsg(text, kind = "error") {
    const el = $("auth-msg");
    const ok = $("auth-ok");
    if (ok) {
      ok.hidden = true;
      ok.textContent = "";
    }
    if (!text) {
      el.hidden = true;
      el.textContent = "";
      return;
    }
    el.hidden = false;
    el.className = `alert alert-${kind === "warning" ? "warning" : "error"}`;
    el.textContent = typeof text === "string" ? text : text.detail || "Erro";
  }

  function setAuthOk(text) {
    const el = $("auth-ok");
    if (!el) return;
    setAuthMsg("");
    if (!text) {
      el.hidden = true;
      el.textContent = "";
      return;
    }
    el.hidden = false;
    el.textContent = text;
  }

  function setLoginStep(step) {
    const title = $("login-title");
    const titles = {
      credentials: "Acesso",
      mfa: "Authenticator",
      enroll: "Ativar Authenticator",
      recovery: "Códigos de recuperação",
      bootstrap: "Acesso",
    };
    if (title) title.textContent = titles[step] || "Acesso";
    const login = $("auth-login-panel");
    const mfa = $("auth-mfa-panel");
    const enroll = $("auth-mfa-enroll-panel");
    const recovery = $("auth-mfa-recovery-panel");
    const boot = $("auth-bootstrap-panel");
    if (login) login.hidden = step !== "credentials";
    if (mfa) mfa.hidden = step !== "mfa";
    if (enroll) enroll.hidden = step !== "enroll";
    if (recovery) recovery.hidden = step !== "recovery";
    if (boot) boot.hidden = step !== "bootstrap";
  }

  function groupSecret(secret) {
    return String(secret || "")
      .replace(/(.{4})/g, "$1 ")
      .trim();
  }

  function showQr(imgId, wrapId, dataUri) {
    const img = $(imgId);
    const wrap = $(wrapId);
    if (!img || !wrap) return;
    if (dataUri) {
      img.src = dataUri;
      wrap.hidden = false;
    } else {
      img.removeAttribute("src");
      wrap.hidden = true;
    }
  }

  function formatDetail(detail) {
    if (detail == null || detail === "") return null;
    if (typeof detail === "string") return detail;
    if (Array.isArray(detail)) {
      return detail
        .map((d) => (typeof d === "string" ? d : d.msg || JSON.stringify(d)))
        .join(" · ");
    }
    if (typeof detail === "object" && detail.msg) return detail.msg;
    try {
      return JSON.stringify(detail);
    } catch {
      return "Erro inesperado.";
    }
  }

  function flashUnidade(msg) {
    const text = formatDetail(msg) || String(msg || "");
    const el = $("unidade-flash");
    el.textContent = text;
    el.hidden = false;
    const local = $("unidade-form-msg");
    if (local) {
      local.textContent = text;
      local.hidden = !text;
    }
    window.clearTimeout(flashUnidade._t);
    flashUnidade._t = window.setTimeout(() => {
      el.hidden = true;
    }, 5200);
  }

  function syncMatrizField() {
    const isFilial = $("uni-tipo").value === "filial";
    const wrap = $("wrap-matriz-id");
    const sel = $("uni-matriz-id");
    wrap.hidden = !isFilial;
    sel.required = isFilial;
    if (isFilial && sel.options.length && (sel.selectedIndex < 0 || !sel.value)) {
      sel.selectedIndex = 0;
    }
  }

  function fillMatrizSelect(unidades) {
    const matrizes = (unidades || []).filter((u) => u.tipo === "matriz" && u.ativo);
    const sel = $("uni-matriz-id");
    if (!matrizes.length) {
      sel.innerHTML = `<option value="">Nenhuma matriz cadastrada</option>`;
    } else {
      sel.innerHTML = matrizes
        .map((m) => `<option value="${m.id}">${escapeHtml(m.nome)}${m.codigo ? ` (${escapeHtml(m.codigo)})` : ""}</option>`)
        .join("");
      sel.selectedIndex = 0;
    }
    syncMatrizField();
  }

  async function refreshAcessoRestritoBanner(forcePublic = false) {
    const banner = $("ops-acesso-banner");
    const loginHint = $("auth-acesso-restrito");
    // Consulta não usa a tela Operação — status público basta para o banner.
    const path =
      forcePublic || !state.me || !state.me.permissoes?.admin
        ? "/api/ops/acesso-publico"
        : "/api/ops/acesso";
    const { res, body } = await api(path);
    if (!res.ok) {
      if (banner) banner.hidden = true;
      if (loginHint) loginHint.hidden = true;
      return null;
    }
    if (loginHint) {
      if (body.restrito) {
        loginHint.hidden = false;
        loginHint.textContent = body.mensagem || "Acesso temporariamente restrito.";
      } else {
        loginHint.hidden = true;
        loginHint.textContent = "";
      }
    }
    if (banner) {
      if (body.restrito && state.me?.permissoes?.admin) {
        banner.hidden = false;
        banner.textContent =
          `Acesso restrito ativo — só administradores. ${body.mensagem || ""}`.trim();
      } else {
        banner.hidden = true;
        banner.textContent = "";
      }
    }
    return body;
  }

  function showLogin({ bootstrap }) {
    $("app-shell").hidden = true;
    $("login-page").hidden = false;
    $("auth-takeover").hidden = true;
    const mfaTakeover = $("auth-mfa-takeover");
    if (mfaTakeover) mfaTakeover.hidden = true;
    setLoginStep(bootstrap ? "bootstrap" : "credentials");
    refreshAcessoRestritoBanner(true);
  }

  async function showApp(me) {
    me = (await garantirVisaoMatrizPadrao(me)) || me;
    state.me = me;
    $("login-page").hidden = true;
    $("app-shell").hidden = false;
    $("whoami").textContent = me.username;
    $("whoami-papel").textContent = me.papel === "admin" ? "Administrador geral" : "Consulta";
    $("card-nova-org").hidden = !me.permissoes?.admin;
    $("form-unidade").hidden = !me.permissoes?.admin;
    $("card-vinculos").hidden = !me.permissoes?.admin;
    $("card-novo-usuario").hidden = !me.permissoes?.admin;
    const cardAcesso = $("card-ops-acesso");
    if (cardAcesso) cardAcesso.hidden = !me.permissoes?.admin;
    renderEscopoHeader(me);
    renderResumo(me);
    syncNavMenus(me);
    popularSeletorTerritorio(me);
    popularSeletorConfig(me);
    await refreshAcessoRestritoBanner();
    navigate(resolveViewName(location.hash));
  }

  /** Compras.gov / Propostas abertas / CNPJs vencedores: só visão de filial. */
  function isVisaoFilial(me = state.me) {
    return me?.escopo?.modo === "filial";
  }

  /**
   * Fonte: me.permissoes.paginas (backend). Escopo filial aplica-se depois.
   * Consulta → Análise sem Alertas; admin → menu completo.
   */
  function paginaPermitida(name, me = state.me) {
    if (!me) return false;
    const paginas = me.permissoes?.paginas;
    if (paginas && Object.prototype.hasOwnProperty.call(paginas, name)) {
      return !!paginas[name];
    }
    if (NAV_ADMIN_FALLBACK.has(name)) return !!me.permissoes?.admin;
    return true;
  }

  function syncNavMenus(me = state.me) {
    const filial = isVisaoFilial(me);
    document.querySelectorAll("[data-nav]").forEach((a) => {
      const name = a.dataset.nav;
      let show = paginaPermitida(name, me);
      if (show && NAV_SOMENTE_FILIAL.has(name)) show = filial;
      if (show && NAV_SOMENTE_REDE.has(name)) show = !filial;
      a.hidden = !show;
    });
    document.querySelectorAll("[data-nav-group]").forEach((g) => {
      const any = [...g.querySelectorAll("[data-nav]")].some((a) => !a.hidden);
      g.hidden = !any;
    });
  }

  /** Compat — preferir syncNavMenus. */
  function syncNavAnaliseFilial(me = state.me) {
    syncNavMenus(me);
  }

  /** Compat — preferir syncNavMenus. */
  function syncNavCompras(me = state.me) {
    syncNavMenus(me);
  }

  /** Matriz preferida no ACL (padrão do filtro de visão — sem «plataforma/visão geral»). */
  function matrizPadraoDoMe(me) {
    const unidades = me?.unidades || [];
    return unidades.find((u) => u.tipo === "matriz") || null;
  }

  /**
   * Sem filtro ativo → aplica a matriz do ACL (consolidado).
   * Remove a necessidade de opção «Plataforma / visão geral / escopo completo».
   */
  let _garantindoVisaoMatriz = false;
  async function garantirVisaoMatrizPadrao(me) {
    if (!me || _garantindoVisaoMatriz) return me;
    const unidades = me.unidades || [];
    if (unidades.length <= 1) return me;
    if (me.filtro_visao?.id || me.unidade_ativa?.id) return me;
    const matriz = matrizPadraoDoMe(me);
    if (!matriz) return me;
    _garantindoVisaoMatriz = true;
    try {
      const { res, body } = await api("/api/auth/filtro-visao", {
        method: "POST",
        body: JSON.stringify({ unidade_id: matriz.id }),
      });
      if (res.ok && body) return body;
    } finally {
      _garantindoVisaoMatriz = false;
    }
    return me;
  }

  function renderEscopoHeader(me) {
    const wrap = $("escopo-header");
    const rotulo = $("escopo-rotulo");
    const filtroWrap = $("filtro-visao-wrap");
    const sel = $("filtro-visao-select");
    if (!wrap || !rotulo) return;

    const escopo = me.escopo;
    const unidades = me.unidades || [];
    wrap.hidden = false;
    rotulo.textContent = escopo?.rotulo
      ? `Escopo: ${escopo.rotulo}`
      : "Escopo: definido pelo login";

    // Filtro: só unidades reais (matriz + filiais). Sem opção vazia / visão geral.
    const precisaFiltro = unidades.length > 1;
    if (!filtroWrap || !sel) return;
    if (!precisaFiltro) {
      filtroWrap.hidden = true;
      sel.innerHTML = "";
      return;
    }
    filtroWrap.hidden = false;
    const matriz = matrizPadraoDoMe(me);
    const filtroId =
      me.filtro_visao?.id || me.unidade_ativa?.id || matriz?.id || unidades[0]?.id || "";
    const opts = unidades.map((u) => {
      const label = `${u.codigo ? u.codigo + " · " : ""}${u.nome} (${u.tipo})`;
      const selected = Number(filtroId) === Number(u.id) ? "selected" : "";
      return `<option value="${u.id}" ${selected}>${escapeHtml(label)}</option>`;
    });
    sel.innerHTML = opts.join("");
  }

  function renderResumo(me) {
    const el = $("resumo-unidade");
    if (!el) return;
    if (me.escopo?.rotulo) {
      el.textContent = me.escopo.rotulo;
      return;
    }
    if (me.filtro_visao || me.unidade_ativa) {
      const u = me.filtro_visao || me.unidade_ativa;
      el.textContent = `${u.organizacao_nome || "Org"} · ${u.tipo} · ${u.nome}`;
      return;
    }
    el.textContent = "Definido pelos vínculos do login.";
  }

  function filiaisDoMe(me) {
    return (me?.unidades || []).filter((u) => u.tipo === "filial");
  }

  function popularSeletorTerritorio(me) {
    const sel = $("territorio-filial-select");
    if (!sel) return;
    const filiais = filiaisDoMe(me);
    const prev = sel.value;
    sel.innerHTML = filiais
      .map((u) => {
        const label = `${u.codigo ? u.codigo + " · " : ""}${u.nome}`;
        return `<option value="${u.id}">${escapeHtml(label)}</option>`;
      })
      .join("");
    if (prev && [...sel.options].some((o) => o.value === prev)) {
      sel.value = prev;
    } else if (filiais.length === 1) {
      sel.value = String(filiais[0].id);
    }
  }

  function popularSeletorConfig(me) {
    const sel = $("config-unidade-select");
    if (!sel) return;
    const unidades = me?.unidades || [];
    const prev = sel.value;
    const opts = [`<option value="">Plataforma (global)</option>`].concat(
      unidades.map((u) => {
        const label = `${u.codigo ? u.codigo + " · " : ""}${u.nome} (${u.tipo})`;
        return `<option value="${u.id}">${escapeHtml(label)}</option>`;
      }),
    );
    sel.innerHTML = opts.join("");
    if (prev && [...sel.options].some((o) => o.value === prev)) {
      sel.value = prev;
    }
  }

  function unidadeConfigSelecionada() {
    const sel = $("config-unidade-select");
    const id = Number(sel?.value || 0);
    if (!id) return null;
    return (state.me?.unidades || []).find((u) => u.id === id) || null;
  }

  /** Hash canônico da home analítica. `#indicadores` é alias legado. */
  function resolveViewName(raw) {
    let name = String(raw || "inicio").replace(/^#/, "").trim() || "inicio";
    if (name === "indicadores") {
      if (location.hash !== "#inicio") {
        history.replaceState(null, "", "#inicio");
      }
      name = "inicio";
    }
    return name;
  }

  function navigate(name) {
    name = resolveViewName(name);
    const papelOk = paginaPermitida(name);
    const filialOk = !NAV_SOMENTE_FILIAL.has(name) || isVisaoFilial();
    const redeOk = !NAV_SOMENTE_REDE.has(name) || !isVisaoFilial();
    if (!papelOk || !filialOk || !redeOk) {
      if (!papelOk) {
        flashUnidade("Esta tela está disponível apenas para administradores.");
      } else if (!redeOk) {
        flashUnidade(
          "Consolidado por filial está disponível apenas na visão de matriz.",
        );
      } else {
        flashUnidade(
          name === "vencedores"
            ? "CNPJs vencedores está disponível apenas na visão de filial."
            : name === "propostas"
              ? "Propostas abertas está disponível apenas na visão de filial."
              : "Compras.gov está disponível apenas na visão de filial.",
        );
      }
      name = "inicio";
      if (location.hash !== "#inicio") {
        history.replaceState(null, "", "#inicio");
      }
    }
    document.querySelectorAll(".view").forEach((v) => {
      v.hidden = true;
    });
    document.querySelectorAll("[data-nav]").forEach((a) => {
      a.classList.toggle("active", a.dataset.nav === name);
    });
    const view = $(`view-${name}`);
    if (view) view.hidden = false;
    $("app-shell")?.classList.toggle("is-view-fill", name === "consolidado");
    if (name === "inicio") loadIndicadores();
    if (name === "consolidado") loadConsolidadoFiliais();
    if (name === "alertas") loadAlertas();
    if (name === "compras") loadCompras();
    if (name === "propostas") loadPropostas();
    if (name === "vencedores") loadVencedores();
    if (name === "coleta") loadColeta();
    if (name === "enriquecimento") loadEnriquecimento();
    if (name === "operacao") loadOperacao();
    if (name === "organizacao") loadOrganizacao();
    if (name === "territorio") loadTerritorio();
    if (name === "configuracao") loadConfiguracao();
    if (name === "usuarios") loadUsuarios();
    if (name === "seguranca") loadSeguranca();
    if (name === "backlog") loadBacklog();
  }

  async function refreshMe() {
    const st = await api("/api/auth/bootstrap-status");
    if (!st.res.ok) {
      setAuthMsg("Não foi possível verificar autenticação.");
      showLogin({ bootstrap: false });
      return;
    }
    if (st.body.precisa_bootstrap) {
      showLogin({ bootstrap: true });
      return;
    }
    const me = await api("/api/auth/me");
    if (me.res.ok) {
      await showApp(me.body);
      return;
    }
    showLogin({ bootstrap: false });
  }

  let _pendingMfaMe = null;

  async function doLogin({ takeover }) {
    setAuthMsg("");
    setAuthOk("");
    $("auth-takeover").hidden = true;
    const username = $("auth-login-user").value.trim();
    const password = $("auth-login-pass").value;
    const { res, body } = await api("/api/auth/login", {
      method: "POST",
      body: JSON.stringify({
        username,
        password,
        encerrar_sessao_anterior: !!takeover,
      }),
    });
    if (res.status === 409) {
      setAuthMsg(body?.detail || "Sessão já ativa.", "warning");
      $("auth-takeover").hidden = false;
      return;
    }
    if (!res.ok) {
      setAuthMsg(body?.detail || "Falha no login.");
      return;
    }
    if (body?.mfa_required) {
      setLoginStep("mfa");
      const codeEl = $("auth-mfa-code");
      if (codeEl) {
        codeEl.value = "";
        codeEl.focus();
      }
      return;
    }
    if (body?.mfa_enrollment_required) {
      setLoginStep("enroll");
      await startEnrollSetup();
      return;
    }
    await showApp(body);
  }

  async function doMfaChallenge({ takeover, recovery }) {
    setAuthMsg("");
    const mfaTakeover = $("auth-mfa-takeover");
    if (mfaTakeover) mfaTakeover.hidden = true;
    const payload = {
      encerrar_sessao_anterior: !!takeover,
    };
    if (recovery) {
      payload.recovery_code = ($("auth-mfa-recovery")?.value || "").trim();
    } else {
      payload.code = ($("auth-mfa-code")?.value || "").trim();
    }
    const { res, body } = await api("/api/auth/mfa/challenge", {
      method: "POST",
      body: JSON.stringify(payload),
    });
    if (res.status === 409) {
      setAuthMsg(body?.detail || "Sessão já ativa.", "warning");
      if (mfaTakeover) mfaTakeover.hidden = false;
      return;
    }
    if (!res.ok) {
      setAuthMsg(body?.detail || "Código inválido.");
      return;
    }
    await showApp(body);
  }

  async function startEnrollSetup() {
    setAuthMsg("");
    const { res, body } = await api("/api/auth/mfa/enroll/setup", { method: "POST" });
    if (!res.ok) {
      setAuthMsg(body?.detail || "Não foi possível iniciar o Authenticator.");
      setLoginStep("credentials");
      return;
    }
    const secretEl = $("auth-mfa-enroll-secret");
    if (secretEl) secretEl.textContent = groupSecret(body.secret);
    showQr("auth-mfa-enroll-qr", "auth-mfa-enroll-qr-wrap", body.qr_svg);
    const codeEl = $("auth-mfa-enroll-code");
    if (codeEl) {
      codeEl.value = "";
      codeEl.focus();
    }
  }

  async function doEnrollConfirm() {
    setAuthMsg("");
    const code = ($("auth-mfa-enroll-code")?.value || "").trim();
    const { res, body } = await api("/api/auth/mfa/enroll/confirm", {
      method: "POST",
      body: JSON.stringify({ code }),
    });
    if (res.status === 409) {
      setAuthMsg(body?.detail || "Sessão já ativa.", "warning");
      return;
    }
    if (!res.ok) {
      setAuthMsg(body?.detail || "Código inválido.");
      return;
    }
    if (Array.isArray(body.recovery_codes) && body.recovery_codes.length) {
      _pendingMfaMe = body;
      const list = $("auth-mfa-recovery-list");
      if (list) {
        list.innerHTML = body.recovery_codes
          .map((c) => `<li><code>${escapeHtml(c)}</code></li>`)
          .join("");
      }
      setAuthOk(body.message || "Authenticator ativado.");
      setLoginStep("recovery");
      return;
    }
    await showApp(body);
  }

  (function initLoginAbout() {
    const btn = $("login-about-hint");
    const panel = $("login-about-panel");
    if (!btn || !panel) return;
    const fechar = () => {
      if (panel.hidden) return;
      panel.hidden = true;
      btn.setAttribute("aria-expanded", "false");
    };
    btn.addEventListener("click", (ev) => {
      ev.preventDefault();
      ev.stopPropagation();
      const abrir = panel.hidden;
      panel.hidden = !abrir;
      btn.setAttribute("aria-expanded", abrir ? "true" : "false");
    });
    document.addEventListener("click", (ev) => {
      if (panel.hidden) return;
      const alvo = ev.target;
      if (alvo instanceof Node && (btn.contains(alvo) || panel.contains(alvo))) return;
      fechar();
    });
    document.addEventListener("keydown", (ev) => {
      if (ev.key === "Escape") fechar();
    });
  })();

  $("form-auth-login").addEventListener("submit", (ev) => {
    ev.preventDefault();
    doLogin({ takeover: false });
  });
  $("btn-auth-takeover").addEventListener("click", () => doLogin({ takeover: true }));

  $("form-auth-mfa")?.addEventListener("submit", (ev) => {
    ev.preventDefault();
    doMfaChallenge({ takeover: false, recovery: false });
  });
  $("form-auth-mfa-recovery")?.addEventListener("submit", (ev) => {
    ev.preventDefault();
    doMfaChallenge({ takeover: false, recovery: true });
  });
  $("btn-auth-mfa-takeover")?.addEventListener("click", () =>
    doMfaChallenge({ takeover: true, recovery: false }),
  );
  $("btn-auth-mfa-voltar")?.addEventListener("click", () => {
    setAuthMsg("");
    setLoginStep("credentials");
  });
  $("form-auth-mfa-enroll")?.addEventListener("submit", (ev) => {
    ev.preventDefault();
    doEnrollConfirm();
  });
  $("btn-auth-enroll-voltar")?.addEventListener("click", () => {
    setAuthMsg("");
    setLoginStep("credentials");
  });
  $("btn-auth-recovery-continuar")?.addEventListener("click", async () => {
    const me = _pendingMfaMe;
    _pendingMfaMe = null;
    if (me) await showApp(me);
  });

  $("form-auth-bootstrap").addEventListener("submit", async (ev) => {
    ev.preventDefault();
    setAuthMsg("");
    const username = $("auth-boot-user").value.trim();
    const password = $("auth-boot-pass").value;
    if (password !== $("auth-boot-pass2").value) {
      setAuthMsg("As senhas não coincidem.");
      return;
    }
    const { res, body } = await api("/api/auth/bootstrap", {
      method: "POST",
      body: JSON.stringify({ username, password }),
    });
    if (!res.ok) {
      setAuthMsg(body?.detail || "Falha no bootstrap.");
      return;
    }
    await showApp(body);
  });

  $("btn-logout").addEventListener("click", async () => {
    await api("/api/auth/logout", { method: "POST", body: "{}" });
    setAuthMsg("");
    setAuthOk("");
    showLogin({ bootstrap: false });
  });

  async function aplicarFiltroVisaoPorId(unidadeId) {
    const unidade_id = Number(unidadeId);
    if (!Number.isFinite(unidade_id)) return false;
    const sel = $("filtro-visao-select");
    if (sel) sel.value = String(unidade_id);
    const { res, body } = await api("/api/auth/filtro-visao", {
      method: "POST",
      body: JSON.stringify({ unidade_id }),
    });
    if (!res.ok) {
      flashUnidade(body?.detail || "Não foi possível aplicar o filtro de visão.");
      return false;
    }
    state.me = body;
    renderEscopoHeader(body);
    renderResumo(body);
    syncNavAnaliseFilial(body);
    // Facetas UASG/modalidade são da filial filtrada — invalida cache ao trocar a visão.
    comprasFiltrosCarregados = false;
    vencedoresFiltrosCarregados = false;
    propFiltrosCarregados = false;
    propFiltrosFilialId = null;
    flashUnidade(
      body.escopo?.rotulo
        ? `Visão: ${body.escopo.rotulo}`
        : "Filtro de visão atualizado",
    );
    let view = resolveViewName(location.hash);
    if (
      (view === "compras" || view === "propostas" || view === "vencedores") &&
      !isVisaoFilial(body)
    ) {
      navigate("inicio");
      return true;
    }
    if (view === "consolidado" && isVisaoFilial(body)) {
      navigate("inicio");
      return true;
    }
    if (view === "territorio") await loadTerritorio();
    if (view === "configuracao") await loadConfiguracao();
    if (view === "inicio") await loadIndicadores();
    if (view === "consolidado") await loadConsolidadoFiliais();
    if (view === "compras") await loadCompras();
    if (view === "propostas") await loadPropostas();
    if (view === "vencedores") await loadVencedores();
    if (view === "alertas") await loadAlertas();
    return true;
  }

  $("filtro-visao-select")?.addEventListener("change", async (ev) => {
    const raw = ev.target.value;
    if (!raw) {
      // Sem opção vazia: volta para a matriz padrão (nunca «visão geral»).
      const matriz = matrizPadraoDoMe(state.me);
      if (!matriz) return;
      ev.target.value = String(matriz.id);
    }
    await aplicarFiltroVisaoPorId(ev.target.value);
  });

  $("territorio-filial-select")?.addEventListener("change", () => loadTerritorio());
  $("config-unidade-select")?.addEventListener("change", () => loadConfiguracao());

  document.querySelectorAll("[data-nav]").forEach((a) => {
    a.addEventListener("click", (ev) => {
      ev.preventDefault();
      const name = resolveViewName(a.dataset.nav);
      location.hash = name;
      navigate(name);
    });
  });

  window.addEventListener("hashchange", () => {
    navigate(resolveViewName(location.hash));
  });

  // —— Organização ——
  async function loadOrganizacao() {
    const { res, body } = await api("/api/org/organizacoes");
    if (!res.ok) return;
    const tbody = $("tbody-orgs");
    const canEdit = !!state.me?.permissoes?.admin;
    tbody.innerHTML = body
      .map(
        (o) => `<tr>
        <td>${escapeHtml(o.nome)}</td>
        <td>${escapeHtml(o.codigo || "—")}</td>
        <td>${o.ativo ? "Ativa" : "Inativa"}</td>
        <td class="td-actions">
          <button type="button" class="btn btn-secondary btn-sm" data-open-org="${o.id}">Abrir</button>
          ${
            canEdit
              ? `<button type="button" class="btn btn-secondary btn-sm" data-edit-org-nome="${o.id}" data-nome-atual="${escapeHtml(o.nome)}">Alterar nome</button>
                 <button type="button" class="btn btn-secondary btn-sm" data-edit-org-codigo="${o.id}" data-codigo-atual="${escapeHtml(o.codigo || "")}">Alterar código</button>
                 <button type="button" class="btn btn-danger btn-sm" data-excluir-org="${o.id}" data-org-nome="${escapeHtml(o.nome)}" data-org-codigo="${escapeHtml(o.codigo || "")}">Excluir</button>`
              : ""
          }
        </td>
      </tr>`,
      )
      .join("") || `<tr><td colspan="4" class="muted">Nenhuma organização ainda.</td></tr>`;

    tbody.querySelectorAll("[data-open-org]").forEach((btn) => {
      btn.addEventListener("click", () => openOrg(Number(btn.dataset.openOrg)));
    });
    tbody.querySelectorAll("[data-edit-org-nome]").forEach((btn) => {
      btn.addEventListener("click", () => editarNomeOrganizacao(btn));
    });
    tbody.querySelectorAll("[data-edit-org-codigo]").forEach((btn) => {
      btn.addEventListener("click", () => editarCodigoOrganizacao(btn));
    });
    tbody.querySelectorAll("[data-excluir-org]").forEach((btn) => {
      btn.addEventListener("click", () => excluirOrganizacao(btn));
    });

    if (state.orgId) openOrg(state.orgId);
    else if (body.length === 1) openOrg(body[0].id);
  }

  async function openOrg(orgId) {
    state.orgId = orgId;
    $("card-unidades").hidden = false;
    const org = (await api(`/api/org/organizacoes/${orgId}`)).body;
    $("titulo-unidades").textContent = `Unidades · ${org?.nome || orgId}`;
    $("desc-unidades").textContent = "Matriz e filiais desta organização.";

    const { res, body } = await api(`/api/org/organizacoes/${orgId}/unidades`);
    if (!res.ok) return;
    state.unidades = body;
    const canEdit = !!state.me?.permissoes?.admin;
    $("tbody-unidades").innerHTML =
      body
        .map(
          (u) => `<tr>
          <td><span class="badge badge-${u.tipo}">${u.tipo}</span></td>
          <td>${escapeHtml(u.nome)}</td>
          <td>${escapeHtml(u.codigo || "—")}</td>
          <td>${escapeHtml(formatCnpjDisplay(u.cnpj) || "—")}</td>
          <td>${u.ativo ? "Ativa" : "Inativa"}</td>
          <td class="td-actions">${
            canEdit
              ? `<button type="button" class="btn btn-secondary btn-sm" data-edit-uni-nome="${u.id}" data-nome-atual="${escapeHtml(u.nome)}">Alterar nome</button>
                 <button type="button" class="btn btn-secondary btn-sm" data-edit-uni-codigo="${u.id}" data-codigo-atual="${escapeHtml(u.codigo || "")}">Alterar código</button>
                 <button type="button" class="btn btn-secondary btn-sm" data-edit-cnpj="${u.id}" data-cnpj-atual="${escapeHtml(u.cnpj || "")}">${u.cnpj ? "Alterar CNPJ" : "Informar CNPJ"}</button>
                 <button type="button" class="btn btn-danger btn-sm" data-excluir-uni="${u.id}" data-uni-nome="${escapeHtml(u.nome)}" data-uni-codigo="${escapeHtml(u.codigo || "")}" data-uni-tipo="${escapeHtml(u.tipo)}">Excluir</button>`
              : ""
          }</td>
        </tr>`,
        )
        .join("") || `<tr><td colspan="6" class="muted">Nenhuma unidade.</td></tr>`;

    $("tbody-unidades").querySelectorAll("[data-edit-uni-nome]").forEach((btn) => {
      btn.addEventListener("click", () => editarNomeUnidade(btn));
    });
    $("tbody-unidades").querySelectorAll("[data-edit-uni-codigo]").forEach((btn) => {
      btn.addEventListener("click", () => editarCodigoUnidade(btn));
    });
    $("tbody-unidades").querySelectorAll("[data-edit-cnpj]").forEach((btn) => {
      btn.addEventListener("click", () => editarCnpjUnidade(btn));
    });
    $("tbody-unidades").querySelectorAll("[data-excluir-uni]").forEach((btn) => {
      btn.addEventListener("click", () => excluirUnidade(btn));
    });

    fillMatrizSelect(body);

    if (state.me?.permissoes?.admin) {
      $("card-vinculos").hidden = false;
      await loadVinculosUi();
    }
  }

  $("uni-tipo").addEventListener("change", syncMatrizField);

  $("form-org").addEventListener("submit", async (ev) => {
    ev.preventDefault();
    const { res, body } = await api("/api/org/organizacoes", {
      method: "POST",
      body: JSON.stringify({
        nome: $("org-nome").value.trim(),
        codigo: $("org-codigo").value.trim() || null,
      }),
    });
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao criar organização.");
      return;
    }
    $("form-org").reset();
    await loadOrganizacao();
    openOrg(body.id);
  });

  $("form-unidade").addEventListener("submit", async (ev) => {
    ev.preventDefault();
    if (!state.orgId) {
      flashUnidade("Abra uma organização na lista antes de adicionar unidades.");
      return;
    }
    const tipo = $("uni-tipo").value;
    const matrizRaw = $("uni-matriz-id").value;
    const matrizId = matrizRaw ? Number(matrizRaw) : null;
    if (tipo === "filial" && (matrizId == null || Number.isNaN(matrizId))) {
      const temMatriz = (state.unidades || []).some((u) => u.tipo === "matriz" && u.ativo);
      flashUnidade(
        temMatriz
          ? "Selecione a matriz da filial."
          : "Cadastre a matriz desta organização antes de criar uma filial.",
      );
      syncMatrizField();
      return;
    }
    const cnpjDigits = onlyDigits($("uni-cnpj").value);
    if (cnpjDigits && cnpjDigits.length !== 14) {
      flashUnidade("CNPJ deve ter 14 dígitos.");
      $("uni-cnpj").focus();
      return;
    }
    const payload = {
      tipo,
      nome: $("uni-nome").value.trim(),
      codigo: $("uni-codigo").value.trim() || null,
      cnpj: cnpjDigits || null,
      matriz_id: tipo === "filial" ? matrizId : null,
    };
    const { res, body } = await api(`/api/org/organizacoes/${state.orgId}/unidades`, {
      method: "POST",
      body: JSON.stringify(payload),
    });
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao criar unidade.");
      return;
    }
    $("form-unidade").reset();
    fillMatrizSelect(state.unidades);
    syncMatrizField();
    const local = $("unidade-form-msg");
    if (local) {
      local.hidden = true;
      local.textContent = "";
    }
    await syncMeEscopoUi();
    flashUnidade(`Unidade «${payload.nome}» criada.`);
    await openOrg(state.orgId);
  });

  function labelPapelUnidade(papel) {
    return PAPEIS_UNIDADE_LABEL[papel] || papel;
  }

  function tipoUnidadePorId(unidadeId) {
    const u = (state.unidades || []).find((x) => x.id === Number(unidadeId));
    return u?.tipo || null;
  }

  function papeisParaTipo(tipo) {
    if (tipo === "matriz" || tipo === "filial") return PAPEIS_POR_TIPO_UNIDADE[tipo];
    return Object.keys(PAPEIS_UNIDADE_LABEL);
  }

  /** Atualiza o select de papéis conforme a unidade (matriz ≠ filial). */
  function syncPapeisVinculo(preferido) {
    const sel = $("vinc-papel");
    if (!sel) return;
    const tipo = tipoUnidadePorId($("vinc-unidade")?.value);
    const papeis = papeisParaTipo(tipo);
    const atual = preferido || sel.value;
    sel.innerHTML = papeis
      .map(
        (p) =>
          `<option value="${p}">${escapeHtml(PAPEIS_UNIDADE_LABEL[p] || p)}</option>`,
      )
      .join("");
    if (atual && papeis.includes(atual)) sel.value = atual;
    else if (papeis.length) {
      sel.value = tipo === "matriz" ? "gestor_matriz" : "analista_filial";
      if (!papeis.includes(sel.value)) sel.value = papeis[0];
    }
  }

  function resetVinculoForm() {
    state.vinculoEdit = null;
    $("titulo-vinculo").textContent = "Vincular usuário à unidade";
    $("desc-vinculo").textContent =
      "Define o acesso operacional do usuário na unidade (papel no escopo).";
    $("btn-vinculo-submit").textContent = "Vincular";
    $("btn-vinculo-cancelar").hidden = true;
    $("vinc-unidade").disabled = false;
    $("vinc-usuario").disabled = false;
    syncPapeisVinculo();
  }

  function entrarEdicaoVinculo(v) {
    state.vinculoEdit = {
      unidade_id: v.unidade_id,
      usuario_id: v.usuario_id,
      username: v.username || String(v.usuario_id),
      unidade_nome: v.unidade_nome || String(v.unidade_id),
    };
    $("titulo-vinculo").textContent = "Editar vínculo";
    $("desc-vinculo").textContent =
      "Altere o papel do usuário nesta unidade. Unidade e usuário não mudam — para outro escopo, exclua e vincule de novo.";
    $("vinc-unidade").value = String(v.unidade_id);
    $("vinc-usuario").value = String(v.usuario_id);
    syncPapeisVinculo(v.papel);
    $("vinc-unidade").disabled = true;
    $("vinc-usuario").disabled = true;
    $("btn-vinculo-submit").textContent = "Salvar alterações";
    $("btn-vinculo-cancelar").hidden = false;
    $("form-vinculo").scrollIntoView({ behavior: "smooth", block: "nearest" });
    $("vinc-papel").focus();
  }

  /** Recarrega /me, garante matriz padrão e atualiza header/resumo/nav. */
  async function syncMeEscopoUi() {
    const me = await api("/api/auth/me");
    if (!me.res.ok) return null;
    const body = (await garantirVisaoMatrizPadrao(me.body)) || me.body;
    state.me = body;
    renderEscopoHeader(body);
    renderResumo(body);
    syncNavCompras(body);
    popularSeletorTerritorio(body);
    popularSeletorConfig(body);
    return body;
  }

  async function refreshEscopoAposVinculo() {
    await syncMeEscopoUi();
  }

  async function loadVinculosUi() {
    const editSnapshot = state.vinculoEdit;
    const unidades = state.unidades || [];
    $("vinc-unidade").innerHTML = unidades
      .map((u) => `<option value="${u.id}">${escapeHtml(u.nome)} (${u.tipo})</option>`)
      .join("");

    const users = await api("/api/auth/usuarios");
    if (users.res.ok) {
      state.usuarios = users.body;
      // Novo vínculo: só contas ativas. Em edição, inclui o usuário atual mesmo se inativo.
      const editUid = editSnapshot?.usuario_id;
      const paraSelect = users.body.filter((u) => u.ativo || u.id === editUid);
      $("vinc-usuario").innerHTML = paraSelect
        .map((u) => {
          const st = u.ativo ? "" : " · inativo";
          return `<option value="${u.id}">${escapeHtml(u.username)} · ${u.papel}${st}</option>`;
        })
        .join("");
    }
    if (!editSnapshot) syncPapeisVinculo();

    const rows = [];
    for (const u of unidades) {
      const r = await api(`/api/org/unidades/${u.id}/usuarios`);
      if (r.res.ok) {
        for (const v of r.body) {
          rows.push({ ...v, unidade_nome: u.nome });
        }
      }
    }
    $("tbody-vinculos").innerHTML =
      rows
        .map(
          (v) => `<tr>
          <td>${escapeHtml(v.unidade_nome)}</td>
          <td>${escapeHtml(v.username || String(v.usuario_id))}</td>
          <td>${escapeHtml(labelPapelUnidade(v.papel))}</td>
          <td>${v.ativo ? "Sim" : "Não"}</td>
          <td class="td-actions">
            <button type="button" class="btn btn-secondary btn-sm" data-edit-vinculo="${v.unidade_id}" data-usuario-id="${v.usuario_id}" data-papel="${escapeHtml(v.papel)}" data-username="${escapeHtml(v.username || "")}" data-unidade-nome="${escapeHtml(v.unidade_nome)}">Editar</button>
            ${
              v.ativo
                ? ""
                : `<button type="button" class="btn btn-secondary btn-sm" data-reativar-vinculo="${v.unidade_id}" data-usuario-id="${v.usuario_id}">Reativar</button>`
            }
            <button type="button" class="btn btn-danger btn-sm" data-excluir-vinculo="${v.unidade_id}" data-usuario-id="${v.usuario_id}" data-username="${escapeHtml(v.username || String(v.usuario_id))}" data-unidade-nome="${escapeHtml(v.unidade_nome)}">Excluir</button>
          </td>
        </tr>`,
        )
        .join("") || `<tr><td colspan="5" class="muted">Nenhum vínculo.</td></tr>`;

    $("tbody-vinculos").querySelectorAll("[data-edit-vinculo]").forEach((btn) => {
      btn.addEventListener("click", () => {
        entrarEdicaoVinculo({
          unidade_id: Number(btn.dataset.editVinculo),
          usuario_id: Number(btn.dataset.usuarioId),
          papel: btn.dataset.papel,
          username: btn.dataset.username,
          unidade_nome: btn.dataset.unidadeNome,
        });
      });
    });
    $("tbody-vinculos").querySelectorAll("[data-reativar-vinculo]").forEach((btn) => {
      btn.addEventListener("click", () => reativarVinculo(btn));
    });
    $("tbody-vinculos").querySelectorAll("[data-excluir-vinculo]").forEach((btn) => {
      btn.addEventListener("click", () => excluirVinculo(btn));
    });

    if (editSnapshot) {
      const aindaExiste = rows.some(
        (v) =>
          v.unidade_id === editSnapshot.unidade_id &&
          v.usuario_id === editSnapshot.usuario_id,
      );
      if (aindaExiste) {
        const atual = rows.find(
          (v) =>
            v.unidade_id === editSnapshot.unidade_id &&
            v.usuario_id === editSnapshot.usuario_id,
        );
        entrarEdicaoVinculo(atual);
      } else {
        resetVinculoForm();
      }
    }
  }

  async function reativarVinculo(btn) {
    const unidade_id = Number(btn.dataset.reativarVinculo);
    const usuario_id = Number(btn.dataset.usuarioId);
    const { res, body } = await api(`/api/org/unidades/${unidade_id}/usuarios/${usuario_id}`, {
      method: "PATCH",
      body: JSON.stringify({ ativo: true }),
    });
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao reativar vínculo.");
      return;
    }
    flashUnidade("Vínculo reativado.");
    await refreshEscopoAposVinculo();
    await loadVinculosUi();
  }

  async function excluirVinculo(btn) {
    const unidade_id = Number(btn.dataset.excluirVinculo);
    const usuario_id = Number(btn.dataset.usuarioId);
    const username = btn.dataset.username || String(usuario_id);
    const unidadeNome = btn.dataset.unidadeNome || String(unidade_id);
    const ok = window.confirm(
      [
        `Excluir o vínculo de «${username}» com «${unidadeNome}»?`,
        "",
        "O usuário perde o acesso a esta unidade.",
        "É possível vincular novamente depois.",
      ].join("\n"),
    );
    if (!ok) return;

    const { res, body } = await api(
      `/api/org/unidades/${unidade_id}/usuarios/${usuario_id}?permanente=true`,
      { method: "DELETE" },
    );
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao excluir vínculo.");
      return;
    }
    if (
      state.vinculoEdit &&
      state.vinculoEdit.unidade_id === unidade_id &&
      state.vinculoEdit.usuario_id === usuario_id
    ) {
      resetVinculoForm();
    }
    flashUnidade(`Vínculo de «${username}» removido.`);
    await refreshEscopoAposVinculo();
    await loadVinculosUi();
  }

  $("btn-vinculo-cancelar").addEventListener("click", () => {
    resetVinculoForm();
  });

  $("vinc-unidade").addEventListener("change", () => {
    if (state.vinculoEdit) return; // unidade travada na edição
    syncPapeisVinculo();
  });

  $("form-vinculo").addEventListener("submit", async (ev) => {
    ev.preventDefault();
    const edit = state.vinculoEdit;
    const papel = $("vinc-papel").value;

    if (edit) {
      const { res, body } = await api(
        `/api/org/unidades/${edit.unidade_id}/usuarios/${edit.usuario_id}`,
        {
          method: "PATCH",
          body: JSON.stringify({ papel, ativo: true }),
        },
      );
      if (!res.ok) {
        flashUnidade(body?.detail || "Falha ao atualizar vínculo.");
        return;
      }
      flashUnidade(
        `Vínculo de «${edit.username || edit.usuario_id}» atualizado (${labelPapelUnidade(papel)}).`,
      );
      resetVinculoForm();
      await refreshEscopoAposVinculo();
      await loadVinculosUi();
      return;
    }

    const unidade_id = Number($("vinc-unidade").value);
    const { res, body } = await api(`/api/org/unidades/${unidade_id}/usuarios`, {
      method: "POST",
      body: JSON.stringify({
        usuario_id: Number($("vinc-usuario").value),
        papel,
      }),
    });
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao vincular.");
      return;
    }
    flashUnidade("Usuário vinculado à unidade.");
    await refreshEscopoAposVinculo();
    await loadVinculosUi();
  });

  function labelPapelPlataforma(papel) {
    if (papel === "admin") return "Admin geral";
    if (papel === "consulta") return "Consulta";
    return papel;
  }

  function cpfDigitosValidos(digits) {
    const d = onlyDigits(digits);
    if (d.length !== 11 || d === d[0].repeat(11)) return false;
    const dv = (base, start) => {
      let total = 0;
      for (let i = 0; i < base.length; i += 1) total += Number(base[i]) * (start - i);
      const resto = total % 11;
      return resto < 2 ? 0 : 11 - resto;
    };
    const d1 = dv(d.slice(0, 9), 10);
    const d2 = dv(d.slice(0, 9) + String(d1), 11);
    return d.slice(9) === `${d1}${d2}`;
  }

  function mostrarMsgUsuario(msg, kind = "error") {
    const text = formatDetail(msg) || String(msg || "");
    const el = $("usuario-form-msg");
    if (el) {
      el.textContent = text;
      el.hidden = !text;
      el.className = `alert ${kind === "ok" ? "alert-ok" : "alert-error"}`;
      if (text) el.scrollIntoView({ behavior: "smooth", block: "nearest" });
    }
    flashUnidade(text);
  }

  function formatCpfMask(digits) {
    const d = onlyDigits(digits).slice(0, 11);
    if (d.length <= 3) return d;
    if (d.length <= 6) return `${d.slice(0, 3)}.${d.slice(3)}`;
    if (d.length <= 9) return `${d.slice(0, 3)}.${d.slice(3, 6)}.${d.slice(6)}`;
    return `${d.slice(0, 3)}.${d.slice(3, 6)}.${d.slice(6, 9)}-${d.slice(9)}`;
  }

  function formatTelefoneMask(digits) {
    const d = onlyDigits(digits).slice(0, 11);
    if (d.length <= 2) return d.length ? `(${d}` : "";
    if (d.length <= 6) return `(${d.slice(0, 2)}) ${d.slice(2)}`;
    if (d.length <= 10) {
      return `(${d.slice(0, 2)}) ${d.slice(2, 6)}-${d.slice(6)}`;
    }
    return `(${d.slice(0, 2)}) ${d.slice(2, 7)}-${d.slice(7)}`;
  }

  function isoDateOnly(val) {
    if (!val) return "";
    return String(val).slice(0, 10);
  }

  function textoEnvioAcesso(envio) {
    if (!envio || !envio.solicitado) return "";
    if (envio.enviado) {
      return ` E-mail de acesso enviado para ${envio.destino || "o destinatário"}.`;
    }
    const motivo = envio.motivo ? ` (${envio.motivo})` : "";
    return ` E-mail de acesso não enviado${motivo}.`;
  }

  function syncHintEnviarAcesso({ editando } = {}) {
    const cb = $("usr-enviar-acesso");
    const label = $("label-usr-enviar-acesso");
    const hint = $("hint-usr-enviar-acesso");
    if (!cb || !label) return;
    if (editando) {
      label.textContent = "Enviar a nova senha ao e-mail cadastrado";
      if (hint) {
        hint.textContent =
          "Só envia se você informar uma nova senha neste formulário. Sem nova senha, use «Enviar acesso» na lista.";
      }
      cb.checked = false;
    } else {
      label.textContent = "Enviar usuário e senha ao e-mail cadastrado";
      if (hint) {
        hint.textContent =
          "A senha só pode ser enviada no momento em que é definida. Depois, use «Enviar acesso» na lista (gera nova senha temporária).";
      }
      cb.checked = true;
    }
  }

  function resetUsuarioForm() {
    state.usuarioEdit = null;
    $("titulo-usuario").textContent = "Novo usuário";
    $("desc-usuario").textContent =
      "Perfil institucional e conta de login. O acesso operacional às unidades é definido em Organização → vínculos.";
    $("btn-usuario-submit").textContent = "Criar";
    $("btn-usuario-cancelar").hidden = true;
    $("usr-username").disabled = false;
    $("usr-username").readOnly = false;
    $("usr-password").required = true;
    $("usr-password").value = "";
    $("usr-password").placeholder = "";
    $("label-usr-password").textContent = "Senha";
    $("form-usuario").reset();
    $("usr-papel").value = "consulta";
    syncHintEnviarAcesso({ editando: false });
    const msg = $("usuario-form-msg");
    if (msg && msg.classList.contains("alert-error")) {
      msg.hidden = true;
      msg.textContent = "";
    }
  }

  function entrarEdicaoUsuario(u) {
    state.usuarioEdit = {
      id: u.id,
      username: u.username,
      papel: u.papel,
      ativo: !!u.ativo,
    };
    $("titulo-usuario").textContent = "Editar usuário";
    $("desc-usuario").textContent =
      "Altere perfil, papel ou senha. O login (usuário) não muda. Desativar a conta encerra a sessão ativa.";
    $("usr-nome").value = u.nome || "";
    $("usr-cpf").value = u.cpf ? formatCpfMask(u.cpf) : "";
    $("usr-nascimento").value = isoDateOnly(u.data_nascimento);
    $("usr-email").value = u.email || "";
    $("usr-telefone").value = u.telefone ? formatTelefoneMask(u.telefone) : "";
    $("usr-username").value = u.username;
    $("usr-username").disabled = true;
    $("usr-papel").value = u.papel === "admin" ? "admin" : "consulta";
    $("usr-password").required = false;
    $("usr-password").value = "";
    $("usr-password").placeholder = "Deixe em branco para manter";
    $("label-usr-password").textContent = "Nova senha (opcional)";
    $("btn-usuario-submit").textContent = "Salvar alterações";
    $("btn-usuario-cancelar").hidden = false;
    syncHintEnviarAcesso({ editando: true });
    $("form-usuario").scrollIntoView({ behavior: "smooth", block: "nearest" });
    const msg = $("usuario-form-msg");
    if (msg) {
      msg.hidden = true;
      msg.textContent = "";
    }
    $("usr-nome").focus();
  }

  function setMfaPageMsg(text, kind = "error") {
    const err = $("mfa-msg");
    const ok = $("mfa-ok");
    if (ok) {
      ok.hidden = true;
      ok.textContent = "";
    }
    if (!err) return;
    if (!text) {
      err.hidden = true;
      err.textContent = "";
      return;
    }
    if (kind === "ok") {
      err.hidden = true;
      if (ok) {
        ok.hidden = false;
        ok.textContent = text;
      }
      return;
    }
    err.hidden = false;
    err.textContent = text;
  }

  function renderMfaPanels({ enabled, mfaRequired, recoveryRemaining }) {
    const status = $("mfa-status-text");
    if (status) {
      let txt = enabled ? "Status: Ativo" : "Status: Desligado";
      if (enabled) txt += ` · ${recoveryRemaining} código(s) de recuperação restantes`;
      if (mfaRequired) txt += " · obrigatório neste ambiente";
      status.textContent = txt;
    }
    const setup = $("mfa-setup-panel");
    const setupActive = !!setup?.dataset.active;
    const idle = $("mfa-idle");
    const enabledPanel = $("mfa-enabled-panel");
    if (setup && !setupActive) setup.hidden = true;
    if (idle) idle.hidden = !!enabled || setupActive;
    if (enabledPanel) enabledPanel.hidden = !enabled || !!mfaRequired;
  }

  async function loadSeguranca() {
    setMfaPageMsg("");
    const recoveryOnce = $("mfa-recovery-once");
    if (recoveryOnce && !recoveryOnce.dataset.keep) recoveryOnce.hidden = true;
    const setup = $("mfa-setup-panel");
    if (setup) {
      setup.hidden = true;
      delete setup.dataset.active;
    }
    const { res, body } = await api("/api/auth/mfa");
    if (!res.ok) {
      setMfaPageMsg(body?.detail || "Não foi possível carregar o status MFA.");
      return;
    }
    if (state.me) state.me.mfa_enabled = !!body.mfa_enabled;
    renderMfaPanels({
      enabled: !!body.mfa_enabled,
      mfaRequired: !!body.mfa_required,
      recoveryRemaining: body.recovery_remaining || 0,
    });
  }

  $("btn-mfa-setup")?.addEventListener("click", async () => {
    setMfaPageMsg("");
    const { res, body } = await api("/api/auth/mfa/setup", { method: "POST" });
    if (!res.ok) {
      setMfaPageMsg(body?.detail || "Falha ao iniciar o Authenticator.");
      return;
    }
    const setup = $("mfa-setup-panel");
    const idle = $("mfa-idle");
    if (idle) idle.hidden = true;
    if (setup) {
      setup.hidden = false;
      setup.dataset.active = "1";
    }
    const secretEl = $("mfa-setup-secret");
    if (secretEl) secretEl.textContent = groupSecret(body.secret);
    showQr("mfa-setup-qr", "mfa-setup-qr-wrap", body.qr_svg);
    const codeEl = $("mfa-confirm-code");
    if (codeEl) {
      codeEl.value = "";
      codeEl.focus();
    }
  });

  $("btn-mfa-setup-cancel")?.addEventListener("click", () => {
    const setup = $("mfa-setup-panel");
    if (setup) {
      setup.hidden = true;
      delete setup.dataset.active;
    }
    loadSeguranca();
  });

  $("form-mfa-confirm")?.addEventListener("submit", async (ev) => {
    ev.preventDefault();
    setMfaPageMsg("");
    const code = ($("mfa-confirm-code")?.value || "").trim();
    const { res, body } = await api("/api/auth/mfa/confirm", {
      method: "POST",
      body: JSON.stringify({ code }),
    });
    if (!res.ok) {
      setMfaPageMsg(body?.detail || "Código inválido.");
      return;
    }
    const list = $("mfa-recovery-once-list");
    const wrap = $("mfa-recovery-once");
    if (list && Array.isArray(body.recovery_codes)) {
      list.innerHTML = body.recovery_codes
        .map((c) => `<li><code>${escapeHtml(c)}</code></li>`)
        .join("");
    }
    if (wrap) {
      wrap.hidden = false;
      wrap.dataset.keep = "1";
    }
    const setup = $("mfa-setup-panel");
    if (setup) {
      setup.hidden = true;
      delete setup.dataset.active;
    }
    setMfaPageMsg(body.message || "Authenticator ativado.", "ok");
    if (state.me) state.me.mfa_enabled = true;
    await loadSeguranca();
  });

  $("form-mfa-disable")?.addEventListener("submit", async (ev) => {
    ev.preventDefault();
    setMfaPageMsg("");
    const password = ($("mfa-disable-pass")?.value || "").trim();
    const code = ($("mfa-disable-code")?.value || "").trim();
    const { res, body } = await api("/api/auth/mfa/disable", {
      method: "POST",
      body: JSON.stringify({ password, code }),
    });
    if (!res.ok) {
      setMfaPageMsg(body?.detail || "Não foi possível desativar.");
      return;
    }
    if ($("mfa-disable-pass")) $("mfa-disable-pass").value = "";
    if ($("mfa-disable-code")) $("mfa-disable-code").value = "";
    const wrap = $("mfa-recovery-once");
    if (wrap) {
      wrap.hidden = true;
      delete wrap.dataset.keep;
    }
    setMfaPageMsg("Authenticator desativado. O login volta a ser só usuário e senha.", "ok");
    if (state.me) state.me.mfa_enabled = false;
    await loadSeguranca();
  });

  async function loadUsuarios() {
    if (!state.me?.permissoes?.admin) return;
    const editSnapshot = state.usuarioEdit;
    const { res, body } = await api("/api/auth/usuarios");
    if (!res.ok) return;
    state.usuarios = Array.isArray(body) ? body : [];
    const meId = state.me?.id;
    $("tbody-usuarios").innerHTML =
      body
        .map((u) => {
          const isSelf = meId != null && u.id === meId;
          const temEmail = !!(u.email || "").trim();
          const acoes = [
            `<button type="button" class="btn btn-secondary btn-sm" data-edit-usr="${u.id}">Editar</button>`,
            u.ativo
              ? `<button type="button" class="btn btn-danger btn-sm" data-desativar-usr="${u.id}" data-username="${escapeHtml(u.username)}"${isSelf ? " disabled title=\"Não desative a própria sessão por aqui\"" : ""}>Desativar</button>`
              : `<button type="button" class="btn btn-secondary btn-sm" data-ativar-usr="${u.id}" data-username="${escapeHtml(u.username)}">Ativar</button>`,
          ];
          if (u.ativo && temEmail) {
            acoes.push(
              `<button type="button" class="btn btn-secondary btn-sm" data-enviar-acesso="${u.id}" data-username="${escapeHtml(u.username)}" data-email="${escapeHtml(u.email)}">Enviar acesso</button>`,
            );
          }
          if (u.sessao_ativa) {
            acoes.push(
              `<button type="button" class="btn btn-secondary btn-sm" data-liberar-sessao="${u.id}" data-username="${escapeHtml(u.username)}">Liberar sessão</button>`,
            );
          }
          return `<tr>
        <td>${escapeHtml(u.nome || "—")}</td>
        <td>${escapeHtml(u.username)}${isSelf ? ' <span class="muted small">(você)</span>' : ""}</td>
        <td>${escapeHtml(u.email || "—")}</td>
        <td>${escapeHtml(labelPapelPlataforma(u.papel))}</td>
        <td>${u.ativo ? "Sim" : "Não"}</td>
        <td>${u.sessao_ativa ? "Ativa" : "—"}</td>
        <td class="td-actions">${acoes.join("")}</td>
      </tr>`;
        })
        .join("") || `<tr><td colspan="7" class="muted">Nenhum usuário.</td></tr>`;

    $("tbody-usuarios").querySelectorAll("[data-edit-usr]").forEach((btn) => {
      btn.addEventListener("click", () => {
        const u = state.usuarios.find((x) => x.id === Number(btn.dataset.editUsr));
        if (u) entrarEdicaoUsuario(u);
      });
    });
    $("tbody-usuarios").querySelectorAll("[data-desativar-usr]").forEach((btn) => {
      btn.addEventListener("click", () => desativarUsuario(btn));
    });
    $("tbody-usuarios").querySelectorAll("[data-ativar-usr]").forEach((btn) => {
      btn.addEventListener("click", () => ativarUsuario(btn));
    });
    $("tbody-usuarios").querySelectorAll("[data-enviar-acesso]").forEach((btn) => {
      btn.addEventListener("click", () => enviarAcessoUsuario(btn));
    });
    $("tbody-usuarios").querySelectorAll("[data-liberar-sessao]").forEach((btn) => {
      btn.addEventListener("click", () => liberarSessaoUsuario(btn));
    });

    if (editSnapshot) {
      const ainda = body.find((u) => u.id === editSnapshot.id);
      if (ainda) entrarEdicaoUsuario(ainda);
      else resetUsuarioForm();
    }
  }

  async function desativarUsuario(btn) {
    const id = Number(btn.dataset.desativarUsr);
    const username = btn.dataset.username || String(id);
    if (state.me?.id === id) {
      flashUnidade("Não é possível desativar a própria conta enquanto estiver logado.");
      return;
    }
    const ok = window.confirm(
      [
        `Desativar a conta «${username}»?`,
        "",
        "O usuário não poderá entrar. Sessões ativas serão encerradas.",
        "É possível reativar depois. Vínculos com unidades são preservados.",
      ].join("\n"),
    );
    if (!ok) return;
    const { res, body } = await api(`/api/auth/usuarios/${id}`, {
      method: "PATCH",
      body: JSON.stringify({ ativo: false }),
    });
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao desativar usuário.");
      return;
    }
    if (state.usuarioEdit?.id === id) resetUsuarioForm();
    flashUnidade(`Conta «${username}» desativada.`);
    await loadUsuarios();
  }

  async function ativarUsuario(btn) {
    const id = Number(btn.dataset.ativarUsr);
    const username = btn.dataset.username || String(id);
    const { res, body } = await api(`/api/auth/usuarios/${id}`, {
      method: "PATCH",
      body: JSON.stringify({ ativo: true }),
    });
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao ativar usuário.");
      return;
    }
    flashUnidade(`Conta «${username}» ativada.`);
    await loadUsuarios();
  }

  async function liberarSessaoUsuario(btn) {
    const id = Number(btn.dataset.liberarSessao);
    const username = btn.dataset.username || String(id);
    const ok = window.confirm(
      `Encerrar a sessão ativa de «${username}»? O usuário precisará entrar de novo.`,
    );
    if (!ok) return;
    const { res, body } = await api(`/api/auth/usuarios/${id}/liberar-sessao`, {
      method: "POST",
      body: "{}",
    });
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao liberar sessão.");
      return;
    }
    const n = body?.sessoes_encerradas ?? 0;
    flashUnidade(
      n
        ? `Sessão de «${username}» encerrada (${n}).`
        : `Nenhuma sessão ativa para «${username}».`,
    );
    if (state.me?.id === id) {
      location.reload();
      return;
    }
    await loadUsuarios();
  }

  async function enviarAcessoUsuario(btn) {
    const id = Number(btn.dataset.enviarAcesso);
    const username = btn.dataset.username || String(id);
    const email = btn.dataset.email || "";
    const ok = window.confirm(
      [
        `Enviar acesso de «${username}» para ${email}?`,
        "",
        "Será gerada uma nova senha temporária e enviada por e-mail.",
        "A senha atual deixa de valer e sessões ativas serão encerradas.",
      ].join("\n"),
    );
    if (!ok) return;
    btn.disabled = true;
    const { res, body } = await api(`/api/auth/usuarios/${id}/enviar-acesso`, {
      method: "POST",
      body: "{}",
    });
    btn.disabled = false;
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao enviar acesso.");
      return;
    }
    const envio = body?.envio_acesso;
    if (envio?.enviado) {
      flashUnidade(
        `Acesso de «${username}» enviado para ${envio.destino || email}.`,
      );
    } else {
      flashUnidade(
        `Senha de «${username}» redefinida, mas o e-mail não foi enviado${
          envio?.motivo ? ` (${envio.motivo})` : ""
        }.`,
      );
    }
    if (state.me?.id === id) {
      location.reload();
      return;
    }
    await loadUsuarios();
  }

  $("btn-usuario-cancelar").addEventListener("click", () => {
    resetUsuarioForm();
  });

  $("usr-cpf")?.addEventListener("input", () => {
    const el = $("usr-cpf");
    el.value = formatCpfMask(el.value);
  });
  $("usr-telefone")?.addEventListener("input", () => {
    const el = $("usr-telefone");
    el.value = formatTelefoneMask(el.value);
  });

  $("form-usuario").addEventListener("submit", async (ev) => {
    ev.preventDefault();
    const edit = state.usuarioEdit;
    const papel = $("usr-papel").value;
    const password = $("usr-password").value;
    const enviarAcesso = !!$("usr-enviar-acesso")?.checked;
    const cpfDigits = onlyDigits($("usr-cpf").value);
    const telDigits = onlyDigits($("usr-telefone").value);
    if (cpfDigits.length !== 11) {
      mostrarMsgUsuario("CPF deve ter 11 dígitos.");
      $("usr-cpf").focus();
      return;
    }
    if (!cpfDigitosValidos(cpfDigits)) {
      mostrarMsgUsuario("CPF inválido. Confira os números e o dígito verificador.");
      $("usr-cpf").focus();
      return;
    }
    if (telDigits.length !== 10 && telDigits.length !== 11) {
      mostrarMsgUsuario("Telefone deve ter DDD + número (10 ou 11 dígitos).");
      $("usr-telefone").focus();
      return;
    }
    if (edit && enviarAcesso && !password) {
      mostrarMsgUsuario("Informe a nova senha para enviá-la por e-mail.");
      $("usr-password").focus();
      return;
    }
    const perfil = {
      nome: $("usr-nome").value.trim(),
      email: $("usr-email").value.trim(),
      telefone: telDigits,
      cpf: cpfDigits,
      data_nascimento: $("usr-nascimento").value,
    };

    if (edit) {
      const payload = { papel, ...perfil };
      if (password) {
        payload.password = password;
        payload.enviar_acesso = enviarAcesso;
      }
      const { res, body } = await api(`/api/auth/usuarios/${edit.id}`, {
        method: "PATCH",
        body: JSON.stringify(payload),
      });
      if (!res.ok) {
        mostrarMsgUsuario(body?.detail || "Falha ao atualizar usuário.");
        return;
      }
      mostrarMsgUsuario(
        `Usuário «${edit.username}» atualizado (${labelPapelPlataforma(papel)}${
          password ? " · senha redefinida" : ""
        }).${textoEnvioAcesso(body?.envio_acesso)}`,
        "ok",
      );
      resetUsuarioForm();
      await loadUsuarios();
      return;
    }

    const { res, body } = await api("/api/auth/usuarios", {
      method: "POST",
      body: JSON.stringify({
        username: $("usr-username").value.trim(),
        password,
        papel,
        enviar_acesso: enviarAcesso,
        ...perfil,
      }),
    });
    if (!res.ok) {
      mostrarMsgUsuario(body?.detail || "Falha ao criar usuário.");
      return;
    }
    mostrarMsgUsuario(
      `Usuário «${body.username || $("usr-username").value.trim()}» criado.${textoEnvioAcesso(
        body?.envio_acesso,
      )}`,
      "ok",
    );
    resetUsuarioForm();
    await loadUsuarios();
  });

  function escapeHtml(s) {
    return String(s)
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function onlyDigits(s) {
    return String(s || "").replace(/\D/g, "");
  }

  function formatCnpjDisplay(cnpj) {
    const d = onlyDigits(cnpj);
    if (d.length !== 14) return d || "";
    return `${d.slice(0, 2)}.${d.slice(2, 5)}.${d.slice(5, 8)}/${d.slice(8, 12)}-${d.slice(12)}`;
  }

  function formatCnpjInput(el) {
    const d = onlyDigits(el.value).slice(0, 14);
    if (d.length <= 2) el.value = d;
    else if (d.length <= 5) el.value = `${d.slice(0, 2)}.${d.slice(2)}`;
    else if (d.length <= 8) el.value = `${d.slice(0, 2)}.${d.slice(2, 5)}.${d.slice(5)}`;
    else if (d.length <= 12)
      el.value = `${d.slice(0, 2)}.${d.slice(2, 5)}.${d.slice(5, 8)}/${d.slice(8)}`;
    else
      el.value = `${d.slice(0, 2)}.${d.slice(2, 5)}.${d.slice(5, 8)}/${d.slice(8, 12)}-${d.slice(12)}`;
  }

  $("uni-cnpj")?.addEventListener("input", () => formatCnpjInput($("uni-cnpj")));

  function normalizarCodigoDigitado(raw) {
    return String(raw || "")
      .trim()
      .toUpperCase();
  }

  async function editarNomeOrganizacao(btn) {
    const id = Number(btn.dataset.editOrgNome);
    const atual = btn.dataset.nomeAtual || "";
    const digitado = window.prompt("Nome da organização:", atual);
    if (digitado == null) return;
    const nome = digitado.trim();
    if (nome.length < 2) {
      flashUnidade("Nome deve ter pelo menos 2 caracteres.");
      return;
    }
    const { res, body } = await api(`/api/org/organizacoes/${id}`, {
      method: "PATCH",
      body: JSON.stringify({ nome }),
    });
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao atualizar nome da organização.");
      return;
    }
    flashUnidade(`Organização renomeada: «${nome}».`);
    await loadOrganizacao();
  }

  async function editarCodigoOrganizacao(btn) {
    const id = Number(btn.dataset.editOrgCodigo);
    const atual = btn.dataset.codigoAtual || "";
    const digitado = window.prompt(
      "Código da organização (mnemônico, ex.: OSB; vazio remove):",
      atual,
    );
    if (digitado == null) return;
    const codigo = normalizarCodigoDigitado(digitado);
    if (codigo && /^\d+$/.test(codigo)) {
      flashUnidade("Código deve ser mnemônico (ex.: OSB), não apenas dígitos.");
      return;
    }
    const { res, body } = await api(`/api/org/organizacoes/${id}`, {
      method: "PATCH",
      body: JSON.stringify({ codigo: codigo || "" }),
    });
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao atualizar código da organização.");
      return;
    }
    flashUnidade(codigo ? `Código da organização: ${codigo}` : "Código da organização removido.");
    await loadOrganizacao();
  }

  async function excluirOrganizacao(btn) {
    const id = Number(btn.dataset.excluirOrg);
    const nome = btn.dataset.orgNome || "";
    const { res, body } = await api(`/api/org/organizacoes/${id}/impacto-exclusao`);
    if (!res.ok) {
      flashUnidade(body?.detail || "Não foi possível avaliar o impacto da exclusão.");
      return;
    }
    const t = body.totais || {};
    const token = body.confirmacao_requerida || btn.dataset.orgCodigo || nome;
    const resumo = [
      `Excluir definitivamente «${nome}»?`,
      "",
      `Serão removidos: ${t.unidades || 0} unidade(s)`,
      `(${t.matrizes || 0} matriz · ${t.filiais || 0} filial),`,
      `${t.vinculos_usuario || 0} vínculo(s),`,
      `${t.filial_municipio || 0} município(s) de monitoramento,`,
      `${t.filial_uasg || 0} UASG(s) de monitoramento,`,
      `${t.configuracoes_coleta || 0} configuração(ões) de coleta.`,
      "",
      body.preserva || "",
      "",
      "Esta ação não pode ser desfeita pelo sistema.",
    ].join("\n");
    if (!window.confirm(resumo)) return;
    const digitado = window.prompt(
      `Para confirmar, digite exatamente o código da organização:\n${token}`,
      "",
    );
    if (digitado == null) return;
    const { res: r2, body: b2 } = await api(`/api/org/organizacoes/${id}`, {
      method: "DELETE",
      body: JSON.stringify({ confirmacao: digitado.trim() }),
    });
    if (!r2.ok) {
      flashUnidade(b2?.detail || "Falha ao excluir organização.");
      return;
    }
    if (state.orgId === id) {
      state.orgId = null;
      $("card-unidades").hidden = true;
      $("card-vinculos").hidden = true;
    }
    await syncMeEscopoUi();
    flashUnidade(`Organização «${b2?.excluida?.nome || nome}» excluída.`);
    await loadOrganizacao();
  }

  async function excluirUnidade(btn) {
    const id = Number(btn.dataset.excluirUni);
    const nome = btn.dataset.uniNome || "";
    const tipo = btn.dataset.uniTipo || "unidade";
    const { res, body } = await api(`/api/org/unidades/${id}/impacto-exclusao`);
    if (!res.ok) {
      flashUnidade(body?.detail || "Não foi possível avaliar o impacto da exclusão.");
      return;
    }
    if (body.pode_excluir === false) {
      flashUnidade(body.bloqueio || "Esta unidade não pode ser excluída agora.");
      return;
    }
    const t = body.totais || {};
    const token = body.confirmacao_requerida || btn.dataset.uniCodigo || nome;
    const resumo = [
      `Excluir definitivamente a ${tipo} «${nome}»?`,
      "",
      `Serão removidos: ${t.vinculos_usuario || 0} vínculo(s),`,
      `${t.filial_municipio || 0} município(s) de monitoramento,`,
      `${t.filial_uasg || 0} UASG(s) de monitoramento,`,
      `${t.configuracoes_coleta || 0} configuração(ões) de coleta.`,
      "",
      body.preserva || "",
      "",
      "Esta ação não pode ser desfeita pelo sistema.",
    ].join("\n");
    if (!window.confirm(resumo)) return;
    const digitado = window.prompt(
      `Para confirmar, digite exatamente o código da unidade:\n${token}`,
      "",
    );
    if (digitado == null) return;
    const { res: r2, body: b2 } = await api(`/api/org/unidades/${id}`, {
      method: "DELETE",
      body: JSON.stringify({ confirmacao: digitado.trim() }),
    });
    if (!r2.ok) {
      flashUnidade(b2?.detail || "Falha ao excluir unidade.");
      return;
    }
    await syncMeEscopoUi();
    flashUnidade(`${tipo.charAt(0).toUpperCase() + tipo.slice(1)} «${b2?.excluida?.nome || nome}» excluída.`);
    if (state.orgId) await openOrg(state.orgId);
    else await loadOrganizacao();
  }

  async function editarNomeUnidade(btn) {
    const id = Number(btn.dataset.editUniNome);
    const atual = btn.dataset.nomeAtual || "";
    const digitado = window.prompt("Nome da unidade:", atual);
    if (digitado == null) return;
    const nome = digitado.trim();
    if (nome.length < 2) {
      flashUnidade("Nome deve ter pelo menos 2 caracteres.");
      return;
    }
    const { res, body } = await api(`/api/org/unidades/${id}`, {
      method: "PATCH",
      body: JSON.stringify({ nome }),
    });
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao atualizar nome da unidade.");
      return;
    }
    flashUnidade(`Unidade renomeada: «${nome}».`);
    await syncMeEscopoUi();
    if (state.orgId) await openOrg(state.orgId);
  }

  async function editarCodigoUnidade(btn) {
    const id = Number(btn.dataset.editUniCodigo);
    const atual = btn.dataset.codigoAtual || "";
    const digitado = window.prompt(
      "Código da unidade (mnemônico, único na org; ex.: OSB, OSBUDI; vazio remove):",
      atual,
    );
    if (digitado == null) return;
    const codigo = normalizarCodigoDigitado(digitado);
    if (codigo && /^\d+$/.test(codigo)) {
      flashUnidade("Código deve ser mnemônico (ex.: OSB), não apenas dígitos.");
      return;
    }
    const { res, body } = await api(`/api/org/unidades/${id}`, {
      method: "PATCH",
      body: JSON.stringify({ codigo: codigo || "" }),
    });
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao atualizar código.");
      return;
    }
    flashUnidade(codigo ? `Código atualizado: ${codigo}` : "Código removido.");
    await syncMeEscopoUi();
    if (state.orgId) await openOrg(state.orgId);
  }

  async function editarCnpjUnidade(btn) {
    const id = Number(btn.dataset.editCnpj);
    const atual = formatCnpjDisplay(btn.dataset.cnpjAtual || "") || "";
    const digitado = window.prompt("CNPJ da unidade (14 dígitos; deixe vazio para limpar):", atual);
    if (digitado == null) return;
    const digits = onlyDigits(digitado);
    if (digits && digits.length !== 14) {
      flashUnidade("CNPJ deve ter 14 dígitos.");
      return;
    }
    const { res, body } = await api(`/api/org/unidades/${id}`, {
      method: "PATCH",
      body: JSON.stringify({ cnpj: digits || "" }),
    });
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao atualizar CNPJ.");
      return;
    }
    flashUnidade(digits ? `CNPJ atualizado: ${formatCnpjDisplay(digits)}` : "CNPJ removido.");
    if (state.orgId) await openOrg(state.orgId);
  }

  // —— Território (Fase 2) ——
  function filialAtivaId() {
    const sel = $("territorio-filial-select");
    const id = Number(sel?.value || 0);
    if (id) return id;
    const filiais = filiaisDoMe(state.me);
    return filiais.length === 1 ? filiais[0].id : null;
  }

  const territorioState = {
    municipiosAtivos: 0,
    catalogoCount: 0,
    uasgsAtivas: 0,
    preferMun: null,
  };

  function atualizarPassosTerritorio() {
    const hasMun = territorioState.municipiosAtivos > 0;
    const hasCat = territorioState.catalogoCount > 0;
    const hasMon = territorioState.uasgsAtivas > 0;
    let current = 1;
    if (hasMun && !hasCat) current = 2;
    else if (hasMun && hasCat && !hasMon) current = 3;
    else if (hasMun && hasCat && hasMon) current = 4;

    document.querySelectorAll(".territorio-step").forEach((el) => {
      const n = Number(el.dataset.step);
      el.classList.toggle("is-done", n < current || (n === 4 && hasMon));
      el.classList.toggle("is-current", n === current);
      if (n === 4 && hasMon) {
        el.classList.add("is-done");
        el.classList.remove("is-current");
      }
    });

    const hints = {
      1: "Passo 1: digite o código IBGE (7 dígitos). Nome e UF preenchem sozinhos.",
      2: "Passo 2: escolha o município e clique em «Sincronizar catálogo» (Compras.gov).",
      3: "Passo 3: em cada UASG do catálogo, clique em «Monitorar».",
      4: "Passo 4: abra Coleta → plano → Executar agora.",
    };
    const hint = $("territorio-passo-hint");
    if (hint) hint.textContent = hints[current] || "";

    const btnSync = $("btn-sync-uasg");
    if (btnSync) btnSync.disabled = !hasMun || !$("sel-mun-catalogo")?.value;

    const ctx = $("territorio-filial-ctx");
    if (ctx) {
      const fid = filialAtivaId();
      const u = (state.me?.unidades || []).find((x) => x.id === fid);
      ctx.textContent = u
        ? `Filial: ${u.nome}${u.codigo ? ` (${u.codigo})` : ""} · escopo do login`
        : "—";
    }
  }

  async function loadTerritorio() {
    popularSeletorTerritorio(state.me);
    const fid = filialAtivaId();
    const sem = $("territorio-sem-filial");
    const painel = $("territorio-painel");
    const seletorCard = $("territorio-seletor-card");
    if (!fid) {
      if (sem) sem.hidden = false;
      if (painel) painel.hidden = true;
      if (seletorCard) seletorCard.hidden = filiaisDoMe(state.me).length === 0;
      return;
    }
    if (seletorCard) seletorCard.hidden = false;
    sem.hidden = true;
    painel.hidden = false;
    await loadMunicipiosFilial(fid);
    await loadUasgsFilial(fid);
    const sel = $("sel-mun-catalogo");
    if (territorioState.preferMun && sel) {
      const opt = [...sel.options].find((o) => o.value === String(territorioState.preferMun));
      if (opt) sel.value = String(territorioState.preferMun);
      territorioState.preferMun = null;
    }
    if (sel?.value) await loadCatalogoUasg(fid, Number(sel.value));
    else {
      territorioState.catalogoCount = 0;
      $("tbody-catalogo-uasg").innerHTML =
        `<tr><td colspan="4" class="muted">Associe um município (passo 1) para sincronizar o catálogo.</td></tr>`;
    }
    atualizarPassosTerritorio();
  }

  async function loadMunicipiosFilial(fid) {
    const { res, body } = await api(
      `/api/territorial/filiais/${fid}/municipios`,
    );
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao listar municípios.");
      return;
    }
    const ativos = body.filter((m) => m.ativo);
    territorioState.municipiosAtivos = ativos.length;
    const prev = $("sel-mun-catalogo").value;
    $("sel-mun-catalogo").innerHTML = ativos
      .map(
        (m) =>
          `<option value="${m.codigo_municipio_ibge}">${escapeHtml(m.nome)}/${escapeHtml(m.uf || "")} (${m.codigo_municipio_ibge})</option>`,
      )
      .join("");
    if (prev && [...$("sel-mun-catalogo").options].some((o) => o.value === prev)) {
      $("sel-mun-catalogo").value = prev;
    }

    $("tbody-municipios").innerHTML =
      body
        .map((m) => {
          const acoes = m.ativo
            ? `<button type="button" class="btn btn-secondary btn-sm" data-desativar-mun="${m.codigo_municipio_ibge}">Desativar</button>`
            : `<span class="muted">histórico</span>`;
          return `<tr>
            <td>${m.codigo_municipio_ibge}</td>
            <td>${escapeHtml(m.nome || "—")}</td>
            <td>${escapeHtml(m.uf || "—")}</td>
            <td>${m.ativo ? "Ativo" : "Inativo"}</td>
            <td>${acoes}</td>
          </tr>`;
        })
        .join("") || `<tr><td colspan="5" class="muted">Nenhum município associado — use o passo 1.</td></tr>`;

    $("tbody-municipios").querySelectorAll("[data-desativar-mun]").forEach((btn) => {
      btn.addEventListener("click", async () => {
        const codigo = Number(btn.dataset.desativarMun);
        const r = await api(
          `/api/territorial/filiais/${fid}/municipios/${codigo}`,
          { method: "DELETE" },
        );
        if (!r.res.ok) {
          flashUnidade(r.body?.detail || "Falha ao desativar.");
          return;
        }
        await loadTerritorio();
      });
    });
  }

  async function loadCatalogoUasg(fid, codigoIbge) {
    const { res, body } = await api(
      `/api/territorial/filiais/${fid}/municipios/${codigoIbge}/uasgs`,
    );
    if (!res.ok) {
      $("tbody-catalogo-uasg").innerHTML =
        `<tr><td colspan="4" class="muted">${escapeHtml(body?.detail || "Sem catálogo.")}</td></tr>`;
      return;
    }
    territorioState.catalogoCount = Array.isArray(body) ? body.length : 0;
    $("tbody-catalogo-uasg").innerHTML =
      body
        .map((u) => {
          let acao;
          if (u.monitoramento_ativo) {
            acao = `<button type="button" class="btn btn-secondary btn-sm" data-off-uasg="${u.id}">Desativar</button>`;
          } else {
            acao = `<button type="button" class="btn btn-primary btn-sm" data-on-uasg="${u.id}">Monitorar</button>`;
          }
          const status = u.monitoramento_ativo
            ? "Ativo"
            : u.monitorando
              ? "Histórico"
              : "—";
          return `<tr>
            <td>${escapeHtml(u.codigo_uasg)}</td>
            <td>${escapeHtml(u.nome_uasg || "—")}</td>
            <td>${status}</td>
            <td>${acao}</td>
          </tr>`;
        })
        .join("") ||
      `<tr><td colspan="4" class="muted">Nenhuma UASG no catálogo — clique em «Sincronizar catálogo».</td></tr>`;

    $("tbody-catalogo-uasg").querySelectorAll("[data-on-uasg]").forEach((btn) => {
      btn.addEventListener("click", async () => {
        const r = await api(`/api/territorial/filiais/${fid}/uasgs`, {
          method: "POST",
          body: JSON.stringify({ uasg_id: Number(btn.dataset.onUasg) }),
        });
        if (!r.res.ok) {
          flashUnidade(r.body?.detail || "Falha ao ativar monitoramento.");
          return;
        }
        flashUnidade("UASG em monitoramento.");
        await loadTerritorio();
      });
    });
    $("tbody-catalogo-uasg").querySelectorAll("[data-off-uasg]").forEach((btn) => {
      btn.addEventListener("click", async () => {
        const r = await api(
          `/api/territorial/filiais/${fid}/uasgs/${btn.dataset.offUasg}`,
          { method: "DELETE" },
        );
        if (!r.res.ok) {
          flashUnidade(r.body?.detail || "Falha ao desativar.");
          return;
        }
        await loadTerritorio();
      });
    });
    atualizarPassosTerritorio();
  }

  async function loadUasgsFilial(fid) {
    const { res, body } = await api(`/api/territorial/filiais/${fid}/uasgs`);
    if (!res.ok) return;
    const ativas = (body || []).filter((u) => u.ativo);
    territorioState.uasgsAtivas = ativas.length;
    $("tbody-uasgs-filial").innerHTML =
      body
        .map(
          (u) => `<tr>
          <td>${escapeHtml(u.codigo_uasg || "—")}</td>
          <td>${escapeHtml(u.nome_uasg || "—")}</td>
          <td>${u.ativo ? "Sim" : "Não"}</td>
          <td>${u.desativado_em ? escapeHtml(String(u.desativado_em)) : "—"}</td>
        </tr>`,
        )
        .join("") || `<tr><td colspan="4" class="muted">Nenhuma UASG monitorada — use «Monitorar» no catálogo.</td></tr>`;
  }

  let munIbgeTimer = null;
  let munIbgeUltimo = "";

  function setMunIbgeStatus(text, kind) {
    const el = $("mun-ibge-status");
    if (!el) return;
    el.textContent = text || "";
    el.style.color =
      kind === "ok" ? "var(--ok)" : kind === "err" ? "var(--danger)" : "var(--text-soft)";
  }

  function limparMunResolvido() {
    $("mun-nome").value = "";
    $("mun-uf").value = "";
    const btn = $("btn-associar-mun");
    if (btn) btn.disabled = true;
  }

  async function resolverMunicipioIbge() {
    const raw = onlyDigits($("mun-ibge").value);
    $("mun-ibge").value = raw;
    if (raw.length !== 7) {
      limparMunResolvido();
      setMunIbgeStatus(
        raw.length ? "Código IBGE tem 7 dígitos (ex.: 3170206 — Uberlândia)." : "",
      );
      munIbgeUltimo = "";
      return;
    }
    if (raw === munIbgeUltimo && $("mun-nome").value) return;
    munIbgeUltimo = raw;
    setMunIbgeStatus("Consultando IBGE…");
    const btn = $("btn-associar-mun");
    if (btn) btn.disabled = true;
    const { res, body } = await api(`/api/territorial/ibge/municipios/${raw}`);
    if (!res.ok) {
      limparMunResolvido();
      setMunIbgeStatus(formatDetail(body?.detail) || "Município não encontrado no IBGE.", "err");
      return;
    }
    $("mun-nome").value = body.nome || "";
    $("mun-uf").value = body.uf || "";
    if (btn) btn.disabled = false;
    const fonte = body.fonte === "cache_local" ? "cache local" : "IBGE Localidades";
    setMunIbgeStatus(`${body.nome}/${body.uf} · ${fonte}`, "ok");
  }

  $("mun-ibge")?.addEventListener("input", () => {
    const raw = onlyDigits($("mun-ibge").value).slice(0, 7);
    $("mun-ibge").value = raw;
    if (raw !== munIbgeUltimo) {
      limparMunResolvido();
      setMunIbgeStatus(raw.length === 7 ? "Consultando…" : "");
    }
    window.clearTimeout(munIbgeTimer);
    if (raw.length === 7) {
      munIbgeTimer = window.setTimeout(() => resolverMunicipioIbge(), 280);
    }
  });
  $("mun-ibge")?.addEventListener("blur", () => resolverMunicipioIbge());

  $("form-municipio").addEventListener("submit", async (ev) => {
    ev.preventDefault();
    const fid = filialAtivaId();
    if (!fid) {
      flashUnidade("Selecione uma filial no cabeçalho.");
      return;
    }
    const codigo = onlyDigits($("mun-ibge").value);
    if (codigo.length !== 7) {
      flashUnidade("Informe o código IBGE com 7 dígitos.");
      return;
    }
    if (!$("mun-nome").value.trim() || !$("mun-uf").value.trim()) {
      await resolverMunicipioIbge();
      if (!$("mun-nome").value.trim()) {
        flashUnidade("Aguarde a resolução do município pelo IBGE.");
        return;
      }
    }
    const { res, body } = await api(`/api/territorial/filiais/${fid}/municipios`, {
      method: "POST",
      body: JSON.stringify({
        codigo_ibge: Number(codigo),
        nome: $("mun-nome").value.trim() || null,
        uf: $("mun-uf").value.trim().toUpperCase() || null,
      }),
    });
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao associar município.");
      return;
    }
    $("form-municipio").reset();
    limparMunResolvido();
    munIbgeUltimo = "";
    setMunIbgeStatus("");
    territorioState.preferMun = body.codigo_municipio_ibge;
    flashUnidade(`Município ${body.nome}/${body.uf} associado. Sincronize o catálogo UASG.`);
    await loadTerritorio();
    $("territorio-card-catalogo")?.scrollIntoView({ behavior: "smooth", block: "start" });
  });

  $("sel-mun-catalogo")?.addEventListener("change", async () => {
    const fid = filialAtivaId();
    const codigo = Number($("sel-mun-catalogo").value);
    if (fid && codigo) await loadCatalogoUasg(fid, codigo);
    atualizarPassosTerritorio();
  });

  $("btn-sync-uasg").addEventListener("click", async () => {
    const fid = filialAtivaId();
    const codigo = Number($("sel-mun-catalogo").value);
    if (!fid || !codigo) {
      flashUnidade("Associe e selecione um município ativo antes de sincronizar.");
      return;
    }
    $("btn-sync-uasg").disabled = true;
    setMunIbgeStatus("");
    flashUnidade("Sincronizando catálogo Compras.gov…");
    const { res, body } = await api(
      `/api/territorial/filiais/${fid}/municipios/${codigo}/sync`,
      { method: "POST" },
    );
    $("btn-sync-uasg").disabled = false;
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha na sincronização Compras.gov.");
      atualizarPassosTerritorio();
      return;
    }
    flashUnidade(`Catálogo atualizado: ${body.total_catalogo} UASG(s). Ative o monitoramento.`);
    await loadTerritorio();
    $("territorio-card-catalogo")?.scrollIntoView({ behavior: "smooth", block: "start" });
  });

  $("sel-mun-catalogo").addEventListener("change", async () => {
    const fid = filialAtivaId();
    const codigo = Number($("sel-mun-catalogo").value);
    if (fid && codigo) await loadCatalogoUasg(fid, codigo);
  });

  // —— Configuração (Fase 3) ——
  async function loadConfiguracao() {
    popularSeletorConfig(state.me);
    const u = unidadeConfigSelecionada();
    const qs = u ? `?unidade_id=${u.id}` : "";
    const ctx = $("config-contexto");
    if (!u) {
      ctx.textContent =
        "Contexto: plataforma (global) — selecione matriz/filial acima para ver herança.";
    } else {
      ctx.textContent = `Contexto: ${u.tipo} · ${u.nome}${u.codigo ? " (" + u.codigo + ")" : ""}`;
    }

    const authBox = $("config-auth-filial");
    if (u && u.tipo === "filial" && state.me?.permissoes?.admin) {
      authBox.hidden = false;
      const btn = $("btn-auth-excecao");
      btn.textContent = "Autorizar / gerenciar exceções da filial";
    } else {
      authBox.hidden = true;
    }

    const params = await api("/api/config/parametros");
    if (params.res.ok) {
      $("cfg-chave").innerHTML = params.body
        .map((p) => `<option value="${escapeHtml(p.chave)}">${escapeHtml(p.chave)} — ${escapeHtml(p.nome)}</option>`)
        .join("");
    }

    const { res, body } = await api(`/api/config/efetiva${qs}`);
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao resolver configuração.");
      return;
    }

    const filialAutorizada = body.some((r) => r.excecoes_filial_autorizadas === true);
    if (u && u.tipo === "filial") {
      $("btn-auth-excecao").textContent = filialAutorizada
        ? "Revogar autorização de exceções"
        : "Autorizar exceções nesta filial";
      $("btn-auth-excecao").dataset.autorizar = filialAutorizada ? "0" : "1";
    }

    $("tbody-config-efetiva").innerHTML = body
      .map((r) => {
        const badge =
          r.origem === "filial"
            ? "filial"
            : r.origem === "matriz"
              ? "matriz"
              : r.origem === "global"
                ? "matriz"
                : "";
        let acao = "";
        if (r.origem === "filial" && u && u.tipo === "filial") {
          acao = `<button type="button" class="btn btn-secondary btn-sm" data-limpar-excecao="${escapeHtml(r.chave)}">Herdar de novo</button>`;
        }
        return `<tr>
          <td><strong>${escapeHtml(r.chave)}</strong><div class="muted" style="font-size:0.78rem">${escapeHtml(r.nome)}</div></td>
          <td><code>${escapeHtml(r.valor ?? "—")}</code></td>
          <td>${badge ? `<span class="badge badge-${badge}">${escapeHtml(r.origem)}</span>` : escapeHtml(r.origem)}</td>
          <td>${r.permite_excecao_filial ? "Sim" : "Não"}</td>
          <td>${acao}</td>
        </tr>`;
      })
      .join("");

    $("tbody-config-efetiva").querySelectorAll("[data-limpar-excecao]").forEach((btn) => {
      btn.addEventListener("click", async () => {
        if (!u) return;
        const r = await api(
          `/api/config/filiais/${u.id}/excecoes/${encodeURIComponent(btn.dataset.limparExcecao)}`,
          { method: "DELETE" },
        );
        if (!r.res.ok) {
          flashUnidade(r.body?.detail || "Falha ao restaurar herança.");
          return;
        }
        flashUnidade("Exceção removida — valor herdado novamente.");
        await loadConfiguracao();
      });
    });
  }

  $("btn-config-refresh").addEventListener("click", () => loadConfiguracao());

  $("btn-auth-excecao").addEventListener("click", async () => {
    const u = unidadeConfigSelecionada();
    if (!u || u.tipo !== "filial") return;
    const autorizar = $("btn-auth-excecao").dataset.autorizar !== "0";
    const r = await api(`/api/config/filiais/${u.id}/autorizar-excecoes`, {
      method: "POST",
      body: JSON.stringify({ autorizar }),
    });
    if (!r.res.ok) {
      flashUnidade(r.body?.detail || "Falha ao alterar autorização.");
      return;
    }
    flashUnidade(
      r.body.excecoes_config_autorizadas
        ? "Filial autorizada a definir exceções."
        : "Autorização de exceções revogada.",
    );
    await loadConfiguracao();
  });

  $("form-config-valor").addEventListener("submit", async (ev) => {
    ev.preventDefault();
    const escopo = $("cfg-escopo").value;
    const u = unidadeConfigSelecionada();
    let unidade_id = null;
    if (escopo === "matriz" || escopo === "filial") {
      if (!u) {
        flashUnidade("Selecione a unidade de contexto (matriz ou filial) acima.");
        return;
      }
      if (escopo === "matriz" && u.tipo !== "matriz") {
        flashUnidade("Para escopo matriz, selecione a unidade matriz no contexto.");
        return;
      }
      if (escopo === "filial" && u.tipo !== "filial") {
        flashUnidade("Para escopo filial, selecione a filial no contexto.");
        return;
      }
      unidade_id = u.id;
    }
    const { res, body } = await api("/api/config/valores", {
      method: "PUT",
      body: JSON.stringify({
        escopo,
        chave: $("cfg-chave").value,
        valor: $("cfg-valor").value,
        unidade_id,
      }),
    });
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao salvar.");
      return;
    }
    flashUnidade(`Salvo · ${body.chave} = ${body.valor} (v${body.versao})`);
    $("cfg-valor").value = "";
    await loadConfiguracao();
  });

  function escHtml(s) {
    return String(s ?? "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;");
  }

  function fmtMoedaBr(n) {
    const v = Number(n);
    if (!Number.isFinite(v)) return "R$ 0,00";
    try {
      return new Intl.NumberFormat("pt-BR", {
        style: "currency",
        currency: "BRL",
      }).format(v);
    } catch {
      return `R$ ${v.toFixed(2).replace(".", ",")}`;
    }
  }

  const IND_METRICA_KEY = "osb50_ind_metrica";
  const IND_PERIODO_KEY = "osb50_ind_periodo";
  const IND_PERIODO_INI_KEY = "osb50_ind_periodo_ini";
  const IND_PERIODO_FIM_KEY = "osb50_ind_periodo_fim";
  const IND_CAMPO_DATA_KEY = "osb50_ind_campo_data";
  const IND_QUAD_ANO_KEY = "osb50_ind_quad_ano";
  const IND_QUAD_Q_KEY = "osb50_ind_quad_q";
  const IND_QUAD_LABELS = {
    1: "Q1 (jan–abr)",
    2: "Q2 (mai–ago)",
    3: "Q3 (set–dez)",
  };
  const IND_PERIODOS_OK = new Set([
    "ano_atual",
    "ano_anterior",
    "quadrimestre",
    "intervalo",
    "tudo",
  ]);
  /** Eixo de data PNCP (quadrimestre/intervalo). Default de produto: Encerramento. */
  const CAMPO_DATA_DEFAULT = "encerramento";
  const CAMPO_DATA_OK = new Set(["publicacao", "abertura", "encerramento"]);
  const CAMPO_DATA_LABELS = {
    publicacao: "Publicação PNCP",
    abertura: "Abertura propostas",
    encerramento: "Encerramento",
  };

  function readCampoData(storageKey) {
    const raw = (sessionStorage.getItem(storageKey) || CAMPO_DATA_DEFAULT).trim();
    return CAMPO_DATA_OK.has(raw) ? raw : CAMPO_DATA_DEFAULT;
  }

  function syncCampoDataSelect(selectId, valor) {
    const el = $(selectId);
    if (!el) return;
    const v = CAMPO_DATA_OK.has(valor) ? valor : CAMPO_DATA_DEFAULT;
    if (el.value !== v) el.value = v;
  }

  function indQuadCorrente(d = new Date()) {
    return Math.floor(d.getMonth() / 4) + 1;
  }

  let indMetrica =
    sessionStorage.getItem(IND_METRICA_KEY) === "valor" ? "valor" : "quantidade";
  let indPeriodo = (() => {
    let raw = sessionStorage.getItem(IND_PERIODO_KEY) || "ano_atual";
    // Migração: preset antigo → novo modo com slider
    if (raw === "quadrimestre_atual") raw = "quadrimestre";
    return IND_PERIODOS_OK.has(raw) ? raw : "ano_atual";
  })();
  let indCampoData = readCampoData(IND_CAMPO_DATA_KEY);
  let indQuadAno = (() => {
    const n = Number(sessionStorage.getItem(IND_QUAD_ANO_KEY));
    return Number.isFinite(n) && n >= 2000 && n <= 2100
      ? n
      : new Date().getFullYear();
  })();
  let indQuadQ = (() => {
    const n = Number(sessionStorage.getItem(IND_QUAD_Q_KEY));
    return n === 1 || n === 2 || n === 3 ? n : indQuadCorrente();
  })();
  let indCompCache = null;
  let indEvoCache = null;
  const IND_ANALISE_KEY = "osb50_ind_analise";
  const IND_PORTE_KEY = "osb50_ind_porte";
  const IND_EVO_GRAN_KEY = "osb50_ind_evo_gran";
  const IND_ANALISES_OK = new Set(["comparativos", "geo", "evolucao"]);
  const IND_EVO_GRAN_OK = new Set(["mes", "quadrimestre", "ano"]);
  const IND_EVO_GRAN_LABEL = {
    mes: "mês",
    quadrimestre: "quadrimestre",
    ano: "ano",
  };
  let indAnalise = (() => {
    const raw = sessionStorage.getItem(IND_ANALISE_KEY) || "comparativos";
    return IND_ANALISES_OK.has(raw) ? raw : "comparativos";
  })();
  let indPorteFiltro = (() => {
    const raw = (sessionStorage.getItem(IND_PORTE_KEY) || "").trim();
    const ok = new Set(["", "ME", "EPP", "Demais", "Não informado"]);
    return ok.has(raw) ? raw : "";
  })();
  /** Preferência explícita; vazio → default do backend conforme o período. */
  let indEvoGran = (() => {
    const raw = (sessionStorage.getItem(IND_EVO_GRAN_KEY) || "").trim();
    return IND_EVO_GRAN_OK.has(raw) ? raw : "";
  })();
  let indLenteUnidade = false;

  const IND_GEO = {
    map: null,
    geoLayer: null,
    heatLayer: null,
    bubbleLayer: null,
    geojson: null,
    centroids: null,
    data: null,
    mode: "estados",
    ufFocus: null,
    leafletReady: false,
    loading: false,
    periodoKey: "",
  };
  /** Mapa da rede (matriz) — estado isolado do mapa de vencedores (filial). */
  const IND_REDE = {
    map: null,
    geoLayer: null,
    bubbleLayer: null,
    ufCentroids: null,
    filiais: [],
    ufFocus: null,
    filialFocus: null,
    markersById: {},
    ready: false,
    loading: false,
  };
  const IND_GEO_PALETTE = [
    "#f2f5e8",
    "#d4e8b5",
    "#b4d574",
    "#91c649",
    "#6e9e28",
    "#3d5f14",
  ];

  function syncIndMetricaToggle() {
    document.querySelectorAll("#ind-metrica-toggle .ind-metrica-btn").forEach((btn) => {
      const on = btn.dataset.metrica === indMetrica;
      btn.classList.toggle("active", on);
      btn.setAttribute("aria-selected", on ? "true" : "false");
    });
  }

  function syncIndPorteFiltroUi() {
    const sel = $("ind-filtro-porte");
    if (sel && sel.value !== indPorteFiltro) sel.value = indPorteFiltro;
  }

  function indPorteParams(base) {
    const params = base || indPeriodoParams();
    if (indPorteFiltro) params.set("porte", indPorteFiltro);
    else params.delete("porte");
    return params;
  }

  function indEvoParams() {
    const params = indPorteParams();
    if (indEvoGran) params.set("granularidade", indEvoGran);
    else params.delete("granularidade");
    return params;
  }

  function syncIndEvoGranToggle(active) {
    const gran = IND_EVO_GRAN_OK.has(active) ? active : indEvoGran || "mes";
    document.querySelectorAll("#ind-evo-gran-toggle .ind-evo-gran-btn").forEach((btn) => {
      const on = btn.dataset.gran === gran;
      btn.classList.toggle("active", on);
      btn.setAttribute("aria-selected", on ? "true" : "false");
    });
  }

  function syncIndAnaliseToggle() {
    const toggle = $("ind-analise-toggle");
    if (toggle) toggle.hidden = false;
    const geoBtn = $("ind-analise-geo");
    if (geoBtn) geoBtn.hidden = !indLenteUnidade;

    let pane = IND_ANALISES_OK.has(indAnalise) ? indAnalise : "comparativos";
    if (pane === "geo" && !indLenteUnidade) pane = "comparativos";

    document.querySelectorAll("#ind-analise-toggle .ind-analise-btn").forEach((btn) => {
      if (btn.dataset.analise === "geo" && !indLenteUnidade) {
        btn.classList.remove("active");
        btn.setAttribute("aria-selected", "false");
        return;
      }
      const on = btn.dataset.analise === pane;
      btn.classList.toggle("active", on);
      btn.setAttribute("aria-selected", on ? "true" : "false");
    });
    const paneComp = $("ind-pane-comparativos");
    const paneGeo = $("ind-pane-geo");
    const paneEvo = $("ind-pane-evolucao");
    if (paneComp) paneComp.hidden = pane !== "comparativos";
    if (paneGeo) paneGeo.hidden = pane !== "geo";
    if (paneEvo) paneEvo.hidden = pane !== "evolucao";
    if (pane === "geo") {
      setTimeout(() => IND_GEO.map?.invalidateSize(), 80);
    }
  }

  function setIndAnalise(next) {
    let ok = IND_ANALISES_OK.has(next) ? next : "comparativos";
    if (ok === "geo" && !indLenteUnidade) ok = "comparativos";
    if (ok === indAnalise) {
      syncIndAnaliseToggle();
      if (ok === "geo") ensureIndGeoLoaded();
      if (ok === "evolucao") ensureIndEvolucaoLoaded();
      return;
    }
    indAnalise = ok;
    sessionStorage.setItem(IND_ANALISE_KEY, indAnalise);
    syncIndAnaliseToggle();
    if (indAnalise === "geo") ensureIndGeoLoaded();
    if (indAnalise === "evolucao") ensureIndEvolucaoLoaded();
  }

  function indGeoFmtNum(n) {
    return Number(n || 0).toLocaleString("pt-BR");
  }

  function indGeoValorDe(item) {
    if (indMetrica === "valor") return Number(item?.valor) || 0;
    // Quantidade nos mapas = contratações (não itens 07.3).
    return Number(item?.contratacoes) || 0;
  }

  function indGeoFmtMetrica(v) {
    return indMetrica === "valor" ? fmtMoedaCompact(v) : indGeoFmtNum(v);
  }

  /** Dual compacto numa linha (evita balão alto). */
  function indMapLinhaContratacoes(total, homologadas) {
    return `Contr. <b>${indGeoFmtNum(total)}</b> · Hom. <b>${indGeoFmtNum(homologadas)}</b>`;
  }

  function indMapLinhaValores(estimado, homologado) {
    const e = Number(estimado) || 0;
    const h = Number(homologado) || 0;
    return `Est. <b>${escHtml(fmtMoedaCompact(e))}</b> · Hom. <b>${escHtml(fmtMoedaCompact(h))}</b>`;
  }

  /**
   * Dica filial (estado/calor): só homologados (mapa = vencedores 07.3).
   * 2 linhas compactas — Hom. (qtd) · valor homologado.
   */
  function indGeoTooltipFilial(tituloHtml, row) {
    const nHom = Number(row?.contratacoes) || 0;
    const vHom = Number(row?.valor) || 0;
    return (
      `${tituloHtml}<br>` +
      `Hom. <b>${indGeoFmtNum(nHom)}</b> · <b>${escHtml(fmtMoedaCompact(vHom))}</b>`
    );
  }

  function indMapTipOpts(extra) {
    return {
      sticky: true,
      className: "ind-geo-tooltip",
      opacity: 1,
      direction: "top",
      offset: [0, -6],
      ...(extra || {}),
    };
  }

  function indGeoCorEscala(t) {
    const x = Math.max(0, Math.min(1, t));
    const idx =
      x <= 0
        ? 0
        : Math.min(IND_GEO_PALETTE.length - 1, Math.ceil(x * (IND_GEO_PALETTE.length - 1)));
    return IND_GEO_PALETTE[idx];
  }

  function indGeoNorm(v, max) {
    if (!max || max <= 0 || !v) return 0;
    return Math.sqrt(v / max);
  }

  function loadScriptOnce(src) {
    return new Promise((resolve, reject) => {
      const existing = document.querySelector(`script[src="${src}"]`);
      if (existing) {
        if (existing.dataset.loaded === "1") {
          resolve();
          return;
        }
        existing.addEventListener("load", () => resolve(), { once: true });
        existing.addEventListener("error", () => reject(new Error(src)), {
          once: true,
        });
        return;
      }
      const s = document.createElement("script");
      s.src = src;
      s.async = true;
      s.onload = () => {
        s.dataset.loaded = "1";
        resolve();
      };
      s.onerror = () => reject(new Error(`Falha ao carregar ${src}`));
      document.head.appendChild(s);
    });
  }

  function loadCssOnce(href) {
    if (document.querySelector(`link[href="${href}"]`)) return;
    const link = document.createElement("link");
    link.rel = "stylesheet";
    link.href = href;
    document.head.appendChild(link);
  }

  async function ensureLeaflet() {
    if (IND_GEO.leafletReady && window.L) return;
    loadCssOnce("https://unpkg.com/leaflet@1.9.4/dist/leaflet.css");
    await loadScriptOnce("https://unpkg.com/leaflet@1.9.4/dist/leaflet.js");
    await loadScriptOnce(
      "https://unpkg.com/leaflet.heat@0.2.0/dist/leaflet-heat.js"
    );
    IND_GEO.leafletReady = true;
  }

  async function indGeoEnsureAssets() {
    if (IND_GEO.geojson && IND_GEO.centroids) return;
    const [geo, cents] = await Promise.all([
      fetch("/static/geo/brasil-ufs.geojson").then((r) => r.json()),
      fetch("/static/geo/municipio-centroids.json").then((r) => r.json()),
    ]);
    IND_GEO.geojson = geo;
    IND_GEO.centroids = cents;
  }

  async function indGeoInitMap() {
    const el = $("ind-geo-map");
    if (!el || IND_GEO.map || !window.L) return;
    IND_GEO.map = L.map(el, {
      zoomControl: true,
      attributionControl: false,
      minZoom: 3,
      maxZoom: 12,
      worldCopyJump: false,
    }).setView([-14.2, -52.5], 4);

    let cartoKey = "";
    try {
      const { res, body } = await api("/api/mapa/basemap");
      if (res.ok) cartoKey = (body?.carto_api_key || "").trim();
    } catch {
      /* basemap opcional */
    }
    const tileUrl = cartoKey
      ? `https://{s}.basemaps.cartocdn.com/light_nolabels/{z}/{x}/{y}{r}.png?key=${encodeURIComponent(cartoKey)}`
      : "https://{s}.basemaps.cartocdn.com/light_nolabels/{z}/{x}/{y}{r}.png";
    L.tileLayer(tileUrl, {
      subdomains: "abcd",
      maxZoom: 18,
      opacity: 0.55,
      attribution:
        '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> · &copy; <a href="https://carto.com/attributions">CARTO</a>',
    }).addTo(IND_GEO.map);
    // prefix = rótulo; créditos legais vêm só do tileLayer (evita OSM/CARTO duplicados)
    L.control
      .attribution({ position: "bottomright", prefix: "Malha UF · Observatório" })
      .addTo(IND_GEO.map);
    setTimeout(() => IND_GEO.map?.invalidateSize(), 80);
  }

  function indGeoClearLayers() {
    if (!IND_GEO.map) return;
    if (IND_GEO.geoLayer) {
      IND_GEO.map.removeLayer(IND_GEO.geoLayer);
      IND_GEO.geoLayer = null;
    }
    if (IND_GEO.heatLayer) {
      IND_GEO.map.removeLayer(IND_GEO.heatLayer);
      IND_GEO.heatLayer = null;
    }
    if (IND_GEO.bubbleLayer) {
      IND_GEO.map.removeLayer(IND_GEO.bubbleLayer);
      IND_GEO.bubbleLayer = null;
    }
  }

  function indGeoByUfMap() {
    const map = {};
    (IND_GEO.data?.por_uf || []).forEach((u) => {
      map[u.uf] = u;
    });
    return map;
  }

  function indGeoRenderLegend(max) {
    const el = $("ind-geo-legend");
    if (!el) return;
    const label =
      indMetrica === "valor" ? "Valor homologado" : "Contr. homologadas";
    const stops = IND_GEO_PALETTE.map(
      (c) => `<span class="ind-geo-legend-swatch" style="background:${c}"></span>`
    ).join("");
    el.innerHTML = `<div class="ind-geo-legend-inner">
      <span class="ind-geo-legend-label">${escHtml(label)}</span>
      <div class="ind-geo-legend-ramp">${stops}</div>
      <div class="ind-geo-legend-ends">
        <span>Baixo</span>
        <span>Máx. ${escHtml(indGeoFmtMetrica(max))}</span>
      </div>
    </div>`;
  }

  function indGeoFitBounds() {
    if (!IND_GEO.map) return;
    if (IND_GEO.ufFocus && IND_GEO.geoLayer) {
      const layers = [];
      IND_GEO.geoLayer.eachLayer((ly) => {
        if (ly.feature?.properties?.sigla === IND_GEO.ufFocus) layers.push(ly);
      });
      if (layers.length) {
        IND_GEO.map.fitBounds(layers[0].getBounds(), {
          padding: [28, 28],
          maxZoom: 7,
        });
        return;
      }
    }
    if (IND_GEO.geoLayer) {
      try {
        IND_GEO.map.fitBounds(IND_GEO.geoLayer.getBounds(), { padding: [16, 16] });
      } catch {
        IND_GEO.map.setView([-14.2, -52.5], 4);
      }
    }
  }

  function indGeoFocarUf(sigla) {
    IND_GEO.ufFocus = sigla || null;
    const btn = $("btn-ind-geo-brasil");
    if (btn) btn.hidden = !IND_GEO.ufFocus;
    indGeoRedraw();
  }

  function indGeoPaintEstados() {
    const byUf = indGeoByUfMap();
    const max = Math.max(...Object.values(byUf).map(indGeoValorDe), 1);
    IND_GEO.geoLayer = L.geoJSON(IND_GEO.geojson, {
      style(feat) {
        const sigla = feat.properties.sigla;
        const row = byUf[sigla];
        const v = row ? indGeoValorDe(row) : 0;
        const focused = !IND_GEO.ufFocus || IND_GEO.ufFocus === sigla;
        return {
          fillColor: v ? indGeoCorEscala(indGeoNorm(v, max)) : "#f3f0e6",
          weight: IND_GEO.ufFocus === sigla ? 2.4 : 1,
          color: IND_GEO.ufFocus === sigla ? "#0d1f2a" : "#c8bfaa",
          fillOpacity: focused ? (v ? 0.88 : 0.35) : 0.12,
          opacity: focused ? 1 : 0.35,
        };
      },
      onEachFeature(feat, layer) {
        const sigla = feat.properties.sigla;
        const nome = feat.properties.nome;
        const row = byUf[sigla];
        const tip = row
          ? indGeoTooltipFilial(
              `<strong>${escHtml(sigla)} · ${escHtml(nome)}</strong>`,
              row
            )
          : `<strong>${escHtml(sigla)} · ${escHtml(nome)}</strong><br>Hom. <b>0</b> · sem sede`;
        layer.bindTooltip(tip, indMapTipOpts());
        layer.on({
          mouseover(e) {
            e.target.setStyle({ weight: 2.2, color: "#0d1f2a" });
            e.target.bringToFront();
          },
          mouseout(e) {
            IND_GEO.geoLayer.resetStyle(e.target);
          },
          click() {
            indGeoFocarUf(sigla);
          },
        });
      },
    }).addTo(IND_GEO.map);
    indGeoRenderLegend(max);
    indGeoFitBounds();
  }

  function indGeoPaintCalor() {
    const munis = (IND_GEO.data?.por_municipio || []).filter((m) => {
      if (IND_GEO.ufFocus && m.uf !== IND_GEO.ufFocus) return false;
      return true;
    });
    const max = Math.max(...munis.map(indGeoValorDe), 1);
    const heatPts = [];
    const bubbles = [];
    munis.forEach((m) => {
      const c = m.ibge ? IND_GEO.centroids[String(m.ibge)] : null;
      if (!c) return;
      const v = indGeoValorDe(m);
      if (!v) return;
      const intensity = Math.max(0.15, indGeoNorm(v, max));
      heatPts.push([c[0], c[1], intensity]);
      bubbles.push({ m, c, v, intensity });
    });

    // Fundo UF primeiro e NÃO interativo — senão cobre as bolhas e a dica some.
    const byUf = indGeoByUfMap();
    IND_GEO.geoLayer = L.geoJSON(IND_GEO.geojson, {
      interactive: false,
      style(feat) {
        const sigla = feat.properties.sigla;
        const focused = !IND_GEO.ufFocus || IND_GEO.ufFocus === sigla;
        const has = !!byUf[sigla];
        return {
          fillColor: "#f3f0e6",
          weight: IND_GEO.ufFocus === sigla ? 2 : 0.8,
          color: IND_GEO.ufFocus === sigla ? "#0d1f2a" : "#d5cdb8",
          fillOpacity: focused ? (has ? 0.25 : 0.12) : 0.05,
          opacity: focused ? 1 : 0.25,
        };
      },
    }).addTo(IND_GEO.map);

    if (typeof L.heatLayer === "function" && heatPts.length) {
      IND_GEO.heatLayer = L.heatLayer(heatPts, {
        radius: 28,
        blur: 22,
        maxZoom: 8,
        minOpacity: 0.35,
        gradient: {
          0.15: "#f2f5e8",
          0.35: "#d4e8b5",
          0.55: "#b4d574",
          0.75: "#91c649",
          0.9: "#6e9e28",
          1.0: "#3d5f14",
        },
      }).addTo(IND_GEO.map);
      // Canvas do heat não deve roubar o mouse das bolhas.
      const heatEl = IND_GEO.heatLayer._canvas || IND_GEO.heatLayer.getContainer?.();
      if (heatEl) heatEl.style.pointerEvents = "none";
    }

    IND_GEO.bubbleLayer = L.layerGroup().addTo(IND_GEO.map);
    bubbles.forEach(({ m, c, intensity }) => {
      const rad = Math.max(8, 5 + intensity * 16);
      const circle = L.circleMarker(c, {
        radius: rad,
        color: "#6e9e28",
        weight: 1.2,
        fillColor: indGeoCorEscala(intensity),
        fillOpacity: 0.65,
        opacity: 0.95,
        bubblingMouseEvents: false,
      });
      circle.bindTooltip(
        indGeoTooltipFilial(
          `<strong>${escHtml(m.municipio)}/${escHtml(m.uf)}</strong>`,
          m
        ),
        indMapTipOpts()
      );
      circle.on("click", () => {
        if (m.uf) indGeoFocarUf(m.uf);
      });
      IND_GEO.bubbleLayer.addLayer(circle);
    });
    IND_GEO.bubbleLayer.bringToFront();
    indGeoRenderLegend(max);
    indGeoFitBounds();
  }

  function indGeoRenderRanking() {
    const el = $("ind-geo-ranking");
    if (!el) return;
    const rows = (IND_GEO.data?.por_uf || []).slice(0, 8);
    if (!rows.length) {
      el.innerHTML = `<p class="muted" style="margin:0;font-size:0.78rem">Sem vencedores com UF no período — enriqueça CNPJs ou amplie o recorte.</p>`;
      return;
    }
    el.innerHTML = rows
      .map((r) => {
        const shown = indGeoFmtMetrica(indGeoValorDe(r));
        const tip =
          indMetrica === "valor"
            ? `Hom. ${fmtMoedaBr(r.valor || 0)}`
            : `Hom. ${indGeoFmtNum(r.contratacoes || 0)}`;
        return `<button type="button" class="ind-geo-rank-item" data-uf="${escHtml(r.uf)}" title="${escHtml(tip)}">
          <strong>${escHtml(r.uf)}</strong>
          <span>${escHtml(shown)}</span>
        </button>`;
      })
      .join("");
    el.querySelectorAll("[data-uf]").forEach((btn) => {
      btn.addEventListener("click", () => indGeoFocarUf(btn.dataset.uf));
    });
  }

  function indGeoRedraw() {
    if (!IND_GEO.map || !IND_GEO.data || !IND_GEO.geojson) return;
    indGeoClearLayers();
    if (IND_GEO.mode === "calor") indGeoPaintCalor();
    else indGeoPaintEstados();
    const foot = $("ind-geo-footer");
    if (foot) {
      const resumo = IND_GEO.data.resumo || {};
      const modo = IND_GEO.mode === "calor" ? "Calor" : "UF";
      const foco = IND_GEO.ufFocus ? ` · ${IND_GEO.ufFocus}` : "";
      const sem = resumo.sem_localidade
        ? ` · ${resumo.sem_localidade} sem UF`
        : "";
      foot.textContent =
        `Hom. ${indGeoFmtNum(resumo.contratacoes)} · ${fmtMoedaCompact(resumo.valor)}` +
        ` · ${modo}${foco} · ${indGeoFmtNum(resumo.ufs)} UF${sem}`;
      const porteTxt = indPorteFiltro ? ` · porte ${indPorteFiltro}` : "";
      foot.title =
        `Mapa = contratações homologadas com sede do vencedor na UF/município` +
        ` (${indGeoFmtNum(resumo.contratacoes)} contr. · ${fmtMoedaBr(resumo.valor)}${porteTxt}).` +
        ` KPI Empresas no topo = CNPJ distintos (local × fora).`;
    }
    const geoHint = $("ind-geo-hint");
    if (geoHint) {
      geoHint.textContent = indPorteFiltro
        ? `Mapa = homologadas porte ${indPorteFiltro} por sede · KPI Empresas = CNPJ distintos (período do Início)`
        : "Mapa = contratações homologadas por sede · KPI Empresas = CNPJ distintos";
    }
    indGeoRenderRanking();
  }

  async function ensureIndGeoLoaded(force = false) {
    if (!indLenteUnidade) return;
    if (indAnalise !== "geo" && !force) return;
    const periodoQs = indPorteParams();
    if (
      indPeriodo === "intervalo" &&
      (!periodoQs.get("data_inicio") || !periodoQs.get("data_fim"))
    ) {
      return;
    }
    const key = `${periodoQs.toString()}|${indMetrica}`;
    if (!force && IND_GEO.data && IND_GEO.periodoKey === key && IND_GEO.map) {
      indGeoRedraw();
      setTimeout(() => IND_GEO.map?.invalidateSize(), 80);
      return;
    }
    if (IND_GEO.loading) return;
    IND_GEO.loading = true;
    const foot = $("ind-geo-footer");
    if (foot) foot.textContent = "Carregando distribuição…";
    try {
      await ensureLeaflet();
      await indGeoEnsureAssets();
      await indGeoInitMap();
      const qs = new URLSearchParams(periodoQs);
      qs.set("metrica", indMetrica);
      const { res, body } = await api(
        `/api/consultas/distribuicao-geografica?${qs}`
      );
      if (!res.ok) {
        if (foot) {
          foot.textContent =
            typeof body?.detail === "string"
              ? body.detail
              : "Falha ao carregar distribuição geográfica.";
        }
        return;
      }
      IND_GEO.data = body;
      IND_GEO.periodoKey = key;
      indGeoRedraw();
      setTimeout(() => IND_GEO.map?.invalidateSize(), 80);
    } catch (err) {
      if (foot) {
        foot.textContent =
          err?.message || "Não foi possível montar o mapa.";
      }
    } finally {
      IND_GEO.loading = false;
    }
  }

  /* ========== Rede geográfica (Início · matriz) ========== */

  function indRedeMetricaDe(row) {
    if (indMetrica === "valor") return Number(row?.valor) || 0;
    return Number(row?.total) || 0;
  }

  function indRedeFmtMetrica(v) {
    return indMetrica === "valor" ? fmtMoedaCompact(v) : indGeoFmtNum(v);
  }

  function indRedeFmtMetricaFull(v) {
    return indMetrica === "valor" ? fmtMoedaBr(v) : indGeoFmtNum(v);
  }

  function indRedeUfDe(row) {
    return String(row?.uf || "")
      .trim()
      .toUpperCase() || null;
  }

  function indRedeAggPorUf(filiais) {
    const map = {};
    (filiais || []).forEach((f) => {
      const uf = indRedeUfDe(f);
      if (!uf) return;
      if (!map[uf]) {
        map[uf] = {
          uf,
          total: 0,
          homologadas: 0,
          valor: 0,
          valor_homologado: 0,
          filiais: 0,
          metrica: 0,
        };
      }
      map[uf].total += Number(f.total) || 0;
      map[uf].homologadas += Number(f.homologadas) || 0;
      map[uf].valor += Number(f.valor) || 0;
      map[uf].valor_homologado += Number(f.valor_homologado) || 0;
      map[uf].filiais += 1;
      map[uf].metrica += indRedeMetricaDe(f);
    });
    return map;
  }

  function indRedeClearLayers() {
    if (!IND_REDE.map) return;
    if (IND_REDE.geoLayer) {
      IND_REDE.map.removeLayer(IND_REDE.geoLayer);
      IND_REDE.geoLayer = null;
    }
    if (IND_REDE.bubbleLayer) {
      IND_REDE.map.removeLayer(IND_REDE.bubbleLayer);
      IND_REDE.bubbleLayer = null;
    }
    IND_REDE.markersById = {};
  }

  function indRedeFitBounds() {
    if (!IND_REDE.map) return;
    if (IND_REDE.ufFocus && IND_REDE.geoLayer) {
      const layers = [];
      IND_REDE.geoLayer.eachLayer((ly) => {
        if (ly.feature?.properties?.sigla === IND_REDE.ufFocus) layers.push(ly);
      });
      if (layers.length) {
        IND_REDE.map.fitBounds(layers[0].getBounds(), {
          padding: [28, 28],
          maxZoom: 7,
        });
        return;
      }
    }
    if (IND_REDE.bubbleLayer && IND_REDE.bubbleLayer.getLayers().length) {
      try {
        IND_REDE.map.fitBounds(IND_REDE.bubbleLayer.getBounds(), {
          padding: [36, 36],
          maxZoom: 7,
        });
        return;
      } catch {
        /* bounds vazios */
      }
    }
    if (IND_REDE.geoLayer) {
      try {
        IND_REDE.map.fitBounds(IND_REDE.geoLayer.getBounds(), { padding: [16, 16] });
        return;
      } catch {
        /* ignore */
      }
    }
    IND_REDE.map.setView([-14.2, -52.5], 4);
  }

  function indRedeFocarUf(sigla) {
    IND_REDE.ufFocus = sigla || null;
    if (!sigla) IND_REDE.filialFocus = null;
    const btn = $("btn-ind-rede-brasil");
    if (btn) btn.hidden = !IND_REDE.ufFocus;
    indRedeRedraw();
  }

  function indRedeLatLng(row) {
    const ibge = row?.ibge != null ? String(row.ibge) : "";
    const cents = IND_GEO.centroids || {};
    if (ibge && cents[ibge]) {
      const [lat, lng] = cents[ibge];
      return [lat, lng];
    }
    const uf = indRedeUfDe(row);
    const ufC = IND_REDE.ufCentroids || {};
    if (uf && ufC[uf]) {
      const [lat, lng] = ufC[uf];
      // Offset leve para não empilhar filiais sem IBGE no mesmo ponto.
      const h = (Number(row.filial_id) || 0) % 7;
      return [lat + (h - 3) * 0.18, lng + ((h % 3) - 1) * 0.22];
    }
    return null;
  }

  function indRedeRenderLegend(max) {
    const el = $("ind-rede-legend");
    if (!el) return;
    const label =
      indMetrica === "valor" ? "Valor estimado (UF)" : "Contratações totais (UF)";
    const stops = IND_GEO_PALETTE.map(
      (c) => `<span class="ind-geo-legend-swatch" style="background:${c}"></span>`
    ).join("");
    el.innerHTML = `<div class="ind-geo-legend-inner">
      <span class="ind-geo-legend-label">${escHtml(label)}</span>
      <div class="ind-geo-legend-ramp">${stops}</div>
      <div class="ind-geo-legend-ends">
        <span>0</span>
        <span>Máx. ${escHtml(indRedeFmtMetrica(max))}</span>
      </div>
    </div>`;
  }

  function indRedeRenderRanking() {
    const el = $("ind-rede-ranking");
    const titulo = $("ind-rede-rank-titulo");
    if (!el) return;
    let rows = IND_REDE.filiais.slice();
    if (IND_REDE.ufFocus) {
      rows = rows.filter((r) => indRedeUfDe(r) === IND_REDE.ufFocus);
    }
    rows.sort(
      (a, b) =>
        indRedeMetricaDe(b) - indRedeMetricaDe(a) ||
        String(a.filial_nome || "").localeCompare(String(b.filial_nome || ""), "pt-BR")
    );
    if (titulo) {
      titulo.textContent = IND_REDE.ufFocus
        ? `Filiais · ${IND_REDE.ufFocus}`
        : "Filiais";
    }
    if (!rows.length) {
      el.innerHTML = `<p class="muted" style="margin:0;font-size:0.8rem">Nenhuma filial${
        IND_REDE.ufFocus ? ` em ${escHtml(IND_REDE.ufFocus)}` : " no escopo"
      }.</p>`;
      return;
    }
    el.innerHTML = rows
      .map((r) => {
        const met = indRedeMetricaDe(r);
        const uf = indRedeUfDe(r) || "—";
        const sedeTxt = r.municipio_sede
          ? `${r.municipio_sede}/${uf}`
          : uf;
        const active =
          IND_REDE.filialFocus === r.filial_id ? " is-active" : "";
        const metaDual =
          indMetrica === "valor"
            ? `${sedeTxt} · Est. ${fmtMoedaCompact(r.valor || 0)} · Hom. ${fmtMoedaCompact(r.valor_homologado || 0)}`
            : `${sedeTxt} · Contr. ${indGeoFmtNum(r.total || 0)} · Hom. ${indGeoFmtNum(r.homologadas || 0)}`;
        const metricTitle =
          indMetrica === "valor"
            ? `Estimado ${fmtMoedaBr(r.valor || 0)} · Homologado ${fmtMoedaBr(r.valor_homologado || 0)}`
            : `Contr. ${indGeoFmtNum(r.total || 0)} · Hom. ${indGeoFmtNum(r.homologadas || 0)}`;
        return `<div class="ind-rede-rank-item${active}" data-filial-id="${r.filial_id}" data-uf="${escHtml(uf)}">
          <div class="ind-rede-rank-main">
            <span class="ind-rede-rank-name" title="${escHtml(r.filial_nome || "")}">${escHtml(r.filial_nome || "—")}</span>
            <span class="ind-rede-rank-meta" title="${escHtml(metaDual)}">${escHtml(metaDual)}</span>
          </div>
          <div class="ind-rede-rank-side">
            <span class="ind-rede-rank-metric" title="${escHtml(metricTitle)}">${escHtml(indRedeFmtMetrica(met))}</span>
            <div class="ind-rede-rank-actions">
              <button type="button" class="btn btn-secondary btn-sm" data-abrir-filial="${r.filial_id}">Abrir visão</button>
            </div>
          </div>
        </div>`;
      })
      .join("");
    el.querySelectorAll(".ind-rede-rank-item").forEach((item) => {
      item.addEventListener("click", (ev) => {
        if (ev.target.closest("[data-abrir-filial]")) return;
        const id = Number(item.dataset.filialId);
        const uf = item.dataset.uf && item.dataset.uf !== "—" ? item.dataset.uf : null;
        IND_REDE.filialFocus = id;
        if (uf && IND_REDE.ufFocus !== uf) {
          IND_REDE.ufFocus = uf;
          const btn = $("btn-ind-rede-brasil");
          if (btn) btn.hidden = false;
        }
        indRedeRedraw({ skipFit: true });
        const mk = IND_REDE.markersById[id];
        if (mk && IND_REDE.map) {
          IND_REDE.map.panTo(mk.getLatLng());
          mk.openPopup();
        }
      });
    });
    el.querySelectorAll("[data-abrir-filial]").forEach((btn) => {
      btn.addEventListener("click", (ev) => {
        ev.stopPropagation();
        const id = Number(btn.dataset.abrirFilial);
        if (Number.isFinite(id)) aplicarFiltroVisaoPorId(id);
      });
    });
  }

  function indRedePaint() {
    if (!IND_REDE.map || !IND_GEO.geojson) return;
    const porUf = indRedeAggPorUf(IND_REDE.filiais);
    const vals = Object.values(porUf).map((u) => u.metrica);
    const maxUf = Math.max(0, ...vals, 0);
    indRedeRenderLegend(maxUf);

    IND_REDE.geoLayer = L.geoJSON(IND_GEO.geojson, {
      style(feat) {
        const sigla = feat.properties?.sigla;
        const row = porUf[sigla];
        const focused = !IND_REDE.ufFocus || IND_REDE.ufFocus === sigla;
        const has = !!row;
        const t = maxUf > 0 && row ? indGeoNorm(row.metrica, maxUf) : 0;
        return {
          fillColor: has ? indGeoCorEscala(t) : "#efeadd",
          weight: IND_REDE.ufFocus === sigla ? 2.4 : 1,
          color: IND_REDE.ufFocus === sigla ? "#0d1f2a" : "#c8bfaa",
          fillOpacity: focused ? (has ? 0.78 : 0.35) : 0.12,
          opacity: focused ? 1 : 0.35,
        };
      },
      onEachFeature(feat, layer) {
        const sigla = feat.properties?.sigla;
        const row = porUf[sigla];
        const nome = feat.properties?.nome || sigla;
        const tip = row
          ? `<strong>${escHtml(nome)} (${escHtml(sigla)})</strong> · ${indGeoFmtNum(row.filiais)} fil.<br>${indMapLinhaContratacoes(row.total, row.homologadas)} · ${indMapLinhaValores(row.valor, row.valor_homologado)}`
          : `<strong>${escHtml(nome)} (${escHtml(sigla)})</strong><br>Sem filiais no escopo`;
        layer.bindTooltip(tip, indMapTipOpts());
        layer.on({
          mouseover(e) {
            if (!IND_REDE.ufFocus || IND_REDE.ufFocus === sigla) {
              e.target.setStyle({ weight: 2.2, color: "#0d1f2a" });
            }
          },
          mouseout(e) {
            IND_REDE.geoLayer?.resetStyle(e.target);
          },
          click() {
            if (row) indRedeFocarUf(sigla);
          },
        });
      },
    }).addTo(IND_REDE.map);

    const filiaisVis = IND_REDE.filiais.filter((f) => {
      const uf = indRedeUfDe(f);
      if (IND_REDE.ufFocus && uf !== IND_REDE.ufFocus) return false;
      return !!indRedeLatLng(f);
    });
    const maxF = Math.max(0, ...filiaisVis.map(indRedeMetricaDe), 0);
    IND_REDE.bubbleLayer = L.layerGroup().addTo(IND_REDE.map);
    filiaisVis.forEach((f) => {
      const ll = indRedeLatLng(f);
      if (!ll) return;
      const met = indRedeMetricaDe(f);
      const t = maxF > 0 ? Math.sqrt(indGeoNorm(met, maxF)) : 0;
      const radius = 8 + t * 18;
      const active = IND_REDE.filialFocus === f.filial_id;
      const icon = L.divIcon({
        className: "ind-rede-bubble-icon",
        html: `<div class="ind-rede-bubble${active ? " is-active" : ""}" style="width:${radius}px;height:${radius}px"></div>`,
        iconSize: [radius, radius],
        iconAnchor: [radius / 2, radius / 2],
      });
      const marker = L.marker(ll, { icon, riseOnHover: true });
      const sede = f.municipio_sede
        ? `${escHtml(f.municipio_sede)}/${escHtml(indRedeUfDe(f) || "—")}`
        : escHtml(indRedeUfDe(f) || "sem UF");
      marker.bindPopup(
        `<strong>${escHtml(f.filial_nome || "Filial")}</strong> · ${sede}<br>` +
          `${indMapLinhaContratacoes(f.total, f.homologadas)} · ${indMapLinhaValores(f.valor, f.valor_homologado)}<br>` +
          `<button type="button" class="btn btn-primary btn-sm" data-popup-abrir-filial="${f.filial_id}" style="margin-top:0.35rem">Abrir visão</button>`,
        { className: "ind-geo-tooltip", maxWidth: 320 }
      );
      marker.on("click", () => {
        IND_REDE.filialFocus = f.filial_id;
        indRedeRenderRanking();
        Object.entries(IND_REDE.markersById).forEach(([id, mk]) => {
          const bubble = mk.getElement()?.querySelector(".ind-rede-bubble");
          bubble?.classList.toggle("is-active", Number(id) === f.filial_id);
        });
      });
      marker.on("popupopen", () => {
        const btn = document.querySelector(
          `[data-popup-abrir-filial="${f.filial_id}"]`
        );
        btn?.addEventListener(
          "click",
          (ev) => {
            ev.preventDefault();
            aplicarFiltroVisaoPorId(f.filial_id);
          },
          { once: true }
        );
      });
      marker.addTo(IND_REDE.bubbleLayer);
      IND_REDE.markersById[f.filial_id] = marker;
    });
  }

  function indRedeRedraw(opts = {}) {
    if (!IND_REDE.map || !IND_GEO.geojson) return;
    indRedeClearLayers();
    indRedePaint();
    indRedeRenderRanking();
    const foot = $("ind-rede-footer");
    if (foot) {
      const comUf = IND_REDE.filiais.filter((f) => indRedeUfDe(f)).length;
      const ufs = new Set(
        IND_REDE.filiais.map(indRedeUfDe).filter(Boolean)
      ).size;
      const foco = IND_REDE.ufFocus ? ` · foco ${IND_REDE.ufFocus}` : "";
      const sem = IND_REDE.filiais.length - comUf;
      const semTxt = sem > 0 ? ` · ${sem} sem UF` : "";
      foot.textContent = `${indGeoFmtNum(IND_REDE.filiais.length)} filiais · ${indGeoFmtNum(ufs)} UF${foco}${semTxt} · bolha = filial · cor = total da UF`;
    }
    if (!opts.skipFit) indRedeFitBounds();
    setTimeout(() => IND_REDE.map?.invalidateSize(), 80);
  }

  async function indRedeEnsureUfCentroids() {
    if (IND_REDE.ufCentroids) return;
    IND_REDE.ufCentroids = await fetch("/static/geo/uf-centroids.json").then(
      (r) => r.json()
    );
  }

  async function indRedeInitMap() {
    const el = $("ind-rede-map");
    if (!el || IND_REDE.map || !window.L) return;
    IND_REDE.map = L.map(el, {
      zoomControl: true,
      attributionControl: false,
      minZoom: 3,
      maxZoom: 12,
      worldCopyJump: false,
    }).setView([-14.2, -52.5], 4);

    let cartoKey = "";
    try {
      const { res, body } = await api("/api/mapa/basemap");
      if (res.ok) cartoKey = (body?.carto_api_key || "").trim();
    } catch {
      /* basemap opcional */
    }
    const tileUrl = cartoKey
      ? `https://{s}.basemaps.cartocdn.com/light_nolabels/{z}/{x}/{y}{r}.png?key=${encodeURIComponent(cartoKey)}`
      : "https://{s}.basemaps.cartocdn.com/light_nolabels/{z}/{x}/{y}{r}.png";
    L.tileLayer(tileUrl, {
      subdomains: "abcd",
      maxZoom: 18,
      opacity: 0.55,
      attribution:
        '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> · &copy; <a href="https://carto.com/attributions">CARTO</a>',
    }).addTo(IND_REDE.map);
    // prefix = rótulo; créditos legais vêm só do tileLayer (evita OSM/CARTO duplicados)
    L.control
      .attribution({ position: "bottomright", prefix: "Rede de filiais" })
      .addTo(IND_REDE.map);
    setTimeout(() => IND_REDE.map?.invalidateSize(), 80);
  }

  async function ensureIndRedeLoaded(filiais) {
    const painel = $("ind-painel-rede");
    if (!painel || painel.hidden) return;
    IND_REDE.filiais = Array.isArray(filiais) ? filiais.slice() : [];
    if (IND_REDE.loading) return;
    IND_REDE.loading = true;
    const foot = $("ind-rede-footer");
    if (foot && !IND_REDE.map) foot.textContent = "Carregando mapa da rede…";
    try {
      await ensureLeaflet();
      await indGeoEnsureAssets();
      await indRedeEnsureUfCentroids();
      await indRedeInitMap();
      IND_REDE.ready = true;
      indRedeRedraw();
    } catch (err) {
      if (foot) {
        foot.textContent =
          err?.message || "Não foi possível montar o mapa da rede.";
      }
    } finally {
      IND_REDE.loading = false;
    }
  }

  function persistIndQuad() {
    sessionStorage.setItem(IND_QUAD_ANO_KEY, String(indQuadAno));
    sessionStorage.setItem(IND_QUAD_Q_KEY, String(indQuadQ));
  }

  function syncIndPeriodoUi() {
    document.querySelectorAll("#ind-periodo-toggle .ind-periodo-btn").forEach((btn) => {
      const on = btn.dataset.periodo === indPeriodo;
      btn.classList.toggle("active", on);
      btn.setAttribute("aria-selected", on ? "true" : "false");
    });
    syncCampoDataSelect("ind-campo-data", indCampoData);

    const rotulo = $("ind-periodo-rotulo");
    const formInt = $("form-ind-periodo-intervalo");
    const quadWrap = $("ind-periodo-quad-wrap");
    const isInt = indPeriodo === "intervalo";
    const isQuad = indPeriodo === "quadrimestre";

    if (rotulo) rotulo.hidden = isInt || isQuad;
    if (formInt) formInt.hidden = !isInt;
    if (quadWrap) quadWrap.hidden = !isQuad;

    if (isInt) {
      const ini = $("ind-data-inicio");
      const fim = $("ind-data-fim");
      if (ini && !ini.value) {
        ini.value = sessionStorage.getItem(IND_PERIODO_INI_KEY) || "";
      }
      if (fim && !fim.value) {
        fim.value = sessionStorage.getItem(IND_PERIODO_FIM_KEY) || "";
      }
    }

    if (isQuad) {
      const anoEl = $("ind-quad-ano");
      const range = $("ind-quad-range");
      const qRotulo = $("ind-quad-rotulo");
      if (anoEl) anoEl.textContent = String(indQuadAno);
      if (range) {
        range.value = String(indQuadQ);
        range.setAttribute("aria-valuenow", String(indQuadQ));
      }
      if (qRotulo) {
        qRotulo.textContent = `${indQuadAno} · ${IND_QUAD_LABELS[indQuadQ] || `Q${indQuadQ}`}`;
      }
    }
  }

  function indPeriodoParams() {
    const params = new URLSearchParams();
    params.set("periodo", indPeriodo);
    params.set("campo_data", indCampoData);
    if (indPeriodo === "intervalo") {
      const ini =
        $("ind-data-inicio")?.value ||
        sessionStorage.getItem(IND_PERIODO_INI_KEY) ||
        "";
      const fim =
        $("ind-data-fim")?.value ||
        sessionStorage.getItem(IND_PERIODO_FIM_KEY) ||
        "";
      if (ini) params.set("data_inicio", ini);
      if (fim) params.set("data_fim", fim);
    } else if (indPeriodo === "quadrimestre") {
      params.set("ano", String(indQuadAno));
      params.set("quadrimestre", String(indQuadQ));
    }
    return params;
  }

  function aplicarPeriodoRotulo(periodoAplicado) {
    const el = $("ind-periodo-rotulo");
    const qRotulo = $("ind-quad-rotulo");
    if (indPeriodo === "quadrimestre") {
      if (qRotulo) {
        qRotulo.textContent = periodoAplicado?.rotulo
          ? periodoAplicado.rotulo
          : `${indQuadAno} · ${IND_QUAD_LABELS[indQuadQ] || `Q${indQuadQ}`}`;
      }
      return;
    }
    if (indPeriodo === "intervalo") {
      // Slot ocupado pelos campos De/Até — sem texto instrucional.
      return;
    }
    if (!el) return;
    if (periodoAplicado?.rotulo) {
      el.textContent = `Período: ${periodoAplicado.rotulo}`;
      return;
    }
    const labels = {
      ano_atual: "Ano atual",
      ano_anterior: "Ano anterior",
      tudo: "Todo o histórico",
    };
    el.textContent = `Período: ${labels[indPeriodo] || indPeriodo}`;
  }

  /** Moeda completa (tooltip/KPI). */
  function fmtIndMetricaFull(n, metrica) {
    const v = Number(n) || 0;
    return metrica === "valor" ? fmtMoedaBr(v) : String(v);
  }

  /** Moeda compacta no gráfico — evita corte; completo fica no title. */
  function fmtMoedaCompact(n) {
    const v = Number(n);
    if (!Number.isFinite(v)) return "R$ 0";
    const abs = Math.abs(v);
    const sinal = v < 0 ? "-" : "";
    const num = (x, dig) =>
      x.toLocaleString("pt-BR", {
        minimumFractionDigits: dig,
        maximumFractionDigits: dig,
      });
    if (abs >= 1_000_000_000) return `${sinal}R$ ${num(abs / 1e9, 1)} bi`;
    if (abs >= 1_000_000) return `${sinal}R$ ${num(abs / 1e6, 1)} mi`;
    if (abs >= 10_000) return `${sinal}R$ ${num(abs / 1e3, abs >= 100_000 ? 0 : 1)} mil`;
    return fmtMoedaBr(v);
  }

  function fmtIndMetricaChart(n, metrica) {
    const v = Number(n) || 0;
    return metrica === "valor" ? fmtMoedaCompact(v) : String(v);
  }

  function indBarSeriesRow(seriesLabel, fillClass, pct, shown, full) {
    return `<div class="ind-bar-track-row">
      <span class="ind-bar-series-label">${escHtml(seriesLabel)}</span>
      <div class="ind-bar-track"><div class="ind-bar-fill ${fillClass}" style="width:${pct}%"></div></div>
      <span class="ind-bar-series-val" title="${escHtml(full)}">${escHtml(shown)}</span>
    </div>`;
  }

  /**
   * Barras Contratado × Homologado (ou série única para porte).
   * Valor por faixa (não concatenado) — evita ellipsis no modo Valor.
   * opts.limit: teto de itens (default 8; null = todos).
   * opts.secondaryKey: campo opcional (ex. nome_uasg) — nome muted + código.
   * opts.secondaryBefore: se true, descrição na frente do código (Por UASG).
   * Andamento por filial: só tabela (sem barras).
   */
  function renderIndBars(el, items, labelKey, opts = {}) {
    if (!el) return;
    const metrica = opts.metrica || indMetrica;
    const dual = opts.dual !== false;
    const limit = "limit" in opts ? opts.limit : 8;
    const secondaryKey = opts.secondaryKey || null;
    const secondaryBefore = !!opts.secondaryBefore;
    const rowClass = "ind-bar-row";

    if (!items?.length) {
      el.innerHTML = '<p class="ind-bars-empty">Sem dados para o escopo.</p>';
      return;
    }
    const list = limit == null ? items : items.slice(0, limit);
    let max = 1;
    for (const i of list) {
      if (dual) {
        if (metrica === "valor") {
          max = Math.max(
            max,
            Number(i.valor) || 0,
            Number(i.valor_homologado) || 0
          );
        } else {
          max = Math.max(
            max,
            Number(i.total) || 0,
            Number(i.homologadas) || 0
          );
        }
      } else {
        max = Math.max(
          max,
          metrica === "valor" ? Number(i.valor) || 0 : Number(i.total) || 0
        );
      }
    }

    function indBarLabelMarkup(label, secondary, title) {
      const primary = `<span class="ind-bar-label-primary">${escHtml(String(label))}</span>`;
      const desc = `<span class="ind-bar-label-desc muted">${escHtml(secondary)}</span>`;
      const sep = `<span class="ind-bar-label-sep muted" aria-hidden="true"> · </span>`;
      const inner = secondary
        ? secondaryBefore
          ? desc + sep + primary
          : primary + sep + desc
        : escHtml(String(label));
      const cls = secondary
        ? "ind-bar-label ind-bar-label--with-desc" +
          (secondaryBefore ? " ind-bar-label--desc-first" : "")
        : "ind-bar-label";
      return `<span class="${cls}" title="${escHtml(title)}">${inner}</span>`;
    }

    el.innerHTML = list
      .map((i) => {
        const label = i[labelKey] ?? i.nome ?? "—";
        const secondary = secondaryKey
          ? String(i[secondaryKey] || "").trim()
          : "";
        const titleBase = secondary
          ? secondaryBefore
            ? `${secondary} · ${label}`
            : `${label} · ${secondary}`
          : String(label);
        if (!dual) {
          const n = metrica === "valor" ? Number(i.valor) || 0 : Number(i.total) || 0;
          const pct = Math.round((n / max) * 100);
          const shown = fmtIndMetricaChart(n, metrica);
          const full = fmtIndMetricaFull(n, metrica);
          return `<div class="${rowClass}">
            ${indBarLabelMarkup(label, secondary, titleBase)}
            <div class="ind-bar-tracks">
              ${indBarSeriesRow("Homolog.", "ind-bar-fill--homologado", pct, shown, full)}
            </div>
          </div>`;
        }
        const c =
          metrica === "valor" ? Number(i.valor) || 0 : Number(i.total) || 0;
        const h =
          metrica === "valor"
            ? Number(i.valor_homologado) || 0
            : Number(i.homologadas) || 0;
        const pctC = Math.round((c / max) * 100);
        const pctH = Math.round((h / max) * 100);
        const shownC = fmtIndMetricaChart(c, metrica);
        const shownH = fmtIndMetricaChart(h, metrica);
        const fullC = fmtIndMetricaFull(c, metrica);
        const fullH = fmtIndMetricaFull(h, metrica);
        const title = `${titleBase} · Contratado ${fullC} · Homologado ${fullH}`;
        return `<div class="${rowClass}">
          ${indBarLabelMarkup(label, secondary, title)}
          <div class="ind-bar-tracks">
            ${indBarSeriesRow("Contrat.", "ind-bar-fill--contratado", pctC, shownC, fullC)}
            ${indBarSeriesRow("Homolog.", "ind-bar-fill--homologado", pctH, shownH, fullH)}
          </div>
        </div>`;
      })
      .join("");
  }

  function renderIndComparativosCharts(c) {
    if (!c) return;
    const metrica = indMetrica;
    renderIndBars($("ind-bars-uasg"), c.por_uasg, "codigo_uasg", {
      metrica,
      dual: true,
      secondaryKey: "nome_uasg",
      secondaryBefore: true,
    });
    renderIndBars($("ind-bars-mod"), c.por_modalidade, "modalidade", {
      metrica,
      dual: true,
    });
    renderIndBars($("ind-bars-sit"), c.por_situacao, "situacao", {
      metrica,
      dual: true,
    });
    renderIndBars($("ind-bars-porte"), c.por_porte, "porte", {
      metrica,
      dual: false,
    });
  }

  const IND_EVO_CORES = {
    ME: "ind-evo-seg--me",
    EPP: "ind-evo-seg--epp",
    Demais: "ind-evo-seg--demais",
    "Não informado": "ind-evo-seg--ni",
  };

  function indEvoValorDe(cell) {
    if (!cell) return 0;
    return indMetrica === "valor"
      ? Number(cell.valor) || 0
      : Number(cell.total) || 0;
  }

  function renderIndEvolucaoLegend(portes) {
    const el = $("ind-evo-legend");
    if (!el) return;
    const list = portes?.length ? portes : ["ME", "EPP", "Demais", "Não informado"];
    el.innerHTML = list
      .map((p) => {
        const cls = IND_EVO_CORES[p] || "ind-evo-seg--outro";
        return `<span class="ind-evo-legend-item"><i class="ind-evo-swatch ${cls}" aria-hidden="true"></i>${escHtml(p)}</span>`;
      })
      .join("");
  }

  function renderIndEvolucaoPorte(data) {
    const chart = $("ind-evo-chart");
    const foot = $("ind-evo-footer");
    const hint = $("ind-evo-hint");
    if (!chart) return;
    indEvoCache = data || null;
    if (!data) {
      chart.innerHTML = '<p class="ind-bars-empty">Sem dados para o escopo.</p>';
      if (foot) foot.textContent = "";
      syncIndEvoGranToggle(indEvoGran || "mes");
      return;
    }
    const portes = data.portes || [];
    const granAtiva = IND_EVO_GRAN_OK.has(data.granularidade)
      ? data.granularidade
      : indEvoGran || "mes";
    syncIndEvoGranToggle(granAtiva);
    renderIndEvolucaoLegend(portes);
    if (hint) {
      const gran = IND_EVO_GRAN_LABEL[granAtiva] || granAtiva;
      const filtro = data.porte_filtro
        ? ` · filtro ${data.porte_filtro}`
        : "";
      const lenteTxt = indLenteUnidade
        ? "visão filial"
        : "visão rede (matriz)";
      const eixoTxt =
        data.interpretacao?.campo_data_rotulo ||
        CAMPO_DATA_LABELS[indCampoData] ||
        "data PNCP";
      hint.textContent =
        `Homologadas por porte · colunas = ${gran} (${eixoTxt})${filtro} · ${lenteTxt} · ` +
        (indMetrica === "valor"
          ? "métrica valor homologado"
          : "métrica quantidade de contratações");
    }
    const pontos = data.pontos || [];
    let max = 1;
    for (const pt of pontos) {
      let soma = 0;
      for (const p of portes) soma += indEvoValorDe(pt.series?.[p]);
      if (soma > max) max = soma;
    }
    if (!pontos.length) {
      chart.innerHTML = '<p class="ind-bars-empty">Sem homologadas no período.</p>';
      if (foot) foot.textContent = "";
      return;
    }
    const fewCols = pontos.length <= 8 ? "few" : "many";
    // Colunas empilhadas em pé (matriz e filial) — leitura mais leve que barras deitadas.
    chart.innerHTML = `<div class="ind-evo-plot" data-cols="${fewCols}" role="list">${pontos
      .map((pt) => {
        const segs = [];
        let soma = 0;
        for (const p of portes) {
          const n = indEvoValorDe(pt.series?.[p]);
          if (n <= 0) continue;
          soma += n;
          const pct = Math.max(0.8, Math.round((n / max) * 1000) / 10);
          const cls = IND_EVO_CORES[p] || "ind-evo-seg--outro";
          const full = fmtIndMetricaFull(n, indMetrica);
          segs.push(
            `<div class="ind-evo-seg ${cls}" style="height:${pct}%" title="${escHtml(p)}: ${escHtml(full)}"></div>`
          );
        }
        const shown = fmtIndMetricaChart(soma, indMetrica);
        const full = fmtIndMetricaFull(soma, indMetrica);
        const rotulo = pt.rotulo || pt.chave || "—";
        return `<div class="ind-evo-col" role="listitem" title="${escHtml(rotulo)}: ${escHtml(full)}">
          <span class="ind-evo-col-total" title="${escHtml(full)}">${escHtml(shown)}</span>
          <div class="ind-evo-col-bar" aria-hidden="true">
            <div class="ind-evo-col-track">${segs.join("") || '<span class="ind-evo-empty"></span>'}</div>
          </div>
          <span class="ind-evo-col-label">${escHtml(rotulo)}</span>
        </div>`;
      })
      .join("")}</div>`;
    if (foot) {
      const totais = data.totais || {};
      const parts = portes.map((p) => {
        const t = totais[p] || {};
        const n = indEvoValorDe(t);
        return `${p} ${fmtIndMetricaChart(n, indMetrica)}`;
      });
      foot.textContent = parts.length
        ? `Totais no período · ${parts.join(" · ")}`
        : "";
    }
  }

  async function ensureIndEvolucaoLoaded(force = false) {
    if (indAnalise !== "evolucao" && !force) return;
    const qs = indEvoParams();
    if (
      indPeriodo === "intervalo" &&
      (!qs.get("data_inicio") || !qs.get("data_fim"))
    ) {
      return;
    }
    const key = qs.toString();
    if (!force && indEvoCache && indEvoCache._cacheKey === key) {
      renderIndEvolucaoPorte(indEvoCache);
      return;
    }
    const chart = $("ind-evo-chart");
    if (chart) chart.innerHTML = '<p class="muted">Carregando evolução…</p>';
    try {
      const { res, body } = await api(`/api/consultas/evolucao-porte?${qs}`);
      if (!res.ok) {
        if (chart) {
          chart.innerHTML = `<p class="ind-bars-empty">${escHtml(
            typeof body?.detail === "string"
              ? body.detail
              : "Falha ao carregar evolução por porte."
          )}</p>`;
        }
        return;
      }
      body._cacheKey = key;
      renderIndEvolucaoPorte(body);
    } catch (err) {
      if (chart) {
        chart.innerHTML = `<p class="ind-bars-empty">${escHtml(
          err?.message || "Não foi possível montar a evolução."
        )}</p>`;
      }
    }
  }

  function aplicarLenteIndicadores(lente, modo) {
    const isRede = lente === "rede" || modo === "consolidado";
    const isUnidade = lente === "unidade" || modo === "filial";
    const showRede = isRede || lente === "plataforma";
    const painelRede = $("ind-painel-rede");
    const kpiFiliais = $("ind-kpi-filiais");
    const kpiCobertura = $("ind-kpi-cobertura-acompanhamento");
    const kpiQuest = $("ind-kpi-questionamento");
    const kpiUasgs = $("ind-kpi-uasgs");
    const kpiAcomp = $("ind-kpi-acompanhamentos");
    const kpiVencMun = $("ind-kpi-vencedores-municipio");
    const blocoUasg = $("ind-bloco-uasg");

    indLenteUnidade = !!isUnidade;
    // Título/badge/Atualizar removidos (padrão denso Compras.gov). Lente = filtro de visão.
    if ($("ind-comp-titulo")) {
      $("ind-comp-titulo").textContent = isUnidade
        ? "Análise da filial"
        : "Análise da rede";
    }
    if ($("ind-comp-desc")) {
      $("ind-comp-desc").textContent = isUnidade
        ? "Comparativos, mapa dos vencedores e evolução por porte — período, porte e métrica do Início."
        : isRede
          ? "Comparativos e evolução por porte — mapa amplo na Rede geográfica acima; porte = homologadas (predominante)."
          : "Agregações nativas no escopo — Compras.gov / PNCP.";
    }
    if (painelRede) painelRede.hidden = !showRede;
    // Filiais só na lente rede; Municípios permanece (mesmo card dual).
    if (kpiFiliais) kpiFiliais.hidden = !showRede;
    const kpiEscopo = $("ind-kpi-escopo");
    if (kpiEscopo) {
      const escopoTitulo = $("ind-escopo-titulo");
      const escopoHint = $("ind-escopo-hint");
      const escopoGroup = $("ind-escopo-group");
      kpiEscopo.classList.toggle("ind-kpi--dual", !!showRede);
      if (showRede) {
        if (escopoTitulo) escopoTitulo.textContent = "Escopo";
        if (escopoHint) escopoHint.textContent = "Filiais · municípios";
        if (escopoGroup) {
          escopoGroup.setAttribute(
            "aria-label",
            "Filiais no escopo e municípios monitorados",
          );
        }
        kpiEscopo.title =
          "Filiais cobertas pelo login e municípios IBGE associados ao monitoramento no escopo.";
      } else {
        if (escopoTitulo) escopoTitulo.textContent = "Municípios";
        if (escopoHint) escopoHint.textContent = "Localidades monitoradas (IBGE)";
        if (escopoGroup) {
          escopoGroup.setAttribute(
            "aria-label",
            "Municípios IBGE associados ao monitoramento no escopo",
          );
        }
        kpiEscopo.title =
          "Municípios IBGE associados ao monitoramento no escopo.";
      }
    }
    // Cobertura (com × sem responsável): rede e filial — sinal operacional primário.
    if (kpiCobertura) {
      kpiCobertura.hidden = !(showRede || isUnidade);
      // Atalho para Compras.gov só na visão filial.
      kpiCobertura.classList.toggle("ind-kpi--acao", !!isUnidade);
      if (isUnidade) {
        kpiCobertura.setAttribute("role", "button");
        kpiCobertura.tabIndex = 0;
        kpiCobertura.setAttribute(
          "aria-label",
          "Responsável — ver com responsável em Compras.gov",
        );
        kpiCobertura.title =
          "Contratações com ≥1 responsável nesta filial (preferência operacional — não ACL). Clique para abrir em Compras.gov.";
      } else {
        kpiCobertura.removeAttribute("role");
        kpiCobertura.removeAttribute("tabindex");
        kpiCobertura.removeAttribute("aria-label");
        kpiCobertura.title =
          "Contratações com ≥1 responsável na filial (preferência operacional — não ACL) e sem responsável.";
      }
    }
    // Questionamento (enviados × respondidos): mesma lente do responsável.
    if (kpiQuest) {
      kpiQuest.hidden = !(showRede || isUnidade);
      kpiQuest.classList.toggle("ind-kpi--acao", !!isUnidade);
      if (isUnidade) {
        kpiQuest.setAttribute("role", "button");
        kpiQuest.tabIndex = 0;
        kpiQuest.setAttribute(
          "aria-label",
          "Questionamento — ver enviados em Compras.gov",
        );
        kpiQuest.title =
          "Contratações com questionamento ao órgão (enviado × respondido). Clique para abrir enviados em Compras.gov.";
      } else {
        kpiQuest.removeAttribute("role");
        kpiQuest.removeAttribute("tabindex");
        kpiQuest.removeAttribute("aria-label");
        kpiQuest.title =
          "Contratações com questionamento ao órgão competente (enviados × respondidos) — distinct na rede.";
      }
    }
    // Matriz/rede: UASG é detalhe da filial — não poluir KPI nem comparativos.
    if (kpiUasgs) kpiUasgs.hidden = !!isRede;
    // Contagem pessoal fica na API; UI prioriza cobertura (filtros em Compras/Propostas).
    if (kpiAcomp) kpiAcomp.hidden = true;
    // Empresas (CNPJ) local × fora: filial e matriz — mesmo funil do Consolidado.
    if (kpiVencMun) {
      const showVencMun = !!(isUnidade || showRede);
      kpiVencMun.hidden = !showVencMun;
      const hint = $("ind-vencedores-municipio-hint");
      const group = $("ind-vencedores-municipio-group");
      const titulo = $("ind-vencedores-municipio-titulo");
      if (titulo) titulo.textContent = "Empresas";
      if (isUnidade) {
        if (hint) hint.textContent = "CNPJ · local × fora";
        if (group) {
          group.setAttribute(
            "aria-label",
            "Empresas vencedoras com sede no município da filial e fora",
          );
        }
        kpiVencMun.title =
          "Funil: Homologadas → Empresas (CNPJ nos 07.3) → Local/Fora (sede no município da filial). 1 contratação pode ter N empresas. Fonte: 07.3 × CNPJ × IBGE.";
      } else {
        if (hint) hint.textContent = "CNPJ · OSB × fora";
        if (group) {
          group.setAttribute(
            "aria-label",
            "Empresas vencedoras com sede nos municípios da OSB e fora",
          );
        }
        kpiVencMun.title =
          "Funil: Homologadas → Empresas (CNPJ nos 07.3) → Local/Fora (sede nos municípios da rede OSB). 1 contratação pode ter N empresas. Visão consolidada da rede.";
      }
    }
    if (blocoUasg) blocoUasg.hidden = !!isRede;
    if (!isUnidade && indAnalise === "geo") {
      indAnalise = "comparativos";
      sessionStorage.setItem(IND_ANALISE_KEY, indAnalise);
    }
    syncIndPorteFiltroUi();
    syncIndAnaliseToggle();
    // Matriz: mapa amplo = Rede geográfica (card acima). Filial: aba Mapa.
    if ($("ind-rede-desc")) {
      $("ind-rede-desc").textContent = indPorteFiltro
        ? `Totais por filial no mapa — período do Início · porte ${indPorteFiltro} (homologadas).`
        : "Totais por filial no mapa — mesmo período e métrica do Início.";
    }
  }

  /** KPI Responsável (filial) → Compras.gov com cobertura «Com responsável». */
  function abrirComprasComResponsavel() {
    if (!isVisaoFilial()) return;
    const sel = $("compras-filtro-acompanhamento");
    if (sel) sel.value = "com";
    if (location.hash !== "#compras") location.hash = "compras";
    navigate("compras");
  }

  /** KPI Questionamento (filial) → Compras.gov «Enviado (aguardando)». */
  function abrirComprasQuestionamentoEnviado() {
    if (!isVisaoFilial()) return;
    const sel = $("compras-filtro-questionamento");
    if (sel) sel.value = "enviado";
    if (location.hash !== "#compras") location.hash = "compras";
    navigate("compras");
  }

  $("ind-kpi-cobertura-acompanhamento")?.addEventListener("click", (ev) => {
    if (!indLenteUnidade) return;
    ev.preventDefault();
    abrirComprasComResponsavel();
  });
  $("ind-kpi-cobertura-acompanhamento")?.addEventListener("keydown", (ev) => {
    if (!indLenteUnidade) return;
    if (ev.key !== "Enter" && ev.key !== " ") return;
    ev.preventDefault();
    abrirComprasComResponsavel();
  });
  $("ind-kpi-questionamento")?.addEventListener("click", (ev) => {
    if (!indLenteUnidade) return;
    ev.preventDefault();
    abrirComprasQuestionamentoEnviado();
  });
  $("ind-kpi-questionamento")?.addEventListener("keydown", (ev) => {
    if (!indLenteUnidade) return;
    if (ev.key !== "Enter" && ev.key !== " ") return;
    ev.preventDefault();
    abrirComprasQuestionamentoEnviado();
  });

  /** Taxa discreta sob KPI dual (homologado / universo). Oculta se base = 0. */
  function setIndKpiTaxa(elId, numerador, denominador, rotulo) {
    const el = $(elId);
    if (!el) return;
    const den = Number(denominador) || 0;
    if (den <= 0) {
      el.hidden = true;
      el.textContent = "";
      el.removeAttribute("title");
      return;
    }
    const num = Number(numerador) || 0;
    const pct = Math.round((num / den) * 1000) / 10; // 1 casa
    const shown = Number.isInteger(pct)
      ? String(pct)
      : pct.toFixed(1).replace(".", ",");
    el.textContent = `${shown}% ${rotulo}`;
    el.title = `${shown}% do universo — ${rotulo}`;
    el.hidden = false;
  }

  /** KPI dual: Empresas (CNPJ) local × fora — funil Homologadas → Empresas → sede. */
  function renderIndVencedoresMunicipio(vm) {
    const elNo = $("ind-vencedores-no-municipio");
    const elFora = $("ind-vencedores-fora");
    const hint = $("ind-vencedores-municipio-hint");
    if (!elNo || !elFora) return;

    const fmtQtd = (n) => Number(n || 0).toLocaleString("pt-BR");
    const data = vm && typeof vm === "object" ? vm : null;
    const temRef = !!(data && data.tem_referencia);
    const nNo = temRef ? Number(data.no_municipio) || 0 : 0;
    const nFora = temRef ? Number(data.fora) || 0 : 0;
    const nSem = data ? Number(data.sem_ibge) || 0 : 0;
    const nTotal = data ? Number(data.total) || 0 : 0;
    const classificados = temRef ? nNo + nFora : 0;
    const redeHint = !indLenteUnidade;

    if (!temRef) {
      elNo.textContent = "—";
      elFora.textContent = "—";
      const msg =
        nTotal > 0
          ? `Associe município IBGE à filial · ${fmtQtd(nTotal)} empresa(s) no período`
          : "Associe município IBGE à filial para classificar sede local × fora";
      elNo.title = msg;
      elFora.title = msg;
      if (hint) {
        hint.textContent = nTotal
          ? `${fmtQtd(nTotal)} CNPJ · sem município ref.`
          : "CNPJ · local × fora";
      }
      setIndKpiTaxa("ind-vencedores-municipio-taxa", 0, 0, "local");
      return;
    }

    elNo.textContent = fmtQtd(nNo);
    elFora.textContent = fmtQtd(nFora);
    const extraSem = nSem ? ` · ${fmtQtd(nSem)} sem IBGE` : "";
    elNo.title = `${fmtQtd(nNo)} de ${fmtQtd(nTotal)} empresa(s) · sede local${extraSem}`;
    elFora.title = `${fmtQtd(nFora)} de ${fmtQtd(nTotal)} empresa(s) · sede fora${extraSem}`;
    if (hint) {
      hint.textContent = redeHint
        ? `${fmtQtd(nTotal)} CNPJ · OSB × fora`
        : `${fmtQtd(nTotal)} CNPJ · local × fora`;
    }
    setIndKpiTaxa("ind-vencedores-municipio-taxa", nNo, classificados, "local");
    const taxaEl = $("ind-vencedores-municipio-taxa");
    if (taxaEl && !taxaEl.hidden && nTotal > 0) {
      const pctTxt = taxaEl.textContent || "";
      taxaEl.textContent = `${fmtQtd(nTotal)} emp. · ${pctTxt}`;
      taxaEl.title =
        `${fmtQtd(nTotal)} empresas (CNPJ) nos 07.3` +
        ` · ${fmtQtd(classificados)} classificadas (local+fora)` +
        extraSem +
        ` · ${pctTxt}`;
    }
  }

  async function loadIndicadores() {
    syncIndPeriodoUi();
    syncIndPorteFiltroUi();
    const periodoQs = indPeriodoParams();
    const analiseQs = indPorteParams();

    // Intervalo sem datas: slot já mostra De/Até — não chama API ainda.
    if (
      indPeriodo === "intervalo" &&
      (!periodoQs.get("data_inicio") || !periodoQs.get("data_fim"))
    ) {
      return;
    }

    // KPIs permanecem no período (sem filtro de porte) — porte restringe mapa/análise.
    const ind = await api(`/api/consultas/indicadores?${periodoQs}`);
    let lente = "plataforma";
    let modo = null;
    if (ind.res.ok) {
      const b = ind.body;
      lente = b.lente || "plataforma";
      modo = b.escopo_modo || null;
      aplicarLenteIndicadores(lente, modo);
      aplicarPeriodoRotulo(b.periodo_aplicado);
      $("ind-contexto").textContent = b.escopo_rotulo
        ? `Escopo: ${b.escopo_rotulo}`
        : b.unidade_nome
          ? `Escopo: ${b.unidade_nome} (${b.unidade_tipo})`
          : "Escopo: plataforma (admin — visão geral).";
      const nCtr = Number(b.contratacoes) || 0;
      const nHom = Number(b.contratacoes_homologadas) || 0;
      const vCtr = Number(b.valor_contratacoes) || 0;
      const vHom = Number(b.valor_contratacoes_homologadas) || 0;
      const fmtQtd = (n) => n.toLocaleString("pt-BR");
      $("ind-contratacoes").textContent = fmtQtd(nCtr);
      $("ind-contratacoes").title = fmtQtd(nCtr);
      if ($("ind-contratacoes-homologadas")) {
        $("ind-contratacoes-homologadas").textContent = fmtQtd(nHom);
        $("ind-contratacoes-homologadas").title = fmtQtd(nHom);
      }
      // Compacto na face (mi/bi); completo no title — evita ellipsis no dual.
      if ($("ind-valor-contratacoes")) {
        $("ind-valor-contratacoes").textContent = fmtMoedaCompact(vCtr);
        $("ind-valor-contratacoes").title = fmtMoedaBr(vCtr);
      }
      if ($("ind-valor-homologadas")) {
        $("ind-valor-homologadas").textContent = fmtMoedaCompact(vHom);
        $("ind-valor-homologadas").title = fmtMoedaBr(vHom);
      }
      setIndKpiTaxa("ind-contratacoes-taxa", nHom, nCtr, "homologadas");
      setIndKpiTaxa("ind-valor-taxa", vHom, vCtr, "homologado");
      const nCom = Number(b.contratacoes_com_acompanhamento) || 0;
      const nSem =
        b.contratacoes_sem_acompanhamento != null
          ? Number(b.contratacoes_sem_acompanhamento) || 0
          : Math.max(0, nCtr - nCom);
      if ($("ind-acompanhamento-com")) {
        $("ind-acompanhamento-com").textContent = fmtQtd(nCom);
        $("ind-acompanhamento-com").title = fmtQtd(nCom);
      }
      if ($("ind-acompanhamento-sem")) {
        $("ind-acompanhamento-sem").textContent = fmtQtd(nSem);
        $("ind-acompanhamento-sem").title = fmtQtd(nSem);
      }
      setIndKpiTaxa("ind-acompanhamento-taxa", nCom, nCtr, "com responsável");
      const nQ = Number(b.contratacoes_com_questionamento) || 0;
      const nQr = Number(b.contratacoes_questionamento_respondido) || 0;
      if ($("ind-questionamento-enviados")) {
        $("ind-questionamento-enviados").textContent = fmtQtd(nQ);
        $("ind-questionamento-enviados").title = fmtQtd(nQ);
      }
      if ($("ind-questionamento-respondidos")) {
        $("ind-questionamento-respondidos").textContent = fmtQtd(nQr);
        $("ind-questionamento-respondidos").title = fmtQtd(nQr);
      }
      setIndKpiTaxa("ind-questionamento-taxa", nQr, nQ, "respondidos");
      $("ind-uasgs").textContent =
        b.uasgs_monitoradas != null ? String(b.uasgs_monitoradas) : "—";
      $("ind-municipios").textContent =
        b.municipios_ativos != null ? String(b.municipios_ativos) : "—";
      if ($("ind-filiais")) {
        $("ind-filiais").textContent =
          b.filiais_no_escopo != null ? String(b.filiais_no_escopo) : "—";
      }
      if ($("ind-acompanhamentos-meus")) {
        $("ind-acompanhamentos-meus").textContent = String(
          b.acompanhamentos_meus ?? 0
        );
      }
      renderIndVencedoresMunicipio(b.vencedores_municipio);
    } else {
      aplicarPeriodoRotulo(null);
      const detail = ind.body?.detail;
      if ($("ind-contexto") && detail) {
        $("ind-contexto").textContent =
          typeof detail === "string" ? detail : "Falha ao carregar indicadores.";
      }
    }

    const comp = await api(`/api/consultas/comparativos?${analiseQs}`);
    if (comp.res.ok) {
      const c = comp.body;
      indCompCache = c;
      if (c.lente) lente = c.lente;
      if (c.escopo_modo) modo = c.escopo_modo;
      aplicarLenteIndicadores(lente, modo);
      if (c.periodo_aplicado) aplicarPeriodoRotulo(c.periodo_aplicado);
      syncIndMetricaToggle();
      renderIndComparativosCharts(c);
      const hintPorte = $("ind-comp-legend-hint");
      if (hintPorte) {
        hintPorte.textContent = indPorteFiltro
          ? `Filtro porte ${indPorteFiltro} · homologadas (predominante; sem 07.3 → Não informado)`
          : "Por porte = homologadas (predominante; sem 07.3 → Não informado)";
      }

      // Mapa da rede (matriz): mesmos dados de por_filial — isolado do mapa de vencedores.
      // Tabela consolidada: menu Análise → Consolidado (não no Início).
      if (!indLenteUnidade && (c.por_filial || []).length >= 0) {
        IND_REDE.ufFocus = null;
        IND_REDE.filialFocus = null;
        const btnBr = $("btn-ind-rede-brasil");
        if (btnBr) btnBr.hidden = true;
        ensureIndRedeLoaded(c.por_filial || []);
      }
    }
    // Listagem analítica: exclusiva de Compras.gov (não no Início).
    if (indLenteUnidade && indAnalise === "geo") {
      ensureIndGeoLoaded(true);
    }
    if (indAnalise === "evolucao") {
      ensureIndEvolucaoLoaded(true);
    }
  }

  /* ========== Consolidado por filial (menu Análise · visão matriz) ========== */
  const CONSOL_PERIODO_KEY = "osb50_consol_periodo";
  const CONSOL_PERIODO_INI_KEY = "osb50_consol_periodo_ini";
  const CONSOL_PERIODO_FIM_KEY = "osb50_consol_periodo_fim";
  const CONSOL_CAMPO_DATA_KEY = "osb50_consol_campo_data";
  const CONSOL_QUAD_ANO_KEY = "osb50_consol_quad_ano";
  const CONSOL_QUAD_Q_KEY = "osb50_consol_quad_q";
  const CONSOL_PERIODOS_OK = IND_PERIODOS_OK;

  let consolPeriodo = (() => {
    let raw = sessionStorage.getItem(CONSOL_PERIODO_KEY) || "ano_atual";
    if (raw === "quadrimestre_atual") raw = "quadrimestre";
    return CONSOL_PERIODOS_OK.has(raw) ? raw : "ano_atual";
  })();
  let consolCampoData = readCampoData(CONSOL_CAMPO_DATA_KEY);
  let consolQuadAno = (() => {
    const n = Number(sessionStorage.getItem(CONSOL_QUAD_ANO_KEY));
    return Number.isFinite(n) && n >= 2000 && n <= 2100
      ? n
      : new Date().getFullYear();
  })();
  let consolQuadQ = (() => {
    const n = Number(sessionStorage.getItem(CONSOL_QUAD_Q_KEY));
    return n === 1 || n === 2 || n === 3 ? n : indQuadCorrente();
  })();

  function persistConsolQuad() {
    sessionStorage.setItem(CONSOL_QUAD_ANO_KEY, String(consolQuadAno));
    sessionStorage.setItem(CONSOL_QUAD_Q_KEY, String(consolQuadQ));
  }

  function syncConsolPeriodoUi() {
    document
      .querySelectorAll("#consol-periodo-toggle .ind-periodo-btn")
      .forEach((btn) => {
        const on = btn.dataset.periodo === consolPeriodo;
        btn.classList.toggle("active", on);
        btn.setAttribute("aria-selected", on ? "true" : "false");
      });
    syncCampoDataSelect("consol-campo-data", consolCampoData);

    const rotulo = $("consol-periodo-rotulo");
    const formInt = $("form-consol-periodo-intervalo");
    const quadWrap = $("consol-periodo-quad-wrap");
    const isInt = consolPeriodo === "intervalo";
    const isQuad = consolPeriodo === "quadrimestre";

    if (rotulo) rotulo.hidden = isInt || isQuad;
    if (formInt) formInt.hidden = !isInt;
    if (quadWrap) quadWrap.hidden = !isQuad;

    if (isInt) {
      const ini = $("consol-data-inicio");
      const fim = $("consol-data-fim");
      if (ini && !ini.value) {
        ini.value = sessionStorage.getItem(CONSOL_PERIODO_INI_KEY) || "";
      }
      if (fim && !fim.value) {
        fim.value = sessionStorage.getItem(CONSOL_PERIODO_FIM_KEY) || "";
      }
    }

    if (isQuad) {
      const anoEl = $("consol-quad-ano");
      const range = $("consol-quad-range");
      const qRotulo = $("consol-quad-rotulo");
      if (anoEl) anoEl.textContent = String(consolQuadAno);
      if (range) {
        range.value = String(consolQuadQ);
        range.setAttribute("aria-valuenow", String(consolQuadQ));
      }
      if (qRotulo) {
        qRotulo.textContent = `${consolQuadAno} · ${IND_QUAD_LABELS[consolQuadQ] || `Q${consolQuadQ}`}`;
      }
    }
  }

  function consolPeriodoParams() {
    const params = new URLSearchParams();
    params.set("periodo", consolPeriodo);
    params.set("campo_data", consolCampoData);
    if (consolPeriodo === "intervalo") {
      const ini =
        $("consol-data-inicio")?.value ||
        sessionStorage.getItem(CONSOL_PERIODO_INI_KEY) ||
        "";
      const fim =
        $("consol-data-fim")?.value ||
        sessionStorage.getItem(CONSOL_PERIODO_FIM_KEY) ||
        "";
      if (ini) params.set("data_inicio", ini);
      if (fim) params.set("data_fim", fim);
    } else if (consolPeriodo === "quadrimestre") {
      params.set("ano", String(consolQuadAno));
      params.set("quadrimestre", String(consolQuadQ));
    }
    return params;
  }

  function aplicarConsolPeriodoRotulo(periodoAplicado) {
    const el = $("consol-periodo-rotulo");
    const qRotulo = $("consol-quad-rotulo");
    if (consolPeriodo === "quadrimestre") {
      if (qRotulo) {
        qRotulo.textContent = periodoAplicado?.rotulo
          ? periodoAplicado.rotulo
          : `${consolQuadAno} · ${IND_QUAD_LABELS[consolQuadQ] || `Q${consolQuadQ}`}`;
      }
      return;
    }
    if (consolPeriodo === "intervalo") return;
    if (!el) return;
    if (periodoAplicado?.rotulo) {
      el.textContent = `Período: ${periodoAplicado.rotulo}`;
      return;
    }
    const labels = {
      ano_atual: "Ano atual",
      ano_anterior: "Ano anterior",
      tudo: "Todo o histórico",
    };
    el.textContent = `Período: ${labels[consolPeriodo] || consolPeriodo}`;
  }

  /* Ordem inicial = a da API (contratações desc, nome). Métrica abre em desc; nome em asc. */
  const CONSOL_SORT_KEYS = new Set([
    "filial",
    "total",
    "homologadas",
    "vencedores_total",
    "vencedores_local",
    "vencedores_fora",
    "valor",
    "valor_homologado",
    "com_acompanhamento",
    "com_questionamento",
    "questionamento_respondido",
  ]);
  let consolRowsCache = [];
  let consolSortKey = "total";
  let consolSortDir = "desc";

  function consolSortMissing(row, key) {
    return (
      (key === "vencedores_local" || key === "vencedores_fora") &&
      !row.vencedores_tem_referencia
    );
  }

  function consolCompare(a, b) {
    const dir = consolSortDir === "asc" ? 1 : -1;
    if (consolSortKey === "filial") {
      const cmp = String(a.filial_nome || "").localeCompare(
        String(b.filial_nome || ""),
        "pt-BR",
        { sensitivity: "base", numeric: true },
      );
      if (cmp) return cmp * dir;
    } else {
      const aMiss = consolSortMissing(a, consolSortKey);
      const bMiss = consolSortMissing(b, consolSortKey);
      if (aMiss !== bMiss) return aMiss ? 1 : -1;
      if (!aMiss) {
        const va = Number(a[consolSortKey]);
        const vb = Number(b[consolSortKey]);
        const na = Number.isFinite(va) ? va : 0;
        const nb = Number.isFinite(vb) ? vb : 0;
        if (na !== nb) return (na - nb) * dir;
      }
    }
    const byName = String(a.filial_nome || "").localeCompare(
      String(b.filial_nome || ""),
      "pt-BR",
      { sensitivity: "base", numeric: true },
    );
    if (byName) return byName;
    return String(a.filial_codigo || "").localeCompare(
      String(b.filial_codigo || ""),
      "pt-BR",
      { numeric: true },
    );
  }

  function markConsolSortHeaders() {
    document.querySelectorAll("#consol-tabela-head th.sortable").forEach((th) => {
      const on = th.dataset.sort === consolSortKey;
      th.classList.toggle("sort-asc", on && consolSortDir === "asc");
      th.classList.toggle("sort-desc", on && consolSortDir === "desc");
      th.setAttribute(
        "aria-sort",
        on ? (consolSortDir === "asc" ? "ascending" : "descending") : "none",
      );
    });
  }

  function ativarConsolSort(key) {
    if (!CONSOL_SORT_KEYS.has(key)) return;
    if (consolSortKey === key) {
      consolSortDir = consolSortDir === "asc" ? "desc" : "asc";
    } else {
      consolSortKey = key;
      consolSortDir = key === "filial" ? "asc" : "desc";
    }
    paintConsolidadoFiliais();
  }

  function renderConsolidadoFiliais(rows) {
    consolRowsCache = Array.isArray(rows) ? rows.slice() : [];
    paintConsolidadoFiliais();
  }

  function paintConsolidadoFiliais() {
    markConsolSortHeaders();
    const tf = $("tbody-consolidado-filial");
    if (!tf) return;
    const fmtQtd = (n) => Number(n || 0).toLocaleString("pt-BR");
    const list = consolRowsCache.slice().sort(consolCompare);
    tf.innerHTML = list.length
      ? list
          .map((r) => {
            const vEst = fmtMoedaBr(r.valor ?? 0);
            const vEstC = fmtMoedaCompact(r.valor ?? 0);
            const vHom = fmtMoedaBr(r.valor_homologado ?? 0);
            const vHomC = fmtMoedaCompact(r.valor_homologado ?? 0);
            const nTotal = r.total ?? 0;
            const nHom = r.homologadas ?? 0;
            const nAcomp = r.com_acompanhamento ?? 0;
            const nQ = r.com_questionamento ?? 0;
            const nQr = r.questionamento_respondido ?? 0;
            const temVencRef = !!r.vencedores_tem_referencia;
            const nVTotal = Number(r.vencedores_total) || 0;
            const nVLocal = temVencRef ? Number(r.vencedores_local) || 0 : null;
            const nVFora = temVencRef ? Number(r.vencedores_fora) || 0 : null;
            const nClass = (nVLocal || 0) + (nVFora || 0);
            const cellSplit = (n, onde) =>
              n == null
                ? `<td class="td-num muted" title="Associe município IBGE à filial para classificar sede local × fora">—</td>`
                : `<td class="td-num" title="${escHtml(
                    `${fmtQtd(n)} de ${fmtQtd(nVTotal)} empresa(s) · sede ${onde}`,
                  )}">${escHtml(fmtQtd(n))}</td>`;
            const uf = (r.uf || "").trim().toUpperCase();
            const codigo = (r.filial_codigo || "").trim();
            const nome = r.filial_nome || "—";
            const meta = [uf, codigo].filter(Boolean).join(" · ");
            const titleFilial = meta ? `${nome} · ${meta}` : nome;
            const titleEmp =
              nVTotal > 0
                ? `${fmtQtd(nVTotal)} CNPJ distintos nos resultados 07.3` +
                  (temVencRef
                    ? ` · ${fmtQtd(nClass)} classificados (local+fora)`
                    : "") +
                  ` · a partir de ${fmtQtd(nHom)} homologada(s)`
                : `Nenhuma empresa vencedora no período · ${fmtQtd(nHom)} homologada(s)`;
            return `<tr>
              <td title="${escHtml(titleFilial)}">
                <span class="consol-filial-nome">${escHtml(nome)}</span>${
                  uf
                    ? ` <span class="muted consol-filial-uf">${escHtml(uf)}</span>`
                    : ""
                }
              </td>
              <td class="td-num">${escHtml(fmtQtd(nTotal))}</td>
              <td class="td-num" title="Homologadas no PNCP">${escHtml(fmtQtd(nHom))}</td>
              <td class="td-num" title="${escHtml(titleEmp)}">${escHtml(fmtQtd(nVTotal))}</td>
              ${cellSplit(nVLocal, "no município da filial")}
              ${cellSplit(nVFora, "fora do município da filial")}
              <td class="td-money td-num" title="${escHtml(vEst)}">${escHtml(vEstC)}</td>
              <td class="td-money td-num" title="${escHtml(vHom)}">${escHtml(vHomC)}</td>
              <td class="td-num" title="Com responsável na filial">${escHtml(fmtQtd(nAcomp))}</td>
              <td class="td-num" title="Questionamentos enviados">${escHtml(fmtQtd(nQ))}</td>
              <td class="td-num" title="Questionamentos respondidos">${escHtml(fmtQtd(nQr))}</td>
            </tr>`;
          })
          .join("")
      : '<tr><td colspan="11" class="muted">Nenhuma filial no escopo.</td></tr>';
  }

  async function loadConsolidadoFiliais() {
    if (isVisaoFilial()) {
      flashUnidade(
        "Consolidado por filial está disponível apenas na visão de matriz.",
      );
      navigate("inicio");
      return;
    }
    syncConsolPeriodoUi();
    const periodoQs = consolPeriodoParams();
    if (
      consolPeriodo === "intervalo" &&
      (!periodoQs.get("data_inicio") || !periodoQs.get("data_fim"))
    ) {
      return;
    }

    const ctx = $("consol-contexto");
    if (ctx) {
      const esc = state.me?.escopo?.rotulo;
      const base = esc
        ? `Escopo: ${esc} — totais por filial da rede.`
        : "Totais por filial da rede OSB.";
      // Funil: Homologadas (processos) → Empresas (CNPJ 07.3) → Local/Fora (sede).
      ctx.textContent = `${base} Funil: Homologadas → Empresas (CNPJ) → Local/Fora.`;
    }

    const comp = await api(`/api/consultas/comparativos?${periodoQs}`);
    if (!comp.res.ok) {
      const detail = comp.body?.detail;
      if (ctx && detail) {
        ctx.textContent =
          typeof detail === "string" ? detail : "Falha ao carregar consolidado.";
      }
      renderConsolidadoFiliais([]);
      return;
    }
    const c = comp.body;
    aplicarConsolPeriodoRotulo(c.periodo_aplicado);
    renderConsolidadoFiliais(c.por_filial || []);
  }

  $("consol-periodo-toggle")?.addEventListener("click", (ev) => {
    const btn = ev.target.closest(".ind-periodo-btn");
    if (!btn?.dataset.periodo) return;
    const next = btn.dataset.periodo;
    if (!CONSOL_PERIODOS_OK.has(next)) return;
    if (next === consolPeriodo && next !== "intervalo") return;
    consolPeriodo = next;
    sessionStorage.setItem(CONSOL_PERIODO_KEY, consolPeriodo);
    if (consolPeriodo === "quadrimestre") {
      if (!sessionStorage.getItem(CONSOL_QUAD_ANO_KEY)) {
        consolQuadAno = new Date().getFullYear();
      }
      if (!sessionStorage.getItem(CONSOL_QUAD_Q_KEY)) {
        consolQuadQ = indQuadCorrente();
      }
      persistConsolQuad();
    }
    syncConsolPeriodoUi();
    if (consolPeriodo === "intervalo") {
      const ini = $("consol-data-inicio")?.value;
      const fim = $("consol-data-fim")?.value;
      if (!ini || !fim) return;
    }
    loadConsolidadoFiliais();
  });
  $("consol-campo-data")?.addEventListener("change", () => {
    const next = ($("consol-campo-data")?.value || "").trim();
    if (!CAMPO_DATA_OK.has(next) || next === consolCampoData) return;
    consolCampoData = next;
    sessionStorage.setItem(CONSOL_CAMPO_DATA_KEY, consolCampoData);
    syncConsolPeriodoUi();
    if (consolPeriodo === "intervalo") {
      const ini = $("consol-data-inicio")?.value;
      const fim = $("consol-data-fim")?.value;
      if (!ini || !fim) return;
    }
    loadConsolidadoFiliais();
  });
  $("form-consol-periodo-intervalo")?.addEventListener("submit", (ev) => {
    ev.preventDefault();
    const ini = $("consol-data-inicio")?.value;
    const fim = $("consol-data-fim")?.value;
    if (!ini || !fim) return;
    if (ini > fim) {
      flashUnidade("A data inicial não pode ser posterior à final.");
      return;
    }
    consolPeriodo = "intervalo";
    sessionStorage.setItem(CONSOL_PERIODO_KEY, consolPeriodo);
    sessionStorage.setItem(CONSOL_PERIODO_INI_KEY, ini);
    sessionStorage.setItem(CONSOL_PERIODO_FIM_KEY, fim);
    syncConsolPeriodoUi();
    loadConsolidadoFiliais();
  });
  function aplicarConsolQuadERecarregar() {
    consolPeriodo = "quadrimestre";
    sessionStorage.setItem(CONSOL_PERIODO_KEY, consolPeriodo);
    persistConsolQuad();
    syncConsolPeriodoUi();
    loadConsolidadoFiliais();
  }
  $("consol-quad-ano-prev")?.addEventListener("click", () => {
    consolQuadAno = Math.max(2000, consolQuadAno - 1);
    aplicarConsolQuadERecarregar();
  });
  $("consol-quad-ano-next")?.addEventListener("click", () => {
    consolQuadAno = Math.min(2100, consolQuadAno + 1);
    aplicarConsolQuadERecarregar();
  });
  $("consol-quad-range")?.addEventListener("input", (ev) => {
    const v = Number(ev.target.value);
    if (v !== 1 && v !== 2 && v !== 3) return;
    consolQuadQ = v;
    persistConsolQuad();
    syncConsolPeriodoUi();
  });
  $("consol-quad-range")?.addEventListener("change", (ev) => {
    const v = Number(ev.target.value);
    if (v !== 1 && v !== 2 && v !== 3) return;
    consolQuadQ = v;
    aplicarConsolQuadERecarregar();
  });
  function onConsolSortPointer(ev) {
    const th = ev.target.closest("th.sortable");
    if (!th?.dataset.sort) return;
    if (ev.type === "keydown" && ev.key !== "Enter" && ev.key !== " ") return;
    if (ev.type === "keydown") ev.preventDefault();
    ativarConsolSort(th.dataset.sort);
  }
  $("consol-tabela-head")?.addEventListener("click", onConsolSortPointer);
  $("consol-tabela-head")?.addEventListener("keydown", onConsolSortPointer);

  $("ind-analise-toggle")?.addEventListener("click", (ev) => {
    const btn = ev.target.closest(".ind-analise-btn");
    if (!btn?.dataset.analise) return;
    setIndAnalise(btn.dataset.analise);
  });

  $("ind-geo-mode-toggle")?.addEventListener("click", (ev) => {
    const btn = ev.target.closest(".ind-geo-mode-btn");
    if (!btn?.dataset.mode) return;
    const next = btn.dataset.mode === "calor" ? "calor" : "estados";
    if (next === IND_GEO.mode) return;
    IND_GEO.mode = next;
    document.querySelectorAll("#ind-geo-mode-toggle .ind-geo-mode-btn").forEach((b) => {
      const on = b.dataset.mode === next;
      b.classList.toggle("active", on);
    });
    indGeoRedraw();
  });

  $("btn-ind-geo-brasil")?.addEventListener("click", () => indGeoFocarUf(null));

  $("btn-ind-geo-fs")?.addEventListener("click", async () => {
    const shell = $("ind-geo-shell");
    const btn = $("btn-ind-geo-fs");
    if (!shell || !btn) return;
    try {
      if (document.fullscreenElement === shell) {
        await document.exitFullscreen();
      } else if (shell.requestFullscreen) {
        await shell.requestFullscreen();
      }
    } catch {
      /* fullscreen pode falhar sem gesto / política */
    }
    const on = document.fullscreenElement === shell;
    btn.setAttribute("aria-pressed", on ? "true" : "false");
    btn.setAttribute(
      "aria-label",
      on ? "Sair da tela cheia" : "Abrir mapa em tela cheia"
    );
    setTimeout(() => IND_GEO.map?.invalidateSize(), 120);
  });

  document.addEventListener("fullscreenchange", () => {
    const shellGeo = $("ind-geo-shell");
    const btnGeo = $("btn-ind-geo-fs");
    if (btnGeo) {
      const onGeo = document.fullscreenElement === shellGeo;
      btnGeo.setAttribute("aria-pressed", onGeo ? "true" : "false");
      btnGeo.setAttribute(
        "aria-label",
        onGeo ? "Sair da tela cheia" : "Abrir mapa em tela cheia"
      );
    }
    const shellRede = $("ind-rede-shell");
    const btnRede = $("btn-ind-rede-fs");
    if (btnRede) {
      const onRede = document.fullscreenElement === shellRede;
      btnRede.setAttribute("aria-pressed", onRede ? "true" : "false");
      btnRede.setAttribute(
        "aria-label",
        onRede ? "Sair da tela cheia" : "Abrir mapa da rede em tela cheia"
      );
    }
    setTimeout(() => {
      IND_GEO.map?.invalidateSize();
      IND_REDE.map?.invalidateSize();
    }, 120);
  });

  $("ind-metrica-toggle")?.addEventListener("click", (ev) => {
    const btn = ev.target.closest(".ind-metrica-btn");
    if (!btn?.dataset.metrica) return;
    const next = btn.dataset.metrica;
    if (next !== "quantidade" && next !== "valor") return;
    if (next === indMetrica) return;
    indMetrica = next;
    sessionStorage.setItem(IND_METRICA_KEY, indMetrica);
    syncIndMetricaToggle();
    renderIndComparativosCharts(indCompCache);
    if (indLenteUnidade && indAnalise === "geo" && IND_GEO.data) {
      indGeoRedraw();
    }
    if (!indLenteUnidade && IND_REDE.ready) {
      indRedeRedraw({ skipFit: true });
    }
    if (indAnalise === "evolucao" && indEvoCache) {
      renderIndEvolucaoPorte(indEvoCache);
    }
  });

  $("ind-filtro-porte")?.addEventListener("change", () => {
    const sel = $("ind-filtro-porte");
    const next = (sel?.value || "").trim();
    const ok = new Set(["", "ME", "EPP", "Demais", "Não informado"]);
    indPorteFiltro = ok.has(next) ? next : "";
    sessionStorage.setItem(IND_PORTE_KEY, indPorteFiltro);
    indEvoCache = null;
    IND_GEO.periodoKey = "";
    loadIndicadores();
  });

  $("ind-evo-gran-toggle")?.addEventListener("click", (ev) => {
    const btn = ev.target.closest(".ind-evo-gran-btn");
    if (!btn?.dataset.gran) return;
    const next = btn.dataset.gran;
    if (!IND_EVO_GRAN_OK.has(next)) return;
    const atual = indEvoGran || indEvoCache?.granularidade || "";
    if (next === atual) return;
    indEvoGran = next;
    sessionStorage.setItem(IND_EVO_GRAN_KEY, indEvoGran);
    syncIndEvoGranToggle(indEvoGran);
    indEvoCache = null;
    ensureIndEvolucaoLoaded(true);
  });

  $("btn-ind-rede-brasil")?.addEventListener("click", () => indRedeFocarUf(null));

  $("btn-ind-rede-fs")?.addEventListener("click", async () => {
    const shell = $("ind-rede-shell");
    const btn = $("btn-ind-rede-fs");
    if (!shell) return;
    try {
      if (document.fullscreenElement === shell) {
        await document.exitFullscreen();
      } else {
        await shell.requestFullscreen();
      }
    } catch {
      /* fullscreen pode falhar em iframe */
    }
    const on = document.fullscreenElement === shell;
    if (btn) {
      btn.setAttribute("aria-pressed", on ? "true" : "false");
      btn.setAttribute(
        "aria-label",
        on ? "Sair da tela cheia" : "Abrir mapa da rede em tela cheia"
      );
    }
    setTimeout(() => IND_REDE.map?.invalidateSize(), 120);
  });
  $("ind-periodo-toggle")?.addEventListener("click", (ev) => {
    const btn = ev.target.closest(".ind-periodo-btn");
    if (!btn?.dataset.periodo) return;
    const next = btn.dataset.periodo;
    if (!IND_PERIODOS_OK.has(next)) return;
    if (next === indPeriodo && next !== "intervalo") return;
    indPeriodo = next;
    sessionStorage.setItem(IND_PERIODO_KEY, indPeriodo);
    if (indPeriodo === "quadrimestre") {
      // Ao entrar: ano/Q correntes se ainda não houver escolha persistida
      if (!sessionStorage.getItem(IND_QUAD_ANO_KEY)) {
        indQuadAno = new Date().getFullYear();
      }
      if (!sessionStorage.getItem(IND_QUAD_Q_KEY)) {
        indQuadQ = indQuadCorrente();
      }
      persistIndQuad();
    }
    syncIndPeriodoUi();
    if (indPeriodo === "intervalo") {
      const ini = $("ind-data-inicio")?.value;
      const fim = $("ind-data-fim")?.value;
      if (!ini || !fim) return;
    }
    loadIndicadores();
  });
  $("ind-campo-data")?.addEventListener("change", () => {
    const next = ($("ind-campo-data")?.value || "").trim();
    if (!CAMPO_DATA_OK.has(next) || next === indCampoData) return;
    indCampoData = next;
    sessionStorage.setItem(IND_CAMPO_DATA_KEY, indCampoData);
    indEvoCache = null;
    IND_GEO.periodoKey = "";
    syncIndPeriodoUi();
    if (indPeriodo === "intervalo") {
      const ini = $("ind-data-inicio")?.value;
      const fim = $("ind-data-fim")?.value;
      if (!ini || !fim) return;
    }
    loadIndicadores();
  });
  $("form-ind-periodo-intervalo")?.addEventListener("submit", (ev) => {
    ev.preventDefault();
    const ini = $("ind-data-inicio")?.value;
    const fim = $("ind-data-fim")?.value;
    if (!ini || !fim) return;
    if (ini > fim) {
      const fimEl = $("ind-data-fim");
      if (fimEl) fimEl.setCustomValidity("Até deve ser ≥ De");
      fimEl?.reportValidity();
      fimEl?.setCustomValidity("");
      return;
    }
    indPeriodo = "intervalo";
    sessionStorage.setItem(IND_PERIODO_KEY, indPeriodo);
    sessionStorage.setItem(IND_PERIODO_INI_KEY, ini);
    sessionStorage.setItem(IND_PERIODO_FIM_KEY, fim);
    syncIndPeriodoUi();
    loadIndicadores();
  });

  function aplicarIndQuadERecarregar() {
    indPeriodo = "quadrimestre";
    sessionStorage.setItem(IND_PERIODO_KEY, indPeriodo);
    persistIndQuad();
    syncIndPeriodoUi();
    loadIndicadores();
  }

  $("ind-quad-ano-prev")?.addEventListener("click", () => {
    indQuadAno = Math.max(2000, indQuadAno - 1);
    aplicarIndQuadERecarregar();
  });
  $("ind-quad-ano-next")?.addEventListener("click", () => {
    indQuadAno = Math.min(2100, indQuadAno + 1);
    aplicarIndQuadERecarregar();
  });
  $("ind-quad-range")?.addEventListener("input", (ev) => {
    const v = Number(ev.target.value);
    if (v !== 1 && v !== 2 && v !== 3) return;
    indQuadQ = v;
    const qRotulo = $("ind-quad-rotulo");
    if (qRotulo) {
      qRotulo.textContent = `${indQuadAno} · ${IND_QUAD_LABELS[indQuadQ]}`;
    }
    ev.target.setAttribute("aria-valuenow", String(indQuadQ));
  });
  $("ind-quad-range")?.addEventListener("change", (ev) => {
    const v = Number(ev.target.value);
    if (v !== 1 && v !== 2 && v !== 3) return;
    indQuadQ = v;
    aplicarIndQuadERecarregar();
  });

  syncIndMetricaToggle();
  syncIndPeriodoUi();

  /* ========== Compras.gov — consulta analítica ========== */
  const COMPRAS_PERIODO_KEY = "osb50_compras_periodo";
  const COMPRAS_PERIODO_INI_KEY = "osb50_compras_periodo_ini";
  const COMPRAS_PERIODO_FIM_KEY = "osb50_compras_periodo_fim";
  const COMPRAS_CAMPO_DATA_KEY = "osb50_compras_campo_data";
  const COMPRAS_QUAD_ANO_KEY = "osb50_compras_quad_ano";
  const COMPRAS_QUAD_Q_KEY = "osb50_compras_quad_q";
  const COMPRAS_PERIODOS_OK = new Set([
    "ano_atual",
    "ano_anterior",
    "quadrimestre",
    "intervalo",
    "tudo",
  ]);

  let comprasPeriodo = (() => {
    let raw = sessionStorage.getItem(COMPRAS_PERIODO_KEY) || "ano_atual";
    if (raw === "quadrimestre_atual") raw = "quadrimestre";
    return COMPRAS_PERIODOS_OK.has(raw) ? raw : "ano_atual";
  })();
  let comprasCampoData = readCampoData(COMPRAS_CAMPO_DATA_KEY);
  let comprasQuadAno = (() => {
    const n = Number(sessionStorage.getItem(COMPRAS_QUAD_ANO_KEY));
    return Number.isFinite(n) && n >= 2000 && n <= 2100
      ? n
      : new Date().getFullYear();
  })();
  let comprasQuadQ = (() => {
    const n = Number(sessionStorage.getItem(COMPRAS_QUAD_Q_KEY));
    return n === 1 || n === 2 || n === 3 ? n : indQuadCorrente();
  })();

  let comprasLastItems = [];
  let comprasSortKey = null;
  let comprasSortDir = "asc";
  let comprasFiltrosCarregados = false;
  const COMPRAS_PAGE_SIZE = 50;
  let comprasPage = 1;
  let comprasTotal = 0;
  let comprasPageSize = COMPRAS_PAGE_SIZE;
  const _msRegistry = new WeakMap();
  let _msDocWired = false;

  function _msWireDocClose() {
    if (_msDocWired) return;
    _msDocWired = true;
    document.addEventListener("click", (ev) => {
      document.querySelectorAll(".ms.ms-open").forEach((host) => {
        if (host.contains(ev.target)) return;
        _msRegistry.get(host)?.close();
      });
    });
    document.addEventListener("keydown", (ev) => {
      if (ev.key !== "Escape") return;
      document.querySelectorAll(".ms.ms-open").forEach((host) => {
        _msRegistry.get(host)?.close();
      });
    });
  }

  function createMultiSelect(host, opts = {}) {
    if (!host) return null;
    const cached = _msRegistry.get(host);
    if (cached) return cached;
    const placeholder = opts.placeholder || host.dataset.placeholder || "Todas";
    host.classList.add("ms");
    host.innerHTML = `
      <button type="button" class="ms-trigger" aria-haspopup="listbox" aria-expanded="false">
        <span class="ms-summary">${escHtml(placeholder)}</span>
        <span class="ms-caret" aria-hidden="true"></span>
      </button>
      <div class="ms-dropdown" hidden role="listbox" aria-multiselectable="true">
        <div class="ms-toolbar">
          <button type="button" class="ms-tool" data-ms-action="all">Marcar todas</button>
          <button type="button" class="ms-tool" data-ms-action="clear">Limpar</button>
        </div>
        <div class="ms-options"></div>
        <p class="ms-empty muted" hidden>Nenhuma opção disponível</p>
      </div>`;
    const trigger = host.querySelector(".ms-trigger");
    const summary = host.querySelector(".ms-summary");
    const dropdown = host.querySelector(".ms-dropdown");
    const optionsEl = host.querySelector(".ms-options");
    const emptyEl = host.querySelector(".ms-empty");
    let options = [];

    function selected() {
      return Array.from(host.querySelectorAll(".ms-opt input:checked")).map(
        (i) => i.value,
      );
    }
    function updateSummary() {
      const vals = selected();
      const n = vals.length;
      trigger.classList.toggle("ms-active", n > 0);
      summary.classList.toggle("ms-has", n > 0);
      if (!n) {
        summary.textContent = placeholder;
        return;
      }
      const labels = vals.map(
        (v) => options.find((o) => String(o.value) === String(v))?.label || v,
      );
      if (n === 1) summary.textContent = labels[0];
      else if (n === 2) summary.textContent = labels.join(", ");
      else summary.textContent = `${n} selecionadas`;
    }
    function setOpen(next) {
      dropdown.hidden = !next;
      trigger.setAttribute("aria-expanded", next ? "true" : "false");
      host.classList.toggle("ms-open", next);
    }
    function emitChange() {
      updateSummary();
      host.dispatchEvent(new Event("change", { bubbles: true }));
    }
    function renderOptions(keepSelection) {
      const prev = keepSelection ? new Set(selected()) : new Set();
      optionsEl.innerHTML = options
        .map((o) => {
          const checked = prev.has(String(o.value)) ? " checked" : "";
          return `<label class="ms-opt">
            <input type="checkbox" value="${escHtml(String(o.value))}"${checked} />
            <span>${escHtml(o.label)}</span>
          </label>`;
        })
        .join("");
      emptyEl.hidden = options.length > 0;
      updateSummary();
    }

    trigger.addEventListener("click", (ev) => {
      ev.preventDefault();
      const willOpen = dropdown.hidden;
      document.querySelectorAll(".ms.ms-open").forEach((other) => {
        if (other !== host) _msRegistry.get(other)?.close();
      });
      setOpen(willOpen);
    });
    dropdown.addEventListener("click", (ev) => ev.stopPropagation());
    optionsEl.addEventListener("change", (ev) => {
      if (ev.target?.matches?.("input[type=checkbox]")) emitChange();
    });

    const apiMs = {
      setOptions(items, { keepSelection = true } = {}) {
        options = (items || []).map((it) =>
          typeof it === "object" && it != null
            ? { value: String(it.value), label: String(it.label ?? it.value) }
            : { value: String(it), label: String(it) },
        );
        renderOptions(keepSelection);
        return apiMs;
      },
      getValues() {
        return selected();
      },
      clear({ silent = false } = {}) {
        host.querySelectorAll(".ms-opt input").forEach((inp) => {
          inp.checked = false;
        });
        if (silent) updateSummary();
        else emitChange();
        return apiMs;
      },
      close() {
        setOpen(false);
      },
    };
    dropdown
      .querySelector('[data-ms-action="all"]')
      ?.addEventListener("click", () => {
        host.querySelectorAll(".ms-opt input").forEach((inp) => {
          inp.checked = true;
        });
        emitChange();
      });
    dropdown
      .querySelector('[data-ms-action="clear"]')
      ?.addEventListener("click", () => {
        apiMs.clear();
      });
    _msRegistry.set(host, apiMs);
    _msWireDocClose();
    updateSummary();
    return apiMs;
  }

  function multiSelectOf(sel) {
    const host = typeof sel === "string" ? $(sel.replace(/^#/, "")) || document.querySelector(sel) : sel;
    if (!host) return null;
    return _msRegistry.get(host) || createMultiSelect(host);
  }

  function comprasTipoLabel(tipos) {
    const codigos = new Set(
      (tipos || []).map((t) => String(t).trim().toUpperCase()),
    );
    if (codigos.has("M") && codigos.has("S")) return "Material e Serviço";
    if (codigos.has("M")) return "Material";
    if (codigos.has("S")) return "Serviço";
    return "—";
  }

  function persistComprasQuad() {
    sessionStorage.setItem(COMPRAS_QUAD_ANO_KEY, String(comprasQuadAno));
    sessionStorage.setItem(COMPRAS_QUAD_Q_KEY, String(comprasQuadQ));
  }

  function syncComprasPeriodoUi() {
    document
      .querySelectorAll("#compras-periodo-toggle .ind-periodo-btn")
      .forEach((btn) => {
        const on = btn.dataset.periodo === comprasPeriodo;
        btn.classList.toggle("active", on);
        btn.setAttribute("aria-selected", on ? "true" : "false");
      });
    syncCampoDataSelect("compras-campo-data", comprasCampoData);
    const rotulo = $("compras-periodo-rotulo");
    const formInt = $("form-compras-periodo-intervalo");
    const quadWrap = $("compras-periodo-quad-wrap");
    const isInt = comprasPeriodo === "intervalo";
    const isQuad = comprasPeriodo === "quadrimestre";
    if (rotulo) rotulo.hidden = isInt || isQuad;
    if (formInt) formInt.hidden = !isInt;
    if (quadWrap) quadWrap.hidden = !isQuad;
    if (isInt) {
      const ini = $("compras-data-inicio");
      const fim = $("compras-data-fim");
      if (ini && !ini.value) {
        ini.value = sessionStorage.getItem(COMPRAS_PERIODO_INI_KEY) || "";
      }
      if (fim && !fim.value) {
        fim.value = sessionStorage.getItem(COMPRAS_PERIODO_FIM_KEY) || "";
      }
    }
    if (isQuad) {
      const anoEl = $("compras-quad-ano");
      const range = $("compras-quad-range");
      const qRotulo = $("compras-quad-rotulo");
      if (anoEl) anoEl.textContent = String(comprasQuadAno);
      if (range) {
        range.value = String(comprasQuadQ);
        range.setAttribute("aria-valuenow", String(comprasQuadQ));
      }
      if (qRotulo) {
        qRotulo.textContent = `${comprasQuadAno} · ${
          IND_QUAD_LABELS[comprasQuadQ] || `Q${comprasQuadQ}`
        }`;
      }
    }
    if (!isInt && !isQuad && rotulo) {
      const labels = {
        ano_atual: "Ano atual",
        ano_anterior: "Ano anterior",
        tudo: "Todo o histórico",
      };
      rotulo.textContent = `Período: ${labels[comprasPeriodo] || comprasPeriodo}`;
    }
  }

  function comprasPeriodoParams() {
    const params = new URLSearchParams();
    params.set("periodo", comprasPeriodo);
    params.set("campo_data", comprasCampoData);
    if (comprasPeriodo === "intervalo") {
      const ini =
        $("compras-data-inicio")?.value ||
        sessionStorage.getItem(COMPRAS_PERIODO_INI_KEY) ||
        "";
      const fim =
        $("compras-data-fim")?.value ||
        sessionStorage.getItem(COMPRAS_PERIODO_FIM_KEY) ||
        "";
      if (ini) params.set("data_inicio", ini);
      if (fim) params.set("data_fim", fim);
    } else if (comprasPeriodo === "quadrimestre") {
      params.set("ano", String(comprasQuadAno));
      params.set("quadrimestre", String(comprasQuadQ));
    }
    return params;
  }

  function aplicarComprasPeriodoRotulo(periodoAplicado) {
    const rotulo = $("compras-periodo-rotulo");
    const qRotulo = $("compras-quad-rotulo");
    if (comprasPeriodo === "quadrimestre") {
      if (qRotulo) {
        qRotulo.textContent = periodoAplicado?.rotulo
          ? periodoAplicado.rotulo
          : `${comprasQuadAno} · ${IND_QUAD_LABELS[comprasQuadQ] || `Q${comprasQuadQ}`}`;
      }
      return;
    }
    if (comprasPeriodo === "intervalo") return;
    if (!rotulo) return;
    if (periodoAplicado?.rotulo) {
      rotulo.textContent = `Período: ${periodoAplicado.rotulo}`;
      return;
    }
    syncComprasPeriodoUi();
  }

  function fillSelect(el, values, emptyLabel) {
    if (!el) return;
    const cur = el.value;
    el.innerHTML =
      `<option value="">${escHtml(emptyLabel)}</option>` +
      (values || [])
        .map((v) => {
          if (typeof v === "object" && v) {
            const val = String(v.value ?? v.codigo ?? "");
            const lab = String(v.label ?? v.nome ?? val);
            return `<option value="${escHtml(val)}">${escHtml(
              v.nome ? `${val} · ${lab}` : lab,
            )}</option>`;
          }
          return `<option value="${escHtml(v)}">${escHtml(v)}</option>`;
        })
        .join("");
    if (cur && Array.from(el.options).some((o) => o.value === cur)) {
      el.value = cur;
    }
  }

  async function carregarComprasFiltros() {
    const { res, body } = await api("/api/compras/filtros");
    if (!res.ok) return;
    const uasgs = (body.uasgs || []).map((u) => ({
      value: u.codigo,
      label: u.nome ? `${u.codigo} · ${u.nome}` : u.codigo,
      nome: u.nome,
      codigo: u.codigo,
    }));
    const uasgEl = $("compras-filtro-uasg");
    if (uasgEl) {
      const cur = uasgEl.value;
      uasgEl.innerHTML =
        '<option value="">Todas do escopo</option>' +
        uasgs
          .map(
            (u) =>
              `<option value="${escHtml(u.value)}">${escHtml(u.label)}</option>`,
          )
          .join("");
      if (cur) uasgEl.value = cur;
    }
    fillSelect($("compras-filtro-situacao"), body.situacoes || [], "Todas");
    multiSelectOf("#compras-filtro-modalidade")?.setOptions(
      (body.modalidades || []).map((m) => ({
        value: String(m.codigo),
        label: `${m.codigo} · ${m.nome}`,
      })),
    );
    comprasFiltrosCarregados = true;
  }

  function comprasFiltroParams() {
    const params = comprasPeriodoParams();
    const uasg = $("compras-filtro-uasg")?.value?.trim();
    const situacao = $("compras-filtro-situacao")?.value?.trim();
    const tipo = $("compras-filtro-tipo")?.value?.trim();
    const processo = $("compras-filtro-processo")?.value?.trim();
    const numero = $("compras-filtro-numero")?.value?.trim();
    const q = $("compras-filtro-q")?.value?.trim();
    const acompanhamento = $("compras-filtro-acompanhamento")?.value?.trim();
    const questionamento = $("compras-filtro-questionamento")?.value?.trim();
    if (uasg) params.set("codigo_uasg", uasg);
    if (situacao) params.set("situacao", situacao);
    if (tipo) params.set("material_ou_servico", tipo);
    if (processo) params.set("processo", processo);
    if (numero) params.set("numero", numero);
    if (q) params.set("q", q);
    if (
      acompanhamento === "minhas" ||
      acompanhamento === "sem" ||
      acompanhamento === "com" ||
      acompanhamento === "sem_resp"
    ) {
      params.set("acompanhamento", acompanhamento);
    }
    if (
      questionamento === "com" ||
      questionamento === "sem" ||
      questionamento === "enviado" ||
      questionamento === "respondido"
    ) {
      params.set("questionamento", questionamento);
    }
    (multiSelectOf("#compras-filtro-modalidade")?.getValues() || []).forEach(
      (cod) => {
        if (cod) params.append("modalidade_codigo", cod);
      },
    );
    params.set("page", String(Math.max(1, comprasPage || 1)));
    params.set("page_size", String(COMPRAS_PAGE_SIZE));
    if (comprasSortKey) {
      params.set("sort", comprasSortKey);
      params.set("sort_dir", comprasSortDir === "desc" ? "desc" : "asc");
    }
    return params;
  }

  function limparComprasFiltros() {
    const form = $("form-compras-busca");
    if (form) form.reset();
    multiSelectOf("#compras-filtro-modalidade")?.clear({ silent: true });
    comprasSortKey = null;
    comprasSortDir = "asc";
    comprasPage = 1;
  }

  function comprasMaxPage() {
    const size = Math.max(1, comprasPageSize || COMPRAS_PAGE_SIZE);
    return Math.max(1, Math.ceil((comprasTotal || 0) / size));
  }

  function syncComprasPager() {
    const pager = $("compras-pager");
    const label = $("compras-pager-label");
    const prev = $("compras-page-prev");
    const next = $("compras-page-next");
    if (!pager) return;
    const total = comprasTotal || 0;
    const size = Math.max(1, comprasPageSize || COMPRAS_PAGE_SIZE);
    const maxP = comprasMaxPage();
    if (comprasPage > maxP) comprasPage = maxP;
    const show = total > size;
    pager.hidden = !show;
    if (!show) return;
    const from = total === 0 ? 0 : (comprasPage - 1) * size + 1;
    const to = Math.min(total, comprasPage * size);
    if (label) {
      label.textContent = `${from}–${to} de ${total} · pág. ${comprasPage}/${maxP}`;
    }
    if (prev) prev.disabled = comprasPage <= 1;
    if (next) next.disabled = comprasPage >= maxP;
  }

  const COMPRAS_COLS = 9;
  let comprasModalId = null;
  let comprasModalAcompanhada = false;

  function markComprasSortHeaders() {
    document.querySelectorAll("#compras-tabela-head th.sortable").forEach((th) => {
      th.classList.toggle("sort-asc", th.dataset.sort === comprasSortKey && comprasSortDir === "asc");
      th.classList.toggle("sort-desc", th.dataset.sort === comprasSortKey && comprasSortDir === "desc");
    });
  }

  /** Marca discreta do responsável na grade: ícone eu × demais (nome no tooltip/modal). */
  const SVG_RESP_EU =
    '<svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true" focusable="false">' +
    '<path fill="currentColor" d="M8 7.75a2.75 2.75 0 1 0 0-5.5 2.75 2.75 0 0 0 0 5.5zm0 1.25c-2.9 0-5.5 1.48-5.5 3.3V14h11v-1.7c0-1.82-2.6-3.3-5.5-3.3z"/>' +
    "</svg>";
  const SVG_RESP_OUTRO =
    '<svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true" focusable="false">' +
    '<path fill="currentColor" fill-rule="evenodd" d="M8 2.5a2.25 2.25 0 1 0 0 4.5 2.25 2.25 0 0 0 0-4.5zM7 4.75a1 1 0 1 1 2 0 1 1 0 0 1-2 0zM8 9c-2.55 0-4.75 1.28-4.75 2.85V13.5h9.5v-1.65C12.75 10.28 10.55 9 8 9zm-3.4 2.85c.22-.7 1.55-1.6 3.4-1.6s3.18.9 3.4 1.6H4.6z"/>' +
    "</svg>";

  function pillResponsavel(obj) {
    const r = obj?.responsavel;
    if (!r || (!r.username && r.id == null)) return "";
    const minha = !!obj.acompanhada_por_mim;
    const title = minha
      ? "Você é o responsável"
      : `Responsável: ${r.username || r.id}`;
    const mod = minha ? "mark-acomp--eu" : "mark-acomp--outro";
    const svg = minha ? SVG_RESP_EU : SVG_RESP_OUTRO;
    return ` <span class="mark-acomp ${mod}" title="${escHtml(title)}" role="img" aria-label="${escHtml(title)}">${svg}</span>`;
  }

  const SVG_QUEST =
    '<svg viewBox="0 0 16 16" width="14" height="14" aria-hidden="true" focusable="false">' +
    '<path fill="currentColor" d="M8 1.5a6.5 6.5 0 1 0 0 13 6.5 6.5 0 0 0 0-13zM8 13a5 5 0 1 1 0-10 5 5 0 0 1 0 10zm0-2.1a.85.85 0 1 0 0 1.7.85.85 0 0 0 0-1.7zm.1-6.15c-1.35 0-2.25.8-2.25 1.85h1.3c0-.45.35-.75.95-.75.5 0 .9.28.9.75 0 .4-.2.6-.75.95l-.4.25c-.55.35-.9.8-.9 1.55v.35h1.3v-.25c0-.35.12-.55.55-.85l.4-.25c.85-.55 1.2-1.15 1.2-1.9 0-1.2-1-1.95-2.4-1.95z"/>' +
    "</svg>";

  function pillQuestionamento(obj) {
    const q = obj?.questionamento;
    if (!q || !q.status) return "";
    const respondido = q.status === "respondido";
    const title = respondido
      ? "Questionamento respondido pelo órgão"
      : "Questionamento enviado — aguardando resposta";
    const mod = respondido ? "mark-quest--respondido" : "mark-quest--enviado";
    return ` <span class="mark-quest ${mod}" title="${escHtml(title)}" role="img" aria-label="${escHtml(title)}">${SVG_QUEST}</span>`;
  }

  function metaResponsavel(obj) {
    const r = obj?.responsavel;
    if (!r) return "";
    if (obj.acompanhada_por_mim) return " · Você é o responsável";
    return ` · Responsável: ${r.username || r.id}`;
  }

  function metaQuestionamento(obj) {
    const q = obj?.questionamento;
    if (!q || !q.status) return "";
    if (q.status === "respondido") return " · Questionamento respondido";
    return " · Questionamento enviado";
  }

  function rotuloQuestionamento(q) {
    if (!q || !q.status) return "—";
    if (q.status === "respondido") return "Respondido";
    return "Enviado (aguardando)";
  }

  let comprasModalResponsavel = null;
  let comprasModalQuestionamento = null;
  let comprasAtualizandoApi = false;
  /** Após 429 (cooldown), o próximo clique envia ``forcar: true``. */
  let comprasAtualizarForcarProximo = false;

  function syncBtnComprasAtualizarApi() {
    const btn = $("btn-compras-atualizar-api");
    if (!btn) return;
    if (!comprasModalId || !isVisaoFilial()) {
      btn.hidden = true;
      return;
    }
    btn.hidden = false;
    btn.disabled = !!comprasAtualizandoApi;
    btn.textContent = comprasAtualizandoApi ? "Atualizando…" : "Atualizar da API";
  }

  function syncBtnComprasAcompanhar() {
    const btn = $("btn-compras-acompanhar");
    if (!btn) return;
    if (!comprasModalId || !isVisaoFilial()) {
      btn.hidden = true;
      return;
    }
    btn.hidden = false;
    btn.disabled = false;
    if (comprasModalAcompanhada) {
      btn.textContent = "Deixar de acompanhar";
      btn.classList.remove("btn-primary");
      btn.classList.add("btn-secondary");
      btn.title = "Deixa de ser o responsável desta contratação";
    } else {
      const outro = comprasModalResponsavel?.username;
      btn.textContent = "Assumir";
      btn.classList.add("btn-primary");
      btn.classList.remove("btn-secondary");
      btn.title = outro
        ? `Assume no lugar de ${outro} (1 responsável por contratação)`
        : "Assume o acompanhamento nesta filial (1 responsável — não altera permissões)";
    }
  }

  function syncBtnComprasQuestionamento() {
    const btn = $("btn-compras-questionamento");
    if (!btn) return;
    if (!comprasModalId || !isVisaoFilial()) {
      btn.hidden = true;
      return;
    }
    const q = comprasModalQuestionamento;
    const temResp = !!(comprasModalResponsavel || comprasModalAcompanhada);
    if (!temResp && !q) {
      btn.hidden = true;
      return;
    }
    btn.hidden = false;
    btn.disabled = false;
    if (!q) {
      btn.textContent = "Registrar questionamento";
      btn.title =
        "Registra questionamento ao órgão competente (exige responsável na filial)";
      return;
    }
    if (q.status === "enviado") {
      btn.textContent = "Marcar respondido";
      btn.title = "Registra que o órgão competente respondeu o questionamento";
      return;
    }
    // Respondido: ação secundária de correção (retirar).
    btn.textContent = "Retirar questionamento";
    btn.title = "Retira o registro de questionamento desta contratação";
  }

  function renderComprasTabela() {
    const tbody = $("tbody-contratacoes");
    if (!tbody) return;
    markComprasSortHeaders();
    if (!comprasLastItems.length) {
      tbody.innerHTML =
        `<tr><td colspan="${COMPRAS_COLS}" class="muted">Nenhuma contratação neste filtro. ` +
        "Ajuste o período/filtros ou sincronize via Coleta / Território.</td></tr>";
      return;
    }
    // Ordem vem do servidor (sort global antes da paginação).
    const items = comprasLastItems;
    tbody.innerHTML = items
      .map((c) => {
        const num = c.numero || c.id_compra || "—";
        const mod = c.modalidade_descricao || "";
        const numTitle = mod ? `${num} · ${mod}` : String(num);
        const uasgLabel = c.unidade_nome
          ? `${c.unidade_compradora} · ${c.unidade_nome}`
          : c.unidade_compradora || "—";
        const temResp = !!c.responsavel;
        const mark = pillResponsavel(c) + pillQuestionamento(c);
        // Objeto: filtro (q) + modal — fora da grade para liberar colunas operacionais.
        return `<tr data-id="${c.id}" class="${temResp ? "compras-row--acomp" : ""}" title="Ver detalhes — objeto no modal">
          <td class="col-num-compra" title="${escHtml(numTitle)}"><strong>${escHtml(num)}</strong>${
            mod ? ` <span class="pill-mod">${escHtml(mod)}</span>` : ""
          }${mark}</td>
          <td class="col-processo">${escHtml(c.processo || "—")}</td>
          <td class="col-uasg" title="${escHtml(uasgLabel)}">${escHtml(c.unidade_compradora || "—")}</td>
          <td class="col-num col-ano">${escHtml(c.ano || "—")}</td>
          <td class="col-situacao">${
            c.situacao
              ? `<span class="pill-sit">${escHtml(c.situacao)}</span>`
              : "—"
          }</td>
          <td class="col-num col-money">${escHtml(c.valor_total_estimado || "—")}</td>
          <td class="col-num col-money">${escHtml(c.valor_total_homologado || "—")}</td>
          <td class="col-pncp" title="${escHtml(
            [c.data_publicacao_pncp, c.numero_controle_pncp].filter(Boolean).join(" · ") || "",
          )}">${escHtml(fmtDataPncpDia(c.data_publicacao_pncp) || "—")}</td>
          <td class="col-tipo">${escHtml(comprasTipoLabel(c.tipos_item))}</td>
        </tr>`;
      })
      .join("");
    tbody.querySelectorAll("tr[data-id]").forEach((tr) => {
      tr.addEventListener("click", () => abrirDetalheCompra(tr.dataset.id));
    });
  }

  function dlPairs(el, pairs) {
    if (!el) return;
    el.innerHTML = pairs
      .filter(([, v]) => v != null && String(v).trim() !== "")
      .map(
        ([k, v]) =>
          `<dt>${escHtml(k)}</dt><dd>${
            k === "Link PNCP"
              ? `<a href="${escHtml(v)}" target="_blank" rel="noopener">Abrir no PNCP</a>`
              : escHtml(v)
          }</dd>`,
      )
      .join("");
  }

  async function abrirDetalheCompra(id) {
    const { res, body } = await api(`/api/compras/contratacoes/${id}`);
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao carregar detalhe.");
      return;
    }
    const dlg = $("modal-compras");
    comprasModalId = body.id || Number(id);
    comprasModalAcompanhada = !!body.acompanhada_por_mim;
    comprasModalResponsavel = body.responsavel || null;
    comprasModalQuestionamento = body.questionamento || null;
    syncBtnComprasAtualizarApi();
    syncBtnComprasAcompanhar();
    syncBtnComprasQuestionamento();
    $("modal-compras-titulo").textContent =
      body.numero_controle_pncp || body.numero || body.id_compra || "Detalhe";
    $("modal-compras-meta").textContent =
      `UASG ${body.unidade_compradora} · ${body.modalidade_descricao || "—"} · ${
        body.situacao || "—"
      }${metaResponsavel(body)}${metaQuestionamento(body)}`;
    dlPairs($("modal-compras-ident"), [
      ["Nº compra", body.numero],
      ["Modalidade", body.modalidade_descricao],
      ["Processo", body.processo],
      ["Ano", body.ano],
      ["Situação", body.situacao],
      ["Id compra", body.id_compra],
      [
        "Responsável",
        body.acompanhada_por_mim
          ? "Você"
          : body.responsavel?.username || "—",
      ],
      ["Questionamento", rotuloQuestionamento(body.questionamento)],
    ]);
    dlPairs($("modal-compras-prazos"), [
      ["Publicação PNCP", body.data_publicacao_pncp],
      ["Abertura propostas", body.data_abertura_proposta_pncp],
      ["Encerramento", body.data_encerramento_proposta_pncp],
      ["Valor estimado", body.valor_total_estimado],
      ["Valor homologado", body.valor_total_homologado],
      ["Coletado em", body.coletado_em],
    ]);
    dlPairs($("modal-compras-orgao"), [
      ["UASG", body.unidade_compradora],
      ["Unidade", body.unidade_nome],
    ]);
    dlPairs($("modal-compras-refs"), [
      ["Nº controle PNCP", body.numero_controle_pncp],
      ["Link PNCP", body.link_pncp],
      ["Tipo itens", comprasTipoLabel(body.tipos_item)],
    ]);
    $("modal-compras-objeto").textContent = body.objeto || "Sem objeto.";
    const nItens = body.itens?.length || 0;
    $("modal-compras-itens-meta").textContent = `${nItens} item(ns) sincronizado(s)`;
    const tbody = $("modal-compras-itens");
    if (!nItens) {
      tbody.innerHTML =
        '<tr><td colspan="6" class="muted">Sem itens sincronizados.</td></tr>';
    } else {
      tbody.innerHTML = body.itens
        .map((it) => {
          const resumo =
            (it.resultados || [])
              .map(
                (r) =>
                  `${r.nome_razao_social_fornecedor || r.ni_fornecedor || "—"}: ${
                    r.valor_total_homologado || "—"
                  }`,
              )
              .join("; ") || "—";
          const tipo =
            it.material_ou_servico_nome ||
            (it.material_ou_servico === "M"
              ? "Material"
              : it.material_ou_servico === "S"
                ? "Serviço"
                : "—");
          return `<tr>
            <td>${escHtml(it.numero_item_pncp ?? "—")}</td>
            <td title="${escHtml(it.descricao_resumida || "")}">${escHtml(
              (it.descricao_resumida || "—").slice(0, 120),
            )}</td>
            <td>${escHtml(tipo)}</td>
            <td>${escHtml(it.quantidade || "—")}</td>
            <td>${escHtml(it.valor_total || it.valor_unitario_estimado || "—")}</td>
            <td>${escHtml(resumo)}</td>
          </tr>`;
        })
        .join("");
    }
    if (dlg && typeof dlg.showModal === "function") dlg.showModal();
    else if (dlg) dlg.setAttribute("open", "");
  }

  function fecharModalCompras() {
    const dlg = $("modal-compras");
    comprasModalId = null;
    comprasModalAcompanhada = false;
    comprasModalResponsavel = null;
    comprasModalQuestionamento = null;
    comprasAtualizandoApi = false;
    syncBtnComprasAtualizarApi();
    syncBtnComprasAcompanhar();
    syncBtnComprasQuestionamento();
    if (!dlg) return;
    if (typeof dlg.close === "function") dlg.close();
    else dlg.removeAttribute("open");
  }

  function aplicarDetalheCompraNaLista(detalhe) {
    if (!detalhe?.id) return;
    const idx = comprasLastItems.findIndex((c) => c.id === detalhe.id);
    if (idx < 0) return;
    const prev = comprasLastItems[idx];
    comprasLastItems[idx] = {
      ...prev,
      numero: detalhe.numero ?? prev.numero,
      modalidade_descricao: detalhe.modalidade_descricao ?? prev.modalidade_descricao,
      processo: detalhe.processo ?? prev.processo,
      situacao: detalhe.situacao ?? prev.situacao,
      valor_total_estimado: detalhe.valor_total_estimado ?? prev.valor_total_estimado,
      valor_total_homologado: detalhe.valor_total_homologado ?? prev.valor_total_homologado,
      data_publicacao_pncp: detalhe.data_publicacao_pncp ?? prev.data_publicacao_pncp,
      numero_controle_pncp: detalhe.numero_controle_pncp ?? prev.numero_controle_pncp,
      total_itens: detalhe.total_itens ?? prev.total_itens,
      tipos_item: detalhe.tipos_item ?? prev.tipos_item,
      acompanhada_por_mim: detalhe.acompanhada_por_mim ?? prev.acompanhada_por_mim,
      responsavel: detalhe.responsavel ?? prev.responsavel,
      questionamento: detalhe.questionamento ?? prev.questionamento,
    };
    renderComprasTabela();
  }

  async function atualizarCompraDaApi({ forcar = false } = {}) {
    if (!comprasModalId || !isVisaoFilial() || comprasAtualizandoApi) return;
    const id = comprasModalId;
    const force = !!(forcar || comprasAtualizarForcarProximo);
    comprasAtualizarForcarProximo = false;
    comprasAtualizandoApi = true;
    syncBtnComprasAtualizarApi();
    flashUnidade("Atualizando contratação na API Compras.gov…");
    try {
      const { res, body } = await api(`/api/compras/contratacoes/${id}/atualizar`, {
        method: "POST",
        body: JSON.stringify({ forcar: force }),
      });
      if (!res.ok) {
        if (res.status === 429 && !force) {
          comprasAtualizarForcarProximo = true;
          flashUnidade(
            (typeof body?.detail === "string" ? body.detail : null) ||
              "Atualização recente — clique de novo para forçar.",
          );
          return;
        }
        flashUnidade(
          (typeof body?.detail === "string" ? body.detail : null) ||
            "Falha ao atualizar da API.",
        );
        return;
      }
      const sync = body.sync || {};
      const partes = [
        `${Number(sync.itens) || 0} item(ns)`,
        `${Number(sync.resultados) || 0} resultado(s)`,
      ];
      if (sync.coletado_em) partes.push(`coletado ${sync.coletado_em}`);
      flashUnidade(`Atualizado · ${partes.join(" · ")}`);
      if (body.detalhe) aplicarDetalheCompraNaLista(body.detalhe);
      await abrirDetalheCompra(id);
    } catch (err) {
      flashUnidade(err?.message || "Não foi possível atualizar da API.");
    } finally {
      comprasAtualizandoApi = false;
      syncBtnComprasAtualizarApi();
    }
  }

  function _atualizarDlCampo(ident, label, valor) {
    if (!ident) return;
    const dts = [...ident.querySelectorAll("dt")];
    const dt = dts.find((el) => el.textContent === label);
    if (dt && dt.nextElementSibling) {
      dt.nextElementSibling.textContent = valor;
    }
  }

  async function acaoQuestionamentoCompra() {
    if (!comprasModalId || !isVisaoFilial()) return;
    const btn = $("btn-compras-questionamento");
    const q = comprasModalQuestionamento;
    let method = "POST";
    let path = `/api/questionamento/contratacoes/${comprasModalId}`;
    if (q && q.status === "enviado") {
      path = `/api/questionamento/contratacoes/${comprasModalId}/responder`;
    } else if (q && q.status === "respondido") {
      if (
        !window.confirm(
          "Retirar o registro de questionamento desta contratação?",
        )
      ) {
        return;
      }
      method = "DELETE";
    } else if (!comprasModalResponsavel && !comprasModalAcompanhada) {
      flashUnidade(
        "Assuma o acompanhamento antes de registrar o questionamento.",
      );
      return;
    }
    if (btn) btn.disabled = true;
    const opts = { method };
    // Registrar: JSON vazio evita 422 com Content-Type application/json sem corpo.
    if (method === "POST" && !q) opts.body = "{}";
    const { res, body } = await api(path, opts);
    if (btn) btn.disabled = false;
    if (!res.ok) {
      flashUnidade(
        formatDetail(body?.detail) || "Falha ao atualizar questionamento.",
      );
      return;
    }
    const ativo = body?.ativo !== false && method !== "DELETE";
    comprasModalQuestionamento = ativo
      ? {
          id: body.id,
          status: body.status,
          referencia: body.referencia,
          enviado_em: body.enviado_em,
          respondido_em: body.respondido_em,
        }
      : null;
    syncBtnComprasQuestionamento();
    const item = comprasLastItems.find((c) => c.id === comprasModalId);
    if (item) item.questionamento = comprasModalQuestionamento;
    renderComprasTabela();
    const meta = $("modal-compras-meta");
    if (meta && meta.textContent) {
      meta.textContent = meta.textContent
        .replace(/\s·\sQuestionamento (enviado|respondido)$/i, "")
        .concat(metaQuestionamento({ questionamento: comprasModalQuestionamento }));
    }
    _atualizarDlCampo(
      $("modal-compras-ident"),
      "Questionamento",
      rotuloQuestionamento(comprasModalQuestionamento),
    );
    flashUnidade(
      !comprasModalQuestionamento
        ? "Questionamento retirado."
        : comprasModalQuestionamento.status === "respondido"
          ? "Questionamento marcado como respondido."
          : "Questionamento registrado como enviado.",
    );
  }

  async function toggleAcompanhamentoCompra() {
    if (!comprasModalId || !isVisaoFilial()) return;
    const btn = $("btn-compras-acompanhar");
    if (!comprasModalAcompanhada && comprasModalResponsavel?.username) {
      const nome = comprasModalResponsavel.username;
      if (
        !window.confirm(
          `«${nome}» deixa de ser responsável e você assume esta contratação?`,
        )
      ) {
        return;
      }
    }
    if (btn) btn.disabled = true;
    const method = comprasModalAcompanhada ? "DELETE" : "POST";
    const { res, body } = await api(
      `/api/acompanhamento/contratacoes/${comprasModalId}`,
      { method },
    );
    if (!res.ok) {
      if (btn) btn.disabled = false;
      flashUnidade(
        formatDetail(body?.detail) || "Falha ao atualizar acompanhamento.",
      );
      return;
    }
    comprasModalAcompanhada = !!body.ativo;
    comprasModalResponsavel = body.ativo
      ? body.responsavel || {
          id: state.me?.id,
          username: state.me?.username || "você",
        }
      : null;
    syncBtnComprasAcompanhar();
    syncBtnComprasQuestionamento();
    const item = comprasLastItems.find((c) => c.id === comprasModalId);
    if (item) {
      item.acompanhada_por_mim = comprasModalAcompanhada;
      item.responsavel = comprasModalResponsavel;
    }
    renderComprasTabela();
    const meta = $("modal-compras-meta");
    if (meta && meta.textContent) {
      meta.textContent = meta.textContent
        .replace(/\s·\s(Associada a você|Você acompanha|Você é o responsável|Responsável:.*)$/, "")
        .replace(/\s·\sQuestionamento (enviado|respondido)$/i, "")
        .concat(
          comprasModalAcompanhada
            ? " · Você é o responsável"
            : "",
        )
        .concat(metaQuestionamento({ questionamento: comprasModalQuestionamento }));
    }
    const ident = $("modal-compras-ident");
    if (ident) {
      // Atualiza linha Responsável no dl sem reabrir o modal.
      const dts = [...ident.querySelectorAll("dt")];
      const dtResp = dts.find((el) => el.textContent === "Responsável");
      if (dtResp && dtResp.nextElementSibling) {
        dtResp.nextElementSibling.textContent = comprasModalAcompanhada
          ? "Você"
          : "—";
      }
    }
    const de = body.transferido_de?.username;
    flashUnidade(
      comprasModalAcompanhada
        ? de
          ? `Você assumiu no lugar de «${de}».`
          : "Você é o responsável desta contratação."
        : "Você deixou de ser o responsável.",
    );
  }

  function comprasEscopoRotulo() {
    return (
      state.me?.escopo?.rotulo ||
      (state.me?.papel === "admin" ? "plataforma" : "")
    );
  }

  async function loadCompras() {
    if (!comprasFiltrosCarregados) {
      await carregarComprasFiltros();
    }
    syncComprasPeriodoUi();

    const params = comprasFiltroParams();
    const tbody = $("tbody-contratacoes");
    const meta = $("compras-consulta-meta");
    if (tbody) {
      tbody.innerHTML =
        `<tr><td colspan="${COMPRAS_COLS}" class="muted">Carregando…</td></tr>`;
    }
    const { res, body } = await api(`/api/compras/contratacoes?${params}`);
    if (!res.ok) {
      comprasLastItems = [];
      if (tbody) {
        tbody.innerHTML = `<tr><td colspan="${COMPRAS_COLS}" class="muted">${escHtml(
          formatDetail(body?.detail) || "Falha ao listar.",
        )}</td></tr>`;
      }
      if (meta) meta.textContent = "Consulta indisponível.";
      return;
    }
    comprasLastItems = body.items || [];
    comprasTotal = Number(body.total) || 0;
    comprasPageSize = Number(body.page_size || body.limit) || COMPRAS_PAGE_SIZE;
    comprasPage = Number(body.page) || comprasPage || 1;
    aplicarComprasPeriodoRotulo(body.periodo);
    const rotuloPeriodo = body.periodo?.rotulo
      ? ` · ${body.periodo.rotulo}`
      : "";
    const escopo = comprasEscopoRotulo();
    const rotuloEscopo = escopo ? ` · ${escopo}` : "";
    if (meta) {
      const size = Math.max(1, comprasPageSize);
      const from = comprasTotal === 0 ? 0 : (comprasPage - 1) * size + 1;
      const to = Math.min(comprasTotal, comprasPage * size);
      const faixa =
        comprasTotal === 0
          ? "0 registro(s)"
          : comprasTotal > size
            ? `Mostrando ${from}–${to} de ${comprasTotal}`
            : `${comprasTotal} registro(s)`;
      meta.textContent = `${faixa} · Compras.gov / PNCP${rotuloPeriodo}${rotuloEscopo}`;
    }
    syncComprasPager();
    renderComprasTabela();
  }

  function comprasIrPagina(nextPage) {
    const maxP = comprasMaxPage();
    const p = Math.max(1, Math.min(maxP, Number(nextPage) || 1));
    if (p === comprasPage && comprasLastItems.length) {
      /* ainda assim recarrega se veio de filtro com page reset */
    }
    comprasPage = p;
    loadCompras();
  }

  $("form-compras-busca")?.addEventListener("submit", (ev) => {
    ev.preventDefault();
    comprasPage = 1;
    loadCompras();
  });
  $("btn-compras-limpar")?.addEventListener("click", () => {
    limparComprasFiltros();
    loadCompras();
  });
  $("compras-page-prev")?.addEventListener("click", () => {
    if (comprasPage <= 1) return;
    comprasIrPagina(comprasPage - 1);
  });
  $("compras-page-next")?.addEventListener("click", () => {
    if (comprasPage >= comprasMaxPage()) return;
    comprasIrPagina(comprasPage + 1);
  });
  $("modal-compras-fechar")?.addEventListener("click", () => fecharModalCompras());
  $("btn-compras-atualizar-api")?.addEventListener("click", (ev) => {
    ev.preventDefault();
    ev.stopPropagation();
    // 2º clique durante cooldown (flash 429) → forçar.
    const forcar = !!ev.shiftKey;
    atualizarCompraDaApi({ forcar });
  });
  $("btn-compras-questionamento")?.addEventListener("click", (ev) => {
    ev.preventDefault();
    acaoQuestionamentoCompra();
  });

  $("btn-compras-acompanhar")?.addEventListener("click", (ev) => {
    ev.preventDefault();
    ev.stopPropagation();
    toggleAcompanhamentoCompra();
  });
  $("modal-compras")?.addEventListener("click", (ev) => {
    if (ev.target === $("modal-compras")) fecharModalCompras();
  });

  $("compras-periodo-toggle")?.addEventListener("click", (ev) => {
    const btn = ev.target.closest(".ind-periodo-btn");
    if (!btn) return;
    const next = btn.dataset.periodo;
    if (!COMPRAS_PERIODOS_OK.has(next)) return;
    if (next === comprasPeriodo && next !== "intervalo") return;
    comprasPeriodo = next;
    sessionStorage.setItem(COMPRAS_PERIODO_KEY, comprasPeriodo);
    if (comprasPeriodo === "quadrimestre") persistComprasQuad();
    syncComprasPeriodoUi();
    if (comprasPeriodo === "intervalo") return;
    comprasPage = 1;
    loadCompras();
  });
  $("compras-campo-data")?.addEventListener("change", () => {
    const next = ($("compras-campo-data")?.value || "").trim();
    if (!CAMPO_DATA_OK.has(next) || next === comprasCampoData) return;
    comprasCampoData = next;
    sessionStorage.setItem(COMPRAS_CAMPO_DATA_KEY, comprasCampoData);
    syncComprasPeriodoUi();
    if (comprasPeriodo === "intervalo") {
      const ini = $("compras-data-inicio")?.value;
      const fim = $("compras-data-fim")?.value;
      if (!ini || !fim) return;
    }
    comprasPage = 1;
    loadCompras();
  });
  $("form-compras-periodo-intervalo")?.addEventListener("submit", (ev) => {
    ev.preventDefault();
    const ini = $("compras-data-inicio")?.value;
    const fim = $("compras-data-fim")?.value;
    if (!ini || !fim) {
      flashUnidade("Informe data inicial e final.");
      return;
    }
    if (ini > fim) {
      flashUnidade("A data inicial não pode ser posterior à final.");
      return;
    }
    sessionStorage.setItem(COMPRAS_PERIODO_INI_KEY, ini);
    sessionStorage.setItem(COMPRAS_PERIODO_FIM_KEY, fim);
    comprasPeriodo = "intervalo";
    sessionStorage.setItem(COMPRAS_PERIODO_KEY, comprasPeriodo);
    syncComprasPeriodoUi();
    comprasPage = 1;
    loadCompras();
  });
  function aplicarComprasQuadERecarregar() {
    comprasPeriodo = "quadrimestre";
    sessionStorage.setItem(COMPRAS_PERIODO_KEY, comprasPeriodo);
    persistComprasQuad();
    syncComprasPeriodoUi();
    comprasPage = 1;
    loadCompras();
  }
  $("compras-quad-ano-prev")?.addEventListener("click", () => {
    comprasQuadAno -= 1;
    aplicarComprasQuadERecarregar();
  });
  $("compras-quad-ano-next")?.addEventListener("click", () => {
    comprasQuadAno += 1;
    aplicarComprasQuadERecarregar();
  });
  $("compras-quad-range")?.addEventListener("input", (ev) => {
    const v = Number(ev.target.value);
    if (v !== 1 && v !== 2 && v !== 3) return;
    comprasQuadQ = v;
    persistComprasQuad();
    syncComprasPeriodoUi();
  });
  $("compras-quad-range")?.addEventListener("change", (ev) => {
    const v = Number(ev.target.value);
    if (v !== 1 && v !== 2 && v !== 3) return;
    comprasQuadQ = v;
    aplicarComprasQuadERecarregar();
  });
  $("compras-tabela-head")?.addEventListener("click", (ev) => {
    const th = ev.target.closest("th.sortable");
    if (!th?.dataset.sort) return;
    const key = th.dataset.sort;
    if (comprasSortKey === key) {
      comprasSortDir = comprasSortDir === "asc" ? "desc" : "asc";
    } else {
      comprasSortKey = key;
      comprasSortDir = "asc";
    }
    comprasPage = 1;
    markComprasSortHeaders();
    loadCompras();
  });

  syncComprasPeriodoUi();

  let stateExecId = null;

  function rotuloStatusAgendamento(body) {
    const st = body?.status_operacional || "";
    const map = {
      inativo: "Agendamento desligado",
      ativo_sem_disparador:
        "Ativo, mas disparador off (defina COLETA_SCHEDULER=1 e reinicie)",
      aguardando_hora: "Aguardando horário de hoje",
      disparado_hoje: "Já disparou hoje",
      pendente_catchup: "Horário passou — próximo poll fará catch-up",
    };
    return map[st] || st || "—";
  }

  async function executarColetaUasg(codigoUasg, btn) {
    const codigo = String(codigoUasg || "").trim();
    if (!codigo) return;
    if (btn?.disabled) return;
    if (btn) btn.disabled = true;
    flashUnidade(`Coletando UASG ${codigo}…`);
    // periodo_dias omitido → servidor usa o Agendamento salvo
    const { res, body } = await api("/api/coleta/executar", {
      method: "POST",
      body: JSON.stringify({ codigo_uasg: codigo }),
    });
    if (!res.ok) {
      flashUnidade(body?.detail || `Falha na coleta da UASG ${codigo}.`);
      if (btn) btn.disabled = false;
      return;
    }
    flashUnidade(
      `Coleta #${body.id} · UASG ${codigo}: ${body.situacao} · ` +
        `${body.sequencias_http} HTTP · ${body.tarefas_ok} ok / ${body.tarefas_falha} falha`,
    );
    await loadColeta();
    if (body.id) await abrirExecucao(body.id);
  }

  async function loadColetaPlano() {
    // Sem query → período do Agendamento (fonte de verdade)
    const { res, body } = await api("/api/coleta/plano");
    const tbody = $("tbody-plano-uasg");
    if (!res.ok) {
      $("coleta-plano-resumo").textContent = body?.detail || "Falha ao planejar.";
      tbody.innerHTML = "";
      return;
    }
    $("coleta-plano-resumo").textContent =
      `${body.total_uasgs_unicas} UASG(s) única(s) · ` +
      `${body.total_vinculos_filial} vínculo(s) filial · ` +
      `economia dedupe: ${body.dedupe_economia} · ` +
      `${body.data_inicial} → ${body.data_final}`;
    if (!body.necessidades?.length) {
      tbody.innerHTML =
        '<tr><td colspan="5" class="muted">Nenhuma UASG monitorada. Ative no Território.</td></tr>';
      return;
    }
    tbody.innerHTML = body.necessidades
      .map((n) => {
        const filiais = (n.filiais_nomes || []).join(", ") || "—";
        const eco = n.filiais_count > 1 ? `${n.filiais_count - 1} evitada(s)` : "—";
        const codigo = escapeHtml(String(n.codigo_uasg || ""));
        return `<tr>
          <td>${codigo}</td>
          <td>${escapeHtml(n.nome_uasg || "—")}</td>
          <td>${escapeHtml(filiais)}</td>
          <td>${eco}</td>
          <td class="td-actions">
            <button type="button" class="btn btn-secondary btn-icon" data-coleta-uasg="${codigo}" title="Coletar esta UASG" aria-label="Coletar UASG ${codigo}">
              <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
                <path fill="currentColor" d="M8 1.5a6.5 6.5 0 0 0-5.7 3.4V3.25a.75.75 0 0 0-1.5 0v3.5c0 .41.34.75.75.75h3.5a.75.75 0 0 0 0-1.5H3.48A5 5 0 1 1 3 8a.75.75 0 0 0-1.5 0A6.5 6.5 0 1 0 8 1.5z"/>
              </svg>
            </button>
          </td>
        </tr>`;
      })
      .join("");
    tbody.querySelectorAll("[data-coleta-uasg]").forEach((btn) => {
      btn.addEventListener("click", () =>
        executarColetaUasg(btn.dataset.coletaUasg, btn),
      );
    });
  }

  async function loadColetaAgendamento() {
    const { res, body } = await api("/api/coleta/agendamento");
    if (!res.ok) return;
    $("ag-ativo").value = body.ativo ? "1" : "0";
    $("ag-hora").value = body.hora_local || "02:00";
    $("ag-dias").value = String(body.periodo_dias || 365);
    const disp = body.disparador || {};
    const modo =
      disp.modo === "scheduler"
        ? `scheduler on${disp.thread_viva ? "" : " (thread ainda não viva)"}`
        : "scheduler off";
    const ultimo = body.ultimo_disparo_chave
      ? `Último: ${body.ultimo_disparo_chave} (#${body.ultimo_execucao_id || "—"})`
      : "Último: nunca";
    const prox = body.proximo_alvo_local
      ? `Próximo alvo: ${String(body.proximo_alvo_local).replace("T", " ").slice(0, 16)}`
      : "Próximo alvo: —";
    const pc = body.pos_coleta || {};
    const orc = pc.orcamento || {};
    const ultPc = pc.ultimo || {};
    const orcTxt = orc.habilitado
      ? `pós-coleta lotes de ${orc.limit || 0} até ${orc.ate_hora || "06:00"} BRT` +
        ` (descanso ${Math.round(orc.descanso_sec || 0)}s)`
      : "pós-coleta off";
    let ultPcTxt = "fase 2: nunca";
    if (ultPc.terminado_em) {
      const quando = String(ultPc.terminado_em).replace("T", " ").slice(0, 19);
      ultPcTxt =
        `fase 2: ${ultPc.ok_count || 0} ok / ${ultPc.erros || 0} erro(s)` +
        ` · ${ultPc.motivo_parada || "—"} · ${quando}` +
        (ultPc.pendentes_restantes != null
          ? ` · restam ${ultPc.pendentes_restantes}`
          : "");
    }
    const fase4 = body.cadeia_noturna?.fase4_mercado_ia || {};
    const fase4Txt = fase4.habilitado
      ? ` · fase 4 IA: ${
          fase4.modo_noturno === "tempo"
            ? `drena até ${Math.round(fase4.max_sec || 0)}s`
            : `lote ${fase4.limit || 0}`
        }`
      : " · fase 4 IA: desligada";
    $("ag-meta").textContent =
      `${rotuloStatusAgendamento(body)} · Disparador: ${modo} · ` +
      `${ultimo} · ${prox} · fuso ${body.timezone || "America/Sao_Paulo"} · ` +
      `${orcTxt} · ${ultPcTxt}${fase4Txt}`;
  }

  async function loadColetaExecucoes() {
    const { res, body } = await api("/api/coleta/execucoes");
    const tbody = $("tbody-execucoes");
    if (!res.ok) {
      tbody.innerHTML = `<tr><td colspan="7" class="muted">${
        body?.detail || "Falha."
      }</td></tr>`;
      return;
    }
    if (!body.length) {
      tbody.innerHTML =
        '<tr><td colspan="7" class="muted">Nenhuma execução ainda.</td></tr>';
      return;
    }
    tbody.innerHTML = body
      .map(
        (e) => `<tr>
        <td>#${e.id}</td>
        <td>${e.origem}</td>
        <td>${e.situacao}</td>
        <td>${e.total_tarefas}</td>
        <td>${e.sequencias_http}</td>
        <td>${e.tarefas_ok} / ${e.tarefas_falha}</td>
        <td><button type="button" class="btn btn-secondary btn-sm" data-exec="${e.id}">Ver</button></td>
      </tr>`,
      )
      .join("");
    tbody.querySelectorAll("[data-exec]").forEach((btn) => {
      btn.addEventListener("click", () => abrirExecucao(btn.dataset.exec));
    });
  }

  async function loadColeta() {
    $("card-exec-detalhe").hidden = true;
    // Agendamento primeiro (fonte de verdade do período); depois plano/execuções.
    await loadColetaAgendamento();
    await Promise.all([loadColetaPlano(), loadColetaExecucoes()]);
  }

  async function abrirExecucao(id) {
    stateExecId = id;
    const { res, body } = await api(`/api/coleta/execucoes/${id}`);
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao abrir execução.");
      return;
    }
    $("card-exec-detalhe").hidden = false;
    $("exec-detalhe-titulo").textContent = `Execução #${body.id}`;
    $("exec-detalhe-meta").textContent =
      `${body.situacao} · ${body.data_inicial} → ${body.data_final} · ` +
      `${body.sequencias_http} sequência(s) HTTP`;
    $("btn-reprocessar").hidden = !(body.tarefas_falha > 0);
    const tbody = $("tbody-tarefas");
    tbody.innerHTML = (body.tarefas || [])
      .map((t) => {
        const filiais = (t.filiais?.nomes || []).join(", ") || "—";
        return `<tr>
          <td>${t.codigo_uasg}</td>
          <td>${filiais}</td>
          <td>${t.situacao}</td>
          <td>${t.tentativas}</td>
          <td>${t.erro ? String(t.erro).slice(0, 120) : "—"}</td>
        </tr>`;
      })
      .join("");
  }

  $("btn-coleta-refresh")?.addEventListener("click", () => loadColeta());
  $("btn-coleta-plano")?.addEventListener("click", () => loadColetaPlano());
  $("btn-fecha-exec")?.addEventListener("click", () => {
    $("card-exec-detalhe").hidden = true;
  });
  $("btn-coleta-executar")?.addEventListener("click", async () => {
    flashUnidade("Iniciando coleta…");
    // Sem periodo_dias → servidor aplica o Agendamento salvo
    const { res, body } = await api("/api/coleta/executar", {
      method: "POST",
      body: JSON.stringify({}),
    });
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha na coleta.");
      return;
    }
    flashUnidade(
      `Coleta #${body.id}: ${body.situacao} · ${body.sequencias_http} HTTP · ` +
        `${body.tarefas_ok} ok / ${body.tarefas_falha} falha`,
    );
    await loadColeta();
    if (body.id) await abrirExecucao(body.id);
  });
  $("btn-reprocessar")?.addEventListener("click", async () => {
    if (!stateExecId) return;
    const { res, body } = await api(
      `/api/coleta/execucoes/${stateExecId}/reprocessar`,
      { method: "POST" },
    );
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao reprocessar.");
      return;
    }
    flashUnidade(`Reprocesso: ${body.situacao}`);
    await loadColetaExecucoes();
    await abrirExecucao(body.id);
  });
  $("form-agendamento")?.addEventListener("submit", async (ev) => {
    ev.preventDefault();
    const { res, body } = await api("/api/coleta/agendamento", {
      method: "PUT",
      body: JSON.stringify({
        ativo: $("ag-ativo").value === "1",
        hora_local: $("ag-hora").value,
        periodo_dias: Number($("ag-dias").value),
      }),
    });
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao salvar agendamento.");
      return;
    }
    flashUnidade("Agendamento salvo.");
    await loadColetaAgendamento();
    await loadColetaPlano();
  });

  function renderEnriqJobStatus(job) {
    const el = $("enriq-job-status");
    if (!el) return;
    if (!job) {
      el.textContent = "Job manual: —";
      return;
    }
    if (job.running) {
      el.textContent =
        `Job manual em andamento · ${job.processados || 0}/${job.total || "?"} · ` +
        `atual ${job.atual || "…"}`;
      return;
    }
    const r = job.resultado;
    if (r && typeof r.total === "number") {
      el.textContent =
        `Último job manual · ${r.ok_count || 0} ok / ${r.erros || 0} erro(s) de ${r.total}` +
        (job.iniciado_em ? ` · ${String(job.iniciado_em).slice(0, 19)}` : "");
      return;
    }
    el.textContent =
      job.fase && job.fase !== "idle" ? `Job manual: ${job.fase}` : "Job manual: ocioso";
  }

  function renderEnriqPosColeta(orcamento, ultimo) {
    const el = $("enriq-pos-coleta-status");
    if (!el) return;
    const orc = orcamento || {};
    const u = ultimo || {};
    const orcTxt = orc.habilitado
      ? `Orçamento automático: lotes de ${orc.limit || 0} CNPJ após a coleta, ` +
        `com descanso de ${Math.round(orc.descanso_sec || 0)}s, até ${orc.ate_hora || "06:00"} BRT` +
        ` (${Math.round(orc.max_sec || 0)}s máx./lote)`
      : "Orçamento automático: desligado (CNPJ_PUBLICO_POS_COLETA_LIMIT=0)";
    if (!u.terminado_em) {
      el.textContent = `${orcTxt} · Última fase 2: nunca`;
      return;
    }
    const quando = String(u.terminado_em).replace("T", " ").slice(0, 19);
    const rest =
      u.pendentes_restantes != null ? ` · restam ${u.pendentes_restantes}` : "";
    const exe =
      u.execucao_coleta_id != null ? ` · coleta #${u.execucao_coleta_id}` : "";
    el.textContent =
      `${orcTxt} · Última fase 2: ${u.ok_count || 0} ok / ${u.erros || 0} erro(s)` +
      ` · ${u.motivo_parada || "—"} · ${quando}${exe}${rest}`;
  }

  function renderEnriqJobQsaStatus(job, orcamento, iaPronta) {
    const el = $("enriq-job-qsa-status");
    if (!el) return;
    const orc = orcamento || {};
    const orcTxt = orc.habilitado
      ? `Fase 3 auto: lotes de ${orc.limit || 0} após a fase 2` +
        ` (${Math.round(orc.max_sec || 0)}s máx. · intervalo ${Math.round(orc.intervalo_sec || 0)}s)`
      : "Fase 3 auto: desligada (QSA_CNPJ_JOB_LIMIT=0) · use o botão para lote manual";
    const iaTxt = iaPronta ? "IA ok" : "IA indisponível";
    if (!job) {
      el.textContent = `${orcTxt} · ${iaTxt}`;
      return;
    }
    if (job.running) {
      el.textContent =
        `Fase 3 QSA em andamento · ${job.processados || 0}/${job.total || "?"} · ` +
        `atual ${job.atual || "…"} · ${iaTxt}`;
      return;
    }
    const r = job.resultado;
    if (r && typeof r.total === "number") {
      const motivo = r.motivo_parada ? ` · ${r.motivo_parada}` : "";
      el.textContent =
        `${orcTxt} · Último lote: ${r.ok_count || 0} ok / ${r.erros || 0} erro(s) de ${r.total}` +
        `${motivo}` +
        (job.iniciado_em ? ` · ${String(job.iniciado_em).slice(0, 19)}` : "") +
        ` · ${iaTxt}`;
      return;
    }
    el.textContent =
      `${orcTxt} · job: ${job.fase && job.fase !== "idle" ? job.fase : "ocioso"} · ${iaTxt}`;
  }

  async function loadEnriquecimento() {
    const resumo = await api("/api/enriquecimento/resumo");
    if (resumo.res.ok) {
      $("kpi-cnpj-pendentes").textContent = String(resumo.body.cnpj_pendentes);
      $("kpi-cnpj-ok").textContent = String(resumo.body.cnpj_enriquecidos);
      $("kpi-ceps").textContent = String(resumo.body.ceps_cache);
      const qr = resumo.body.qsa_resolucao || {};
      const por = qr.por_status || {};
      if ($("kpi-qsa-resolucao")) {
        $("kpi-qsa-resolucao").textContent = String(qr.total || 0);
      }
      if ($("enriq-qsa-resolucao-status")) {
        $("enriq-qsa-resolucao-status").textContent =
          `Fila QSA→CNPJ: ${qr.total || 0} · pendente ${por.pendente || 0}` +
          ` · enriquecido ${por.enriquecido || 0}` +
          ` · falha ${por.falha || 0}` +
          ` · ambíguo ${por.ambiguo || 0}`;
      }
      renderEnriqJobStatus(resumo.body.job);
      renderEnriqPosColeta(
        resumo.body.orcamento_pos_coleta,
        resumo.body.ultimo_pos_coleta,
      );
      renderEnriqJobQsaStatus(
        resumo.body.job_qsa,
        resumo.body.orcamento_qsa,
        !!resumo.body.ia_pronta_qsa,
      );
      const btnQsa = $("btn-enriq-job-qsa");
      if (btnQsa) {
        btnQsa.disabled = !resumo.body.ia_pronta_qsa || !!resumo.body.job_qsa?.running;
      }
    }
    const pend = await api("/api/enriquecimento/pendentes?limit=50");
    const tbody = $("tbody-pendentes-cnpj");
    if (!pend.res.ok) {
      tbody.innerHTML = `<tr><td colspan="4" class="muted">${
        pend.body?.detail || "Falha."
      }</td></tr>`;
      return;
    }
    if (!pend.body.length) {
      tbody.innerHTML =
        '<tr><td colspan="4" class="muted">Nenhum CNPJ pendente.</td></tr>';
      return;
    }
    tbody.innerHTML = pend.body
      .map((p) => {
        const ni = String(p.ni || "");
        const erro = p.cnpj_ultimo_erro
          ? escapeHtml(String(p.cnpj_ultimo_erro).slice(0, 80))
          : "—";
        return `<tr>
        <td>${escapeHtml(ni)}</td>
        <td>${escapeHtml(p.razao_social || "—")}</td>
        <td>${erro}</td>
        <td class="td-actions">
          <button type="button" class="btn btn-secondary btn-icon" data-enriq-ni="${escapeHtml(ni)}" title="Enriquecer" aria-label="Enriquecer ${escapeHtml(ni)}">
            <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
              <path fill="currentColor" d="M8 1.5a6.5 6.5 0 0 0-5.7 3.4V3.25a.75.75 0 0 0-1.5 0v3.5c0 .41.34.75.75.75h3.5a.75.75 0 0 0 0-1.5H3.48A5 5 0 1 1 3 8a.75.75 0 0 0-1.5 0A6.5 6.5 0 1 0 8 1.5z"/>
            </svg>
          </button>
        </td>
      </tr>`;
      })
      .join("");

    tbody.querySelectorAll("[data-enriq-ni]").forEach((btn) => {
      btn.addEventListener("click", async () => {
        const ni = btn.dataset.enriqNi;
        if (!ni || btn.disabled) return;
        btn.disabled = true;
        flashUnidade(`Enriquecendo ${ni}…`);
        const { res, body } = await api("/api/enriquecimento/cnpj", {
          method: "POST",
          body: JSON.stringify({ cnpj: ni, forcar: true }),
        });
        if (!res.ok) {
          flashUnidade(body?.detail || `Falha ao enriquecer ${ni}.`);
          btn.disabled = false;
          return;
        }
        flashUnidade(
          body.cache
            ? `Cache · ${ni} · fonte ${body.fonte_cnpj || "—"}`
            : `OK · ${ni} · ${body.razao_social || body.fonte_cnpj || ""}`,
        );
        await loadEnriquecimento();
      });
    });
  }

  $("btn-enriq-refresh")?.addEventListener("click", () => loadEnriquecimento());
  $("btn-enriq-job")?.addEventListener("click", async () => {
    const btn = $("btn-enriq-job");
    if (btn?.disabled) return;
    if (btn) btn.disabled = true;
    flashUnidade("Processando pendentes…");
    renderEnriqJobStatus({ running: true, processados: 0, total: "…", atual: "…" });
    try {
      const { res, body } = await api("/api/enriquecimento/job/pendentes", {
        method: "POST",
      });
      if (!res.ok) {
        flashUnidade(body?.detail || "Falha no job.");
        return;
      }
      flashUnidade(
        `Job: ${body.ok_count || 0} ok / ${body.erros || 0} erro(s) de ${body.total || 0}`,
      );
    } finally {
      if (btn) btn.disabled = false;
      await loadEnriquecimento();
    }
  });
  $("btn-enriq-job-qsa")?.addEventListener("click", async () => {
    const btn = $("btn-enriq-job-qsa");
    if (btn?.disabled) return;
    if (btn) btn.disabled = true;
    flashUnidade("Processando fila QSA→CNPJ…");
    renderEnriqJobQsaStatus(
      { running: true, processados: 0, total: "…", atual: "…" },
      null,
      true,
    );
    try {
      const { res, body } = await api("/api/enriquecimento/job/qsa", {
        method: "POST",
      });
      if (!res.ok) {
        flashUnidade(body?.detail || "Falha no job QSA.");
        return;
      }
      if (body.motivo_parada === "sem_ia") {
        flashUnidade(body.erro || "Configure um provedor de IA em Operação/Setup.");
        return;
      }
      flashUnidade(
        `QSA: ${body.ok_count || 0} ok / ${body.erros || 0} erro(s) de ${body.total || 0}` +
          (body.motivo_parada ? ` · ${body.motivo_parada}` : ""),
      );
    } finally {
      if (btn) btn.disabled = false;
      await loadEnriquecimento();
    }
  });
  $("form-enriq-cnpj")?.addEventListener("submit", async (ev) => {
    ev.preventDefault();
    const { res, body } = await api("/api/enriquecimento/cnpj", {
      method: "POST",
      body: JSON.stringify({ cnpj: $("enriq-cnpj").value, forcar: false }),
    });
    const el = $("enriq-cnpj-result");
    if (!res.ok) {
      el.textContent = body?.detail || "Falha.";
      return;
    }
    el.textContent = body.cache
      ? `Cache · fonte ${body.fonte_cnpj}`
      : `OK · fonte ${body.fonte_cnpj} · ${body.razao_social || ""}`;
    await loadEnriquecimento();
  });
  $("form-enriq-cep")?.addEventListener("submit", async (ev) => {
    ev.preventDefault();
    const { res, body } = await api("/api/enriquecimento/cep", {
      method: "POST",
      body: JSON.stringify({ cep: $("enriq-cep").value }),
    });
    const el = $("enriq-cep-result");
    if (!res.ok) {
      el.textContent = body?.detail || "Falha.";
      return;
    }
    el.textContent =
      `${body.cache ? "Cache" : "OK"} · ${body.fonte_cep} · ` +
      `${body.municipio || "—"}/${body.uf || "—"}` +
      (body.codigo_municipio_ibge ? ` · IBGE ${body.codigo_municipio_ibge}` : "");
    await loadEnriquecimento();
  });

  async function loadOpsAcesso() {
    const meta = $("ops-acesso-meta");
    const btn = $("btn-ops-acesso-toggle");
    if (!meta || !btn) return;
    if (!state.me?.permissoes?.admin) {
      if ($("card-ops-acesso")) $("card-ops-acesso").hidden = true;
      return;
    }
    const { res, body } = await api("/api/ops/acesso");
    if (!res.ok) {
      meta.textContent = body?.detail || "Falha ao carregar modo de acesso.";
      return;
    }
    btn.textContent = body.restrito ? "Liberar acesso" : "Ativar restrição";
    btn.classList.toggle("btn-primary", !body.restrito);
    btn.classList.toggle("btn-secondary", !!body.restrito);
    meta.textContent = body.restrito
      ? `Restrito · ${body.mensagem}` +
        (body.atualizado_em
          ? ` · desde ${String(body.atualizado_em).replace("T", " ").slice(0, 19)}`
          : "")
      : "Acesso normal — consulta e admin podem entrar.";
    await refreshAcessoRestritoBanner();
  }

  async function loadMailStatus() {
    const el = $("ops-mail-status");
    if (!el) return;
    const { res, body } = await api("/api/mail/status");
    if (!res.ok) {
      el.textContent = body?.detail || "Não foi possível ler o envio de e-mail.";
      return;
    }
    el.textContent = body.pronto
      ? `Pronto · ${body.mailer} · remetente ${body.remetente_nome} <${body.remetente}>`
      : `Não configurado · remetente ${body.remetente || "—"}`;
  }

  const IA_MODELO_SUGESTAO = {
    openai: "gpt-4o-mini",
    deepseek: "deepseek-chat",
    gemini: "gemini-2.0-flash",
    anthropic: "claude-3-5-haiku-latest",
    groq: "llama-3.3-70b-versatile",
    mistral: "mistral-small-latest",
    xai: "grok-2-latest",
    openrouter: "openai/gpt-4o-mini",
    together: "meta-llama/Meta-Llama-3.1-8B-Instruct-Turbo",
    perplexity: "sonar",
    openai_compatible: "gpt-4o-mini",
  };

  async function loadOpsIa() {
    const tb = $("tbody-ops-ia");
    const msg = $("ops-ia-msg");
    if (!tb) return;
    const { res, body } = await api("/api/sistema/ia-provedores");
    if (!res.ok) {
      tb.innerHTML = `<tr><td colspan="7" class="muted">${escHtml(
        body?.detail || "Falha ao carregar provedores.",
      )}</td></tr>`;
      return;
    }
    const items = body.items || [];
    if (msg && body.aviso_custo) msg.textContent = body.aviso_custo;
    if (!items.length) {
      tb.innerHTML =
        '<tr><td colspan="7" class="muted">Nenhum provedor cadastrado.</td></tr>';
      return;
    }
    tb.innerHTML = items
      .map(
        (r) => `<tr>
        <td class="mono">${escHtml(String(r.prioridade ?? ""))}</td>
        <td>${escHtml(r.nome || "—")}</td>
        <td>${escHtml(r.provedor || "—")}</td>
        <td class="mono">${escHtml(r.modelo || "—")}</td>
        <td class="mono">${escHtml(r.api_key_mascara || "—")}</td>
        <td>${r.ativo ? "Ativo" : "Inativo"}${
          r.ultimo_teste_ok === true
            ? " · teste OK"
            : r.ultimo_teste_ok === false
              ? " · teste falhou"
              : ""
        }</td>
        <td>
          <button type="button" class="btn btn-secondary btn-sm" data-ia-edit="${r.id}">Editar</button>
          <button type="button" class="btn btn-secondary btn-sm" data-ia-test="${r.id}">Testar</button>
          <button type="button" class="btn btn-secondary btn-sm" data-ia-del="${r.id}">Excluir</button>
        </td>
      </tr>`,
      )
      .join("");
    tb.querySelectorAll("[data-ia-edit]").forEach((btn) => {
      btn.addEventListener("click", async () => {
        const id = btn.dataset.iaEdit;
        const row = items.find((x) => String(x.id) === String(id));
        if (!row) return;
        $("ops-ia-id").value = String(row.id);
        $("ops-ia-nome").value = row.nome || "";
        $("ops-ia-provedor").value = row.provedor || "openai";
        $("ops-ia-modelo").value = row.modelo || "";
        $("ops-ia-prioridade").value = String(row.prioridade ?? 100);
        $("ops-ia-base-url").value = row.base_url || "";
        $("ops-ia-api-key").value = "";
        $("ops-ia-key-label").textContent = "API key (deixe vazio p/ manter)";
        $("btn-ops-ia-salvar").textContent = "Salvar";
        $("btn-ops-ia-cancelar").hidden = false;
      });
    });
    tb.querySelectorAll("[data-ia-test]").forEach((btn) => {
      btn.addEventListener("click", async () => {
        const id = btn.dataset.iaTest;
        btn.disabled = true;
        const r = await api(`/api/sistema/ia-provedores/${id}/testar`, {
          method: "POST",
          body: "{}",
        });
        btn.disabled = false;
        flashUnidade(r.body?.mensagem || (r.res.ok ? "Teste OK" : "Falha no teste"));
        await loadOpsIa();
      });
    });
    tb.querySelectorAll("[data-ia-del]").forEach((btn) => {
      btn.addEventListener("click", async () => {
        if (!window.confirm("Excluir este provedor de IA?")) return;
        const id = btn.dataset.iaDel;
        await api(`/api/sistema/ia-provedores/${id}`, { method: "DELETE" });
        await loadOpsIa();
      });
    });
  }

  function resetOpsIaForm() {
    $("ops-ia-id").value = "";
    $("ops-ia-nome").value = "";
    $("ops-ia-provedor").value = "openai";
    $("ops-ia-modelo").value = IA_MODELO_SUGESTAO.openai || "";
    $("ops-ia-prioridade").value = "100";
    $("ops-ia-base-url").value = "";
    $("ops-ia-api-key").value = "";
    $("ops-ia-key-label").textContent = "API key *";
    $("btn-ops-ia-salvar").textContent = "Adicionar";
    $("btn-ops-ia-cancelar").hidden = true;
  }

  $("ops-ia-provedor")?.addEventListener("change", () => {
    const sug = IA_MODELO_SUGESTAO[$("ops-ia-provedor").value];
    if (sug && !$("ops-ia-modelo").value) $("ops-ia-modelo").value = sug;
  });

  $("btn-ops-ia-cancelar")?.addEventListener("click", () => resetOpsIaForm());

  $("form-ops-ia")?.addEventListener("submit", async (ev) => {
    ev.preventDefault();
    const id = $("ops-ia-id").value.trim();
    const payload = {
      nome: $("ops-ia-nome").value.trim(),
      provedor: $("ops-ia-provedor").value,
      modelo: $("ops-ia-modelo").value.trim() || null,
      prioridade: Number($("ops-ia-prioridade").value || 100),
      base_url: $("ops-ia-base-url").value.trim() || null,
      ativo: true,
    };
    const key = $("ops-ia-api-key").value.trim();
    if (!id && !key) {
      flashUnidade("Informe a API key.");
      return;
    }
    if (key) payload.api_key = key;
    const { res, body } = id
      ? await api(`/api/sistema/ia-provedores/${id}`, {
          method: "PATCH",
          body: JSON.stringify(payload),
        })
      : await api("/api/sistema/ia-provedores", {
          method: "POST",
          body: JSON.stringify(payload),
        });
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao salvar provedor.");
      return;
    }
    resetOpsIaForm();
    await loadOpsIa();
    flashUnidade("Provedor de IA salvo.");
  });

  async function loadOperacao() {
    await loadMailStatus();
    await loadOpsIa();
    const info = await api("/api/ops/info");
    if (info.res.ok) {
      const b = info.body;
      $("ops-info").textContent =
        `v${b.version} · fase ${b.fase} · analytics ${b.analytics} · ` +
        `Power BI: ${b.power_bi ? "ON (inválido)" : "off"}`;
    }
    await loadOpsAcesso();
    const pr = await api("/api/ops/prontidao");
    if (!pr.res.ok) {
      $("ops-pronto").textContent = pr.body?.detail || "Falha ao avaliar prontidão.";
      return;
    }
    $("ops-pronto").textContent = pr.body.pronto_app
      ? "App pronto nos checks automáticos — conclua os manuais na VM."
      : "App ainda incompleto nos checks automáticos.";
    $("tbody-ops-auto").innerHTML = (pr.body.itens || [])
      .map(
        (i) => `<tr>
          <td>${i.titulo}</td>
          <td>${i.ok ? "OK" : "Pendente"}</td>
          <td>${i.detalhe || "—"}</td>
        </tr>`,
      )
      .join("");
    $("tbody-ops-manual").innerHTML = (pr.body.manuais || [])
      .map(
        (i) => `<tr>
          <td>${i.titulo}</td>
          <td><code>${i.detalhe || "—"}</code></td>
        </tr>`,
      )
      .join("");

    const rm = await api("/api/ops/roadmap");
    if (rm.res.ok && $("tbody-roadmap")) {
      $("tbody-roadmap").innerHTML = (rm.body.itens || [])
        .map(
          (i) => `<tr>
          <td>${i.titulo}</td>
          <td>${i.status}</td>
          <td>${i.nota || "—"}</td>
        </tr>`,
        )
        .join("");
    }
  }

  $("btn-ops-acesso-toggle")?.addEventListener("click", async () => {
    if (!state.me?.permissoes?.admin) return;
    const cur = await api("/api/ops/acesso");
    if (!cur.res.ok) {
      flashUnidade(cur.body?.detail || "Falha ao ler modo de acesso.");
      return;
    }
    const next = !cur.body.restrito;
    const { res, body } = await api("/api/ops/acesso", {
      method: "PUT",
      body: JSON.stringify({
        restrito: next,
        mensagem: next
          ? "Sistema em janela operacional (coleta/enriquecimento). Acesso liberado apenas para administradores."
          : undefined,
      }),
    });
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao alterar acesso.");
      return;
    }
    flashUnidade(
      next
        ? `Acesso restrito ativado` +
          (body.sessoes_nao_admin_encerradas
            ? ` · ${body.sessoes_nao_admin_encerradas} sessão(ões) encerrada(s)`
            : "")
        : "Acesso liberado para todos os usuários ativos.",
    );
    await loadOpsAcesso();
  });

  async function loadAlertas() {
    const av = await api("/api/alertas/avaliacao");
    if (av.res.ok) {
      const d = av.body.disparados || [];
      const ok = av.body.ok || [];
      $("alertas-resumo").textContent = d.length
        ? `${d.length} alerta(s) disparado(s) · ${ok.length} ok`
        : `Nenhum alerta disparado · ${ok.length} regra(s) ok`;
      const rows = [...d, ...ok];
      $("tbody-alertas").innerHTML = rows.length
        ? rows
            .map(
              (a) => `<tr>
            <td>${a.nome}</td>
            <td>${a.severidade}</td>
            <td>${a.valor}</td>
            <td>${a.operador} ${a.limiar}</td>
            <td>${a.disparado ? "Disparado" : "OK"}</td>
          </tr>`,
            )
            .join("")
        : '<tr><td colspan="5" class="muted">Sem regras ativas.</td></tr>';
    }
    const rg = await api("/api/alertas/regras");
    if (rg.res.ok) {
      $("tbody-alerta-regras").innerHTML = (rg.body || [])
        .map(
          (r) => `<tr>
          <td>${r.chave}</td>
          <td>${r.metrica}</td>
          <td>${r.limiar}</td>
          <td>${r.ativo ? "sim" : "não"}</td>
          <td>
            <button type="button" class="btn btn-secondary btn-sm" data-toggle-alerta="${r.id}" data-ativo="${r.ativo ? "1" : "0"}">
              ${r.ativo ? "Desativar" : "Ativar"}
            </button>
          </td>
        </tr>`,
        )
        .join("");
      $("tbody-alerta-regras").querySelectorAll("[data-toggle-alerta]").forEach((btn) => {
        btn.addEventListener("click", async () => {
          const ativo = btn.dataset.ativo === "1" ? false : true;
          const r = await api(`/api/alertas/regras/${btn.dataset.toggleAlerta}`, {
            method: "PATCH",
            body: JSON.stringify({ ativo }),
          });
          if (!r.res.ok) {
            flashUnidade(r.body?.detail || "Somente admin altera regras.");
            return;
          }
          await loadAlertas();
        });
      });
    }
  }

  $("btn-alertas-refresh")?.addEventListener("click", () => loadAlertas());

  $("form-mail-teste")?.addEventListener("submit", async (ev) => {
    ev.preventDefault();
    const destino = $("mail-teste-destino").value.trim();
    const resultado = $("ops-mail-resultado");
    const btn = $("btn-mail-teste");
    if (btn) btn.disabled = true;
    const { res, body } = await api("/api/mail/teste", {
      method: "POST",
      body: JSON.stringify({ destino }),
    });
    if (btn) btn.disabled = false;
    if (resultado) {
      resultado.hidden = false;
      if (!res.ok) {
        resultado.textContent = body?.detail || "Falha ao enviar o teste.";
      } else if (body.enviado) {
        resultado.textContent = `Teste enviado para ${body.destino} · remetente ${body.remetente}.`;
      } else {
        resultado.textContent = `Teste não enviado (${body.motivo || "falha_envio"}).`;
      }
    }
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao enviar o teste de e-mail.");
      return;
    }
    flashUnidade(
      body.enviado
        ? `E-mail de teste enviado para ${body.destino}.`
        : `E-mail de teste não enviado (${body.motivo || "falha_envio"}).`,
    );
  });

  $("btn-ops-refresh")?.addEventListener("click", () => loadOperacao());
  $("btn-ops-backup")?.addEventListener("click", async () => {
    const { res, body } = await api("/api/ops/backup", {
      method: "POST",
      body: JSON.stringify({ label: "ui", manter: 14 }),
    });
    if (!res.ok) {
      flashUnidade(body?.detail || "Backup restrito a admin ou falhou.");
      return;
    }
    flashUnidade(`Backup criado: ${body.pasta}`);
    await loadOperacao();
  });

  // —— Backlog (melhorias BLG-) ——
  function canWriteBacklog() {
    return !!(state.me && state.me.permissoes && state.me.permissoes.admin);
  }

  function formatDateTimeBlg(value) {
    if (!value) return "—";
    const raw = String(value).replace("T", " ").trim();
    const m = raw.match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/);
    if (!m) return escapeHtml(raw);
    return `${m[3]}/${m[2]}/${m[1]} ${m[4]}:${m[5]}`;
  }

  function toDatetimeLocalValue(value) {
    if (!value) return "";
    const raw = String(value).replace("T", " ").trim();
    const m = raw.match(/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})/);
    return m ? `${m[1]}T${m[2]}` : "";
  }

  function fromDatetimeLocalValue(value) {
    if (!value) return null;
    return String(value).replace("T", " ").slice(0, 16);
  }

  async function loadBacklog() {
    const canWrite = canWriteBacklog();
    const cardNovo = $("card-backlog-novo");
    const thAcoes = $("th-blg-acoes");
    if (cardNovo) cardNovo.hidden = !canWrite;
    if (thAcoes) thAcoes.hidden = !canWrite;

    const q = ($("blg-q")?.value || "").trim();
    const situacao = $("blg-situacao")?.value || "todos";
    const params = new URLSearchParams();
    if (q) params.set("q", q);
    if (situacao) params.set("situacao", situacao);
    const qs = params.toString();
    const { res, body } = await api(`/api/backlog${qs ? `?${qs}` : ""}`);
    const tbody = $("tbody-backlog");
    const stats = $("blg-stats");
    if (!res.ok) {
      if (stats) stats.textContent = formatDetail(body?.detail) || "Falha ao carregar backlog.";
      if (tbody) {
        tbody.innerHTML = `<tr><td colspan="${canWrite ? 7 : 6}" class="muted">Não foi possível carregar.</td></tr>`;
      }
      return;
    }
    const rows = body.data || [];
    if (stats) {
      stats.textContent = `${body.total ?? rows.length} item(ns) · ${body.abertos ?? 0} aberto(s) · ${body.concluidos ?? 0} concluído(s)`;
    }
    if (!tbody) return;
    if (!rows.length) {
      tbody.innerHTML = `<tr><td colspan="${canWrite ? 7 : 6}" class="muted" style="padding:1.25rem">Nenhuma tarefa neste filtro.${canWrite ? " Lance a primeira acima." : ""}</td></tr>`;
      return;
    }
    tbody.innerHTML = rows
      .map((r) => {
        const aberto = r.situacao === "ABERTO";
        const pill = aberto
          ? `<span class="badge badge-matriz">ABERTO</span>`
          : `<span class="badge badge-filial">CONCLUIDO</span>`;
        const obs = r.observacao_conclusao
          ? escapeHtml(r.observacao_conclusao)
          : `<span class="muted">—</span>`;
        let acoes = "";
        if (canWrite) {
          if (aberto) {
            acoes = `
              <button type="button" class="btn btn-primary btn-sm" data-blg-concluir="${r.id}" data-blg-inicio="${escapeHtml(r.inicio_em || "")}">Concluir</button>
              <button type="button" class="btn btn-secondary btn-sm" data-blg-excluir="${r.id}">Excluir</button>`;
          } else {
            acoes = `
              <button type="button" class="btn btn-secondary btn-sm" data-blg-reabrir="${r.id}">Reabrir</button>
              <button type="button" class="btn btn-secondary btn-sm" data-blg-excluir="${r.id}">Excluir</button>`;
          }
        }
        return `<tr>
          <td><code>${escapeHtml(r.codigo)}</code></td>
          <td>${escapeHtml(r.tarefa)}</td>
          <td>${formatDateTimeBlg(r.inicio_em)}</td>
          <td>${formatDateTimeBlg(r.fim_em)}</td>
          <td>${obs}</td>
          <td>${pill}</td>
          ${canWrite ? `<td><div style="display:flex;gap:0.35rem;flex-wrap:wrap">${acoes}</div></td>` : ""}
        </tr>`;
      })
      .join("");

    tbody.querySelectorAll("[data-blg-concluir]").forEach((btn) => {
      btn.addEventListener("click", async () => {
        const id = Number(btn.dataset.blgConcluir);
        const obs = window.prompt("Observação da conclusão (como ficou / o que foi feito):", "") ?? "";
        const fimDefault = new Date();
        const pad = (n) => String(n).padStart(2, "0");
        const sugestao = `${fimDefault.getFullYear()}-${pad(fimDefault.getMonth() + 1)}-${pad(fimDefault.getDate())}T${pad(fimDefault.getHours())}:${pad(fimDefault.getMinutes())}`;
        const fimLocal = window.prompt("Data/hora de fim (AAAA-MM-DDTHH:MM):", sugestao);
        if (fimLocal === null) return;
        const fim = fromDatetimeLocalValue(fimLocal);
        if (!fim) {
          flashUnidade("Informe a data/hora de fim.");
          return;
        }
        const { res: r2, body: b2 } = await api(`/api/backlog/${id}/concluir`, {
          method: "POST",
          body: JSON.stringify({
            fim_em: fim,
            observacao_conclusao: obs.trim() || null,
          }),
        });
        if (!r2.ok) {
          flashUnidade(b2?.detail || "Falha ao concluir.");
          return;
        }
        await loadBacklog();
      });
    });
    tbody.querySelectorAll("[data-blg-reabrir]").forEach((btn) => {
      btn.addEventListener("click", async () => {
        const id = Number(btn.dataset.blgReabrir);
        const { res: r2, body: b2 } = await api(`/api/backlog/${id}/reabrir`, {
          method: "POST",
          body: "{}",
        });
        if (!r2.ok) {
          flashUnidade(b2?.detail || "Falha ao reabrir.");
          return;
        }
        await loadBacklog();
      });
    });
    tbody.querySelectorAll("[data-blg-excluir]").forEach((btn) => {
      btn.addEventListener("click", async () => {
        if (!window.confirm("Excluir este item do backlog?")) return;
        const id = Number(btn.dataset.blgExcluir);
        const { res: r2, body: b2 } = await api(`/api/backlog/${id}`, { method: "DELETE" });
        if (!r2.ok) {
          flashUnidade(b2?.detail || "Falha ao excluir.");
          return;
        }
        await loadBacklog();
      });
    });
  }

  $("btn-backlog-refresh")?.addEventListener("click", () => loadBacklog());
  $("form-backlog-filtro")?.addEventListener("submit", (ev) => {
    ev.preventDefault();
    loadBacklog();
  });
  $("form-backlog-novo")?.addEventListener("submit", async (ev) => {
    ev.preventDefault();
    if (!canWriteBacklog()) return;
    const tarefa = ($("blg-tarefa")?.value || "").trim();
    const inicio = fromDatetimeLocalValue($("blg-inicio")?.value);
    const fim = fromDatetimeLocalValue($("blg-fim")?.value);
    const obs = ($("blg-obs")?.value || "").trim();
    if (!tarefa || !inicio) {
      flashUnidade("Informe tarefa e data de início.");
      return;
    }
    const payload = {
      tarefa,
      inicio_em: inicio,
      fim_em: fim || null,
      observacao_conclusao: fim ? obs || null : null,
    };
    const { res, body } = await api("/api/backlog", {
      method: "POST",
      body: JSON.stringify(payload),
    });
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao lançar.");
      return;
    }
    $("blg-tarefa").value = "";
    $("blg-inicio").value = "";
    $("blg-fim").value = "";
    $("blg-obs").value = "";
    flashUnidade(`Lançado ${body.data?.codigo || "BLG"}`);
    await loadBacklog();
  });

  /* ========== CNPJs vencedores (visão filial · padrão Compras.gov) ========== */
  const VENCEDORES_PERIODO_KEY = "osb50_vencedores_periodo";
  const VENCEDORES_PERIODO_INI_KEY = "osb50_vencedores_periodo_ini";
  const VENCEDORES_PERIODO_FIM_KEY = "osb50_vencedores_periodo_fim";
  const VENCEDORES_CAMPO_DATA_KEY = "osb50_vencedores_campo_data";
  const VENCEDORES_QUAD_ANO_KEY = "osb50_vencedores_quad_ano";
  const VENCEDORES_QUAD_Q_KEY = "osb50_vencedores_quad_q";
  const VENCEDORES_PAGE_SIZE = 50;
  const VENCEDORES_COLS = 9;
  const VENCEDORES_PORTES = ["ME", "EPP", "Demais", "Não informado"];
  const VENCEDORES_SVG_REFRESH =
    '<svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path fill="currentColor" d="M8 1.5a6.5 6.5 0 0 0-5.7 3.4V3.25a.75.75 0 0 0-1.5 0v3.5c0 .41.34.75.75.75h3.5a.75.75 0 0 0 0-1.5H3.48A5 5 0 1 1 3 8a.75.75 0 0 0-1.5 0A6.5 6.5 0 1 0 8 1.5z"/></svg>';
  let vencedoresPeriodo = (() => {
    let raw = sessionStorage.getItem(VENCEDORES_PERIODO_KEY) || "ano_atual";
    if (raw === "quadrimestre_atual") raw = "quadrimestre";
    return COMPRAS_PERIODOS_OK.has(raw) ? raw : "ano_atual";
  })();
  let vencedoresCampoData = readCampoData(VENCEDORES_CAMPO_DATA_KEY);
  let vencedoresQuadAno = (() => {
    const n = Number(sessionStorage.getItem(VENCEDORES_QUAD_ANO_KEY));
    return Number.isFinite(n) && n >= 2000 && n <= 2100
      ? n
      : new Date().getFullYear();
  })();
  let vencedoresQuadQ = (() => {
    const n = Number(sessionStorage.getItem(VENCEDORES_QUAD_Q_KEY));
    return n === 1 || n === 2 || n === 3 ? n : indQuadCorrente();
  })();
  let vencedoresItems = [];
  let vencedoresTotal = 0;
  let vencedoresPage = 1;
  let vencedoresPageSize = VENCEDORES_PAGE_SIZE;
  let vencedoresSortKey = null;
  let vencedoresSortDir = "asc";
  let vencedoresFiltrosCarregados = false;
  let vencedoresAtualizando = new Set();

  function fmtCnpjCpf(ni) {
    const d = String(ni || "").replace(/\D/g, "");
    if (d.length === 14) {
      return d.replace(/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/, "$1.$2.$3/$4-$5");
    }
    if (d.length === 11) {
      return d.replace(/^(\d{3})(\d{3})(\d{3})(\d{2})$/, "$1.$2.$3-$4");
    }
    return ni || "—";
  }

  function fmtDataCurtaIso(iso) {
    if (!iso) return "—";
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return String(iso).slice(0, 19);
    return d.toLocaleString("pt-BR", {
      day: "2-digit",
      month: "2-digit",
      year: "numeric",
      hour: "2-digit",
      minute: "2-digit",
    });
  }

  function fmtDataHomolog(raw) {
    if (!raw) return "—";
    const s = String(raw).trim();
    const m = s.match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (m) return `${m[3]}/${m[2]}/${m[1]}`;
    return s.length > 10 ? s.slice(0, 10) : s;
  }

  function persistVencedoresQuad() {
    sessionStorage.setItem(VENCEDORES_QUAD_ANO_KEY, String(vencedoresQuadAno));
    sessionStorage.setItem(VENCEDORES_QUAD_Q_KEY, String(vencedoresQuadQ));
  }

  function syncVencedoresPeriodoUi() {
    document
      .querySelectorAll("#vencedores-periodo-toggle .ind-periodo-btn")
      .forEach((btn) => {
        const on = btn.dataset.periodo === vencedoresPeriodo;
        btn.classList.toggle("active", on);
        btn.setAttribute("aria-selected", on ? "true" : "false");
      });
    syncCampoDataSelect("vencedores-campo-data", vencedoresCampoData);
    const rotulo = $("vencedores-periodo-rotulo");
    const formInt = $("form-vencedores-periodo-intervalo");
    const quadWrap = $("vencedores-periodo-quad-wrap");
    const isInt = vencedoresPeriodo === "intervalo";
    const isQuad = vencedoresPeriodo === "quadrimestre";
    if (rotulo) rotulo.hidden = isInt || isQuad;
    if (formInt) formInt.hidden = !isInt;
    if (quadWrap) quadWrap.hidden = !isQuad;
    if (isInt) {
      const ini = $("vencedores-data-inicio");
      const fim = $("vencedores-data-fim");
      if (ini && !ini.value) {
        ini.value = sessionStorage.getItem(VENCEDORES_PERIODO_INI_KEY) || "";
      }
      if (fim && !fim.value) {
        fim.value = sessionStorage.getItem(VENCEDORES_PERIODO_FIM_KEY) || "";
      }
    }
    if (isQuad) {
      const anoEl = $("vencedores-quad-ano");
      const range = $("vencedores-quad-range");
      const qRotulo = $("vencedores-quad-rotulo");
      if (anoEl) anoEl.textContent = String(vencedoresQuadAno);
      if (range) {
        range.value = String(vencedoresQuadQ);
        range.setAttribute("aria-valuenow", String(vencedoresQuadQ));
      }
      if (qRotulo) {
        qRotulo.textContent = `${vencedoresQuadAno} · ${
          IND_QUAD_LABELS[vencedoresQuadQ] || `Q${vencedoresQuadQ}`
        }`;
      }
    }
    if (!isInt && !isQuad && rotulo) {
      const labels = {
        ano_atual: "Ano atual",
        ano_anterior: "Ano anterior",
        tudo: "Todo o histórico",
      };
      rotulo.textContent = `Período: ${labels[vencedoresPeriodo] || vencedoresPeriodo}`;
    }
  }

  function vencedoresPeriodoParams() {
    const params = new URLSearchParams();
    params.set("periodo", vencedoresPeriodo);
    params.set("campo_data", vencedoresCampoData);
    if (vencedoresPeriodo === "intervalo") {
      const ini =
        $("vencedores-data-inicio")?.value ||
        sessionStorage.getItem(VENCEDORES_PERIODO_INI_KEY) ||
        "";
      const fim =
        $("vencedores-data-fim")?.value ||
        sessionStorage.getItem(VENCEDORES_PERIODO_FIM_KEY) ||
        "";
      if (ini) params.set("data_inicio", ini);
      if (fim) params.set("data_fim", fim);
    } else if (vencedoresPeriodo === "quadrimestre") {
      params.set("ano", String(vencedoresQuadAno));
      params.set("quadrimestre", String(vencedoresQuadQ));
    }
    return params;
  }

  function aplicarVencedoresPeriodoRotulo(periodoAplicado) {
    const rotulo = $("vencedores-periodo-rotulo");
    const qRotulo = $("vencedores-quad-rotulo");
    if (vencedoresPeriodo === "quadrimestre") {
      if (qRotulo) {
        qRotulo.textContent = periodoAplicado?.rotulo
          ? periodoAplicado.rotulo
          : `${vencedoresQuadAno} · ${IND_QUAD_LABELS[vencedoresQuadQ] || `Q${vencedoresQuadQ}`}`;
      }
      return;
    }
    if (vencedoresPeriodo === "intervalo") return;
    if (!rotulo) return;
    if (periodoAplicado?.rotulo) {
      rotulo.textContent = `Período: ${periodoAplicado.rotulo}`;
      return;
    }
    syncVencedoresPeriodoUi();
  }

  async function carregarVencedoresFiltros() {
    const { res, body } = await api("/api/consultas/vencedores-cnpj/filtros");
    if (!res.ok) return;
    const uasgEl = $("vencedores-filtro-uasg");
    if (uasgEl) {
      const cur = uasgEl.value;
      uasgEl.innerHTML =
        '<option value="">Todas do escopo</option>' +
        (body.uasgs || [])
          .map((u) => {
            const cod = escHtml(u.codigo || "");
            const lab = u.nome ? `${cod} · ${escHtml(u.nome)}` : cod;
            return `<option value="${cod}">${lab}</option>`;
          })
          .join("");
      if (cur) uasgEl.value = cur;
    }
    multiSelectOf("#vencedores-filtro-modalidade")?.setOptions(
      (body.modalidades || []).map((m) => ({
        value: String(m.codigo),
        label: `${m.codigo} · ${m.nome}`,
      })),
    );
    const ufEl = $("vencedores-filtro-uf");
    if (ufEl) {
      const cur = ufEl.value;
      ufEl.innerHTML =
        '<option value="">Todas</option>' +
        (body.ufs || [])
          .map(
            (u) =>
              `<option value="${escHtml(u.sigla)}">${escHtml(u.sigla)} · ${escHtml(
                u.nome || u.sigla,
              )}</option>`,
          )
          .join("");
      if (cur) ufEl.value = cur;
    }
    const porteEl = $("vencedores-filtro-porte");
    if (porteEl) {
      const cur = porteEl.value;
      const portes =
        Array.isArray(body.portes) && body.portes.length
          ? body.portes
          : VENCEDORES_PORTES;
      porteEl.innerHTML =
        '<option value="">Todos</option>' +
        portes
          .map((p) => `<option value="${escHtml(p)}">${escHtml(p)}</option>`)
          .join("");
      if (cur) porteEl.value = cur;
    }
    vencedoresFiltrosCarregados = true;
  }

  function vencedoresFiltroParams() {
    const params = vencedoresPeriodoParams();
    const uasg = $("vencedores-filtro-uasg")?.value?.trim();
    const uf = $("vencedores-filtro-uf")?.value?.trim();
    const porte = $("vencedores-filtro-porte")?.value?.trim();
    const q = $("vencedores-filtro-q")?.value?.trim();
    if (uasg) params.set("codigo_uasg", uasg);
    if (uf) params.set("uf", uf);
    if (porte) params.set("porte", porte);
    if (q) params.set("q", q);
    (multiSelectOf("#vencedores-filtro-modalidade")?.getValues() || []).forEach(
      (cod) => {
        if (cod) params.append("modalidade_codigo", cod);
      },
    );
    params.set("page", String(Math.max(1, vencedoresPage || 1)));
    params.set("page_size", String(VENCEDORES_PAGE_SIZE));
    if (vencedoresSortKey) {
      params.set("sort", vencedoresSortKey);
      params.set("sort_dir", vencedoresSortDir === "desc" ? "desc" : "asc");
    }
    return params;
  }

  function limparVencedoresFiltros() {
    const form = $("form-vencedores-busca");
    if (form) form.reset();
    multiSelectOf("#vencedores-filtro-modalidade")?.clear({ silent: true });
    vencedoresSortKey = null;
    vencedoresSortDir = "asc";
    vencedoresPage = 1;
  }

  function vencedoresMaxPage() {
    const size = Math.max(1, vencedoresPageSize || VENCEDORES_PAGE_SIZE);
    return Math.max(1, Math.ceil((vencedoresTotal || 0) / size));
  }

  function syncVencedoresPager() {
    const pager = $("vencedores-pager");
    const label = $("vencedores-pager-label");
    const prev = $("vencedores-page-prev");
    const next = $("vencedores-page-next");
    if (!pager) return;
    const total = vencedoresTotal || 0;
    const size = Math.max(1, vencedoresPageSize || VENCEDORES_PAGE_SIZE);
    const maxP = vencedoresMaxPage();
    if (vencedoresPage > maxP) vencedoresPage = maxP;
    const show = total > size;
    pager.hidden = !show;
    if (!show) return;
    const from = total === 0 ? 0 : (vencedoresPage - 1) * size + 1;
    const to = Math.min(total, vencedoresPage * size);
    if (label) {
      label.textContent = `${from}–${to} de ${total} · pág. ${vencedoresPage}/${maxP}`;
    }
    if (prev) prev.disabled = vencedoresPage <= 1;
    if (next) next.disabled = vencedoresPage >= maxP;
  }

  function markVencedoresSortHeaders() {
    document
      .querySelectorAll("#vencedores-tabela-head th.sortable")
      .forEach((th) => {
        th.classList.toggle(
          "sort-asc",
          th.dataset.sort === vencedoresSortKey && vencedoresSortDir === "asc",
        );
        th.classList.toggle(
          "sort-desc",
          th.dataset.sort === vencedoresSortKey && vencedoresSortDir === "desc",
        );
      });
  }

  function atualizarMetaVencedores() {
    const meta = $("vencedores-consulta-meta");
    if (!meta) return;
    const total = Number(vencedoresTotal || 0);
    const size = Math.max(1, vencedoresPageSize || VENCEDORES_PAGE_SIZE);
    const from = total === 0 ? 0 : (vencedoresPage - 1) * size + 1;
    const to = Math.min(total, vencedoresPage * size);
    if (total <= 0) {
      meta.textContent = "Nenhum fornecedor no filtro atual.";
      return;
    }
    const faixa =
      total > size
        ? `Mostrando ${from}–${to} de ${total}`
        : `${total} fornecedor(es)`;
    meta.textContent = `${faixa} · empresas (CNPJ) vencedoras`;
  }

  function renderVencedoresTabela() {
    const tb = $("tbody-vencedores");
    if (!tb) return;
    markVencedoresSortHeaders();
    if (!vencedoresItems.length) {
      tb.innerHTML = `<tr><td colspan="${VENCEDORES_COLS}" class="muted">Nenhum fornecedor vencedor encontrado com os filtros atuais.</td></tr>`;
      return;
    }
    // Ordem vem do servidor (sort global antes da paginação).
    const rows = vencedoresItems;
    tb.innerHTML = rows
      .map((r) => {
        const ni = String(r.cod_fornecedor || "");
        const nome = r.nome_fornecedor || "—";
        const mun = r.municipio
          ? `${r.municipio}${r.uf ? `/${r.uf}` : ""}`
          : "—";
        const busy = vencedoresAtualizando.has(ni);
        const pode = r.pode_atualizar;
        let acao = `<span class="muted">—</span>`;
        if (pode) {
          acao = `<button type="button" class="btn btn-secondary btn-icon btn-vencedor-atualizar" data-ni="${escHtml(
            ni,
          )}" data-nome="${escHtml(nome)}" title="Atualizar CNPJ via API pública" aria-label="Atualizar ${escHtml(
            fmtCnpjCpf(ni),
          )}" ${busy ? "disabled" : ""}>${VENCEDORES_SVG_REFRESH}</button>`;
        }
        return `<tr data-ni="${escHtml(ni)}">
          <td class="col-fornecedor">
            <button type="button" class="link-vencedor btn-vencedor-detalhe" data-ni="${escHtml(
              ni,
            )}" data-nome="${escHtml(nome)}" title="${escHtml(
              nome,
            )}">${escHtml(nome)}</button>
          </td>
          <td class="col-ni mono" title="${escHtml(fmtCnpjCpf(ni))}">${escHtml(
            fmtCnpjCpf(ni),
          )}</td>
          <td class="col-porte">${escHtml(r.porte || "Não informado")}</td>
          <td class="col-num">
            <button type="button" class="link-vencedor btn-vencedor-homolog" data-ni="${escHtml(
              ni,
            )}" data-nome="${escHtml(nome)}" title="Ver homologações">${
              r.qtd_itens ?? 0
            }</button>
          </td>
          <td class="col-num">${r.qtd_compras ?? 0}</td>
          <td class="col-num col-money">${
            r.valor_total_homologado != null
              ? escHtml(fmtMoedaBr(r.valor_total_homologado))
              : "—"
          }</td>
          <td>${escHtml(mun)}</td>
          <td>${escHtml(fmtDataCurtaIso(r.cnpj_enriquecido_em))}</td>
          <td class="td-actions">${acao}</td>
        </tr>`;
      })
      .join("");

    tb.querySelectorAll(".btn-vencedor-detalhe").forEach((btn) => {
      btn.addEventListener("click", () =>
        abrirModalVencedor(btn.dataset.ni, btn.dataset.nome, { modo: "cadastro" }),
      );
    });
    tb.querySelectorAll(".btn-vencedor-homolog").forEach((btn) => {
      btn.addEventListener("click", (ev) => {
        ev.stopPropagation();
        abrirModalVencedor(btn.dataset.ni, btn.dataset.nome, {
          modo: "homologacoes",
        });
      });
    });
    tb.querySelectorAll(".btn-vencedor-atualizar").forEach((btn) => {
      btn.addEventListener("click", () =>
        atualizarVencedorIndividual(btn.dataset.ni, btn.dataset.nome),
      );
    });
  }

  function renderEmpresaVencedor(empresa, { tipo } = {}) {
    const dl = $("modal-vencedor-empresa");
    const qsaWrap = $("modal-vencedor-qsa-wrap");
    const qsaTb = $("modal-vencedor-qsa");
    const cnaesWrap = $("modal-vencedor-cnaes-wrap");
    const cnaesTb = $("modal-vencedor-cnaes");
    if (!dl) return;
    if (!empresa) {
      dl.innerHTML = `<dt>Cadastro</dt><dd class="muted">${
        tipo === "cpf"
          ? "CPF sem enriquecimento cadastral."
          : "Cadastro ainda não enriquecido. Use o ícone de atualizar na tabela."
      }</dd>`;
      if (qsaWrap) qsaWrap.hidden = true;
      if (qsaTb) qsaTb.innerHTML = "";
      if (cnaesWrap) cnaesWrap.hidden = true;
      if (cnaesTb) cnaesTb.innerHTML = "";
      return;
    }
    const mun = empresa.municipio
      ? `${empresa.municipio}${empresa.uf ? `/${empresa.uf}` : ""}`
      : null;
    const endParts = [
      empresa.logradouro,
      empresa.numero,
      empresa.bairro,
      empresa.cep,
    ].filter((v) => v != null && String(v).trim() !== "");
    const cnae =
      empresa.cnae_codigo != null && empresa.cnae
        ? `${empresa.cnae_codigo} — ${empresa.cnae}`
        : empresa.cnae || empresa.cnae_codigo || null;
    dlPairs(dl, [
      ["Razão social", empresa.razao_social],
      ["Nome fantasia", empresa.nome_fantasia],
      ["Porte", empresa.porte],
      ["Natureza jurídica", empresa.natureza_juridica],
      ["Situação", empresa.situacao_cadastral],
      ["CNAE principal", cnae],
      ["Município", mun],
      ["Endereço", endParts.length ? endParts.join(", ") : null],
      ["Fonte CNPJ", empresa.fonte_cnpj],
    ]);
    const secundarios = Array.isArray(empresa.cnaes_secundarios)
      ? empresa.cnaes_secundarios
      : Array.isArray(empresa.cnaes)
        ? empresa.cnaes.filter((c) => c && c.tipo === "secundario")
        : [];
    if (cnaesWrap && cnaesTb) {
      if (!secundarios.length) {
        cnaesWrap.hidden = true;
        cnaesTb.innerHTML = "";
      } else {
        cnaesWrap.hidden = false;
        cnaesTb.innerHTML = secundarios
          .map(
            (c) =>
              `<tr><td class="mono">${escHtml(
                c.codigo != null ? String(c.codigo) : "—",
              )}</td><td>${escHtml(c.descricao || "—")}</td></tr>`,
          )
          .join("");
      }
    }
    const qsa = Array.isArray(empresa.qsa) ? empresa.qsa : [];
    if (qsaWrap && qsaTb) {
      if (!qsa.length) {
        qsaWrap.hidden = true;
        qsaTb.innerHTML = "";
      } else {
        qsaWrap.hidden = false;
        qsaTb.innerHTML = qsa
          .map((s, idx) => {
            const pj = s.tipo_pessoa === "pj" && s.raiz_cnpj;
            const res = s.resolucao || {};
            const niRes = res.ni || "";
            const st = res.status || "";
            let acao = "";
            if (pj) {
              const label =
                st === "enriquecido" && niRes
                  ? "Ver cadastro"
                  : st === "falha" || st === "ambiguo"
                    ? "Tentar de novo"
                    : "Resolver CNPJ";
              const erroHint = res.ultimo_erro
                ? `<div class="muted" style="font-size:0.72rem;margin-top:0.2rem" title="${escHtml(
                    res.ultimo_erro,
                  )}">${escHtml(String(res.ultimo_erro).slice(0, 90))}</div>`
                : "";
              acao = `<button type="button" class="btn btn-secondary btn-sm" data-qsa-resolve="${idx}" data-raiz="${escHtml(
                s.raiz_cnpj || "",
              )}" data-nome="${escHtml(s.nome || "")}" data-qual="${escHtml(
                s.qualificacao || "",
              )}" data-ni-res="${escHtml(niRes)}" data-status="${escHtml(
                st,
              )}">${escHtml(label)}</button>${erroHint}`;
            }
            return `<tr>
              <td>${escHtml(s.nome || "—")}${
                pj
                  ? ` <span class="muted" style="font-size:0.75rem">(empresa)</span>`
                  : ""
              }</td>
              <td>${escHtml(s.qualificacao || "—")}</td>
              <td class="mono">${escHtml(s.documento || "—")}</td>
              <td class="mono">${escHtml(s.data_entrada || "—")}</td>
              <td>${escHtml(s.faixa_etaria || "—")}${
                acao ? `<div style="margin-top:0.35rem">${acao}</div>` : ""
              }</td>
            </tr>`;
          })
          .join("");
        qsaTb.querySelectorAll("[data-qsa-resolve]").forEach((btn) => {
          btn.addEventListener("click", () => onQsaResolveClick(btn));
        });
      }
    }
  }

  const _vencedorStack = [];

  function atualizarBreadcrumbVencedor() {
    const bc = $("modal-vencedor-breadcrumb");
    const voltar = $("modal-vencedor-voltar");
    if (!bc || !voltar) return;
    if (_vencedorStack.length <= 1) {
      bc.hidden = true;
      bc.textContent = "";
      voltar.hidden = true;
      return;
    }
    bc.hidden = false;
    bc.textContent = _vencedorStack.map((x) => x.nome || x.ni).join(" → ");
    voltar.hidden = false;
  }

  async function onQsaResolveClick(btn) {
    const raiz = btn.dataset.raiz || "";
    const nome = btn.dataset.nome || "";
    const qual = btn.dataset.qual || "";
    const niRes = btn.dataset.niRes || "";
    const st = btn.dataset.status || "";
    const origem =
      _vencedorStack.length > 0
        ? _vencedorStack[_vencedorStack.length - 1].ni
        : "";
    if (st === "enriquecido" && niRes) {
      await abrirModalVencedor(niRes, nome, {
        modo: "cadastro",
        pushStack: true,
      });
      return;
    }
    btn.disabled = true;
    const prev = btn.textContent;
    btn.textContent = "Resolvendo…";
    const forcar = st === "falha" || st === "ambiguo" || st === "pendente";
    const { res, body } = await api(
      "/api/consultas/vencedores-cnpj/qsa-resolucao/resolver",
      {
        method: "POST",
        body: JSON.stringify({
          raiz,
          nome,
          qualificacao: qual || null,
          fornecedor_origem_ni: origem || null,
          forcar: !!forcar,
        }),
      },
    );
    btn.disabled = false;
    btn.textContent = prev;
    if (!res.ok || !body?.ok) {
      const msg =
        body?.erro ||
        body?.detail ||
        "Não foi possível resolver o CNPJ do sócio.";
      flashUnidade(msg);
      // Atualiza o modal para mostrar último erro / botão "Tentar de novo".
      if (origem) {
        const origemNome =
          _vencedorStack.length > 0
            ? _vencedorStack[_vencedorStack.length - 1].nome
            : origem;
        await abrirModalVencedor(origem, origemNome, {
          modo: "cadastro",
          pushStack: false,
          resetStack: false,
        });
      }
      return;
    }
    const ni = body.ni;
    if (ni) {
      await abrirModalVencedor(ni, body.razao_social || nome, {
        modo: "cadastro",
        pushStack: true,
      });
    }
  }

  function renderHomologacoesVencedor(items) {
    const wrap = $("modal-vencedor-homolog-wrap");
    const meta = $("modal-vencedor-homolog-meta");
    const tb = $("modal-vencedor-homolog");
    if (!wrap || !tb) return;
    wrap.hidden = false;
    if (meta) {
      meta.textContent = items?.length
        ? `${items.length} homologação(ões) no recorte`
        : "Nenhuma homologação no recorte.";
    }
    if (!items?.length) {
      tb.innerHTML =
        '<tr><td colspan="6" class="muted">Nenhuma homologação encontrada.</td></tr>';
      return;
    }
    tb.innerHTML = items
      .map((r) => {
        const cid = r.contratacao_id != null ? String(r.contratacao_id) : "";
        const valor =
          r.valor_homologado ||
          (r.valor_homologado_num != null
            ? fmtMoedaBr(r.valor_homologado_num)
            : "—");
        return `<tr${
          cid ? ` class="clickable" data-contratacao-id="${escHtml(cid)}"` : ""
        }>
          <td class="mono">${escHtml(fmtDataHomolog(r.data))}</td>
          <td class="mono">${escHtml(r.compra || "—")}</td>
          <td class="mono">${escHtml(r.processo || "—")}</td>
          <td>${escHtml(r.objeto || "—")}</td>
          <td>${escHtml(r.descricao_item || "—")}</td>
          <td class="col-num col-money">${escHtml(valor)}</td>
        </tr>`;
      })
      .join("");
    tb.querySelectorAll("tr[data-contratacao-id]").forEach((tr) => {
      tr.addEventListener("click", () => {
        const id = tr.dataset.contratacaoId;
        if (!id) return;
        fecharModalVencedor();
        abrirDetalheCompra(id);
      });
    });
  }

  async function abrirModalVencedor(
    ni,
    nomeHint,
    { modo = "cadastro", pushStack = false, resetStack = true } = {},
  ) {
    if (!ni) return;
    const dlg = $("modal-vencedor");
    if (!dlg) return;
    if (pushStack) {
      _vencedorStack.push({ ni: String(ni), nome: nomeHint || String(ni) });
    } else if (resetStack) {
      _vencedorStack.length = 0;
      _vencedorStack.push({ ni: String(ni), nome: nomeHint || String(ni) });
    }
    atualizarBreadcrumbVencedor();
    $("modal-vencedor-titulo").textContent = nomeHint || "Fornecedor";
    $("modal-vencedor-meta").textContent = fmtCnpjCpf(ni);
    $("modal-vencedor-empresa").innerHTML =
      '<dt></dt><dd class="muted">Carregando…</dd>';
    $("modal-vencedor-qsa-wrap").hidden = true;
    if ($("modal-vencedor-cnaes-wrap")) $("modal-vencedor-cnaes-wrap").hidden = true;
    $("modal-vencedor-homolog-wrap").hidden = modo !== "homologacoes";
    if ($("modal-vencedor-homolog")) {
      $("modal-vencedor-homolog").innerHTML =
        modo === "homologacoes"
          ? '<tr><td colspan="6" class="muted">Carregando…</td></tr>'
          : "";
    }
    if (typeof dlg.showModal === "function") dlg.showModal();
    else dlg.setAttribute("open", "");

    const det = await api(
      `/api/consultas/vencedores-cnpj/${encodeURIComponent(ni)}`,
    );
    if (det.res.ok) {
      const nomeOk = det.body.nome_fornecedor || nomeHint || "Fornecedor";
      $("modal-vencedor-titulo").textContent = nomeOk;
      $("modal-vencedor-meta").textContent = `${fmtCnpjCpf(ni)} · ${
        det.body.status_cache || "—"
      }`;
      if (_vencedorStack.length) {
        _vencedorStack[_vencedorStack.length - 1].nome = nomeOk;
        atualizarBreadcrumbVencedor();
      }
      renderEmpresaVencedor(det.body.empresa, { tipo: det.body.tipo });
    } else {
      renderEmpresaVencedor(null, {});
    }

    if (modo === "homologacoes") {
      const params = vencedoresPeriodoParams();
      const uasg = $("vencedores-filtro-uasg")?.value?.trim();
      const uf = $("vencedores-filtro-uf")?.value?.trim();
      if (uasg) params.set("codigo_uasg", uasg);
      if (uf) params.set("uf", uf);
      (multiSelectOf("#vencedores-filtro-modalidade")?.getValues() || []).forEach(
        (cod) => {
          if (cod) params.append("modalidade_codigo", cod);
        },
      );
      const hom = await api(
        `/api/consultas/vencedores-cnpj/${encodeURIComponent(
          ni,
        )}/homologacoes?${params}`,
      );
      if (hom.res.ok) {
        if (hom.body.nome_fornecedor) {
          $("modal-vencedor-titulo").textContent = hom.body.nome_fornecedor;
        }
        if (hom.body.empresa) {
          renderEmpresaVencedor(hom.body.empresa, { tipo: hom.body.tipo });
        }
        renderHomologacoesVencedor(hom.body.items || []);
      } else {
        renderHomologacoesVencedor([]);
        flashUnidade(hom.body?.detail || "Falha ao carregar homologações.");
      }
    }
  }

  function fecharModalVencedor() {
    const dlg = $("modal-vencedor");
    if (!dlg) return;
    _vencedorStack.length = 0;
    atualizarBreadcrumbVencedor();
    if (typeof dlg.close === "function") dlg.close();
    else dlg.removeAttribute("open");
  }

  $("modal-vencedor-voltar")?.addEventListener("click", async () => {
    if (_vencedorStack.length <= 1) return;
    _vencedorStack.pop();
    const prev = _vencedorStack[_vencedorStack.length - 1];
    if (!prev) return;
    await abrirModalVencedor(prev.ni, prev.nome, {
      modo: "cadastro",
      pushStack: false,
      resetStack: false,
    });
  });

  async function atualizarVencedorIndividual(ni, nome) {
    if (!ni || vencedoresAtualizando.has(ni)) return;
    vencedoresAtualizando.add(ni);
    renderVencedoresTabela();
    flashUnidade(`Atualizando ${fmtCnpjCpf(ni)}…`);
    const { res, body } = await api("/api/enriquecimento/cnpj", {
      method: "POST",
      body: JSON.stringify({ cnpj: ni, forcar: true }),
    });
    vencedoresAtualizando.delete(ni);
    if (!res.ok) {
      flashUnidade(body?.detail || `Falha ao atualizar ${fmtCnpjCpf(ni)}.`);
      renderVencedoresTabela();
      return;
    }
    flashUnidade(
      body.cache
        ? `Cache · ${fmtCnpjCpf(ni)} · ${body.fonte_cnpj || "—"}`
        : `OK · ${fmtCnpjCpf(ni)} · ${body.razao_social || nome || body.fonte_cnpj || ""}`,
    );
    await loadVencedores({ silencioso: true });
  }

  async function loadVencedores({ silencioso = false } = {}) {
    if (!isVisaoFilial()) return;
    syncVencedoresPeriodoUi();
    if (!vencedoresFiltrosCarregados) {
      await carregarVencedoresFiltros();
    }
    if (
      vencedoresPeriodo === "intervalo" &&
      (!$("vencedores-data-inicio")?.value || !$("vencedores-data-fim")?.value)
    ) {
      const meta = $("vencedores-consulta-meta");
      if (meta) meta.textContent = "Informe o intervalo e clique em Aplicar.";
      return;
    }

    const params = vencedoresFiltroParams();
    const tb = $("tbody-vencedores");
    const meta = $("vencedores-consulta-meta");
    if (!silencioso && meta) meta.textContent = "Carregando…";
    if (!silencioso && tb) {
      tb.innerHTML = `<tr><td colspan="${VENCEDORES_COLS}" class="muted">Carregando…</td></tr>`;
    }

    const { res, body } = await api(
      `/api/consultas/vencedores-cnpj?${params}`,
    );
    if (!res.ok) {
      vencedoresItems = [];
      flashUnidade(body?.detail || "Falha ao carregar CNPJs vencedores.");
      if (tb) {
        tb.innerHTML = `<tr><td colspan="${VENCEDORES_COLS}" class="muted">${escHtml(
          body?.detail || "Falha.",
        )}</td></tr>`;
      }
      if (meta) meta.textContent = "Consulta indisponível.";
      syncVencedoresPager();
      return;
    }

    vencedoresItems = body.items || [];
    vencedoresTotal = Number(body.total || 0);
    vencedoresPageSize =
      Number(body.page_size || body.limit) || VENCEDORES_PAGE_SIZE;
    vencedoresPage = Number(body.page) || vencedoresPage || 1;
    aplicarVencedoresPeriodoRotulo(body.periodo_aplicado);
    atualizarMetaVencedores();
    syncVencedoresPager();
    renderVencedoresTabela();
  }

  function vencedoresIrPagina(nextPage) {
    const maxP = vencedoresMaxPage();
    const p = Math.max(1, Math.min(maxP, Number(nextPage) || 1));
    vencedoresPage = p;
    loadVencedores();
  }

  $("form-vencedores-busca")?.addEventListener("submit", (ev) => {
    ev.preventDefault();
    vencedoresPage = 1;
    loadVencedores();
  });
  $("btn-vencedores-limpar")?.addEventListener("click", () => {
    limparVencedoresFiltros();
    loadVencedores();
  });
  $("vencedores-page-prev")?.addEventListener("click", () => {
    if (vencedoresPage <= 1) return;
    vencedoresIrPagina(vencedoresPage - 1);
  });
  $("vencedores-page-next")?.addEventListener("click", () => {
    if (vencedoresPage >= vencedoresMaxPage()) return;
    vencedoresIrPagina(vencedoresPage + 1);
  });
  $("vencedores-tabela-head")?.addEventListener("click", (ev) => {
    const th = ev.target.closest("th.sortable");
    if (!th?.dataset.sort) return;
    const key = th.dataset.sort;
    if (vencedoresSortKey === key) {
      vencedoresSortDir = vencedoresSortDir === "asc" ? "desc" : "asc";
    } else {
      vencedoresSortKey = key;
      vencedoresSortDir = "asc";
    }
    vencedoresPage = 1;
    markVencedoresSortHeaders();
    loadVencedores();
  });

  $("vencedores-periodo-toggle")?.addEventListener("click", (ev) => {
    const btn = ev.target.closest(".ind-periodo-btn");
    if (!btn?.dataset.periodo) return;
    const next = btn.dataset.periodo;
    if (next === vencedoresPeriodo && next !== "intervalo") return;
    vencedoresPeriodo = next;
    sessionStorage.setItem(VENCEDORES_PERIODO_KEY, vencedoresPeriodo);
    if (vencedoresPeriodo === "quadrimestre") persistVencedoresQuad();
    vencedoresPage = 1;
    syncVencedoresPeriodoUi();
    if (vencedoresPeriodo === "intervalo") return;
    loadVencedores();
  });
  $("vencedores-campo-data")?.addEventListener("change", () => {
    const next = ($("vencedores-campo-data")?.value || "").trim();
    if (!CAMPO_DATA_OK.has(next) || next === vencedoresCampoData) return;
    vencedoresCampoData = next;
    sessionStorage.setItem(VENCEDORES_CAMPO_DATA_KEY, vencedoresCampoData);
    syncVencedoresPeriodoUi();
    if (vencedoresPeriodo === "intervalo") {
      const ini = $("vencedores-data-inicio")?.value;
      const fim = $("vencedores-data-fim")?.value;
      if (!ini || !fim) return;
    }
    vencedoresPage = 1;
    loadVencedores();
  });
  $("form-vencedores-periodo-intervalo")?.addEventListener("submit", (ev) => {
    ev.preventDefault();
    const ini = $("vencedores-data-inicio")?.value;
    const fim = $("vencedores-data-fim")?.value;
    if (!ini || !fim) {
      flashUnidade("Informe data inicial e final.");
      return;
    }
    sessionStorage.setItem(VENCEDORES_PERIODO_INI_KEY, ini);
    sessionStorage.setItem(VENCEDORES_PERIODO_FIM_KEY, fim);
    vencedoresPeriodo = "intervalo";
    sessionStorage.setItem(VENCEDORES_PERIODO_KEY, vencedoresPeriodo);
    vencedoresPage = 1;
    syncVencedoresPeriodoUi();
    loadVencedores();
  });
  $("vencedores-quad-ano-prev")?.addEventListener("click", () => {
    vencedoresQuadAno -= 1;
    persistVencedoresQuad();
    vencedoresPeriodo = "quadrimestre";
    sessionStorage.setItem(VENCEDORES_PERIODO_KEY, vencedoresPeriodo);
    vencedoresPage = 1;
    syncVencedoresPeriodoUi();
    loadVencedores();
  });
  $("vencedores-quad-ano-next")?.addEventListener("click", () => {
    vencedoresQuadAno += 1;
    persistVencedoresQuad();
    vencedoresPeriodo = "quadrimestre";
    sessionStorage.setItem(VENCEDORES_PERIODO_KEY, vencedoresPeriodo);
    vencedoresPage = 1;
    syncVencedoresPeriodoUi();
    loadVencedores();
  });
  $("vencedores-quad-range")?.addEventListener("input", (ev) => {
    const n = Number(ev.target.value);
    if (n !== 1 && n !== 2 && n !== 3) return;
    vencedoresQuadQ = n;
    persistVencedoresQuad();
    vencedoresPeriodo = "quadrimestre";
    sessionStorage.setItem(VENCEDORES_PERIODO_KEY, vencedoresPeriodo);
    vencedoresPage = 1;
    syncVencedoresPeriodoUi();
    loadVencedores();
  });

  $("modal-vencedor-fechar")?.addEventListener("click", () => fecharModalVencedor());
  $("modal-vencedor")?.addEventListener("click", (ev) => {
    if (ev.target === $("modal-vencedor")) fecharModalVencedor();
  });

  /* ========== Propostas abertas (visão filial · mediana local + mercado IA) ========== */
  const PROP_PAGE_SIZE = 50;
  const PROP_COLS = 12;
  const PROP_COMP_LABEL = {
    mais_barato: "Processo mais barato que o mercado",
    alinhado: "Processo alinhado ao mercado",
    mais_caro: "Processo mais caro que o mercado",
    indeterminado: "Comparativo indeterminado",
  };
  let propFiltrosCarregados = false;
  /** Filial cujo cadastro UASG está no select — invalida ao trocar a visão. */
  let propFiltrosFilialId = null;
  let propLastItems = [];
  let propTotal = 0;
  let propPage = 1;
  let propPageSize = PROP_PAGE_SIZE;
  let propSortKey = "horas_restantes";
  let propSortDir = "asc";
  let propItemAtual = null;
  let propItemAtualId = null;
  let propMercadoBusy = false;
  let propMercadoPrompt = "";
  let propJobMercadoPoll = null;
  let propJobMercadoViuRodando = false;

  function propFilialIdAtual(me = state.me) {
    const id =
      me?.escopo?.filtro_unidade_id ??
      me?.filtro_visao?.id ??
      me?.unidade_ativa?.id ??
      null;
    return id != null ? Number(id) : null;
  }

  function propPillUrgencia(urg, horas) {
    const map = {
      critica: "Crítica",
      alta: "Alta",
      media: "Média",
      normal: "Normal",
    };
    const label = map[urg] || urg || "—";
    let tempo = "—";
    if (horas != null && Number.isFinite(Number(horas))) {
      const h = Number(horas);
      tempo = h < 48 ? `${Math.round(h)}h` : `${(h / 24).toFixed(1)}d`;
    }
    return `<span class="pill-urg pill-urg-${escHtml(urg || "normal")}" title="${escHtml(label)}">${escHtml(tempo)}</span>`;
  }

  function propPillDesvio(desvio) {
    if (!desvio) return '<span class="muted">—</span>';
    const cls = `pill-desvio pill-desvio-${escHtml(desvio.sinal || "alinhado")}`;
    return `<span class="${cls}" title="Em relação à mediana local do catálogo">${escHtml(
      desvio.percentual_fmt || "—",
    )}</span>`;
  }

  function propFmtMoney(n) {
    if (n == null || !Number.isFinite(Number(n))) return "—";
    return fmtMoedaBr(Number(n));
  }

  /** Data PNCP na grade (só dia) — hora/controle ficam no tooltip. */
  function fmtDataPncpDia(raw) {
    if (raw == null) return "";
    const s = String(raw).trim();
    if (!s) return "";
    const br = s.match(/^(\d{2}\/\d{2}\/\d{4})/);
    if (br) return br[1];
    const iso = s.match(/^(\d{4})-(\d{2})-(\d{2})/);
    if (iso) return `${iso[3]}/${iso[2]}/${iso[1]}`;
    return s.length > 10 ? s.slice(0, 10) : s;
  }

  function propFmtEncerramento(r) {
    const raw = r?.data_encerramento_proposta_pncp;
    if (raw != null && String(raw).trim()) return fmtDataPncpDia(raw);
    if (r?.encerramento_iso) {
      const d = new Date(r.encerramento_iso);
      if (!Number.isNaN(d.getTime())) {
        return d.toLocaleDateString("pt-BR", {
          day: "2-digit",
          month: "2-digit",
          year: "numeric",
        });
      }
      return fmtDataPncpDia(r.encerramento_iso);
    }
    return "";
  }

  async function carregarPropostasFiltros() {
    const { res, body } = await api("/api/propostas-abertas/filtros");
    if (!res.ok) return;
    const uasgEl = $("prop-filtro-uasg");
    const codigos = new Set((body.uasgs || []).map((u) => String(u.codigo)));
    if (uasgEl) {
      const cur = uasgEl.value;
      uasgEl.innerHTML =
        '<option value="">Todas da filial</option>' +
        (body.uasgs || [])
          .map((u) => {
            const label = u.nome ? `${u.codigo} · ${u.nome}` : u.codigo;
            return `<option value="${escHtml(u.codigo)}">${escHtml(label)}</option>`;
          })
          .join("");
      // Mantém seleção só se a UASG ainda pertence à filial filtrada.
      uasgEl.value = cur && codigos.has(cur) ? cur : "";
    }
    multiSelectOf("#prop-filtro-modalidade")?.setOptions(
      (body.modalidades || []).map((m) => ({
        value: String(m.codigo),
        label: `${m.codigo} · ${m.nome}`,
      })),
    );
    propFiltrosCarregados = true;
    propFiltrosFilialId =
      body.filial_id != null ? Number(body.filial_id) : propFilialIdAtual();
  }

  function propEhAdmin() {
    return !!state.me?.permissoes?.admin;
  }

  function propFiltroParams() {
    const params = new URLSearchParams();
    const horizonte = $("prop-filtro-horizonte")?.value?.trim() || "todos";
    const uasg = $("prop-filtro-uasg")?.value?.trim();
    const tipo = $("prop-filtro-tipo")?.value?.trim();
    const q = $("prop-filtro-q")?.value?.trim();
    const acompanhamento = $("prop-filtro-acompanhamento")?.value?.trim();
    const ia = $("prop-filtro-ia")?.value?.trim() || "todos";
    params.set("horizonte", horizonte);
    if (uasg) params.set("codigo_uasg", uasg);
    if (tipo) params.set("material_ou_servico", tipo);
    if (q) params.set("q", q);
    if (ia && ia !== "todos") params.set("ia_desvio", ia);
    if (
      acompanhamento === "minhas" ||
      acompanhamento === "sem" ||
      acompanhamento === "com" ||
      acompanhamento === "sem_resp"
    ) {
      params.set("acompanhamento", acompanhamento);
    }
    (multiSelectOf("#prop-filtro-modalidade")?.getValues() || []).forEach((cod) => {
      if (cod) params.append("modalidade_codigo", cod);
    });
    params.set("page", String(Math.max(1, propPage || 1)));
    params.set("page_size", String(PROP_PAGE_SIZE));
    if (propSortKey) {
      params.set("sort", propSortKey);
      params.set("sort_dir", propSortDir === "desc" ? "desc" : "asc");
    }
    return params;
  }

  function limparPropostasFiltros() {
    const form = $("form-propostas-busca");
    if (form) form.reset();
    const h = $("prop-filtro-horizonte");
    if (h) h.value = "todos";
    const ia = $("prop-filtro-ia");
    if (ia) ia.value = "todos";
    multiSelectOf("#prop-filtro-modalidade")?.clear({ silent: true });
    propSortKey = "horas_restantes";
    propSortDir = "asc";
    propPage = 1;
  }

  function tituloAnaliseIa(analise) {
    if (!analise) return "Sem análise de mercado IA";
    if (analise.status === "pendente") return "Análise IA em andamento";
    if (analise.status !== "ok") return "Análise IA com erro";
    const base = PROP_COMP_LABEL[analise.comparativo] || "Análise concluída";
    const d = analise.desvio_percentual_aprox;
    if (d == null || !Number.isFinite(Number(d))) return base;
    const n = Number(d);
    const sign = n > 0 ? "+" : "";
    return `${base} · ${sign}${n}%`;
  }

  function fmtDesvioIaPct(analise) {
    const desvioNum = Number(analise?.desvio_percentual_aprox);
    if (analise?.desvio_percentual_aprox == null || !Number.isFinite(desvioNum)) return "";
    const abs = Math.abs(desvioNum).toLocaleString("pt-BR", {
      maximumFractionDigits: Math.abs(desvioNum) >= 10 ? 0 : 1,
    });
    const sign = desvioNum > 0 ? "+" : desvioNum < 0 ? "−" : "";
    return `${sign}${abs}%`;
  }

  function pillAnaliseIa(analise) {
    const title = tituloAnaliseIa(analise);
    if (!analise || analise.status === "pendente") {
      return (
        `<span class="prop-ia-cell prop-ia-table-pendente" role="img" ` +
        `aria-label="Sem análise de IA" title="${escHtml(title)}">` +
        `<span class="prop-ia-mark" aria-hidden="true"></span></span>`
      );
    }
    if (analise.status !== "ok") {
      return (
        `<span class="prop-ia-cell prop-ia-table-erro" role="img" ` +
        `aria-label="Análise de IA indisponível" title="${escHtml(title)}">` +
        `<span class="prop-ia-mark" aria-hidden="true"></span></span>`
      );
    }
    const comparativo = analise.comparativo || "indeterminado";
    const pct = fmtDesvioIaPct(analise);
    const ariaBase = PROP_COMP_LABEL[comparativo] || "Análise concluída";
    const aria = pct ? `${ariaBase} · ${pct}` : ariaBase;
    const pctHtml = pct ? `<span class="prop-ia-pct">${escHtml(pct)}</span>` : "";
    return (
      `<span class="prop-ia-cell prop-ia-table-${escHtml(comparativo)}" role="img" ` +
      `aria-label="${escHtml(aria)}" title="${escHtml(title)}">` +
      `<span class="prop-ia-mark" aria-hidden="true"></span>${pctHtml}</span>`
    );
  }

  function atualizarAnaliseIaTabela(itemId, analise) {
    const item = propLastItems.find((r) => String(r.item_id) === String(itemId));
    if (!item || !analise) return;
    const estruturado = analise.resposta_estruturada || {};
    item.analise_ia = {
      status: analise.status,
      comparativo: estruturado.comparativo || null,
      desvio_percentual_aprox: estruturado.desvio_percentual_aprox ?? null,
      criado_em: analise.criado_em || null,
    };
    renderPropostasTabela();
  }

  function propMaxPage() {
    const size = Math.max(1, propPageSize || PROP_PAGE_SIZE);
    return Math.max(1, Math.ceil((propTotal || 0) / size));
  }

  function syncPropostasPager() {
    const pager = $("prop-pager");
    const label = $("prop-pager-label");
    const prev = $("prop-page-prev");
    const next = $("prop-page-next");
    if (!pager) return;
    const total = propTotal || 0;
    const size = Math.max(1, propPageSize || PROP_PAGE_SIZE);
    const maxP = propMaxPage();
    if (propPage > maxP) propPage = maxP;
    const show = total > size;
    pager.hidden = !show;
    if (!show) return;
    const from = total === 0 ? 0 : (propPage - 1) * size + 1;
    const to = Math.min(total, propPage * size);
    if (label) {
      label.textContent = `${from}–${to} de ${total} · pág. ${propPage}/${maxP}`;
    }
    if (prev) prev.disabled = propPage <= 1;
    if (next) next.disabled = propPage >= maxP;
  }

  function markPropostasSortHeaders() {
    document.querySelectorAll("#prop-tabela-head th.sortable").forEach((th) => {
      th.classList.toggle(
        "sort-asc",
        th.dataset.sort === propSortKey && propSortDir === "asc",
      );
      th.classList.toggle(
        "sort-desc",
        th.dataset.sort === propSortKey && propSortDir === "desc",
      );
    });
  }

  function renderPropostasResumo(resumo) {
    const el = $("prop-resumo");
    if (!el) return;
    if (!resumo || !resumo.itens) {
      el.hidden = true;
      el.innerHTML = "";
      return;
    }
    el.hidden = false;
    const chips = [
      ["Itens", Number(resumo.itens || 0).toLocaleString("pt-BR")],
      ["Contratações", Number(resumo.contratacoes || 0).toLocaleString("pt-BR")],
      ["Valor est.", resumo.valor_estimado_total_fmt || "—"],
      ["≤24h", Number(resumo.urgentes_24h || 0).toLocaleString("pt-BR"), "critica"],
      ["≤72h", Number(resumo.urgentes_72h || 0).toLocaleString("pt-BR"), "alta"],
    ];
    el.innerHTML =
      `<p class="prop-resumo-label">Síntese do recorte</p>` +
      `<div class="prop-chips">${chips
        .map(
          ([l, n, tone]) =>
            `<span class="prop-chip${tone ? ` prop-chip-${tone}` : ""}">` +
            `<span class="prop-chip-n">${escHtml(String(n))}</span>` +
            `<span class="prop-chip-l">${escHtml(l)}</span></span>`,
        )
        .join("")}</div>`;
  }

  function renderPropostasTabela() {
    const tbody = $("tbody-propostas");
    if (!tbody) return;
    markPropostasSortHeaders();
    if (!propLastItems.length) {
      tbody.innerHTML =
        `<tr><td colspan="${PROP_COLS}" class="muted">Nenhum item com proposta aberta neste filtro. ` +
        "Confira o horizonte, a coleta de itens e o prazo PNCP.</td></tr>";
      return;
    }
    tbody.innerHTML = propLastItems
      .map((r) => {
        const temResp = !!r.responsavel;
        const mark = pillResponsavel(r);
        const desc = r.descricao_resumida || "—";
        const uasgLabel = r.unidade_nome
          ? `${r.unidade_compradora} · ${r.unidade_nome}`
          : r.unidade_compradora || "—";
        const mod = r.modalidade_descricao || "";
        const encRaw = String(
          r?.data_encerramento_proposta_pncp || r?.encerramento_iso || "",
        ).trim();
        const enc = propFmtEncerramento(r);
        const encCell = enc
          ? `<td class="col-encerramento" title="${escHtml(encRaw || enc)}">${escHtml(enc)}</td>`
          : `<td class="col-encerramento muted">—</td>`;
        return `<tr data-item-id="${r.item_id}" class="${temResp ? "compras-row--acomp" : ""}" title="Ver detalhe do item">
          <td class="col-analise-ia">${pillAnaliseIa(r.analise_ia)}</td>
          <td class="col-prazo">${propPillUrgencia(r.urgencia, r.horas_restantes)}</td>
          ${encCell}
          <td class="col-num-compra" title="${escHtml(mod ? `${r.numero_compra} · ${mod}` : r.numero_compra || "")}"><strong>${escHtml(
            r.numero_compra || "—",
          )}</strong>${mark}</td>
          <td class="col-processo" title="${escHtml(r.processo || "")}">${escHtml(r.processo || "—")}</td>
          <td class="col-num col-item">${escHtml(r.numero_item ?? "—")}</td>
          <td class="col-descricao" title="${escHtml(r.descricao_resumida || "")}">${escHtml(desc)}</td>
          <td class="col-num col-qtd">${escHtml(r.quantidade || "—")}</td>
          <td class="col-num col-money">${escHtml(propFmtMoney(r.valor_unitario_estimado_num))}</td>
          <td class="col-num col-money">${escHtml(propFmtMoney(r.valor_total_num))}</td>
          <td class="col-num col-desvio">${propPillDesvio(r.desvio_preco)}</td>
          <td class="col-uasg" title="${escHtml(uasgLabel)}">${escHtml(r.unidade_compradora || "—")}</td>
        </tr>`;
      })
      .join("");
    tbody.querySelectorAll("tr[data-item-id]").forEach((tr) => {
      tr.addEventListener("click", () => abrirDetalheProposta(tr.dataset.itemId));
    });
  }

  async function loadPropostas() {
    if (!isVisaoFilial()) return;
    const filialAtual = propFilialIdAtual();
    if (
      !propFiltrosCarregados ||
      (filialAtual != null && propFiltrosFilialId !== filialAtual)
    ) {
      await carregarPropostasFiltros();
    }
    const params = propFiltroParams();
    const tbody = $("tbody-propostas");
    const meta = $("prop-consulta-meta");
    if (tbody) {
      tbody.innerHTML = `<tr><td colspan="${PROP_COLS}" class="muted">Carregando…</td></tr>`;
    }
    const [lista, resumo] = await Promise.all([
      api(`/api/propostas-abertas/itens?${params}`),
      api(`/api/propostas-abertas/resumo?${params}`),
    ]);
    if (!lista.res.ok) {
      propLastItems = [];
      propTotal = 0;
      if (tbody) {
        tbody.innerHTML = `<tr><td colspan="${PROP_COLS}" class="muted">${escHtml(
          lista.body?.detail || "Falha ao carregar.",
        )}</td></tr>`;
      }
      if (meta) meta.textContent = "Consulta indisponível.";
      renderPropostasResumo(null);
      syncPropostasPager();
      flashUnidade(lista.body?.detail || "Falha ao carregar propostas abertas.");
      return;
    }
    const body = lista.body || {};
    propLastItems = body.items || [];
    propTotal = Number(body.total || 0);
    propPageSize = Number(body.page_size) || PROP_PAGE_SIZE;
    propPage = Number(body.page) || propPage || 1;
    const horizonte = $("prop-filtro-horizonte")?.value || "todos";
    const rotuloEscopo = state.me?.escopo?.rotulo || "";
    if (meta) {
      meta.textContent =
        `${propTotal.toLocaleString("pt-BR")} item(ns) · horizonte ${horizonte}` +
        (rotuloEscopo ? ` · ${rotuloEscopo}` : "") +
        (body.aviso ? ` · ${body.aviso}` : "");
    }
    renderPropostasResumo(resumo.res.ok ? resumo.body : null);
    syncPropostasPager();
    renderPropostasTabela();
    await loadPropostasJobMercado();
  }

  function pararPollPropostasJobMercado() {
    if (propJobMercadoPoll) {
      clearInterval(propJobMercadoPoll);
      propJobMercadoPoll = null;
    }
  }

  function renderPropostasJobMercado(body) {
    const box = $("prop-job-mercado");
    const meta = $("prop-job-mercado-status");
    const btn = $("btn-prop-job-mercado");
    const btnCancel = $("btn-prop-job-mercado-cancelar");
    if (!box || !meta) return;
    if (!propEhAdmin()) {
      box.hidden = true;
      pararPollPropostasJobMercado();
      return;
    }
    box.hidden = false;
    const orc = body?.orcamento || {};
    const pend = body?.pendentes;
    const pendTxt =
      pend == null
        ? "pendentes —"
        : `${Number(pend).toLocaleString("pt-BR")} Material(is) sem IA OK na fila global`;
    const autoTxt = orc.habilitado
      ? orc.modo_noturno === "tempo"
        ? `noite: drena até ${Math.round(orc.max_sec || 0)}s`
        : `noite: lote ${orc.limit || 0}`
      : "noite: desligada";
    if (body?.running) {
      const atual = body.atual?.descricao || body.atual?.item_id || "…";
      meta.textContent =
        `Lote IA em andamento · ${body.processados || 0}/${body.total || "?"} · ` +
        `${atual} · ${pendTxt}`;
      if (btn) btn.disabled = true;
      if (btnCancel) btnCancel.hidden = false;
      return;
    }
    if (btnCancel) btnCancel.hidden = true;
    if (btn) btn.disabled = false;
    const r = body?.resultado;
    if (r && typeof r.total === "number") {
      meta.textContent =
        `${pendTxt} · ${autoTxt} · último lote: ${r.ok_count || 0} ok / ` +
        `${r.erros || 0} erro(s) de ${r.processados || r.total || 0}` +
        (r.motivo_parada ? ` · ${r.motivo_parada}` : "");
      return;
    }
    meta.textContent = `${pendTxt} · ${autoTxt} · prazo mais curto primeiro`;
  }

  async function loadPropostasJobMercado() {
    if (!propEhAdmin() || !isVisaoFilial()) {
      renderPropostasJobMercado(null);
      return null;
    }
    const { res, body } = await api("/api/propostas-abertas/job/mercado-ia");
    if (!res.ok) {
      const meta = $("prop-job-mercado-status");
      const box = $("prop-job-mercado");
      if (box) box.hidden = false;
      if (meta) meta.textContent = body?.detail || "Fila IA indisponível.";
      return null;
    }
    renderPropostasJobMercado(body);
    if (body.running) {
      propJobMercadoViuRodando = true;
      if (!propJobMercadoPoll) {
        propJobMercadoPoll = setInterval(() => {
          loadPropostasJobMercado().catch(() => {});
        }, 2500);
      }
    } else {
      pararPollPropostasJobMercado();
      if (propJobMercadoViuRodando) {
        propJobMercadoViuRodando = false;
        loadPropostas();
      }
    }
    return body;
  }

  function propDl(pairs) {
    return pairs
      .filter(([, v]) => v != null && String(v).trim() !== "")
      .map(
        ([k, v]) =>
          `<dt>${escHtml(k)}</dt><dd>${
            k === "Link PNCP"
              ? `<a href="${escHtml(v)}" target="_blank" rel="noopener">Abrir no PNCP</a>`
              : escHtml(v)
          }</dd>`,
      )
      .join("");
  }

  function fmtFaixaMoedaProp(n) {
    if (n == null || n === "") return "—";
    return propFmtMoney(n);
  }

  function renderPropIaResultado(analise) {
    const box = $("modal-prop-ia-resultado");
    if (!box) return;
    if (!analise) {
      box.hidden = true;
      box.innerHTML = "";
      box.classList.remove("err");
      return;
    }
    box.hidden = false;
    const ok = analise.status === "ok";
    box.classList.toggle("err", !ok);
    if (!ok) {
      box.innerHTML =
        `<p class="prop-ia-resultado-meta"><span class="prop-ia-status-erro">Erro</span>` +
        `${analise.criado_em ? ` · ${escHtml(analise.criado_em)}` : ""}` +
        `${analise.provedor_nome ? ` · ${escHtml(analise.provedor_nome)}` : ""}</p>` +
        `<p class="prop-ia-texto">${escHtml(analise.erro || "Falha na busca de preços de mercado.")}</p>`;
      return;
    }
    const est = analise.resposta_estruturada || {};
    const faixa = est.faixa_unitario || {};
    const comp = est.comparativo || "";
    const compLabel = PROP_COMP_LABEL[comp] || "";
    const metaParts = [analise.criado_em, analise.provedor_nome, analise.modelo].filter(Boolean);
    let faixaHtml = "";
    if (faixa.minimo != null || faixa.tipico != null || faixa.maximo != null) {
      faixaHtml =
        `<div class="prop-ia-faixa">` +
        `<div class="prop-ia-faixa-chip"><span>Mín.</span><strong>${escHtml(fmtFaixaMoedaProp(faixa.minimo))}</strong></div>` +
        `<div class="prop-ia-faixa-chip"><span>Típico</span><strong>${escHtml(fmtFaixaMoedaProp(faixa.tipico))}</strong></div>` +
        `<div class="prop-ia-faixa-chip"><span>Máx.</span><strong>${escHtml(fmtFaixaMoedaProp(faixa.maximo))}</strong></div>` +
        `</div>`;
    }
    const desvio = est.desvio_percentual_aprox;
    const desvioHtml =
      desvio != null && Number.isFinite(Number(desvio))
        ? `<p class="prop-ia-desvio">Desvio aproximado vs. processo: <strong>${Number(desvio) > 0 ? "+" : ""}${escHtml(String(Number(desvio)))}%</strong></p>`
        : "";
    const achados = Array.isArray(est.achados) ? est.achados : [];
    let achadosHtml = "";
    if (achados.length) {
      const tipoLabel = {
        marketplace: "Marketplace",
        varejo: "Varejo",
        atacado_b2b: "Atacado / B2B",
        painel_publico: "Painel público",
        catalogo: "Catálogo",
        fabricante: "Fabricante",
        outro: "Outro",
      };
      const rows = achados
        .map((a) => {
          const site = a?.site || "—";
          const tipo = tipoLabel[a?.tipo] || a?.tipo || "—";
          const preco = a?.preco_unitario != null ? fmtFaixaMoedaProp(a.preco_unitario) : "—";
          const produto = a?.produto || "—";
          const ref = a?.referencia_data || "";
          const nota = a?.nota || "";
          const url = (a?.url && String(a.url).trim()) || "";
          const urlCell =
            url && /^https?:\/\//i.test(url)
              ? `<a href="${escHtml(url)}" target="_blank" rel="noopener noreferrer" class="prop-ia-achado-link">Abrir</a>`
              : `<span class="muted">${escHtml(url || "—")}</span>`;
          const detalhe = [ref, nota].filter(Boolean).join(" · ");
          return (
            `<tr><td><strong>${escHtml(site)}</strong><br><span class="prop-ia-achado-tipo">${escHtml(tipo)}</span></td>` +
            `<td class="col-num">${escHtml(preco)}</td>` +
            `<td>${escHtml(produto)}${detalhe ? `<br><span class="muted">${escHtml(detalhe)}</span>` : ""}</td>` +
            `<td>${urlCell}</td></tr>`
          );
        })
        .join("");
      achadosHtml =
        `<div class="prop-ia-achados"><h5 class="prop-ia-achados-titulo">Sites e preços encontrados</h5>` +
        `<div class="table-wrap prop-ia-achados-scroll"><table class="data-table prop-ia-achados-table">` +
        `<thead><tr><th>Site / fonte</th><th class="col-num">Preço unit.</th><th>Produto / oferta</th><th>Referência</th></tr></thead>` +
        `<tbody>${rows}</tbody></table></div></div>`;
    }
    const textoVisivel = est.resumo_item
      ? [
          est.resumo_item,
          est.observacoes ? `\n\nObservações: ${est.observacoes}` : "",
          Array.isArray(est.fontes) && est.fontes.length
            ? `\n\nFontes: ${est.fontes.join("; ")}`
            : "",
        ].join("")
      : analise.resposta_texto || "—";
    const bruto =
      analise.resposta_texto && est.resumo_item
        ? `<details class="prop-prompt-wrap"><summary>Resposta completa da IA</summary><pre class="prop-ia-texto">${escHtml(analise.resposta_texto)}</pre></details>`
        : "";
    box.innerHTML =
      `<p class="prop-ia-resultado-meta"><span class="prop-ia-status-ok">Concluída</span>` +
      `${metaParts.length ? ` · ${escHtml(metaParts.join(" · "))}` : ""}</p>` +
      `${compLabel ? `<span class="prop-ia-comparativo prop-ia-comp-${escHtml(comp)}">${escHtml(compLabel)}</span>` : ""}` +
      `${faixaHtml}${desvioHtml}${achadosHtml}` +
      `<pre class="prop-ia-texto">${escHtml(textoVisivel)}</pre>${bruto}`;
  }

  function renderPropIaHistorico(historico) {
    const wrap = $("modal-prop-ia-historico-wrap");
    const ul = $("modal-prop-ia-historico");
    if (!wrap || !ul) return;
    const lista = Array.isArray(historico) ? historico : [];
    if (!lista.length) {
      wrap.hidden = true;
      ul.innerHTML = "";
      return;
    }
    wrap.hidden = false;
    ul.innerHTML = lista
      .map((a) => {
        const stCls =
          a.status === "ok"
            ? "prop-ia-status-ok"
            : a.status === "erro"
              ? "prop-ia-status-erro"
              : "prop-ia-status-pendente";
        const stLabel = a.status === "ok" ? "ok" : a.status === "erro" ? "erro" : a.status || "—";
        return (
          `<li data-analise-id="${a.id}">` +
          `<span class="${stCls}">${escHtml(stLabel)}</span>` +
          `<span>${escHtml(a.criado_em || "—")}</span>` +
          `<span class="muted">${escHtml(a.provedor_nome || a.modelo || "—")}</span>` +
          `<button type="button" class="btn btn-secondary btn-sm btn-prop-ver-analise">Ver</button></li>`
        );
      })
      .join("");
    ul.querySelectorAll(".btn-prop-ver-analise").forEach((btn) => {
      btn.addEventListener("click", () => {
        const id = Number(btn.closest("li")?.dataset.analiseId);
        const found = lista.find((x) => x.id === id);
        if (found) renderPropIaResultado(found);
      });
    });
  }

  function resetPropIaPainel() {
    propMercadoPrompt = "";
    const promptEl = $("modal-prop-prompt");
    if (promptEl) promptEl.textContent = "";
    const wrap = $("modal-prop-prompt-wrap");
    if (wrap) wrap.open = false;
    const meta = $("modal-prop-ia-meta");
    if (meta) meta.textContent = "";
    renderPropIaResultado(null);
    renderPropIaHistorico([]);
    const btn = $("btn-prop-buscar-mercado");
    if (btn) {
      const admin = propEhAdmin();
      btn.hidden = false;
      btn.disabled = !admin || propMercadoBusy;
      btn.title = admin
        ? "Consulta preços de mercado via tokens ativos"
        : "Somente administradores podem disparar a busca";
      btn.textContent = "Buscar preços de mercado";
    }
  }

  async function carregarPropMercadoIa(itemId) {
    const meta = $("modal-prop-ia-meta");
    const { res, body } = await api(`/api/propostas-abertas/itens/${itemId}/mercado-ia`);
    if (!res.ok) {
      if (meta) meta.textContent = body?.detail || "Falha ao carregar análises de IA.";
      return;
    }
    propMercadoPrompt = body.prompt_previsto || "";
    const promptEl = $("modal-prop-prompt");
    if (promptEl) promptEl.textContent = propMercadoPrompt;
    if (body.aviso && $("modal-prop-ia-aviso")) {
      $("modal-prop-ia-aviso").textContent =
        `${body.aviso} Utiliza os tokens ativos cadastrados em Operação → Provedores de IA.`;
    }
    renderPropIaHistorico(body.historico || []);
    if (body.ultima) {
      renderPropIaResultado(body.ultima);
      if (meta) {
        meta.textContent = body.historico?.length
          ? `${body.historico.length} análise(s) registrada(s)`
          : "";
      }
    } else if (meta) {
      meta.textContent = propEhAdmin()
        ? "Nenhuma busca ainda — use o botão para consultar o mercado via IA."
        : "Nenhuma análise registrada para este item.";
    }
  }

  async function buscarPrecoMercadoIa() {
    if (!propItemAtualId || propMercadoBusy) return;
    if (!propEhAdmin()) {
      const meta = $("modal-prop-ia-meta");
      if (meta) meta.textContent = "Somente administradores podem disparar a busca.";
      return;
    }
    propMercadoBusy = true;
    const btn = $("btn-prop-buscar-mercado");
    const meta = $("modal-prop-ia-meta");
    if (btn) {
      btn.disabled = true;
      btn.textContent = "Consultando IA…";
    }
    if (meta) {
      meta.textContent =
        "Enviando prompt com Descrição, NCM, Qtd, Unitário e Total est.…";
    }
    try {
      const { res, body } = await api(
        `/api/propostas-abertas/itens/${propItemAtualId}/mercado-ia`,
        { method: "POST", body: "{}" },
      );
      if (!res.ok) {
        throw new Error(body?.detail || "Falha na busca.");
      }
      renderPropIaResultado(body);
      atualizarAnaliseIaTabela(propItemAtualId, body);
      await carregarPropMercadoIa(propItemAtualId);
      if (meta) {
        meta.textContent =
          body.status === "ok"
            ? `Busca concluída via ${body.provedor_nome || "IA"}${body.modelo ? ` · ${body.modelo}` : ""}.`
            : body.erro || "Busca finalizada com erro — item original intacto.";
      }
    } catch (err) {
      if (meta) meta.textContent = err.message || "Falha na busca.";
      renderPropIaResultado({
        status: "erro",
        erro: err.message || "Falha na busca de preços de mercado.",
        criado_em: new Date().toISOString().slice(0, 19),
      });
    } finally {
      propMercadoBusy = false;
      if (btn) {
        btn.disabled = !propEhAdmin();
        btn.textContent = "Buscar preços de mercado";
      }
    }
  }

  async function abrirDetalheProposta(itemId) {
    const { res, body } = await api(`/api/propostas-abertas/itens/${itemId}`);
    if (!res.ok) {
      flashUnidade(body?.detail || "Falha ao carregar item.");
      return;
    }
    propItemAtual = body;
    propItemAtualId = itemId;
    resetPropIaPainel();
    const dlg = $("modal-prop-item");
    const it = body.item || {};
    const c = body.contratacao || {};
    const titulo = [
      it.numero_item != null ? `Item ${it.numero_item}` : null,
      c.numero || null,
    ]
      .filter(Boolean)
      .join(" · ");
    $("modal-prop-titulo").textContent = titulo || "Item · proposta aberta";
    $("modal-prop-meta").textContent = [
      c.unidade_compradora ? `UASG ${c.unidade_compradora}` : null,
      c.modalidade_descricao,
      c.horas_restantes != null ? `${c.horas_restantes}h restantes` : null,
    ]
      .filter(Boolean)
      .join(" · ");
    $("modal-prop-leitura").textContent = body.leitura || "";
    $("modal-prop-dados-item").innerHTML = propDl([
      ["Descrição", it.descricao_resumida],
      ["Detalhe", it.descricao_detalhada],
      ["NCM", it.codigo_ncm],
      ["Catálogo", it.cod_item_catalogo],
      ["Tipo", it.material_ou_servico_nome || it.material_ou_servico],
      ["Qtd", it.quantidade],
      ["Unidade", it.unidade_medida],
      ["Unitário est.", it.valor_unitario_estimado],
      ["Total est.", it.valor_total],
      ["Situação", it.situacao_item],
    ]);
    $("modal-prop-contratacao").innerHTML = propDl([
      ["Nº compra", c.numero],
      ["Processo", c.processo],
      ["Ano", c.ano],
      ["Modalidade", c.modalidade_descricao],
      ["UASG", c.unidade_compradora],
      ["Unidade", c.unidade_nome],
      ["Encerramento", c.data_encerramento_proposta_pncp],
      ["Link PNCP", c.link_pncp],
      ["Objeto", c.objeto],
    ]);
    const b = body.benchmark_catalogo;
    const desvio = body.desvio_preco;
    if (b) {
      $("modal-prop-benchmark").innerHTML = propDl([
        ["Origem", b.origem === "catalogo" ? "Mesmo catálogo" : "Mesma descrição"],
        ["Amostras", b.amostras],
        ["Mediana", b.mediana_fmt],
        ["Mínimo", b.minimo_fmt],
        ["Máximo", b.maximo_fmt],
        ["Média", b.media_fmt],
        ["Desvio", desvio?.percentual_fmt],
      ]);
    } else {
      $("modal-prop-benchmark").innerHTML =
        "<p class='muted' style='margin:0'>Sem amostra local suficiente.</p>";
    }
    const chave = $("modal-prop-campos-chave");
    if (chave) {
      const cards = [
        ["Prazo", propPillUrgencia(c.urgencia, c.horas_restantes)],
        ["Unitário", escHtml(it.valor_unitario_estimado || "—")],
        ["vs mediana", propPillDesvio(desvio)],
        ["Total", escHtml(it.valor_total || "—")],
      ];
      chave.innerHTML = cards
        .map(
          ([l, v]) =>
            `<div class="prop-chave"><span class="prop-chave-l">${escHtml(l)}</span>` +
            `<span class="prop-chave-v">${v}</span></div>`,
        )
        .join("");
    }
    const comps = body.comparaveis || [];
    $("modal-prop-comp-meta").textContent = comps.length
      ? `${comps.length} comparável(is) na base local`
      : "Nenhum comparável encontrado.";
    const tb = $("modal-prop-comparaveis");
    if (tb) {
      tb.innerHTML = comps.length
        ? comps
            .map(
              (x) => `<tr>
                <td>${escHtml(x.numero_compra || "—")}</td>
                <td>${escHtml(x.processo || "—")}</td>
                <td>${escHtml(x.unidade_nome || "—")}</td>
                <td class="col-num">${escHtml(x.valor_unitario || "—")}</td>
                <td>${escHtml(x.origem_preco || "—")}</td>
              </tr>`,
            )
            .join("")
        : `<tr><td colspan="5" class="muted">Sem comparáveis.</td></tr>`;
    }
    if (dlg && typeof dlg.showModal === "function") dlg.showModal();
    else if (dlg) dlg.setAttribute("open", "");
    await carregarPropMercadoIa(itemId);
  }

  function fecharModalProposta() {
    const dlg = $("modal-prop-item");
    propItemAtual = null;
    propItemAtualId = null;
    if (!dlg) return;
    if (typeof dlg.close === "function") dlg.close();
    else dlg.removeAttribute("open");
  }

  $("form-propostas-busca")?.addEventListener("submit", (ev) => {
    ev.preventDefault();
    propPage = 1;
    loadPropostas();
  });
  $("btn-prop-limpar")?.addEventListener("click", () => {
    limparPropostasFiltros();
    loadPropostas();
  });
  $("prop-page-prev")?.addEventListener("click", () => {
    if (propPage <= 1) return;
    propPage -= 1;
    loadPropostas();
  });
  $("prop-page-next")?.addEventListener("click", () => {
    if (propPage >= propMaxPage()) return;
    propPage += 1;
    loadPropostas();
  });
  $("prop-tabela-head")?.addEventListener("click", (ev) => {
    const th = ev.target.closest("th.sortable");
    if (!th || !th.dataset.sort) return;
    const key = th.dataset.sort;
    if (propSortKey === key) {
      propSortDir = propSortDir === "asc" ? "desc" : "asc";
    } else {
      propSortKey = key;
      propSortDir = key === "horas_restantes" ? "asc" : "asc";
    }
    propPage = 1;
    loadPropostas();
  });
  $("modal-prop-fechar")?.addEventListener("click", () => fecharModalProposta());
  $("modal-prop-item")?.addEventListener("click", (ev) => {
    if (ev.target === $("modal-prop-item")) fecharModalProposta();
  });
  $("btn-prop-abrir-compra")?.addEventListener("click", () => {
    const cid = propItemAtual?.contratacao?.id;
    if (!cid) return;
    fecharModalProposta();
    abrirDetalheCompra(cid);
  });
  $("btn-prop-buscar-mercado")?.addEventListener("click", () => {
    buscarPrecoMercadoIa();
  });
  $("btn-prop-job-mercado")?.addEventListener("click", async () => {
    if (!propEhAdmin()) return;
    const btn = $("btn-prop-job-mercado");
    if (btn) btn.disabled = true;
    try {
      const { res, body } = await api("/api/propostas-abertas/job/mercado-ia", {
        method: "POST",
      });
      if (!res.ok) {
        flashUnidade(body?.detail || "Falha ao iniciar o lote IA.");
        if (btn) btn.disabled = false;
        return;
      }
      flashUnidade("Lote IA iniciado · prazo mais curto primeiro.");
      propJobMercadoViuRodando = true;
      await loadPropostasJobMercado();
    } catch (err) {
      flashUnidade(err.message || "Falha ao iniciar o lote IA.");
      if (btn) btn.disabled = false;
    }
  });
  $("btn-prop-job-mercado-cancelar")?.addEventListener("click", async () => {
    const { res, body } = await api("/api/propostas-abertas/job/mercado-ia/cancelar", {
      method: "POST",
    });
    flashUnidade(body?.mensagem || (res.ok ? "Cancelamento solicitado." : "Falha ao cancelar."));
    await loadPropostasJobMercado();
  });

  const ICONE_ACAO_PATH = {
    refresh:
      "M8 1.5a6.5 6.5 0 0 0-5.7 3.4V3.25a.75.75 0 0 0-1.5 0v3.5c0 .41.34.75.75.75h3.5a.75.75 0 0 0 0-1.5H3.48A5 5 0 1 1 3 8a.75.75 0 0 0-1.5 0A6.5 6.5 0 1 0 8 1.5z",
    sync: "M8 1.5a6.5 6.5 0 0 0-5.7 3.4V3.25a.75.75 0 0 0-1.5 0v3.5c0 .41.34.75.75.75h3.5a.75.75 0 0 0 0-1.5H3.48A5 5 0 1 1 3 8a.75.75 0 0 0-1.5 0A6.5 6.5 0 1 0 8 1.5z",
    edit: "M11.7 1.8a1.4 1.4 0 0 1 2 0l.5.5a1.4 1.4 0 0 1 0 2L6.4 12.1 3 13l.9-3.4 7.8-7.8zM10.6 3.4 5 9l-.3 1.2L5.9 9.9l5.6-5.6-.9-.9z",
    code: "M5.7 4.2 2.4 8l3.3 3.8.9-.8L3.9 8l2.7-3-.9-.8zm4.6 0-.9.8L12.1 8l-2.7 3 .9.8L13.6 8l-3.3-3.8zM8.7 3.2 6.4 12.8l1 .3 2.3-9.6-1-.3z",
    id: "M2.5 3.2h11c.7 0 1.2.5 1.2 1.2v7.2c0 .7-.5 1.2-1.2 1.2h-11c-.7 0-1.2-.5-1.2-1.2V4.4c0-.7.5-1.2 1.2-1.2zm.4 1.5v1.4h2.2V4.7H2.9zm3.4 0v1.4h6.8V4.7H6.3zM2.9 8v3h10.2V8H2.9z",
    trash:
      "M6.2 2.2h3.6l.4.8H13v1.2H3V3h2.8l.4-.8zM4.1 5.2h7.8l-.5 8.1c0 .5-.4.9-.9.9H5.5c-.5 0-.9-.4-.9-.9L4.1 5.2zm2 1.4v5.4h1V6.6h-1zm2.4 0v5.4h1V6.6h-1z",
    pause: "M4.4 3.2h2.2v9.6H4.4V3.2zm5 0h2.2v9.6H9.4V3.2z",
    play: "M5 3.2v9.6L12.4 8 5 3.2z",
    unlock:
      "M8 1.8a3 3 0 0 0-3 3V6.2H4.2c-.6 0-1 .4-1 1v5.4c0 .6.4 1 1 1h7.6c.6 0 1-.4 1-1V7.2c0-.6-.4-1-1-1H6.4V4.8A1.6 1.6 0 0 1 9.4 4a.75.75 0 0 0 1.4-.5A3.1 3.1 0 0 0 8 1.8z",
    lock: "M8 1.8a3 3 0 0 0-3 3V6.2H4.2c-.6 0-1 .4-1 1v5.4c0 .6.4 1 1 1h7.6c.6 0 1-.4 1-1V7.2c0-.6-.4-1-1-1H11V4.8a3 3 0 0 0-3-3zm0 1.5a1.5 1.5 0 0 1 1.5 1.5V6.2h-3V4.8A1.5 1.5 0 0 1 8 3.3z",
    open: "M3.2 3.2h4.1v1.3H4.5v7h7V8.8h1.3v3.5c0 .4-.3.7-.7.7H3.9c-.4 0-.7-.3-.7-.7V3.9c0-.4.3-.7.7-.7zm6.2 0h3.4v3.4h-1.3V5.5L8.2 8.8 7.3 7.9l3.3-3.3H9.4V3.2z",
    eye: "M8 3.4c3.2 0 5.6 2.3 6.5 4.6C13.6 10.3 11.2 12.6 8 12.6S2.4 10.3 1.5 8C2.4 5.7 4.8 3.4 8 3.4zm0 1.4A3.2 3.2 0 1 0 8 11.2 3.2 3.2 0 0 0 8 4.8zm0 1.4A1.8 1.8 0 1 1 8 9.8 1.8 1.8 0 0 1 8 6.2z",
    map: "M2.4 3.4 6 2.2l4 1.4 3.6-1.2v10.2L10 13.8 6 12.4 2.4 13.6V3.4zm4.3.5v7.3l2.6.9V5.3L6.7 3.9z",
    undo: "M7.2 3.1 3.4 6.4l3.8 3.3V7.6h2.4a3.2 3.2 0 1 1 0 6.4H6.2v-1.4h3.4a1.8 1.8 0 1 0 0-3.6H7.2v-1.9z",
    check: "M6.4 11.3 2.8 7.7l1.1-1.1 2.5 2.5 5.7-5.7 1.1 1.1-6.8 6.8z",
    save: "M3.2 2.4h7.4L13.6 5v8.2c0 .4-.3.8-.8.8H3.2c-.4 0-.8-.4-.8-.8V3.2c0-.4.4-.8.8-.8zm1.4 1.3v3.2h5.2V3.7H4.6zm0 9h6.8V8.4H4.6v4.3z",
    close:
      "M4.2 3.1a.75.75 0 0 1 1.06 0L8 5.84l2.74-2.74a.75.75 0 1 1 1.06 1.06L9.06 6.9l2.74 2.74a.75.75 0 1 1-1.06 1.06L8 7.96l-2.74 2.74a.75.75 0 0 1-1.06-1.06L6.94 6.9 4.2 4.16a.75.75 0 0 1 0-1.06z",
    filter: "M2.4 3.2h11.2l-4.2 5v4.2l-2.8 1.2V8.2L2.4 3.2z",
    plus: "M7.25 2.6h1.5v4.65H13.4v1.5H8.75V13.4h-1.5V8.75H2.6v-1.5h4.65V2.6z",
    link: "M6.4 9.6 5.3 10.7a2.2 2.2 0 0 1-3.1-3.1L4.4 5.4a2.2 2.2 0 0 1 3.1 0l.4.4-1 1-.4-.4a.8.8 0 0 0-1.1 0L3.2 8.6a.8.8 0 0 0 1.1 1.1l1.1-1.1 1 1zm3.2-3.2 1.1-1.1a2.2 2.2 0 0 1 3.1 3.1L11.6 10.6a2.2 2.2 0 0 1-3.1 0l-.4-.4 1-1 .4.4a.8.8 0 0 0 1.1 0l2.2-2.2a.8.8 0 0 0-1.1-1.1L10.6 7.4l-1-1z",
    search:
      "M11.7 10.3a5.5 5.5 0 1 0-1.4 1.4l3.3 3.3a1 1 0 0 0 1.4-1.4l-3.3-3.3zM6.5 10a3.5 3.5 0 1 1 0-7 3.5 3.5 0 0 1 0 7z",
    spark: "M8 1.6 9.1 6 13.6 7.2 9.1 8.4 8 12.8 6.9 8.4 2.4 7.2 6.9 6 8 1.6zM12.2 10.4l.5 1.6 1.6.5-1.6.5-.5 1.6-.5-1.6-1.6-.5 1.6-.5.5-1.6z",
    archive:
      "M2.6 3.2h10.8v2.2H2.6V3.2zm.6 3.2h9.6v6.2c0 .5-.4.9-.9.9H4.1c-.5 0-.9-.4-.9-.9V6.4zm3 1.6v1.3h3.6V8H6.2z",
    mail: "M2.4 3.6h11.2c.4 0 .8.3.8.8v7.2c0 .4-.4.8-.8.8H2.4c-.4 0-.8-.4-.8-.8V4.4c0-.5.4-.8.8-.8zm.4 1.5v.3L8 8.7l5.2-3.3v-.3H2.8zm0 1.8v4.3h10.4V6.9L8 10.2 2.8 6.9z",
    shield: "M8 1.7 13 3.4v4.1c0 3-2.1 5.4-5 6.3-2.9-.9-5-3.3-5-6.3V3.4L8 1.7zm0 2.1L4.6 4.8v2.7c0 2.1 1.4 3.9 3.4 4.7 2-.8 3.4-2.6 3.4-4.7V4.8L8 3.8z",
    shieldoff:
      "M8 1.7 13 3.4v4.1c0 3-2.1 5.4-5 6.3-2.9-.9-5-3.3-5-6.3V3.4L8 1.7zM4.4 4.2l7.4 7.4-.9.9-1.2-1.2A6 6 0 0 1 8 12.6c-2-.8-3.4-2.6-3.4-4.7V5.6l-.2-.2v-1.2z",
    logout: "M6.2 2.6h-3c-.4 0-.8.3-.8.8v9.2c0 .4.4.8.8.8h3v-1.3H3.8V3.9h2.4V2.6zm3.1 2.2-.9.9 1.5 1.5H6.4v1.3h3.5l-1.5 1.5.9.9L13 7.7 9.3 4.8z",
    user: "M8 2.2a2.5 2.5 0 1 1 0 5 2.5 2.5 0 0 1 0-5zM3.4 12.8c0-2.2 1.9-3.6 4.6-3.6s4.6 1.4 4.6 3.6v.6H3.4v-.6z",
    useroff:
      "M8 2.2a2.5 2.5 0 1 1 0 5 2.5 2.5 0 0 1 0-5zM3.4 12.8c0-2.2 1.9-3.6 4.6-3.6.6 0 1.2.1 1.7.3l-5.4 2.7c-.6.1-.9.4-.9.6zm8.3-1.2 1.4 1.4-.9.9-1.4-1.4-1.4 1.4-.9-.9 1.4-1.4-1.4-1.4.9-.9 1.4 1.4 1.4-1.4.9.9-1.4 1.4z",
    message:
      "M2.6 2.8h10.8c.5 0 .9.4.9.9v6.2c0 .5-.4.9-.9.9H7.1L4.2 13.2V10.8H2.6c-.5 0-.9-.4-.9-.9V3.7c0-.5.4-.9.9-.9z",
    login: "M9.4 2.6h3.4c.4 0 .8.3.8.8v9.2c0 .4-.4.8-.8.8H9.4v-1.3h2.6V3.9H9.4V2.6zM3 7.1h4.2L5.8 5.7l.9-.9L9.8 7.8 6.7 10.9l-.9-.9 1.4-1.4H3V7.1z",
  };

  const ICONE_POR_ROTULO = {
    Editar: "edit",
    "Alterar nome": "edit",
    "Alterar código": "code",
    "Alterar CNPJ": "id",
    "Informar CNPJ": "id",
    Excluir: "trash",
    Desativar: "pause",
    Ativar: "play",
    Reativar: "play",
    "Liberar sessão": "unlock",
    Abrir: "open",
    "Abrir visão": "open",
    "Abrir contratação": "open",
    Ver: "eye",
    "Ver Brasil": "map",
    Monitorar: "eye",
    "Herdar de novo": "undo",
    Concluir: "check",
    Reabrir: "undo",
    Atualizar: "refresh",
    "Avaliar agora": "refresh",
    "Recalcular plano": "refresh",
    "Reprocessar falhas": "refresh",
    "Executar agora": "play",
    "Processar pendentes": "play",
    Salvar: "save",
    "Salvar alterações": "save",
    Cancelar: "close",
    Fechar: "close",
    Aplicar: "check",
    Filtrar: "filter",
    Lançar: "plus",
    Criar: "plus",
    "Criar organização": "plus",
    "Adicionar unidade": "plus",
    Vincular: "link",
    "Associar município": "plus",
    "Sincronizar catálogo": "sync",
    Enriquecer: "spark",
    Consultar: "search",
    "Backup agora": "archive",
    "Enviar teste": "mail",
    "Enviar acesso": "mail",
    "Ativar restrição": "lock",
    "Liberar acesso": "unlock",
    "Autorizar exceções nesta filial": "shield",
    "Autorizar / gerenciar exceções da filial": "shield",
    "Revogar autorização de exceções": "shieldoff",
    Sair: "logout",
    Assumir: "user",
    "Deixar de acompanhar": "useroff",
    "Registrar questionamento": "message",
    "Marcar respondido": "check",
    "Retirar questionamento": "undo",
    "Marcar todas": "check",
    Limpar: "close",
    Entrar: "login",
    "Criar administrador": "plus",
    "Encerrar sessão anterior e entrar": "login",
  };

  const SELETOR_BOTAO_TEXTO =
    ".ind-periodo-btn, .ind-analise-btn, .ind-metrica-btn, .ind-geo-mode-btn, .ind-geo-rank-item, .ind-quad-ano-btn, .ind-geo-fs, .ms-trigger, .link-vencedor, .nav-btn";

  function svgAcao(nome) {
    const d = ICONE_ACAO_PATH[nome] || ICONE_ACAO_PATH.check;
    return `<svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path fill="currentColor" d="${d}"/></svg>`;
  }

  function rotuloBotao(btn) {
    return (btn.textContent || "").replace(/\s+/g, " ").trim();
  }

  function decorarBotaoAcao(btn) {
    if (!(btn instanceof HTMLButtonElement)) return;
    if (btn.matches(SELETOR_BOTAO_TEXTO)) return;
    if (btn.querySelector("svg") && !rotuloBotao(btn)) {
      btn.classList.add("btn-icon");
      return;
    }
    const rotulo = rotuloBotao(btn);
    if (!rotulo) return;
    const icone = ICONE_POR_ROTULO[rotulo];
    if (!icone) return;
    const manterTexto =
      btn.closest("#form-auth-login") ||
      btn.closest("#form-auth-bootstrap") ||
      btn.id === "btn-auth-takeover";
    if (manterTexto) {
      if (btn.querySelector("svg")) return;
      btn.classList.add("btn-com-icone");
      btn.insertAdjacentHTML("afterbegin", svgAcao(icone));
      return;
    }
    const anterior = btn.dataset.iconeRotulo || "";
    if (!anterior) {
      if (!btn.getAttribute("title")) btn.setAttribute("title", rotulo);
      if (!btn.getAttribute("aria-label")) btn.setAttribute("aria-label", rotulo);
    } else if (anterior !== rotulo) {
      if (!btn.getAttribute("title") || btn.getAttribute("title") === anterior) {
        btn.setAttribute("title", rotulo);
      }
      btn.setAttribute("aria-label", rotulo);
    }
    btn.classList.add("btn-icon");
    btn.dataset.iconeRotulo = rotulo;
    btn.innerHTML = svgAcao(icone);
  }

  function decorarBotoesAcao(raiz) {
    const escopo = raiz && raiz.querySelectorAll ? raiz : document;
    if (escopo instanceof HTMLButtonElement) decorarBotaoAcao(escopo);
    escopo.querySelectorAll?.("button").forEach(decorarBotaoAcao);
  }

  const obsBotoesAcao = new MutationObserver((mutacoes) => {
    for (const m of mutacoes) {
      if (m.type === "characterData") {
        const btn = m.target.parentElement?.closest?.("button");
        if (btn) decorarBotaoAcao(btn);
        continue;
      }
      m.addedNodes.forEach((no) => {
        if (no.nodeType !== 1) {
          const btn = no.parentElement?.closest?.("button");
          if (btn && !btn.querySelector("svg")) decorarBotaoAcao(btn);
          return;
        }
        if (no.matches?.("button")) decorarBotaoAcao(no);
        no.querySelectorAll?.("button").forEach(decorarBotaoAcao);
        const dono = no.closest?.("button") || no.parentElement?.closest?.("button");
        if (dono && !dono.querySelector("svg")) decorarBotaoAcao(dono);
      });
    }
  });

  decorarBotoesAcao(document);
  obsBotoesAcao.observe(document.body, { childList: true, subtree: true, characterData: true });

  refreshMe();
})();
