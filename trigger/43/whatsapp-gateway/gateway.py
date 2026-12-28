"""Gateway WhatsApp enxuto entre o ERP e a Evolution (QR Code).

Mantém o contrato POST /v1/messages que o ERP já usa para enviar a proposta
e encaminha as mensagens recebidas ao atendimento do ERP.
"""

from __future__ import annotations

import base64
import hashlib
import hmac
import json
import logging
import os
import re
import sqlite3
import threading
import time
import urllib.error
import urllib.request
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path

log = logging.getLogger("gateway")

MAX_BODY = 2 * 1024 * 1024
MAX_MIDIA = 8 * 1024 * 1024
MIDIAS = {"image/jpeg", "image/png", "image/webp", "application/pdf"}


class Config:
    def __init__(self, env: dict[str, str] | None = None):
        e = env if env is not None else os.environ
        self.token = e.get("GATEWAY_TOKEN", "")
        self.webhook_key = e.get("EVOLUTION_WEBHOOK_KEY", "")
        self.evolution_url = e.get("EVOLUTION_URL", "http://evolution:8080").rstrip("/")
        self.evolution_key = e.get("EVOLUTION_KEY", "")
        self.instance = e.get("EVOLUTION_INSTANCE", "rlp")
        self.erp_url = e.get("ERP_WEBHOOK_URL", "")
        self.erp_secret = e.get("ERP_WEBHOOK_SECRET", "")
        self.data_dir = Path(e.get("DATA_DIR", "/data"))
        self.intervalo = float(e.get("SEND_INTERVAL_SEC", "2"))
        self.por_minuto = int(e.get("SEND_PER_MINUTE", "20"))
        self.port = int(e.get("PORT", "8080"))

    def validar(self) -> None:
        for nome, valor in (
            ("GATEWAY_TOKEN", self.token),
            ("EVOLUTION_KEY", self.evolution_key),
            ("EVOLUTION_WEBHOOK_KEY", self.webhook_key),
        ):
            if len(valor) < 32:
                raise SystemExit(f"{nome} precisa de pelo menos 32 caracteres")
        if self.erp_url and len(self.erp_secret) < 32:
            raise SystemExit("ERP_WEBHOOK_SECRET precisa de pelo menos 32 caracteres")


def http(method: str, url: str, body: bytes | None = None, headers: dict | None = None, timeout: float = 20):
    req = urllib.request.Request(url, data=body, method=method, headers=headers or {})
    try:
        with urllib.request.urlopen(req, timeout=timeout) as resp:
            return resp.status, resp.read(MAX_MIDIA * 2)
    except urllib.error.HTTPError as exc:
        return exc.code, exc.read(4096)
    except (urllib.error.URLError, TimeoutError, OSError) as exc:
        return 0, str(exc).encode()


def as_json(raw: bytes) -> dict:
    try:
        data = json.loads(raw or b"{}")
    except ValueError:
        return {}
    return data if isinstance(data, dict) else {}


def telefone_do_jid(key: dict) -> str | None:
    for campo in ("remoteJid", "remoteJidAlt", "senderPn"):
        jid = str(key.get(campo) or "")
        if jid.endswith("@s.whatsapp.net") or jid.endswith("@c.us"):
            numero = re.sub(r"\D", "", jid.split("@")[0].split(":")[0])
            if 10 <= len(numero) <= 15:
                return numero
    return None


