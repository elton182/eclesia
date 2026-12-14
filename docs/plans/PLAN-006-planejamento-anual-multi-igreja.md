# PLAN-006 — Planejamento anual consolidado multi-igreja

**Spec:** [SPEC-039](../specs/SPEC-039-planejamento-anual-multi-igreja.md)  
**ADR:** [ADR-0010](../architecture/ADR-0010-planejamento-consolidado-multi-igreja.md)

## Entregas

1. Docs + OpenAPI  
2. Migration + backfill/merge  
3. API (service, requests, controller, testes)  
4. Front (interno + público)

## Âncora (paróquia principal)

Elegível: primeira `igrejas` com `tipo = paroquia` ordenada por `created_at`, senão a mais antiga do tenant.

## Merge de dados

Para cada `ano` com N `planejamento_anuais`:

1. Eleger sobrevivente: anual cuja `igreja_id` = âncora; senão o mais antigo.
2. Para cada anual perdedor: setar `eventos.igreja_id` = `anual.igreja_id` de origem; reapontar `planejamento_anual_id` ao sobrevivente; mover tokens pastorais/genéricos (revogar duplicatas).
3. Atualizar `sobrevivente.igreja_id` = âncora.
4. Apagar anuais perdedores.
5. Eventos do sobrevivente sem `igreja_id` ainda → backfill com `anual.igreja_id` antigo / âncora.

## Riscos

- Tokens públicos apontando a anuais apagados → reapontar antes do delete.
- Capacidade: ocupação permanece no mesmo anual (agora consolidado); recursos continuam por igreja do evento.
