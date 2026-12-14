# ADR-0010 — Planejamento anual consolidado multi-igreja

**Status:** accepted  
**Data:** 2026-11-24  
**Relacionado:** [ADR-0002](./ADR-0002-hierarquia-tenant-igreja.md), [ADR-0008](./ADR-0008-espacos-recursos-planejamento.md), [SPEC-039](../specs/SPEC-039-planejamento-anual-multi-igreja.md)

## Contexto

ADR-0002 define Igreja como menor unidade operacional com particionamento por `igreja_id` e contexto `X-Igreja`. O planejamento anual nasceu 1:1 com `(igreja_id, ano)`, o que impede um calendário único de coleta quando o tenant tem paróquia + comunidades (registros irmãos em `igrejas`).

## Decisão

1. **Planejamento anual** é visão **consolidada do tenant**: unique `ano` em `planejamento_anuais`.
2. `planejamento_anuais.igreja_id` = **igreja âncora** (paróquia principal), não o filtro exclusivo dos eventos.
3. **`planejamento_eventos.igreja_id`** = unidade onde o evento acontece; obrigatório.
4. Catálogos `planejamento_recursos` e `calendario_locais` **permanecem por igreja**; validação e disponibilidade usam a igreja **do evento**.
5. Demais módulos (ECC, calendário oficial, etc.) **continuam** isolados por `X-Igreja` conforme ADR-0002.
6. Não introduz sub-hierarquia capela/comunidade-filha.

## Consequências

- Listagem/criação de anuais deixa de filtrar só a igreja do header; permissão de gestão usa âncora / `admin-tenant` / SuperAdmin.
- Link público lista igrejas do tenant e exige `igreja_id` no create.
- Migração de dados necessária para tenants que já tinham N anuais no mesmo ano.
- Conflitos de local e capacidade: mesmo anual, mas recursos/locais só competem dentro da mesma `evento.igreja_id` quando o pedido é daquela igreja (ocupação já é por recurso_id → implicitamente por igreja).
