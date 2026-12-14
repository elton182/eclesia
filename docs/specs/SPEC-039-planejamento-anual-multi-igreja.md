# SPEC-039 — Planejamento anual consolidado multi-igreja

**Status:** approved  
**Data:** 2026-11-24  
**Relacionado:** [SPEC-018](./SPEC-018-pastorais-planejamento-anual.md), [SPEC-019](./SPEC-019-planejamento-espacos-recursos.md), [SPEC-032](./SPEC-032-planejamento-link-generico.md), [SPEC-038](./SPEC-038-planejamento-repetir-evento.md), [ADR-0010](../architecture/ADR-0010-planejamento-consolidado-multi-igreja.md)

## Contexto

O cadastro `Igreja` (`tipo` ∈ `paroquia` \| `comunidade` \| `outro`) já existe no tenant, mas o planejamento anual era 1 por `(igreja_id, ano)`. Pastorais e gestores não conseguiam escolher em qual unidade o evento acontece dentro de um único calendário.

## Objetivo

1. **1 `PlanejamentoAnual` por ano** no tenant (unique `ano`).
2. Cada evento carrega **`igreja_id`** (onde acontece).
3. Formulários interno e link público permitem selecionar a Igreja.
4. Espaços/recursos e `calendario_locais` continuam por `igreja_id`; no evento só os da Igreja escolhida.
5. Agendas duplicadas do mesmo ano migram para a **paróquia âncora** (primeira `tipo=paroquia` por `created_at`).

## Critérios de aceite (testáveis)

- [ ] Unique `planejamento_anuais.ano` (um anual por ano no tenant).
- [ ] `planejamento_eventos.igreja_id` obrigatório; create/PATCH auth e público exigem `igreja_id`.
- [ ] Pastoral do evento pertence à mesma `igreja_id` do evento (genérico cria pastoral nessa igreja).
- [ ] Recurso/`calendario_local` de outra igreja → 422.
- [ ] Meta pública inclui `igrejas[]` e `igreja_ancora_id` (default).
- [ ] Disponibilidade filtra recursos da `igreja_id` informada.
- [ ] Migração: N anuais do mesmo ano → 1; eventos preservam `igreja_id` de origem.
- [ ] SPEC-038: ocorrências repetidas herdam a mesma `igreja_id`.
- [ ] Front interno e público: select Igreja; picker de recursos recarrega ao trocar.

## Fora de escopo

- Sub-hierarquia capela (ADR-0002).
- Catálogo único de recursos compartilhado entre igrejas.
- Pastorais N:N entre igrejas.
- Consolidar calendário oficial (SPEC-012).

## Contrato de API

OpenAPI: emenda `PlanejamentoEvento`, POSTs de evento, meta `/public/planejamento/{token}`, disponibilidade com `igreja_id`.

## Notas

- `planejamento_anuais.igreja_id` passa a ser a **igreja âncora** (matriz), não o escopo exclusivo dos eventos.
- Demais módulos continuam isolados por `X-Igreja` (ADR-0002).
