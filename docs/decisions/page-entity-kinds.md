# Decision: descriptor-driven page-entity kinds (generic entity lifecycle)

- **Status**: Accepted (Dec 21 2026). Owner: ronzz.org.

## Context

`Source:`, `Person:`, `Animation:`, `GeoGebra:` and now `Lego:` all pair a
wiki page with a sitelinked semantic item: auto-creation on page save, sitelink
maintenance on move, label/description policy, field statements, credit line
and metadata. The media family had its own copies (`MediaItemCreator`,
`MediaPageMover`, `AnimationItemWriter`, `MediaCredit`); adding LEGO would
have copied them again.

## Decision

1. Introduce `EmbeddableContent\PageEntity\PageEntityKind` — a descriptor
   with `matches(Title)`, label rule, item class, field specs, credit roles,
   auto-create/move-sync flags and content/description policies — registered
   by extensions through `EmbeddableContentRegisterPageEntityKinds`.
2. Generic services read it: `PageEntityRegistry`, `PageEntityLifecycle`
   (`PageSaveComplete` auto-create + `PageMoveComplete` sitelink sync),
   `EntityItemWriter` (sitelinked item create/update, field statements, GUIDs),
   `PageEntityFlowService` (validation) and `EntityCredit` (credit/metadata +
   `RawHtmlSandboxRendererDocumentInfo`).
3. `Animations` and `GeoGebra` register descriptors instead of owning
   item-creator/writer/mover copies; `Lego` adds only its descriptor and the
   `addlego` thin API wrapper. Animation-specific flow/API/special-page code
   moved out of EmbeddableContent into `extensions/Animations` (the shared
   `MediaFieldMap`/`MediaFlowService`/`MediaItemWriter` remain generic for
   `Special:UpdateMediaInfo`).
4. `MediaNamespaceRegistry` descriptors are now registered by the owning
   extensions via `EmbeddableContentRegisterMediaNamespaces` (no hardcoded
   animation/GeoGebra entries in EmbeddableContent).
5. Field contract: the `animation` flow comes from Animations'
   `AnimationFieldMap`; the new `lego` flow comes from `LegoFieldMap`; the
   `semantic-entity` contract gains `kind=lego-set`.

## Consequences

Adding a page kind is a descriptor + registration hook; the generic
lifecycle/writer/credit/validation code is shared. Behaviour and API names
(`action=addanimation`, etc.) are unchanged.