def ler_mensagem(payload: dict) -> dict | None:
    evento = str(payload.get("event") or "").lower().replace("_", ".")
    if evento != "messages.upsert":
        return None
    data = payload.get("data")
    if isinstance(data, list):
        data = data[0] if data else None
    if not isinstance(data, dict):
        return None
    key = data.get("key") if isinstance(data.get("key"), dict) else {}
    jid = str(key.get("remoteJid") or "")
    if not key.get("id") or jid.endswith("@g.us") or jid.endswith("@broadcast") or jid.endswith("@newsletter"):
        return None
    telefone = telefone_do_jid(key)
    if not telefone:
        log.warning("mensagem sem telefone identificável")
        return None

    msg = data.get("message") if isinstance(data.get("message"), dict) else {}
    for envelope in ("ephemeralMessage", "viewOnceMessage", "viewOnceMessageV2", "documentWithCaptionMessage"):
        interno = msg.get(envelope)
        if isinstance(interno, dict) and isinstance(interno.get("message"), dict):
            msg = interno["message"]

    tipo, texto, midia = "other", "", None
    if isinstance(msg.get("conversation"), str):
        tipo, texto = "text", msg["conversation"]
    elif isinstance(msg.get("extendedTextMessage"), dict):
        tipo, texto = "text", str(msg["extendedTextMessage"].get("text") or "")
    elif isinstance(msg.get("imageMessage"), dict):
        tipo, midia = "image", msg["imageMessage"]
    elif isinstance(msg.get("documentMessage"), dict):
        tipo, midia = "document", msg["documentMessage"]
    elif not any(k in msg for k in ("audioMessage", "videoMessage", "stickerMessage", "locationMessage", "contactMessage")):
        return None  # reações, recibos e mensagens de protocolo

    if midia is not None:
        texto = str(midia.get("caption") or "")

    try:
        ts = int(data.get("messageTimestamp") or 0)
    except (TypeError, ValueError):
        ts = 0

    return {
        "message_id": str(key["id"])[:120],
        "telefone": telefone,
        "nome": str(data.get("pushName") or "")[:180] or None,
        "da_equipe": bool(key.get("fromMe")),
        "tipo": tipo,
        "texto": texto[:8000],
        "midia_mime": str(midia.get("mimetype") or "").split(";")[0].lower() if midia else None,
        "midia_nome": str(midia.get("fileName") or "")[:180] or None if midia else None,
        "midia_tamanho": _tamanho(midia.get("fileLength")) if midia else 0,
        "timestamp": ts,
        "key": key,
    }


def _tamanho(valor) -> int:
    if isinstance(valor, dict):
        valor = valor.get("low")
    try:
        return int(valor or 0)
    except (TypeError, ValueError):
        return 0


