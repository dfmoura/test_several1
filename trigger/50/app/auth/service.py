"""Regras de negócio: usuários, sessões e teto de contas."""

from __future__ import annotations

import re
import secrets
from datetime import date, datetime, timedelta, timezone

from sqlalchemy import func, select
from sqlalchemy.orm import Session

from app.auth.passwords import hash_senha, verificar_senha
from app.config import (
    AUTH_BOOTSTRAP_PASSWORD,
    AUTH_BOOTSTRAP_USERNAME,
    AUTH_MFA_CHALLENGE_TTL_SEC,
    AUTH_MFA_ENROLL_TTL_SEC,
    AUTH_SESSION_DIAS,
    AUTH_SESSION_IDLE_MINUTOS,
    MAX_ADMIN,
    MAX_CONSULTA,
)
from app.database import PAPEIS_USUARIO, MfaPendente, Sessao, Usuario

MODO_MFA_CHALLENGE = "challenge"
MODO_MFA_ENROLL = "enroll"

_EMAIL_RE = re.compile(r"^[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}$")
_IDADE_MINIMA = 16
_IDADE_MAXIMA = 120

PAPEL_ADMIN = "admin"
PAPEL_CONSULTA = "consulta"

MSG_SESSAO_OCUPADA = (
    "Já existe uma sessão ativa com este usuário. "
    "Peça que a pessoa encerre o acesso (sair) ou, se a sessão ficou órfã "
    "(cookie perdido / outro dispositivo), use «Encerrar sessão anterior e entrar» "
    "neste login (exige senha)."
)


def _utcnow() -> datetime:
    return datetime.now(timezone.utc).replace(tzinfo=None)


class AuthError(Exception):
    """Erro de regra de autenticação (mensagem segura para a API)."""

    def __init__(self, message: str, status_code: int = 400):
        super().__init__(message)
        self.message = message
        self.status_code = status_code


def max_total_contas() -> int:
    return MAX_ADMIN + MAX_CONSULTA


def contar_por_papel(db: Session, papel: str, *, apenas_ativos: bool = False) -> int:
    q = select(func.count()).select_from(Usuario).where(Usuario.papel == papel)
    if apenas_ativos:
        q = q.where(Usuario.ativo.is_(True))
    return int(db.scalar(q) or 0)


def total_usuarios(db: Session) -> int:
    return int(db.scalar(select(func.count()).select_from(Usuario)) or 0)


def precisa_bootstrap(db: Session) -> bool:
    return total_usuarios(db) == 0


def limites_atual(db: Session) -> dict:
    n_admin = contar_por_papel(db, PAPEL_ADMIN, apenas_ativos=True)
    n_consulta = contar_por_papel(db, PAPEL_CONSULTA, apenas_ativos=True)
    return {
        "max_admin": MAX_ADMIN,
        "max_consulta": MAX_CONSULTA,
        "max_total": max_total_contas(),
        "admin": n_admin,
        "consulta": n_consulta,
        "total": n_admin + n_consulta,
        "vagas_admin": max(0, MAX_ADMIN - n_admin),
        "vagas_consulta": max(0, MAX_CONSULTA - n_consulta),
    }


def _validar_username(username: str) -> str:
    nome = (username or "").strip().lower()
    if len(nome) < 3 or len(nome) > 80:
        raise AuthError("Usuário deve ter entre 3 e 80 caracteres.")
    if not all(c.isalnum() or c in "._-" for c in nome):
        raise AuthError("Usuário: use apenas letras, números, ponto, hífen ou underscore.")
    return nome


def _validar_papel(papel: str) -> str:
    p = (papel or "").strip().lower()
    if p not in PAPEIS_USUARIO:
        raise AuthError(f"Papel inválido. Use: {', '.join(sorted(PAPEIS_USUARIO))}.")
    return p


def _validar_nome(nome: str) -> str:
    n = " ".join((nome or "").split())
    if len(n) < 3 or len(n) > 200:
        raise AuthError("Nome completo deve ter entre 3 e 200 caracteres.")
    return n


def _validar_email(email: str) -> str:
    e = (email or "").strip().lower()
    if not e or len(e) > 254 or not _EMAIL_RE.fullmatch(e):
        raise AuthError("E-mail inválido.")
    return e


def _validar_telefone(telefone: str) -> str:
    digits = re.sub(r"\D", "", telefone or "")
    if len(digits) == 13 and digits.startswith("55"):
        digits = digits[2:]
    if len(digits) not in (10, 11):
        raise AuthError("Telefone deve ter DDD + número (10 ou 11 dígitos).")
    if digits[0] == "0":
        raise AuthError("Telefone inválido.")
    return digits


