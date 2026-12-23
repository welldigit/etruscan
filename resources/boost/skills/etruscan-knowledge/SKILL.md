---
name: etruscan-knowledge
description: >
  How to read and write this project's Knowledge as Code: the specs, decisions,
  findings, notes, rules and terms kept as markdown under
  `.etruscan/knowledge/` and bound to the classes they are about. Use it when a task touches intent
  rather than mechanics: what a feature must do, why code is shaped the way it
  is, what a business term means, or when you learn something the next session
  should know. Also use it when the map tools return a knowledge entry or a
  trust line and you need to decide how far to rely on it.
---

# Etruscan knowledge — intent, kept next to the code

The code says what the system does. The knowledge folder says what it must
do and why: `.etruscan/knowledge/` by default, `knowledge/` at the app root
in a project that has not moved it, or wherever `knowledge_path` points. Each entry is a markdown file with frontmatter: `id`, `type` (spec,
decision, finding, note, rule, term), `title`, `status`, `provenance` and
`about`, the classes it describes (or config keys, as
`config:billing.refunds.window`). A value that lives in `config/` is
witnessed through its `config:` key, so changing it drifts the entry.

## Reading

- `search-map` lists matching entries under **Knowledge**; `lookup-node`
  takes an entry id and returns it in full. Node and inventory cards list
  the entries about that class.
- Every entry ends with a trust line: `Trust: id · provenance · freshness`.
  - `human` or `human-approved` and `current`: a person stands behind the
    words and the code has not changed since. Rely on it for intent.
  - `drifted`: the code changed after a person last checked the words.
    Read the source before repeating the claim.
  - `broken`: it names a class that no longer exists.
  - `agent-proposed`: an agent wrote it and no person has approved it yet.
    Treat it as a lead, not a fact.
- On anything checkable (validation, authorization, limits), the source is
  the authority. Knowledge tells you what to look for, not what is true.
- A spec lists what implements it and which tests are tagged with its id.

## Writing

- When you learn something the code does not say — a trap, a constraint
  with no visible cause, the real reason behind odd code — call
  `record-finding` with a one-line title, a short body and the classes it
  is about. It is saved as agent-proposed for a person to review.
- Record only what a future reader can act on. Never record secrets,
  credentials or personal data. Do not restate what the code already says.
- Do not edit `witness` or `provenance` lines yourself, and do not run
  `etruscan:approve`, `etruscan:verify` or `etruscan:reject` on your own
  judgement: they are a person's statement. People run them, often from
  `php artisan etruscan:review --walk`.
- When a person asks you to help review knowledge, run
  `php artisan etruscan:review --diff` and walk them through each entry
  beside what changed in its code; run the commands they decide on.
- When you change code an entry is about, say so in your summary, so a
  person can re-read the entry and verify it.

## Specs and tests

- A class or method that implements a spec can say so:
  `#[\EtruscanSpec('refund-cap')]`.
- Tag the tests that prove a spec with its id: Pest `->group('refund-cap')`
  or PHPUnit `#[Group('refund-cap')]`. `etruscan:check` warns about active
  specs with no bound code or no tagged test.
