@php
    $etruscanVault = \WellDigit\Etruscan\Utilities\EtruscanConfig::vaultPath();
    $etruscanVaultRelative = \WellDigit\Etruscan\Utilities\SourcePathRelativizer::relativize($etruscanVault);
    $etruscanMapExists = is_file($etruscanVault.'/map.md');
@endphp
## Etruscan (welldigit/etruscan)

This project keeps a map of its codebase. Every class in the scanned roots is an inventory item with a kind (model, controller, job…) and axes such as domain or layer, classified by the `etruscan.php` manifest at the app root and by any `#[\Etruscan*]` attributes. Landmarks, the classes worth a human sentence, get a note in `{{ $etruscanVaultRelative }}/`. Knowledge (specs, decisions, findings, notes, rules and terms) lives as markdown under `knowledge/`, bound to the classes it is about.
@if ($etruscanMapExists)

The index of the map, loaded at session start:

{{ '@' }}{{ $etruscanVaultRelative }}/map.md
@endif

- **Let the map tell you which code to read.** Before crawling files, use the map tools (`search-map`, `lookup-node`, `trace-node`, `map-overview`, served by the `laravel-boost` server or a separate `etruscan` server) or read `{{ $etruscanVaultRelative }}/` directly. `lookup-node` takes an alias, a knowledge id, an FQCN or a short class name. The map is an index, not a stand-in: open the file at the card's `source` path for the implementation. The `etruscan-navigate` skill has the full workflow.
- **Read the trust line before repeating knowledge.** Every entry ends with `Trust: id · provenance · freshness`. Rely on it for intent only when a person stands behind it (`human`, `human-approved`) and it is `current`. When it is `drifted`, `broken` or `agent-proposed`, verify in source first. On anything checkable (validation, authorization, limits) the source is the authority. The `etruscan-knowledge` skill covers reading and writing knowledge.
- **Respect the rules on a card.** A card lists the architecture rules its class must follow. Do not add a reference a rule forbids; `etruscan:check` reports it.
- **Leave what you learned.** When you find something the code does not say (a trap, a constraint with no visible cause, the real reason behind odd code), call `record-finding`. It is saved as agent-proposed for a person to approve. Never edit `witness` or `provenance` lines: people run `etruscan:verify` and `etruscan:approve`.
- **Classify in the manifest, not in the code.** To put a new class on the map, add it to `landmarks` in `etruscan.php` (alias => FQCN), or extend a `rules` pattern for its axes, and regenerate. Use `#[\EtruscanNode('kebab-alias')]` and the axis attributes only if this project already annotates its classes that way; when Etruscan is a dev dependency, attributes would put a dev package's names into production code.
- **Keep the map fresh.** After changing PHP classes, run `php artisan etruscan:generate`, then `php artisan etruscan:check --fresh --strict`. Each tool response states the map's freshness; `unknown` on a fresh checkout only means the local index is not built yet.
- **Never hand-edit generated blocks** (note frontmatter, `## References`, `## Referenced by`). They are overwritten on regeneration. A note's `## Description` and everything below the generated blocks are human-written: fill an empty description as a person would, and correct words only where your own change has just made them wrong.
