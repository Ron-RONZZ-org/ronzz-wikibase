# Decision: a reusable media-namespace item/credit layer

- **Status**: Accepted (2026-12-02)
- **Scope**: `extensions/EmbeddableContent` — the item, credit, banner,
  metadata form and machine API shared by `Animation:` and `GeoGebra:`
  (and any future similar namespace)
- **Decider**: Rongzhou (`ron@ronzz.org`)

## Context

The `Animation:` namespace's semantic-item machinery was hard-coded to that
one namespace:

- `Media/AnimationCredit` read a title and built the animation credit;
- `Flow/AnimationItemWriter` used `animationClasses()['animation']`,
  `AnimationLabel` and `AnimationContent::description`;
- `Flow/AnimationItemCreator` checked `NS_ANIMATION` and
  `AnimationContent::looksLikeHtml`;
- `Flow/AnimationPageMover`, `Spec/SpecialUpdateAnimationInfo` and
  `Api/ApiAddAnimation` repeated the namespace/class/label assumptions;
- `Hooks.php` checked `NS_ANIMATION` for the banner, "Edit metadata",
  classic-article exclusion, raw-source comment and page save/move.

Adding `GeoGebra:` as a second media namespace would have duplicated that
layer. The request was explicit: make it reusable for any number of
similar namespaces, and add GeoGebra support.

## Decision

1. **A descriptor registry.** `Media/MediaNamespace` is a value object:
   `type`, namespace id/name, class id, item-label suffix, raw-comment
   prefix, content kind (`html`/`commands`), description source
   (`meta`/`none`) and raw-comment treatment. `MediaNamespaceRegistry`
   registers `animation` and `geogebra` (and accepts future entries).
2. **Generic core.** `MediaCredit`, `MediaItemWriter`, `MediaItemCreator`,
   `MediaPageMover`, `MediaFlowService`, `MediaFieldMap`,
   `Special:UpdateMediaInfo` and `action=addmediainfo` are descriptor-driven.
3. **Compatibility shims.** The old `Animation*` classes remain as thin
   wrappers/subclasses; the old service names, `Special:UpdateAnimationInfo`
   route and `action=addanimation` modules keep working, so the `Animations`
   extension and the MCP animation tools do not change.
4. **Seed config.** `classes.csv` gains `GeoGebra worksheet`; the seed emits
   `geogebraClasses` and a generic `mediaClasses` map. `animationClasses` is
   kept for older instances; `mediaClasses()` falls back to it.
5. **One Hooks path.** `PageSaveComplete` calls `MediaItemCreator`,
   `PageMoveComplete` calls `MediaPageMover`; the banner, metadata action,
   classic-article exclusion and raw-source comment resolve the descriptor
   from the registry.

## Class/label mapping

| Descriptor | Class | Item label suffix | Content | Raw source |
|---|---|---|---|---|
| `animation` | `animation` (Q4425) | ` (Animation)` | complete HTML | provenance comment |
| `geogebra` | `GeoGebra worksheet` (new) | ` (GeoGebra)` | raw commands | untouched (commands must stay evaluable) |

## Consequences

- Animation items, labels, descriptions, credits, banners, move sync and the
  raw-source comment are unchanged; no data migration.
- A new similar namespace is: register the namespace + content model, add a
  descriptor, add the class row to the seed, add the page/embed — no new
  item/credit code.
- The descriptor's `contentKind`/`descriptionSource`/`rawComment` are the
  only per-namespace switches; the property vocabulary
  (author/licence/source/year/topic) is shared.
- `MediaCredit` keeps the animation prefix message for the `animation`
  descriptor (localized "Animation"/"Animacio"), and uses the brand name for
  the other descriptors.
- The generic API/Special page are additive; the legacy animation names stay
  as aliases.

## References

- `extensions/EmbeddableContent/includes/Media/MediaNamespace.php` ·
  `MediaNamespaceRegistry.php` · `MediaCredit.php`
- `Flow/MediaItemWriter.php` · `MediaItemCreator.php` · `MediaPageMover.php` ·
  `MediaFlowService.php` · `MediaFieldMap.php`
- `Spec/SpecialUpdateMediaInfo.php` · `Api/ApiAddMediaInfo.php` ·
  `Api/ApiAddMediaInfoFields.php`
- `docs/decisions/animation-entities.md` · `docs/decisions/geogebra-namespace.md`
- tests: `tests/Unit/MediaNamespaceTest.php`,
  `tests/e2e/run_animations_e2e.py`, `tests/e2e/run_geogebra_namespace_e2e.py`
