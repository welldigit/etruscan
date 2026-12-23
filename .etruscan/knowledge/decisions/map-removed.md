---
id: map-removed
type: decision
title: The codebase map was removed
status: active
provenance: agent-proposed
about:
---

Through 1.x Etruscan generated a map of the codebase: a note per important class with its references, axes such as domain and layer, an index loaded into every agent session, and MCP tools to search it. 2.0 removes all of it.

- The structure it described can be read from the code, by people and by agents.
- It asked for attributes on every class and put generated files in every diff.
- What held up was the words people wrote and knowing when they stopped being true.

What stays is documentation linked to code, change detection, the review commands and the CI check. The class scan exists only for that, and for the rules entries declare. A new feature belongs here when it helps keep a page right, not when it describes the code.
