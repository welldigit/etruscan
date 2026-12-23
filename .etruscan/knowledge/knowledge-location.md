---
alias: knowledge-location
class: KnowledgeLocation
fqcn: WellDigit\Etruscan\Utilities\KnowledgeLocation
source: src/Utilities/KnowledgeLocation.php
layer: utility
context: knowledge
generated_by: etruscan
---

## Description

Picks the knowledge folder when a project configures none: `.etruscan/knowledge/`, or the
`knowledge/` folder that was the default through 1.7 while its entries are still there, so an
upgrade never loses a team's words.

## References

- [[etruscan-config]]
- [[frontmatter-parser]]
- [[knowledge-type]]

## Referenced by

- [[etruscan-check]]
- [[etruscan-config]]
- [[eval-plan-loader]]
- [[knowledge-checker]]
