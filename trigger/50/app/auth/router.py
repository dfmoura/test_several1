"""Rotas HTTP de autenticação e gestão de usuários."""

from __future__ import annotations

from datetime import date, datetime

from fastapi import APIRouter, Depends, HTTPException, Request, Response
from pydantic import BaseModel, Field
from sqlalchemy.orm import Session

from app.auth.acesso_mail import notificar_acesso_senha_definida
from app.auth.deps import require_admin, require_login
from app.auth import mfa as mfa_svc
from app.auth.passwords import gerar_senha_temporaria
from app.auth.rate_limit import login_limiter, mfa_limiter
from app.auth.service import (
    AuthError,
    MODO_MFA_CHALLENGE,
    MODO_MFA_ENROLL,
    PAPEL_ADMIN,
    atualizar_usuario,
    autenticar,
    criar_mfa_pendente,
    criar_sessao,
    criar_usuario,
    encerrar_sessao,
    encerrar_sessoes_usuario,
    limpar_mfa_pendente,
    limites_atual,
    listar_sessoes_ativas,
    listar_usuarios,
    mapa_presenca_sessoes,
    obter_usuario,
    precisa_bootstrap,
    usuario_do_mfa_pendente,
)
from app.config import (
    AUTH_LOGIN_RATE_LIMIT,
    AUTH_LOGIN_RATE_WINDOW_SEC,
    AUTH_MFA_CHALLENGE_TTL_SEC,
    AUTH_MFA_ENROLL_TTL_SEC,
    AUTH_MFA_PENDING_COOKIE,
    AUTH_MFA_RATE_LIMIT,
    AUTH_MFA_RATE_WINDOW_SEC,
    AUTH_SESSION_COOKIE,
    AUTH_SESSION_DIAS,
    auth_mfa_required,
    cookie_secure_for_request,
)
from app.database import Usuario, get_db

router = APIRouter(prefix="/api/auth", tags=["auth"])


class LoginIn(BaseModel):
    username: str = Field(min_length=1, max_length=80)
    password: str = Field(min_length=1, max_length=200)
    encerrar_sessao_anterior: bool = False


class BootstrapIn(BaseModel):
    username: str = Field(min_length=3, max_length=80)
    password: str = Field(min_length=6, max_length=200)


class UsuarioCreateIn(BaseModel):
    username: str = Field(min_length=3, max_length=80)
    password: str = Field(min_length=6, max_length=200)
    papel: str = Field(default="consulta", max_length=20)
    nome: str = Field(min_length=3, max_length=200)
    email: str = Field(min_length=5, max_length=254)
    telefone: str = Field(min_length=8, max_length=20)
    cpf: str = Field(min_length=11, max_length=14)
    data_nascimento: date
    enviar_acesso: bool = False


class UsuarioUpdateIn(BaseModel):
    ativo: bool | None = None
    password: str | None = Field(default=None, min_length=6, max_length=200)
    papel: str | None = Field(default=None, max_length=20)
    nome: str | None = Field(default=None, min_length=3, max_length=200)
    email: str | None = Field(default=None, min_length=5, max_length=254)
    telefone: str | None = Field(default=None, min_length=8, max_length=20)
    cpf: str | None = Field(default=None, min_length=11, max_length=14)
    data_nascimento: date | None = None
    enviar_acesso: bool = False


class UsuarioOut(BaseModel):
    id: int
    username: str
    papel: str
    ativo: bool
    nome: str | None = None
    email: str | None = None
    telefone: str | None = None
    cpf: str | None = None
    data_nascimento: date | None = None
    criado_em: datetime | None = None

    model_config = {"from_attributes": True}


class EnvioAcessoOut(BaseModel):
    solicitado: bool = False
    enviado: bool = False
    destino: str | None = None
    motivo: str | None = None


class UsuarioMutacaoOut(UsuarioOut):
    """Resposta de criar/atualizar com resultado opcional do e-mail de acesso."""

    envio_acesso: EnvioAcessoOut | None = None


