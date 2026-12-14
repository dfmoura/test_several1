"""Propostas abertas — prazo PNCP vigente (visão filial) + mercado IA isolado."""

from app.propostas_abertas.analise_preco import router as analise_preco_router
from app.propostas_abertas.router import router

__all__ = ["router", "analise_preco_router"]