class Gateway:
    def __init__(self, cfg: Config):
        self.cfg = cfg
        cfg.data_dir.mkdir(parents=True, exist_ok=True)
        self.midia_dir = cfg.data_dir / "midia"
        self.midia_dir.mkdir(exist_ok=True)
        self.lock = threading.RLock()
        self.db = sqlite3.connect(cfg.data_dir / "gateway.db", check_same_thread=False)
        self.db.row_factory = sqlite3.Row
        self.db.executescript(
            """
            PRAGMA journal_mode=WAL;
            CREATE TABLE IF NOT EXISTS saida (
              id INTEGER PRIMARY KEY, external_id TEXT UNIQUE NOT NULL, destino TEXT NOT NULL,
              corpo TEXT NOT NULL, status TEXT NOT NULL DEFAULT 'queued', tentativas INTEGER NOT NULL DEFAULT 0,
              proxima REAL NOT NULL DEFAULT 0, message_id TEXT, erro TEXT, criado REAL NOT NULL, enviado REAL);
            CREATE INDEX IF NOT EXISTS saida_msg ON saida(message_id);
            CREATE TABLE IF NOT EXISTS entrada (
              id INTEGER PRIMARY KEY, message_id TEXT UNIQUE NOT NULL, payload TEXT NOT NULL,
              status TEXT NOT NULL DEFAULT 'queued', tentativas INTEGER NOT NULL DEFAULT 0,
              proxima REAL NOT NULL DEFAULT 0, erro TEXT, criado REAL NOT NULL);
            """
        )
        self.db.commit()
        self.acordar_saida = threading.Event()
        self.acordar_entrada = threading.Event()
        self.enviando: dict[str, float] = {}

    def sql(self, q: str, args: tuple = ()) -> list[sqlite3.Row]:
        with self.lock:
            cur = self.db.execute(q, args)
            rows = cur.fetchall()
            self.db.commit()
            return rows

    def evo(self, method: str, path: str, body: dict | None = None, timeout: float = 20):
        raw = json.dumps(body).encode() if body is not None else None
        status, resp = http(
            method,
            self.cfg.evolution_url + path,
            raw,
            {"apikey": self.cfg.evolution_key, "Content-Type": "application/json"},
            timeout,
        )
        return status, as_json(resp)

    # ---- saída ----

    def enfileirar(self, external_id: str, destino: str, corpo: str) -> tuple[bool, sqlite3.Row]:
        with self.lock:
            atual = self.db.execute("SELECT * FROM saida WHERE external_id=?", (external_id,)).fetchone()
            if atual:
                return False, atual
            self.db.execute(
                "INSERT INTO saida(external_id, destino, corpo, criado) VALUES (?,?,?,?)",
                (external_id, destino, corpo, time.time()),
            )
            self.db.commit()
            novo = self.db.execute("SELECT * FROM saida WHERE external_id=?", (external_id,)).fetchone()
        self.acordar_saida.set()
        return True, novo

    def processar_saida(self) -> bool:
        agora = time.time()
        enviados = self.sql("SELECT COUNT(*) n FROM saida WHERE enviado > ?", (agora - 60,))[0]["n"]
        if enviados >= self.cfg.por_minuto:
            return False
        rows = self.sql("SELECT * FROM saida WHERE status='queued' AND proxima<=? ORDER BY id LIMIT 1", (agora,))
        if not rows:
            return False
        row = rows[0]
        marca = self._marca(row["corpo"])
        self.enviando[marca] = agora
        status, resp = self.evo(
            "POST", f"/message/sendText/{self.cfg.instance}", {"number": row["destino"], "text": row["corpo"]}, 30
        )
        if status in (200, 201):
            mid = (resp.get("key") or {}).get("id") if isinstance(resp.get("key"), dict) else None
            self.sql(
                "UPDATE saida SET status='sent', message_id=?, enviado=?, erro=NULL WHERE id=?",
                (mid, time.time(), row["id"]),
            )
            return True
        tentativas = row["tentativas"] + 1
        definitivo = status == 400 or tentativas >= 5
        self.sql(
            "UPDATE saida SET status=?, tentativas=?, proxima=?, erro=? WHERE id=?",
            ("failed" if definitivo else "queued", tentativas, agora + 10 * tentativas, f"http {status}", row["id"]),
        )
        log.warning("falha no envio %s: http %s", row["external_id"], status)
        return True

    @staticmethod
    def _marca(texto: str) -> str:
        return hashlib.sha256(texto.strip().encode()).hexdigest()

    def enviado_pelo_gateway(self, msg: dict) -> bool:
        if self.sql("SELECT 1 FROM saida WHERE message_id=?", (msg["message_id"],)):
            return True
        quando = self.enviando.get(self._marca(msg["texto"])) if msg["texto"] else None
        return quando is not None and time.time() - quando < 120

    # ---- entrada ----

    def receber(self, payload: dict) -> bool:
        if not self.cfg.erp_url:
            return False
        instancia = payload.get("instance")
        if isinstance(instancia, str) and instancia != self.cfg.instance:
            return False
        msg = ler_mensagem(payload)
        if msg is None:
            return False
        if msg["timestamp"] and time.time() - msg["timestamp"] > 600:
            return False  # histórico sincronizado na reconexão
        if msg["da_equipe"] and self.enviado_pelo_gateway(msg):
            return False
        with self.lock:
            cur = self.db.execute(
                "INSERT OR IGNORE INTO entrada(message_id, payload, criado) VALUES (?,?,?)",
                (msg["message_id"], json.dumps(msg, ensure_ascii=False), time.time()),
            )
            self.db.commit()
            novo = cur.rowcount == 1
        if novo:
            self.acordar_entrada.set()
        return novo

    def processar_entrada(self) -> bool:
        agora = time.time()
        rows = self.sql("SELECT * FROM entrada WHERE status='queued' AND proxima<=? ORDER BY id LIMIT 1", (agora,))
        if not rows:
            return False
        row = rows[0]
        msg = json.loads(row["payload"])
        if msg["da_equipe"] and self.enviado_pelo_gateway(msg):
            self.sql("UPDATE entrada SET status='ignored' WHERE id=?", (row["id"],))
            return True

        evento = {k: msg[k] for k in ("message_id", "telefone", "nome", "da_equipe", "tipo", "texto")}
        if msg["tipo"] in ("image", "document") and not msg["da_equipe"]:
            ref = self.baixar_midia(msg)
            if ref:
                evento.update(midia_ref=ref, midia_mime=msg["midia_mime"], midia_nome=msg["midia_nome"])

        corpo = json.dumps(evento, ensure_ascii=False, separators=(",", ":")).encode()
        ts = str(int(time.time()))
        assinatura = hmac.new(self.cfg.erp_secret.encode(), ts.encode() + b"." + corpo, hashlib.sha256).hexdigest()
        status, _ = http(
            "POST",
            self.cfg.erp_url,
            corpo,
            {
                "Content-Type": "application/json",
                "Accept": "application/json",
                "User-Agent": "flexoerp-whatsapp-gateway/1",
                "X-WhatsApp-Timestamp": ts,
                "X-WhatsApp-Signature": assinatura,
            },
            15,
        )
        if 200 <= status < 300:
            self.sql("UPDATE entrada SET status='sent', erro=NULL WHERE id=?", (row["id"],))
            return True
        tentativas = row["tentativas"] + 1
        definitivo = status in (400, 401, 422) or tentativas >= 6
        self.sql(
            "UPDATE entrada SET status=?, tentativas=?, proxima=?, erro=? WHERE id=?",
            ("failed" if definitivo else "queued", tentativas, agora + 5 * tentativas, f"http {status}", row["id"]),
        )
        log.warning("falha ao entregar ao ERP: http %s", status)
        return True

    def baixar_midia(self, msg: dict) -> str | None:
        if msg["midia_mime"] not in MIDIAS or msg["midia_tamanho"] > MAX_MIDIA:
            return None
        ref = hashlib.sha256(msg["message_id"].encode()).hexdigest()[:40]
        destino = self.midia_dir / ref
        if destino.exists():
            return ref
        status, resp = self.evo(
            "POST",
            f"/chat/getBase64FromMediaMessage/{self.cfg.instance}",
            {"message": {"key": msg["key"]}, "convertToMp4": False},
            40,
        )
        b64 = resp.get("base64") if status in (200, 201) else None
        if not isinstance(b64, str) or not b64:
            log.warning("falha ao baixar mídia: http %s", status)
            return None
        try:
            dados = base64.b64decode(b64.split(",")[-1])
        except ValueError:
            return None
        if not dados or len(dados) > MAX_MIDIA:
            return None
        destino.write_bytes(dados)
        return ref

    # ---- conexão ----

    def estado(self) -> str:
        status, resp = self.evo("GET", f"/instance/connectionState/{self.cfg.instance}", timeout=8)
        if status == 404:
            return "missing"
        if status != 200:
            return "unavailable"
        inst = resp.get("instance") if isinstance(resp.get("instance"), dict) else resp
        return str(inst.get("state") or "close").lower()

    def conectar(self) -> dict:
        estado = self.estado()
        if estado == "open":
            return {"state": "open", "qrcode": None}
        if estado == "missing":
            status, resp = self.evo(
                "POST",
                "/instance/create",
                {
                    "instanceName": self.cfg.instance,
                    "integration": "WHATSAPP-BAILEYS",
                    "qrcode": True,
                    "groupsIgnore": True,
                    "readMessages": False,
                    "syncFullHistory": False,
                },
                30,
            )
            if status not in (200, 201):
                return {"state": "unavailable", "qrcode": None}
            qr = resp.get("qrcode") if isinstance(resp.get("qrcode"), dict) else {}
        else:
            status, qr = self.evo("GET", f"/instance/connect/{self.cfg.instance}", timeout=30)
            if status != 200:
                return {"state": "unavailable", "qrcode": None}
        b64 = qr.get("base64") if isinstance(qr, dict) else None
        return {"state": "connecting", "qrcode": b64 if isinstance(b64, str) else None}

    def limpar(self) -> None:
        corte = time.time() - 7 * 86400
        self.sql("DELETE FROM saida WHERE criado < ? AND status != 'queued'", (corte,))
        self.sql("DELETE FROM entrada WHERE criado < ? AND status != 'queued'", (corte,))
        for arq in self.midia_dir.iterdir():
            if arq.stat().st_mtime < time.time() - 86400:
                arq.unlink(missing_ok=True)
        self.enviando = {k: v for k, v in self.enviando.items() if time.time() - v < 120}

    def laco(self, passo, evento: threading.Event, pausa: float) -> None:
        while True:
            try:
                if passo():
                    time.sleep(pausa)
                    continue
            except Exception:  # noqa: BLE001
                log.exception("erro no processamento")
            evento.wait(2)
            evento.clear()

    def iniciar(self) -> None:
        threading.Thread(target=self.laco, args=(self.processar_saida, self.acordar_saida, self.cfg.intervalo), daemon=True).start()
        threading.Thread(target=self.laco, args=(self.processar_entrada, self.acordar_entrada, 0), daemon=True).start()

        def faxina():
            while True:
                time.sleep(3600)
                try:
                    self.limpar()
                except Exception:  # noqa: BLE001
                    log.exception("erro na limpeza")

        threading.Thread(target=faxina, daemon=True).start()