class EnviarAcessoOut(BaseModel):
    ok: bool = True
    usuario_id: int
    username: str
    envio_acesso: EnvioAcessoOut


class UsuarioListaOut(UsuarioOut):
    sessao_ativa: bool
    ultimo_acesso: datetime | None = None


class UnidadeContextoOut(BaseModel):
    id: int
    organizacao_id: int
    tipo: str
    nome: str
    codigo: str | None = None
    organizacao_nome: str | None = None
    papel_unidade: str | None = None


class EscopoOut(BaseModel):
    """Escopo efetivo derivado do login (+ filtro opcional de visão)."""

    modo: str
    rotulo: str
    filtro_unidade_id: int | None = None
    filiais_ids: list[int] = []


class MeOut(UsuarioOut):
    permissoes: dict
    unidades: list[UnidadeContextoOut] = []
    escopo: EscopoOut | None = None
    # Compat: filtro de visão opcional (não é mais a fonte de autorização)
    unidade_ativa: UnidadeContextoOut | None = None
    filtro_visao: UnidadeContextoOut | None = None
    mfa_enabled: bool = False


class MfaChallengeIn(BaseModel):
    code: str | None = Field(default=None, max_length=32)
    recovery_code: str | None = Field(default=None, max_length=64)
    encerrar_sessao_anterior: bool | None = None


class MfaCodeIn(BaseModel):
    code: str = Field(min_length=6, max_length=32)


class MfaDisableIn(BaseModel):
    password: str = Field(min_length=1, max_length=200)
    code: str = Field(min_length=6, max_length=32)


class MfaStatusOut(BaseModel):
    mfa_enabled: bool
    mfa_required: bool
    recovery_remaining: int


class UnidadeAtivaIn(BaseModel):
    """Filtro de visão opcional — estreita o escopo dentro do ACL do login."""

    unidade_id: int | None = None


class BootstrapStatusOut(BaseModel):
    precisa_bootstrap: bool
    limites: dict


class LimitesOut(BaseModel):
    limites: dict


def _permissoes(user: Usuario) -> dict:
    """ACL de UI/navegação — espelhado no menu e no guard de hash.

    Admin: todas as páginas do menu.
    Consulta: só o grupo Análise, sem Alertas. Compras/Propostas/CNPJs
    dependem da visão filial; Consolidado depende da visão matriz
    (escopo ≠ papel — filtrado no frontend).
    """
    admin = user.papel == PAPEL_ADMIN
    return {
        "papel": user.papel,
        "admin": admin,
        "paginas": {
            # Análise
            "inicio": True,
            "consolidado": True,  # UI: só visão matriz/rede (escopo ≠ papel)
            "alertas": admin,
            "compras": True,
            "propostas": True,
            "vencedores": True,
            # Dados — só admin
            "coleta": admin,
            "enriquecimento": admin,
            "operacao": admin,
            # Cadastros — só admin
            "organizacao": admin,
            "territorio": admin,
            "configuracao": admin,
            "usuarios": admin,
            "backlog": admin,
            # Conta — Authenticator (todos os logados)
            "seguranca": True,
            # Compat legada
            "consultas": True,
        },
    }


def _usuario_out(user: Usuario) -> UsuarioOut:
    return UsuarioOut.model_validate(user)


def _usuario_lista_out(user: Usuario, ultimo_acesso: datetime | None) -> UsuarioListaOut:
    return UsuarioListaOut(
        **_usuario_out(user).model_dump(),
        sessao_ativa=ultimo_acesso is not None,
        ultimo_acesso=ultimo_acesso,
    )


def _unidade_contexto(u, papel: str | None = None) -> UnidadeContextoOut:
    return UnidadeContextoOut(
        id=u.id,
        organizacao_id=u.organizacao_id,
        tipo=u.tipo,
        nome=u.nome,
        codigo=u.codigo,
        organizacao_nome=u.organizacao.nome if getattr(u, "organizacao", None) else None,
        papel_unidade=papel,
    )