def _cpf_dv(digitos: str, pesos: range) -> str:
    total = sum(int(d) * p for d, p in zip(digitos, pesos, strict=True))
    resto = total % 11
    return "0" if resto < 2 else str(11 - resto)


def _validar_cpf(cpf: str) -> str:
    digits = re.sub(r"\D", "", cpf or "")
    if len(digits) != 11 or digits == digits[0] * 11:
        raise AuthError("CPF inválido.")
    d1 = _cpf_dv(digits[:9], range(10, 1, -1))
    d2 = _cpf_dv(digits[:9] + d1, range(11, 1, -1))
    if digits[-2:] != d1 + d2:
        raise AuthError("CPF inválido.")
    return digits


def _validar_data_nascimento(valor: date | str) -> date:
    if isinstance(valor, date):
        d = valor
    else:
        try:
            d = date.fromisoformat(str(valor).strip()[:10])
        except ValueError as exc:
            raise AuthError("Data de nascimento inválida.") from exc
    hoje = date.today()
    if d > hoje:
        raise AuthError("Data de nascimento não pode ser futura.")
    idade = hoje.year - d.year - ((hoje.month, hoje.day) < (d.month, d.day))
    if idade < _IDADE_MINIMA:
        raise AuthError(f"Idade mínima: {_IDADE_MINIMA} anos.")
    if idade > _IDADE_MAXIMA:
        raise AuthError("Data de nascimento inválida.")
    return d


def _checar_unicidade_perfil(
    db: Session,
    *,
    email: str | None,
    cpf: str | None,
    excluir_id: int | None = None,
) -> None:
    if email:
        q = select(Usuario).where(Usuario.email == email)
        if excluir_id is not None:
            q = q.where(Usuario.id != excluir_id)
        if db.scalar(q):
            raise AuthError("Já existe um usuário com este e-mail.", status_code=409)
    if cpf:
        q = select(Usuario).where(Usuario.cpf == cpf)
        if excluir_id is not None:
            q = q.where(Usuario.id != excluir_id)
        if db.scalar(q):
            raise AuthError("Já existe um usuário com este CPF.", status_code=409)


def _checar_teto(db: Session, papel: str, *, excluir_id: int | None = None) -> None:
    limites = limites_atual(db)
    if excluir_id is not None:
        atual = db.get(Usuario, excluir_id)
        if atual and atual.ativo and atual.papel == papel:
            return

    if papel == PAPEL_ADMIN and limites["vagas_admin"] <= 0:
        raise AuthError(
            f"Limite de administradores atingido (máximo {MAX_ADMIN}).",
            status_code=409,
        )
    if papel == PAPEL_CONSULTA and limites["vagas_consulta"] <= 0:
        raise AuthError(
            f"Limite de usuários de consulta atingido (máximo {MAX_CONSULTA}).",
            status_code=409,
        )
    if limites["total"] >= max_total_contas():
        raise AuthError(
            f"Limite total de contas atingido (máximo {max_total_contas()}).",
            status_code=409,
        )


def criar_usuario(
    db: Session,
    *,
    username: str,
    senha: str,
    papel: str,
    nome: str | None = None,
    email: str | None = None,
    telefone: str | None = None,
    cpf: str | None = None,
    data_nascimento: date | str | None = None,
    exigir_perfil: bool = True,
) -> Usuario:
    login = _validar_username(username)
    papel_ok = _validar_papel(papel)
    existente = db.scalar(select(Usuario).where(Usuario.username == login))
    if existente:
        raise AuthError("Já existe um usuário com este nome.", status_code=409)
    _checar_teto(db, papel_ok)

    nome_ok: str | None = None
    email_ok: str | None = None
    telefone_ok: str | None = None
    cpf_ok: str | None = None
    nasc_ok: date | None = None
    if exigir_perfil:
        if not all([nome, email, telefone, cpf, data_nascimento is not None]):
            raise AuthError(
                "Informe nome completo, e-mail, telefone, CPF e data de nascimento."
            )
        nome_ok = _validar_nome(nome or "")
        email_ok = _validar_email(email or "")
        telefone_ok = _validar_telefone(telefone or "")
        cpf_ok = _validar_cpf(cpf or "")
        nasc_ok = _validar_data_nascimento(data_nascimento)  # type: ignore[arg-type]
        _checar_unicidade_perfil(db, email=email_ok, cpf=cpf_ok)
    else:
        if nome:
            nome_ok = _validar_nome(nome)
        if email:
            email_ok = _validar_email(email)
        if telefone:
            telefone_ok = _validar_telefone(telefone)
        if cpf:
            cpf_ok = _validar_cpf(cpf)
        if data_nascimento is not None and data_nascimento != "":
            nasc_ok = _validar_data_nascimento(data_nascimento)
        _checar_unicidade_perfil(db, email=email_ok, cpf=cpf_ok)

    try:
        senha_h = hash_senha(senha)
    except ValueError as exc:
        raise AuthError(str(exc)) from exc

    user = Usuario(
        username=login,
        senha_hash=senha_h,
        papel=papel_ok,
        nome=nome_ok,
        email=email_ok,
        telefone=telefone_ok,
        cpf=cpf_ok,
        data_nascimento=nasc_ok,
        ativo=True,
    )
    db.add(user)
    db.commit()
    db.refresh(user)
    return user


