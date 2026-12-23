---
alias: etruscan-config
class: EtruscanConfig
fqcn: WellDigit\Etruscan\Utilities\EtruscanConfig
source: src/Utilities/EtruscanConfig.php
layer: utility
context:
  - cli
  - mcp
  - usage
generated_by: etruscan
---

## Description

The typed reading of `config/etruscan.php`. Every key is read here and nowhere else, so a default
lives in exactly two places — the published config file and this class — instead of being
retyped at each call site, where one stale literal was enough to send a command and a tool to
different vaults. Returning settled types also stops `mixed` leaking out of `config()` into the rest
of the package, which is what kept static analysis pinned below level 9.

## References

- [[absolute-path-resolver]]
- [[knowledge-location]]
- [[scanned-folder-resolver]]
- [[token-estimator]]

## Referenced by

- [[broken-link-checker]]
- [[consultation-recorder]]
- [[digest-staleness-checker]]
- [[etruscan-approve]]
- [[etruscan-check]]
- [[etruscan-eval]]
- [[etruscan-export]]
- [[etruscan-generate]]
- [[etruscan-graph]]
- [[etruscan-hotspots]]
- [[etruscan-new]]
- [[etruscan-review]]
- [[etruscan-service-provider]]
- [[etruscan-usage]]
- [[etruscan-verify]]
- [[eval-plan-loader]]
- [[eval-runner]]
- [[evidence-lens]]
- [[history-index]]
- [[knowledge-base]]
- [[knowledge-checker]]
- [[knowledge-lens]]
- [[knowledge-location]]
- [[lookup-node]]
- [[manifest-loader]]
- [[map-digest-renderer]]
- [[map-overview]]
- [[map-reader]]
- [[map-search]]
- [[record-finding]]
- [[reference-index]]
- [[rule-baseline]]
- [[search-map]]
- [[source-freshness]]
- [[source-reference-trace]]
- [[spec-test-index]]
- [[structural-map-checker]]
- [[test-trace-index]]
- [[token-estimator]]
- [[trace-node]]
- [[usage-page-renderer]]