def _me_out(db: Session, user: Usuario, token: str | None = None) -> MeOut:
    from app.auth.service import obter_sessao_por_token
    from app.escopo import resolver_escopo
    from app.org.service import (
        is_admin_plataforma,
        listar_vinculos_usuario,
        papel_na_unidade,
        unidades_acessiveis,
    )

    unidades = unidades_acessiveis(db, user)
    papeis: dict[int, str | None] = {}
    if is_admin_plataforma(user):
        for u in unidades:
            papeis[u.id] = "admin_plataforma"
    else:
        for u in unidades:
            papeis[u.id] = papel_na_unidade(db, user, u.id)
        for v in listar_vinculos_usuario(db, user.id):
            papeis.setdefault(v.unidade_id, v.papel)

    unidades_out = [_unidade_contexto(u, papeis.get(u.id)) for u in unidades]

    # Filtro de visão opcional (sessão) — nunca amplia o ACL
    filtro_out = None
    sessao = obter_sessao_por_token(db, token) if token else None
    filtro_id = sessao.unidade_ativa_id if sessao else None
    if filtro_id:
        match = next((u for u in unidades if u.id == filtro_id), None)
        if match:
            filtro_out = _unidade_contexto(
                match, papel_na_unidade(db, user, match.id)
            )
        else:
            from app.auth.service import definir_unidade_ativa

            definir_unidade_ativa(db, token, None, user)
            filtro_id = None

    # Escopo efetivo = login (+ filtro de visão se houver)
    ctx = resolver_escopo(
        db,
        user,
        filtro_unidade_id=filtro_id,
        usar_filtro_sessao=False,
    )
    escopo = EscopoOut(
        modo=ctx.modo,
        rotulo=ctx.rotulo,
        filtro_unidade_id=ctx.filtro_unidade_id,
        filiais_ids=list(ctx.ids_filiais or []),
    )

    return MeOut(
        **_usuario_out(user).model_dump(),
        permissoes=_permissoes(user),
        unidades=unidades_out,
        escopo=escopo,
        unidade_ativa=filtro_out,
        filtro_visao=filtro_out,
        mfa_enabled=mfa_svc.mfa_ativo(user),
    )


def _set_cookie(response: Response, token: str, *, secure: bool = False) -> None:
    response.set_cookie(
        key=AUTH_SESSION_COOKIE,
        value=token,
        httponly=True,
        samesite="lax",
        secure=secure,
        max_age=AUTH_SESSION_DIAS * 24 * 3600,
        path="/",
    )


def _clear_cookie(response: Response, *, secure: bool = False) -> None:
    response.delete_cookie(key=AUTH_SESSION_COOKIE, path="/", secure=secure)


def _set_mfa_pending_cookie(
    response: Response, token: str, *, ttl_sec: int, secure: bool = False
) -> None:
    response.set_cookie(
        key=AUTH_MFA_PENDING_COOKIE,
        value=token,
        httponly=True,
        samesite="lax",
        secure=secure,
        max_age=max(60, ttl_sec),
        path="/",
    )


def _clear_mfa_pending_cookie(response: Response, *, secure: bool = False) -> None:
    response.delete_cookie(key=AUTH_MFA_PENDING_COOKIE, path="/", secure=secure)


def _client_ip(request: Request) -> str:
    forwarded = (request.headers.get("x-forwarded-for") or "").split(",")[0].strip()
    if forwarded:
        return forwarded
    if request.client and request.client.host:
        return request.client.host
    return "unknown"


def _http_from_auth(exc: AuthError) -> HTTPException:
    return HTTPException(status_code=exc.status_code, detail=exc.message)


def _http_from_mfa(exc: mfa_svc.MfaError) -> HTTPException:
    return HTTPException(status_code=exc.status_code, detail=exc.message)


def _completar_login_sessao(
    db: Session,
    request: Request,
    response: Response,
    user: Usuario,
    *,
    substituir_ativa: bool,
) -> MeOut:
    sessao = criar_sessao(
        db,
        user,
        token_atual=request.cookies.get(AUTH_SESSION_COOKIE),
        substituir_ativa=substituir_ativa,
    )
    secure = cookie_secure_for_request(request.url.scheme)
    _set_cookie(response, sessao.token, secure=secure)
    _clear_mfa_pending_cookie(response, secure=secure)
    return _me_out(db, user, sessao.token)


