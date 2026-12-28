import hashlib
import hmac
import json
import tempfile
import threading
import time
import unittest
from http.server import ThreadingHTTPServer

import gateway as g


def upsert(mid="A1", jid="5531999990000@s.whatsapp.net", texto="oi", from_me=False, **extra):
    key = {"id": mid, "remoteJid": jid, "fromMe": from_me, **extra}
    return {"event": "messages.upsert", "instance": "rlp",
            "data": {"key": key, "pushName": "Ana", "message": {"conversation": texto},
                     "messageTimestamp": int(time.time())}}


class GatewayTest(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory()
        self.cfg = g.Config({"GATEWAY_TOKEN": "t" * 40, "EVOLUTION_KEY": "e" * 40,
                             "EVOLUTION_WEBHOOK_KEY": "w" * 40, "ERP_WEBHOOK_URL": "https://erp/hook",
                             "ERP_WEBHOOK_SECRET": "s" * 40, "DATA_DIR": self.tmp.name})
        self.gw = g.Gateway(self.cfg)
        self.chamadas = []

        def evo(method, path, body=None, timeout=20):
            self.chamadas.append(path)
            if "connectionState" in path:
                return 200, {"instance": {"state": "open"}}
            return 201, {"key": {"id": "OUT1"}}

        self.gw.evo = evo
        self.srv = ThreadingHTTPServer(("127.0.0.1", 0), g.criar_handler(self.gw))
        threading.Thread(target=self.srv.serve_forever, daemon=True).start()
        self.base = f"http://127.0.0.1:{self.srv.server_address[1]}"

    def tearDown(self):
        self.srv.shutdown()
        self.srv.server_close()
        self.gw.db.close()
        self.tmp.cleanup()

    def post(self, path, body, token="t" * 40):
        return g.http("POST", self.base + path, json.dumps(body).encode(), {"Authorization": f"Bearer {token}"})

    def test_contrato_de_envio(self):
        msg = {"external_id": "ORC-1:x", "to": "31999990000", "type": "text", "body": "proposta"}
        self.assertEqual(self.post("/v1/messages", msg, "errado")[0], 401)
        self.assertEqual(self.post("/v1/messages", msg)[0], 202)
        self.assertEqual(self.post("/v1/messages", msg)[0], 200)
        self.assertTrue(self.gw.processar_saida())
        row = self.gw.sql("SELECT * FROM saida")[0]
        self.assertEqual((row["status"], row["destino"]), ("sent", "5531999990000"))
        self.assertFalse(self.gw.receber(upsert("OUT1", texto="proposta", from_me=True)))

    def test_leitura_de_mensagens(self):
        self.assertIsNone(g.ler_mensagem(upsert(jid="123@g.us")))
        lid = g.ler_mensagem(upsert(jid="999@lid", remoteJidAlt="553188887777@s.whatsapp.net"))
        self.assertEqual(lid["telefone"], "553188887777")
        self.assertTrue(g.ler_mensagem(upsert(from_me=True))["da_equipe"])

    def test_entrega_assinada_ao_erp(self):
        self.assertEqual(self.post("/evolution/errada", upsert())[0], 404)
        self.assertEqual(self.post("/evolution/" + "w" * 40, upsert())[0], 200)
        self.assertFalse(self.gw.receber(upsert()))
        visto = {}
        original = g.http

        def falso(method, url, body=None, headers=None, timeout=20):
            visto.update(body=body, headers=headers)
            return 202, b"{}"

        g.http = falso
        try:
            self.assertTrue(self.gw.processar_entrada())
        finally:
            g.http = original
        h = visto["headers"]
        esperado = hmac.new(b"s" * 40, h["X-WhatsApp-Timestamp"].encode() + b"." + visto["body"], hashlib.sha256).hexdigest()
        self.assertEqual(h["X-WhatsApp-Signature"], esperado)


if __name__ == "__main__":
    unittest.main()