def criar_handler(gw: Gateway):
    class Handler(BaseHTTPRequestHandler):
        server_version = "gateway"
        sys_version = ""
        timeout = 30

        def log_message(self, fmt, *args):  # noqa: A003
            return

        def responder(self, status: int, dados: dict) -> None:
            raw = json.dumps(dados).encode()
            self.send_response(status)
            self.send_header("Content-Type", "application/json")
            self.send_header("Content-Length", str(len(raw)))
            self.end_headers()
            self.wfile.write(raw)

        def corpo(self) -> dict | None:
            try:
                n = int(self.headers.get("Content-Length") or 0)
            except ValueError:
                n = -1
            if n < 0 or n > MAX_BODY:
                self.responder(413, {"error": "corpo grande demais"})
                return None
            try:
                dados = json.loads(self.rfile.read(n) or b"{}")
            except ValueError:
                dados = None
            if not isinstance(dados, dict):
                self.responder(400, {"error": "json inválido"})
                return None
            return dados

        def autorizado(self) -> bool:
            recebido = self.headers.get("Authorization", "")
            if hmac.compare_digest(recebido.encode(), f"Bearer {gw.cfg.token}".encode()):
                return True
            self.responder(401, {"error": "não autorizado"})
            return False

        def do_GET(self):  # noqa: N802
            if self.path == "/health":
                return self.responder(200, {"status": "ok"})
            if not self.path.startswith("/v1/"):
                return self.responder(404, {"error": "não encontrado"})
            if not self.autorizado():
                return
            if self.path == "/v1/status":
                fila = gw.sql("SELECT COUNT(*) n FROM saida WHERE status='queued'")[0]["n"]
                return self.responder(200, {"state": gw.estado(), "fila": fila})
            m = re.fullmatch(r"/v1/midia/([a-f0-9]{40})", self.path)
            if m:
                arq = gw.midia_dir / m.group(1)
                if not arq.exists():
                    return self.responder(404, {"error": "não encontrado"})
                dados = arq.read_bytes()
                self.send_response(200)
                self.send_header("Content-Type", "application/octet-stream")
                self.send_header("Content-Length", str(len(dados)))
                self.end_headers()
                self.wfile.write(dados)
                return
            self.responder(404, {"error": "não encontrado"})

        def do_POST(self):  # noqa: N802
            if self.path.startswith("/evolution/"):
                chave = self.path.removeprefix("/evolution/")
                if not hmac.compare_digest(chave.encode(), gw.cfg.webhook_key.encode()):
                    return self.responder(404, {"error": "não encontrado"})
                dados = self.corpo()
                if dados is not None:
                    gw.receber(dados)
                    self.responder(200, {"status": "ok"})
                return
            if not self.path.startswith("/v1/"):
                return self.responder(404, {"error": "não encontrado"})
            if not self.autorizado():
                return
            if self.path == "/v1/conexao":
                return self.responder(200, gw.conectar())
            if self.path != "/v1/messages":
                return self.responder(404, {"error": "não encontrado"})
            dados = self.corpo()
            if dados is None:
                return
            external_id = str(dados.get("external_id") or "").strip()
            destino = re.sub(r"\D", "", str(dados.get("to") or ""))
            texto = str(dados.get("body") or "")
            if dados.get("type", "text") != "text" or not external_id or len(external_id) > 160 \
                    or not 10 <= len(destino) <= 15 or not texto.strip() or len(texto) > 4096:
                return self.responder(422, {"error": "mensagem inválida"})
            if len(destino) <= 11:
                destino = "55" + destino
            existente = gw.sql("SELECT id, status FROM saida WHERE external_id=?", (external_id,))
            if existente:
                return self.responder(200, {"id": existente[0]["id"], "status": existente[0]["status"]})
            if gw.estado() != "open":
                return self.responder(503, {"error": "whatsapp desconectado"})
            novo, row = gw.enfileirar(external_id, destino, texto)
            self.responder(202 if novo else 200, {"id": row["id"], "status": row["status"]})

    return Handler


def main() -> None:
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s")
    cfg = Config()
    cfg.validar()
    gw = Gateway(cfg)
    gw.iniciar()
    log.info("gateway na porta %s", cfg.port)
    ThreadingHTTPServer(("0.0.0.0", cfg.port), criar_handler(gw)).serve_forever()


if __name__ == "__main__":
    main()