def autenticar(db: Session, username: str, senha: str) -> Usuario:
    nome = (username or "").strip().lower()
    user = db.scalar(select(Usuario).where(Usuario.username == nome))
    if user is None or not verificar_senha(senha, user.senha_hash):
        raise AuthError("Usuário ou senha inválidos.", status_code=401)
    if not user.ativo:
        raise AuthError("Conta desativada. Contate o administrador.", status_code=403)
    return user


def _atividade_em(sessao: Sessao) -> datetime:
    return sessao.ultimo_acesso or sessao.criado_em


def _idle_esgotado(sessao: Sessao, agora: datetime) -> bool:
    if AUTH_SESSION_IDLE_MINUTOS <= 0:
        return False
    limite = timedelta(minutes=AUTH_SESSION_IDLE_MINUTOS)
    return _atividade_em(sessao) + limite < agora


def _sessao_invalida(sessao: Sessao, agora: datetime) -> bool:
    return sessao.expira_em < agora or _idle_esgotado(sessao, agora)


def purgar_sessoes_expiradas(db: Session, usuario_id: int | None = None) -> int:
    agora = _utcnow()
    stmt = select(Sessao)
    if usuario_id is not None:
        stmt = stmt.where(Sessao.usuario_id == usuario_id)
    rows = [s for s in db.scalars(stmt).all() if _sessao_invalida(s, agora)]
    for s in rows:
        db.delete(s)
    if rows:
        db.commit()
    return len(rows)


def mapa_presenca_sessoes(db: Session) -> dict[int, datetime]:
    agora = _utcnow()
    presenca: dict[int, datetime] = {}
    for sessao in db.scalars(select(Sessao)).all():
        if _sessao_invalida(sessao, agora):
            continue
        marca = _atividade_em(sessao)
        anterior = presenca.get(sessao.usuario_id)
        if anterior is None or marca > anterior:
            presenca[sessao.usuario_id] = marca
    return presenca


def listar_sessoes_ativas(db: Session, usuario_id: int) -> list[Sessao]:
    purgar_sessoes_expiradas(db, usuario_id)
    agora = _utcnow()
    return list(
        db.scalars(
            select(Sessao)
            .where(Sessao.usuario_id == usuario_id, Sessao.expira_em >= agora)
            .order_by(Sessao.criado_em.asc())
        ).all()
    )


def purgar_mfa_pendentes_expirados(db: Session) -> int:
    agora = _utcnow()
    rows = [r for r in db.scalars(select(MfaPendente)).all() if r.expira_em < agora]
    for row in rows:
        db.delete(row)
    if rows:
        db.commit()
    return len(rows)


def criar_mfa_pendente(
    db: Session,
    usuario: Usuario,
    *,
    modo: str,
    substituir_ativa: bool = False,
) -> MfaPendente:
    if modo not in (MODO_MFA_CHALLENGE, MODO_MFA_ENROLL):
        raise AuthError("Modo MFA inválido.")
    # Um pending por usuário — evita acumular tokens órfãos.
    antigos = db.scalars(
        select(MfaPendente).where(MfaPendente.usuario_id == usuario.id)
    ).all()
    for row in antigos:
        db.delete(row)
    ttl = (
        AUTH_MFA_ENROLL_TTL_SEC
        if modo == MODO_MFA_ENROLL
        else AUTH_MFA_CHALLENGE_TTL_SEC
    )
    agora = _utcnow()
    pendente = MfaPendente(
        token=secrets.token_urlsafe(32),
        usuario_id=usuario.id,
        modo=modo,
        substituir_ativa=bool(substituir_ativa),
        expira_em=agora + timedelta(seconds=max(60, ttl)),
        criado_em=agora,
    )
    db.add(pendente)
    db.commit()
    db.refresh(pendente)
    return pendente


