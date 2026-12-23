---
alias: relevance-ranker
class: RelevanceRanker
fqcn: WellDigit\Etruscan\Services\RelevanceRanker
source: src/Services/RelevanceRanker.php
layer: service
context: mcp
generated_by: etruscan
---

## Description

The one ranking behind notes, inventory and knowledge search. One matching word is enough; complete
matches come first, then rare words count for more than common ones, and weak matches are dropped.

## References

- [[search-query]]

## Referenced by

- [[inventory-index]]
- [[knowledge-lens]]
- [[map-search]]