@router.get("/bootstrap-status", response_model=BootstrapStatusOut)
def bootstrap_status(db: Session = Depends(get_db)) -> BootstrapStatusOut:
    return BootstrapStatusOut(
        precisa_bootstrap=precisa_bootstrap(db),
        limites=limites_atual(db),
    )


@router.post("/bootstrap", response_model=MeOut)
def bootstrap_admin(
    body: BootstrapIn,
    request: Request,
    response: Response,
    db: Session = Depends(get_db),
) -> MeOut:
    if not precisa_bootstrap(db):
        raise HTTPException(
            status_code=409,
            detail="Bootstrap já realizado. Use o login normal.",
        )
    try:
        user = criar_usuario(
            db,
            username=body.username,
            senha=body.password,
            papel=PAPEL_ADMIN,
            exigir_perfil=False,
        )
        sessao = criar_sessao(db, user)
    except AuthError as exc:
        raise _http_from_auth(exc) from exc
    _set_cookie(
        response,
        sessao.token,
        secure=cookie_secure_for_request(request.url.scheme),
    )
    return _me_out(db, user, sessao.token)


@router.post("/login")
def login(
    body: LoginIn,
    request: Request,
    response: Response,
    db: Session = Depends(get_db),
):
    ip = _client_ip(request)
    rate_key = f"login:{ip}:{body.username.strip().lower()}"
    if not login_limiter.allow(
        rate_key,
        limit=AUTH_LOGIN_RATE_LIMIT,
        window_seconds=AUTH_LOGIN_RATE_WINDOW_SEC,
    ):
        raise HTTPException(
            status_code=429,
            detail="Muitas tentativas de login. Aguarde um minuto.",
        )

    secure = cookie_secure_for_request(request.url.scheme)
    try:
        user = autenticar(db, body.username, body.password)
        from app.ops.acesso import (
            acesso_restrito_ativo,
            mensagem_acesso_restrito,
            usuario_pode_acessar_em_restricao,
        )

        if acesso_restrito_ativo(db) and not usuario_pode_acessar_em_restricao(user):
            raise AuthError(mensagem_acesso_restrito(db), status_code=403)

        substituir = bool(body.encerrar_sessao_anterior)

        # MFA ativo → pending challenge; cookie de sessão NÃO é emitido.
        if mfa_svc.mfa_ativo(user):
            pendente = criar_mfa_pendente(
                db,
                user,
                modo=MODO_MFA_CHALLENGE,
                substituir_ativa=substituir,
            )
            # Garante que nenhum osb_session residual autentique antes do 2º fator.
            _clear_cookie(response, secure=secure)
            _set_mfa_pending_cookie(
                response,
                pendente.token,
                ttl_sec=AUTH_MFA_CHALLENGE_TTL_SEC,
                secure=secure,
            )
            return {
                "mfa_required": True,
                "mfa_enrollment_required": False,
                "message": "Informe o código do Authenticator.",
            }

        # Fase 2: MFA obrigatório sem app → enrollment gated (sem sessão plena).
        if auth_mfa_required():
            pendente = criar_mfa_pendente(
                db,
                user,
                modo=MODO_MFA_ENROLL,
                substituir_ativa=substituir,
            )
            _clear_cookie(response, secure=secure)
            _set_mfa_pending_cookie(
                response,
                pendente.token,
                ttl_sec=AUTH_MFA_ENROLL_TTL_SEC,
                secure=secure,
            )
            return {
                "mfa_required": False,
                "mfa_enrollment_required": True,
                "message": "Ative o Google Authenticator para entrar no sistema.",
            }

        return _completar_login_sessao(
            db, request, response, user, substituir_ativa=substituir
        )
    except AuthError as exc:
        raise _http_from_auth(exc) from exc


