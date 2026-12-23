---
id: change-detection
type: page
title: How change detection works
status: active
provenance: agent-proposed
about:
  - ItemResolver
  - KnowledgeFreshness
  - KnowledgeStamper
  - BodyFingerprinter
witness:
  "BodyFingerprinter": 462801c53d80
  "ItemResolver": fe75e4e0d3fc
  "KnowledgeFreshness": 0b4131f22eac
  "KnowledgeStamper": 5f31ffa1db5b
---

An entry is outdated when code it is linked to no longer looks as it did when a person last checked the words. Four steps decide that, and each has one class.

1. **Scan.** `CodebaseScanner` parses every PHP file in the scanned folders and gives each class two hashes: its public surface, and its whole body as printed by `BodyFingerprinter`. Nothing is loaded.
2. **Link.** `ItemResolver::links()` collects what an entry is linked to: its `about` list, then the classes that name it with `#[\EtruscanSpec]`.
3. **Compare.** `KnowledgeFreshness` compares each link with the witness in the entry's frontmatter. A witness that is no longer linked and resolves to nothing means a class was deleted or renamed and took its attribute along.
4. **Stamp.** `KnowledgeStamper` is the only writer of witnesses. `verify()` records a person's check. `stampMissing()` may fill gaps, but never moves a witness that is really out of date.

Changing how a class is hashed would make every entry in every project look outdated. So an old hash is kept in `ScannedClass::$legacyHashes`, and `ItemResolver::restampable()` treats a witness that matches one as unstamped, not drifted.
