"""Rate limit simples em memória (processo único — padrão v1 Docker)."""

from __future__ import annotations

import threading
import time
from collections import defaultdict, deque


class RateLimiter:
    """Janela deslizante por chave (ex.: ip, ip:username)."""

    def __init__(self) -> None:
        self._lock = threading.Lock()
        self._hits: dict[str, deque[float]] = defaultdict(deque)

    def allow(self, key: str, *, limit: int, window_seconds: float) -> bool:
        agora = time.monotonic()
        with self._lock:
            fila = self._hits[key]
            limite = agora - window_seconds
            while fila and fila[0] < limite:
                fila.popleft()
            if len(fila) >= limit:
                return False
            fila.append(agora)
            return True

    def reset(self) -> None:
        with self._lock:
            self._hits.clear()


# Instâncias de processo (testes podem chamar .reset()).
login_limiter = RateLimiter()
mfa_limiter = RateLimiter()