@router.post("/mfa/challenge")
def mfa_challenge(
    body: MfaChallengeIn,
    request: Request,
    response: Response,
    db: Session = Depends(get_db),
):
    ip = _client_ip(request)
    if not mfa_limiter.allow(
        f"mfa:{ip}",
        limit=AUTH_MFA_RATE_LIMIT,
        window_seconds=AUTH_MFA_RATE_WINDOW_SEC,
    ):
        raise HTTPException(
            status_code=429,
            detail="Muitas tentativas do Authenticator. Aguarde um minuto.",
        )

    code = (body.code or "").strip()
    recovery = (body.recovery_code or "").strip()
    if not code and not recovery:
        raise HTTPException(
            status_code=400,
            detail="Informe o código do Authenticator ou um código de recuperação.",
        )

    pending_token = request.cookies.get(AUTH_MFA_PENDING_COOKIE)
    resolved = usuario_do_mfa_pendente(
        db, pending_token, modo_esperado=MODO_MFA_CHALLENGE
    )
    if resolved is None:
        raise HTTPException(
            status_code=401,
            detail="Sessão MFA expirada. Faça login novamente.",
        )
    user, pendente = resolved

    ok = False
    if code:
        ok = mfa_svc.verify_login_code(user, code)
    if not ok and recovery:
        ok = mfa_svc.consume_recovery_code(db, user, recovery)
    if not ok:
        raise HTTPException(status_code=401, detail="Código inválido.")

    substituir = (
        bool(body.encerrar_sessao_anterior)
        if body.encerrar_sessao_anterior is not None
        else bool(pendente.substituir_ativa)
    )

    try:
        me = _completar_login_sessao(
            db, request, response, user, substituir_ativa=substituir
        )
    except AuthError as exc:
        # 409 sessão ocupada: mantém pending para takeover no painel MFA.
        raise _http_from_auth(exc) from exc

    limpar_mfa_pendente(db, pending_token)
    return me


@router.post("/mfa/enroll/setup")
def mfa_enroll_setup(
    request: Request,
    db: Session = Depends(get_db),
):
    pending_token = request.cookies.get(AUTH_MFA_PENDING_COOKIE)
    resolved = usuario_do_mfa_pendente(
        db, pending_token, modo_esperado=MODO_MFA_ENROLL
    )
    if resolved is None:
        raise HTTPException(
            status_code=401,
            detail="Sessão de ativação expirada. Faça login novamente.",
        )
    user, _pendente = resolved
    try:
        return mfa_svc.begin_setup(db, user)
    except mfa_svc.MfaError as exc:
        raise _http_from_mfa(exc) from exc


@router.post("/mfa/enroll/confirm")
def mfa_enroll_confirm(
    body: MfaCodeIn,
    request: Request,
    response: Response,
    db: Session = Depends(get_db),
):
    pending_token = request.cookies.get(AUTH_MFA_PENDING_COOKIE)
    resolved = usuario_do_mfa_pendente(
        db, pending_token, modo_esperado=MODO_MFA_ENROLL
    )
    if resolved is None:
        raise HTTPException(
            status_code=401,
            detail="Sessão de ativação expirada. Faça login novamente.",
        )
    user, pendente = resolved
    try:
        recovery = mfa_svc.confirm_setup(db, user, body.code)
    except mfa_svc.MfaError as exc:
        raise _http_from_mfa(exc) from exc

    try:
        me = _completar_login_sessao(
            db,
            request,
            response,
            user,
            substituir_ativa=bool(pendente.substituir_ativa),
        )
    except AuthError as exc:
        raise _http_from_auth(exc) from exc

    limpar_mfa_pendente(db, pending_token)
    payload = me.model_dump()
    payload["recovery_codes"] = recovery
    payload["message"] = (
        "Guarde os códigos de recuperação em local seguro. Eles só aparecem agora."
    )
    return payload


@router.get("/mfa", response_model=MfaStatusOut)
def mfa_status(
    user: Usuario = Depends(require_login),
) -> MfaStatusOut:
    return MfaStatusOut(
        mfa_enabled=mfa_svc.mfa_ativo(user),
        mfa_required=auth_mfa_required(),
        recovery_remaining=mfa_svc.recovery_restantes(user),
    )


