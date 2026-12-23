---
name: etruscan-knowledge
description: >
  How to read and write this project's technical documentation: pages, specs,
  decisions, findings, notes, rules and terms kept as markdown under
  `.etruscan/knowledge/` and linked to the code they describe. Use it when a
  task touches intent rather than mechanics (what a feature must do, why code
  is shaped the way it is, what a business term means), when a class carries
  `#[\EtruscanSpec]`, when `etruscan:check` reports an outdated page, or when
  you learn something the next person should know.
---

# Etruscan: documentation that knows when it is outdated

Each file in the knowledge folder (`.etruscan/knowledge/` by default, or
wherever `knowledge_path` points) is markdown with a small frontmatter: `id`,
`type`, `title`, `status`, `provenance` and `about`, the code it describes.

| Type | Answers |
| ---- | ------- |
| `page` | How does this part of the system work? |
| `spec` | What must it do? |
| `decision` | Why is it shaped this way? |
| `finding` | What trap did someone hit? |
| `note` | What is worth knowing about one class? |
| `rule` | Which references are forbidden? |
| `term` | What does this business word mean? |

What a single class is for belongs in the comment above that class, not here.

## Reading

- `#[\EtruscanSpec('refund-cap')]` on a class or method names an entry about
  it. Otherwise search the folder for the class name.
- `provenance: agent-proposed` means no person has approved the words: treat
  them as a lead, not a fact. `human` and `human-approved` have a person
  behind them.
- `php artisan etruscan:review` lists the entries whose code changed since a
  person last checked them. Read the source before repeating one of those.
- On anything checkable (validation, authorization, limits), the source is
  the authority.

## Writing

- Start an entry with
  `php artisan etruscan:new finding "Ledger posts refunds twice when retried" --about=Ledger --agent`,
  then write the body of the file it creates. `--agent` marks it as yours
  until a person approves it: always pass it.
- `about` takes a full class name, a short one that is unique, or a config
  key as `config:billing.refunds.window`.
- Record what a future reader can act on and the code does not say. Never
  record secrets, credentials or personal data.
- When you change code an entry is about, read the entry. If your change made
  it wrong, correct the words and say so in your summary.
- Do not edit `witness` or `provenance` lines, and do not run
  `etruscan:verify`, `etruscan:approve` or `etruscan:reject` on your own
  judgement: each is a person's statement.
- When a person asks you to help review, run
  `php artisan etruscan:review --diff`, go through each entry beside what
  changed in its code, and run the commands they decide on.

## Specs and tests

- Link the class or method that implements a spec: `#[\EtruscanSpec('refund-cap')]`.
  The leading backslash matters, unless you import the attribute.
- Tag the tests that prove it: Pest `->group('refund-cap')` or PHPUnit
  `#[Group('refund-cap')]`. `etruscan:check` warns about an active spec with
  no linked code or no tagged test.