def obter_mfa_pendente(
    db: Session,
    token: str | None,
    *,
    modo_esperado: str | None = None,
) -> MfaPendente | None:
    if not token:
        return None
    pendente = db.scalar(select(MfaPendente).where(MfaPendente.token == token))
    if pendente is None:
        return None
    agora = _utcnow()
    if pendente.expira_em < agora:
        db.delete(pendente)
        db.commit()
        return None
    if modo_esperado and pendente.modo != modo_esperado:
        return None
    return pendente


def limpar_mfa_pendente(db: Session, token: str | None) -> None:
    if not token:
        return
    pendente = db.scalar(select(MfaPendente).where(MfaPendente.token == token))
    if pendente:
        db.delete(pendente)
        db.commit()


def usuario_do_mfa_pendente(
    db: Session,
    token: str | None,
    *,
    modo_esperado: str,
) -> tuple[Usuario, MfaPendente] | None:
    """Resolve pending válido → usuário. Não autentica API geral."""
    from app.auth.mfa import mfa_ativo

    pendente = obter_mfa_pendente(db, token, modo_esperado=modo_esperado)
    if pendente is None:
        return None
    user = db.get(Usuario, pendente.usuario_id)
    if user is None or not user.ativo:
        limpar_mfa_pendente(db, pendente.token)
        return None
    if modo_esperado == MODO_MFA_CHALLENGE and not mfa_ativo(user):
        limpar_mfa_pendente(db, pendente.token)
        return None
    if modo_esperado == MODO_MFA_ENROLL and mfa_ativo(user):
        limpar_mfa_pendente(db, pendente.token)
        return None
    return user, pendente


def criar_sessao(
    db: Session,
    usuario: Usuario,
    *,
    token_atual: str | None = None,
    substituir_ativa: bool = False,
) -> Sessao:
    ativas = listar_sessoes_ativas(db, usuario.id)
    token_limpo = (token_atual or "").strip() or None

    if token_limpo:
        propria = next((s for s in ativas if s.token == token_limpo), None)
        if propria is not None:
            agora = _utcnow()
            propria.expira_em = agora + timedelta(days=AUTH_SESSION_DIAS)
            propria.ultimo_acesso = agora
            db.commit()
            db.refresh(propria)
            return propria

    if ativas:
        if not substituir_ativa:
            raise AuthError(MSG_SESSAO_OCUPADA, status_code=409)
        encerrar_sessoes_usuario(db, usuario.id)

    token = secrets.token_urlsafe(32)
    agora = _utcnow()
    sessao = Sessao(
        token=token,
        usuario_id=usuario.id,
        criado_em=agora,
        expira_em=agora + timedelta(days=AUTH_SESSION_DIAS),
        ultimo_acesso=agora,
    )
    db.add(sessao)
    db.commit()
    db.refresh(sessao)
    return sessao


def obter_sessao_por_token(db: Session, token: str | None) -> Sessao | None:
    if not token:
        return None
    sessao = db.scalar(select(Sessao).where(Sessao.token == token))
    if sessao is None:
        return None
    agora = _utcnow()
    if _sessao_invalida(sessao, agora):
        db.delete(sessao)
        db.commit()
        return None
    return sessao


def obter_usuario_por_token(db: Session, token: str | None) -> Usuario | None:
    sessao = obter_sessao_por_token(db, token)
    if sessao is None:
        return None
    user = db.get(Usuario, sessao.usuario_id)
    if user is None or not user.ativo:
        db.delete(sessao)
        db.commit()
        return None
    sessao.ultimo_acesso = _utcnow()
    db.commit()
    return user