@router.post("/mfa/setup")
def mfa_setup(
    db: Session = Depends(get_db),
    user: Usuario = Depends(require_login),
):
    try:
        return mfa_svc.begin_setup(db, user)
    except mfa_svc.MfaError as exc:
        raise _http_from_mfa(exc) from exc


@router.post("/mfa/confirm")
def mfa_confirm(
    body: MfaCodeIn,
    db: Session = Depends(get_db),
    user: Usuario = Depends(require_login),
):
    try:
        recovery = mfa_svc.confirm_setup(db, user, body.code)
    except mfa_svc.MfaError as exc:
        raise _http_from_mfa(exc) from exc
    return {
        "mfa_enabled": True,
        "recovery_codes": recovery,
        "message": (
            "Guarde os códigos de recuperação em local seguro. "
            "Eles só aparecem agora."
        ),
    }


@router.post("/mfa/disable")
def mfa_disable(
    body: MfaDisableIn,
    db: Session = Depends(get_db),
    user: Usuario = Depends(require_login),
):
    if auth_mfa_required():
        raise HTTPException(
            status_code=403,
            detail=(
                "Authenticator é obrigatório neste ambiente. "
                "Não é possível desativar."
            ),
        )
    if not mfa_svc.mfa_ativo(user):
        return {"mfa_enabled": False, "ok": True}
    try:
        mfa_svc.disable_mfa(
            db,
            user,
            password=body.password,
            code=body.code,
            senha_hash=user.senha_hash,
        )
    except mfa_svc.MfaError as exc:
        raise _http_from_mfa(exc) from exc
    return {"mfa_enabled": False, "ok": True}


@router.post("/logout")
def logout(
    request: Request,
    response: Response,
    db: Session = Depends(get_db),
) -> dict:
    token = request.cookies.get(AUTH_SESSION_COOKIE)
    pending = request.cookies.get(AUTH_MFA_PENDING_COOKIE)
    encerrar_sessao(db, token)
    limpar_mfa_pendente(db, pending)
    secure = cookie_secure_for_request(request.url.scheme)
    _clear_cookie(response, secure=secure)
    _clear_mfa_pending_cookie(response, secure=secure)
    return {"ok": True}


@router.get("/me", response_model=MeOut)
def me(
    request: Request,
    db: Session = Depends(get_db),
    user: Usuario = Depends(require_login),
) -> MeOut:
    return _me_out(db, user, request.cookies.get(AUTH_SESSION_COOKIE))


@router.post("/unidade-ativa", response_model=MeOut)
@router.post("/filtro-visao", response_model=MeOut)
def post_filtro_visao(
    body: UnidadeAtivaIn,
    request: Request,
    db: Session = Depends(get_db),
    user: Usuario = Depends(require_login),
) -> MeOut:
    """Define filtro de visão opcional (compat: /unidade-ativa).

    Não altera autorização: o escopo vem dos vínculos do login.
    """
    from app.auth.service import definir_unidade_ativa

    token = request.cookies.get(AUTH_SESSION_COOKIE)
    try:
        definir_unidade_ativa(db, token, body.unidade_id, user)
    except AuthError as exc:
        raise _http_from_auth(exc) from exc
    return _me_out(db, user, token)


@router.get("/limites", response_model=LimitesOut)
def limites(
    db: Session = Depends(get_db),
    _: Usuario = Depends(require_admin),
) -> LimitesOut:
    return LimitesOut(limites=limites_atual(db))


@router.get("/usuarios", response_model=list[UsuarioListaOut])
def get_usuarios(
    db: Session = Depends(get_db),
    _: Usuario = Depends(require_admin),
) -> list[UsuarioListaOut]:
    presenca = mapa_presenca_sessoes(db)
    return [_usuario_lista_out(u, presenca.get(u.id)) for u in listar_usuarios(db)]


def _envio_acesso_out(dados: dict | None) -> EnvioAcessoOut | None:
    if dados is None:
        return None
    return EnvioAcessoOut.model_validate(dados)


def _usuario_mutacao_out(
    user: Usuario, envio: dict | None = None
) -> UsuarioMutacaoOut:
    return UsuarioMutacaoOut(
        **_usuario_out(user).model_dump(),
        envio_acesso=_envio_acesso_out(envio),
    )


@router.post("/usuarios", response_model=UsuarioMutacaoOut, status_code=201)
def post_usuario(
    body: UsuarioCreateIn,
    db: Session = Depends(get_db),
    _: Usuario = Depends(require_admin),
) -> UsuarioMutacaoOut:
    try:
        user = criar_usuario(
            db,
            username=body.username,
            senha=body.password,
            papel=body.papel,
            nome=body.nome,
            email=body.email,
            telefone=body.telefone,
            cpf=body.cpf,
            data_nascimento=body.data_nascimento,
            exigir_perfil=True,
        )
    except AuthError as exc:
        raise _http_from_auth(exc) from exc
    envio = None
    if body.enviar_acesso:
        envio = notificar_acesso_senha_definida(user, body.password)
    return _usuario_mutacao_out(user, envio)


@router.patch("/usuarios/{uid}", response_model=UsuarioMutacaoOut)
def patch_usuario(
    uid: int,
    body: UsuarioUpdateIn,
    db: Session = Depends(get_db),
    _: Usuario = Depends(require_admin),
) -> UsuarioMutacaoOut:
    if body.enviar_acesso and not body.password:
        raise HTTPException(
            status_code=400,
            detail="Informe a nova senha para enviá-la por e-mail.",
        )
    try:
        user = atualizar_usuario(
            db,
            uid,
            ativo=body.ativo,
            nova_senha=body.password,
            papel=body.papel,
            nome=body.nome,
            email=body.email,
            telefone=body.telefone,
            cpf=body.cpf,
            data_nascimento=body.data_nascimento,
        )
    except AuthError as exc:
        raise _http_from_auth(exc) from exc
    envio = None
    if body.enviar_acesso and body.password:
        envio = notificar_acesso_senha_definida(user, body.password)
    return _usuario_mutacao_out(user, envio)


@router.post("/usuarios/{uid}/enviar-acesso", response_model=EnviarAcessoOut)
def post_enviar_acesso(
    uid: int,
    db: Session = Depends(get_db),
    _: Usuario = Depends(require_admin),
) -> EnviarAcessoOut:
    """Gera senha temporária, grava o hash e envia ao e-mail do usuário.

    A senha anterior deixa de valer; sessões ativas são encerradas.
    A senha em claro não retorna na API — só no e-mail.
    """
    try:
        user = obter_usuario(db, uid)
    except AuthError as exc:
        raise _http_from_auth(exc) from exc
    if not user.ativo:
        raise HTTPException(
            status_code=409,
            detail="Ative a conta antes de enviar o acesso por e-mail.",
        )
    if not (user.email or "").strip():
        raise HTTPException(
            status_code=400,
            detail="Usuário sem e-mail cadastrado.",
        )

    senha_temp = gerar_senha_temporaria()
    try:
        user = atualizar_usuario(db, uid, nova_senha=senha_temp)
    except AuthError as exc:
        raise _http_from_auth(exc) from exc

    envio = notificar_acesso_senha_definida(user, senha_temp)
    return EnviarAcessoOut(
        ok=True,
        usuario_id=user.id,
        username=user.username,
        envio_acesso=EnvioAcessoOut.model_validate(envio),
    )


@router.post("/usuarios/{uid}/liberar-sessao")
def liberar_sessao_usuario(
    uid: int,
    db: Session = Depends(get_db),
    _: Usuario = Depends(require_admin),
) -> dict:
    try:
        user = obter_usuario(db, uid)
    except AuthError as exc:
        raise _http_from_auth(exc) from exc
    ativas = listar_sessoes_ativas(db, user.id)
    encerrar_sessoes_usuario(db, user.id)
    return {
        "ok": True,
        "usuario_id": user.id,
        "username": user.username,
        "sessoes_encerradas": len(ativas),
    }