def definir_unidade_ativa(
    db: Session,
    token: str | None,
    unidade_id: int | None,
    user: Usuario,
) -> Sessao:
    """Persiste filtro de visão opcional na sessão (coluna histórica unidade_ativa_id).

    Autorização e escopo de dados vêm dos vínculos do login + hierarquia matriz→filial.
    Este valor só estreita a visão dentro do ACL — nunca amplia.
    """
    from app.org.service import is_admin_plataforma, usuario_acessa_unidade

    sessao = obter_sessao_por_token(db, token)
    if sessao is None:
        raise AuthError("Sessão inválida.", status_code=401)
    if unidade_id is None:
        sessao.unidade_ativa_id = None
    else:
        if not is_admin_plataforma(user) and not usuario_acessa_unidade(
            db, user, unidade_id
        ):
            raise AuthError("Sem acesso a esta unidade.", status_code=403)
        sessao.unidade_ativa_id = unidade_id
    sessao.ultimo_acesso = _utcnow()
    db.commit()
    db.refresh(sessao)
    return sessao


def encerrar_sessao(db: Session, token: str | None) -> None:
    if not token:
        return
    sessao = db.scalar(select(Sessao).where(Sessao.token == token))
    if sessao:
        db.delete(sessao)
        db.commit()


def encerrar_sessoes_usuario(db: Session, usuario_id: int) -> None:
    sessoes = db.scalars(select(Sessao).where(Sessao.usuario_id == usuario_id)).all()
    for s in sessoes:
        db.delete(s)
    db.commit()


def listar_usuarios(db: Session) -> list[Usuario]:
    return list(
        db.scalars(select(Usuario).order_by(Usuario.papel.asc(), Usuario.username.asc())).all()
    )


def obter_usuario(db: Session, uid: int) -> Usuario:
    user = db.get(Usuario, uid)
    if user is None:
        raise AuthError("Usuário não encontrado.", status_code=404)
    return user


def atualizar_usuario(
    db: Session,
    uid: int,
    *,
    ativo: bool | None = None,
    nova_senha: str | None = None,
    papel: str | None = None,
    nome: str | None = None,
    email: str | None = None,
    telefone: str | None = None,
    cpf: str | None = None,
    data_nascimento: date | str | None = None,
) -> Usuario:
    user = obter_usuario(db, uid)

    if papel is not None:
        papel_ok = _validar_papel(papel)
        if papel_ok != user.papel:
            if user.ativo and user.papel == PAPEL_ADMIN and papel_ok != PAPEL_ADMIN:
                ativos_admin = contar_por_papel(db, PAPEL_ADMIN, apenas_ativos=True)
                if ativos_admin <= 1:
                    raise AuthError(
                        "Não é possível alterar o papel do único administrador ativo.",
                        status_code=409,
                    )
            if user.ativo:
                _checar_teto(db, papel_ok)
            user.papel = papel_ok

    if ativo is not None:
        if ativo and not user.ativo:
            _checar_teto(db, user.papel)
        if not ativo and user.ativo and user.papel == PAPEL_ADMIN:
            ativos_admin = contar_por_papel(db, PAPEL_ADMIN, apenas_ativos=True)
            if ativos_admin <= 1:
                raise AuthError(
                    "Não é possível desativar o único administrador ativo.",
                    status_code=409,
                )
        user.ativo = ativo
        if not ativo:
            encerrar_sessoes_usuario(db, user.id)

    if nova_senha is not None:
        try:
            user.senha_hash = hash_senha(nova_senha)
        except ValueError as exc:
            raise AuthError(str(exc)) from exc
        encerrar_sessoes_usuario(db, user.id)

    email_ok = _validar_email(email) if email is not None else None
    cpf_ok = _validar_cpf(cpf) if cpf is not None else None
    if email is not None or cpf is not None:
        _checar_unicidade_perfil(
            db,
            email=email_ok,
            cpf=cpf_ok,
            excluir_id=user.id,
        )
    if nome is not None:
        user.nome = _validar_nome(nome)
    if email is not None:
        user.email = email_ok
    if telefone is not None:
        user.telefone = _validar_telefone(telefone)
    if cpf is not None:
        user.cpf = cpf_ok
    if data_nascimento is not None:
        user.data_nascimento = _validar_data_nascimento(data_nascimento)

    db.commit()
    db.refresh(user)
    return user


def garantir_bootstrap_env(db: Session) -> Usuario | None:
    """Cria o 1º admin a partir de AUTH_BOOTSTRAP_* se a base estiver vazia."""
    if not precisa_bootstrap(db):
        return None
    if not AUTH_BOOTSTRAP_USERNAME or not AUTH_BOOTSTRAP_PASSWORD:
        return None
    return criar_usuario(
        db,
        username=AUTH_BOOTSTRAP_USERNAME,
        senha=AUTH_BOOTSTRAP_PASSWORD,
        papel=PAPEL_ADMIN,
        exigir_perfil=False,
    )
