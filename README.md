# Etruscan

Etruscan keeps two things next to your Laravel code, in your repo, readable by people and coding agents alike:

- a **Code Inventory**: every class in the app, classified (what kind of thing it is, which domain and layer it belongs to) and linked to what it references, derived from the source by static analysis and never written by hand;
- **Knowledge as Code**: the team's specs, decisions, findings, rules and terms as reviewed markdown files, each bound to the classes it is about, and checked so that words about code that has since changed are flagged instead of trusted.

Tests and git history add **evidence** to each class (which tests name it, its coverage, how often it changes and with what). Agents reach all of it through a few MCP tools and one small index file, so they read the right files and the team's intent without crawling the codebase, and without the package itself adding much to every prompt.

Made by [Well Digit](https://welldigit.com) — [etruscan.dev](https://etruscan.dev). The whole concept, end to end, is in [docs/CONCEPT.md](docs/CONCEPT.md).

## How it fits together

```
 source code ──scan──▶ Code Inventory ──▶ landmarks ──▶ notes in .etruscan/ ──▶ map.md (budgeted index)
   (app/, src/)        every class: id, kind,            the classes worth      one per landmark,
                       axes, references                  a human sentence       human Description kept
        ▲                     │
        │                     ├── etruscan.php manifest: general rules and kinds (attributes speak for one class)
        │                     ├── .etruscan/knowledge/: specs, decisions, findings, notes, rules, terms (bound by `about`)
        │                     └── evidence: tests that name the class, coverage, git history
        │
   etruscan:check ── fails CI on drift: stale map, broken knowledge, broken rules
```

| Layer | Who writes it | Where it lives | Committed? |
| ----- | ------------- | -------------- | ---------- |
| Inventory | derived from code | `{vault}/.reports/inventory.json` | no, rebuilt by `etruscan:generate` |
| Classification | you, in code or manifest | `#[\Etruscan…]` attributes, `etruscan.php` | yes |
| Notes | derived sections + your `## Description` | `.etruscan/*.md` | yes |
| Knowledge | people (agents may propose) | `.etruscan/knowledge/**/*.md` | yes |
| Evidence | derived from tests and git | `{vault}/.reports/traces.json`, `history.json` | no |
| Orientation index | derived, token-budgeted | `.etruscan/map.md` | yes |

Two kinds of knowledge meet here. **Structure** (what exists, what references what) lives in the source, and any tool can re-derive it; Etruscan derives it once per generation and serves it in a few lines instead of a crawl. **Intent** (which classes matter, what they are for, what must stay true, why the design took this shape) is not in the source at all. It lives in people's heads until someone writes it down; Etruscan gives it a place next to the code, ties it to the classes it describes, and tells you when the code has moved underneath it.

The design goal is the reverse of a bigger prompt: Etruscan should not noticeably raise the tokens an agent spends. The always-loaded index is capped (`orientation_budget`, 1,500 tokens by default), every tool reply is bounded and says what it held back, and knowledge appears only when a question reaches it.

## The Code Inventory and the manifest

Every named class, interface, trait and enum in the scanned roots is an **inventory item**, whether or not anyone marked it: `etruscan:generate` writes them all to `{vault}/.reports/inventory.json` (machine-local, like the reference index) with a typed ID such as `class:App\Models\Invoice`, a **kind**, its axes, its alias if it has one, its source path and the items it references.

The kind is what the class is in Laravel — `model`, `controller`, `form-request`, `resource`, `job`, `event`, `listener`, `policy`, `middleware`, `command`, `provider`, `mailable`, `notification`, `livewire`, `view-component`, `cast`, `scope`, `validation-rule`, `factory`, `seeder`, `action`, `exception`, `collection` (Eloquent collections), `mcp-tool`, `mcp-server`, `mcp-resource`, `mcp-prompt` (laravel/mcp) and `ai-agent` (laravel/ai) — resolved statically from the parent chain, interfaces, traits, namespace and name. The chain is followed through your own base classes and on through vendor ones, whose source files are parsed but never loaded, so `App\Models\User` (which extends `Illuminate\Foundation\Auth\User`) is a `model` and a Horizon service provider is a `provider`. Anything else is `class`, `interface`, `trait` or `enum`.

Notes are still written only for **landmarks**: the classes worth a human sentence. Mark one on the class itself, with `#[\EtruscanNode('alias')]`.

Each kind of statement has one home. **Attributes** say anything about one class: they move with a rename, go with a delete, show up in the same review as the code, and leave no shared list for two branches to conflict on. The **manifest**, an optional `etruscan.php` at the app root, holds the general rules: axes by namespace, and kinds. Its `items` and `landmarks` are for scanned classes you cannot edit, such as generated or vendored code. Attributes are safe when Etruscan is a dev dependency, because PHP never loads an attribute's class unless something reads it by reflection.

```php
<?php

return [
    // FQCN pattern => axes. `*` matches within one namespace segment, `**` across segments.
    'rules' => [
        'App\Domain\Billing\**' => ['domain' => 'billing'],
        'App\Domain\Monitor\**' => ['domain' => 'monitor'],
        '**\Actions\*'           => ['layer' => 'action'],
    ],

    // One class you cannot annotate, overriding the rules.
    'items' => [
        'App\Generated\BillingClient' => ['domain' => 'billing', 'layer' => 'service'],
    ],

    // alias => FQCN: landmarks you cannot annotate. Everywhere else, use #[\EtruscanNode].
    'landmarks' => [
        'billing-client' => 'App\Generated\BillingClient',
    ],

    // Your own base types => kind, checked before the built-in ones. A key with `*`
    // is a class glob instead, for classes that share a folder but no base type.
    'kinds' => [
        'App\Support\Handler' => 'handler',
        '**\Queries\*'        => 'query',
    ],
];
```

For each axis the most specific matching rule wins over a broader one, an `items` entry wins over rules, and an attribute on the class wins over everything — code that speaks about itself has the last word. `etruscan:check` reports landmarks that point at a class the scan did not find (an error: usually a rename), classes marked as a landmark both on the class and in the manifest (an error: remove the manifest entry), and items or rules that match nothing (warnings). Editing the manifest marks the map stale until you regenerate.

With the map tools, `lookup-node` takes an FQCN or a unique short class name and answers with the item's inventory card when it has no note, `trace-node` traces it the same way, and `search-map` lists matching inventory classes beside the notes it finds.

## Landmarks: what a node looks like

Notes are written only for **landmarks**, the classes worth a human sentence: a class carrying `#[\EtruscanNode('alias')]` (or, when you cannot edit it, one named under `landmarks` in the manifest).

Annotate a class:

```php
namespace Core\Domain\Monitor\Actions;

#[\EtruscanNode('monitor-create')]
#[\EtruscanLayer('action')]
#[\EtruscanContext('monitor')]
final readonly class MonitorCreate { /* … */ }
```

**No imports.** The attributes ship as global classes, so a leading `\` is all a class needs to join the map. That backslash is load-bearing: without it PHP resolves `EtruscanNode` inside your own namespace, accepts it in silence, and the class never reaches the map — `etruscan:check` warns when it finds one. If you prefer imports, the namespaced classes are unchanged (`WellDigit\Etruscan\Attributes\EtruscanNode`, `…\Attributes\Vocabulary\EtruscanLayer`), and both spellings scan identically. Pint leaves the global form as written; Rector's `importNames()` puts `use EtruscanNode;` back unless you set `importShortClasses(false)` — which still works, it just is not import-free.

Run the projector:

```bash
php artisan etruscan:generate
```

Each node becomes one note, with an empty `## Description` already waiting. That slot is the generator's only contribution to the section: it writes the heading, never the words. Fill it with the sentence that matters — it is the manual, human-written part of the map, and regeneration will never touch it.

```markdown
---
alias: monitor-create
class: MonitorCreate
fqcn: Core\Domain\Monitor\Actions\MonitorCreate
source: src/Core/Domain/Monitor/Actions/MonitorCreate.php
layer: action
context: monitor
generated_by: etruscan
---

## Description

Creates a monitor for the account after guarding the plan cap.

## References

- [[monitor]]
- [[monitor-create-data]]

## Referenced by

- [[monitor-store-controller]]
```

`## References` lists the nodes this class points at, extracted from real code. `## Referenced by` is the inverse — who points at it — so a dependency can be traced in either direction from the note itself.

## Declared, not inferred

Most attempts to give agents a map infer it. Embedding search retrieves whatever looks similar to the question. Automatically derived dependency graphs can rank likely entry points. Etruscan adds explicit selection and team-owned intent to that structural information.

An Etruscan graph is declared. A person decided this class is a node, gave it a stable name, and said what it is for. That judgment is the signal: information absent from the source, which no tool can re-derive at any price.

Declaration buys determinism.

- **"Who references `monitor-create`?" has an answer.** `## Referenced by` is an inverse index — the exact query grep handles worst, and the first question that matters before changing anything.
- **Retrieval is file reads.** No vector store, no chunking, no similarity thresholds, no reranking, no infrastructure. The graph is markdown in a folder.
- **Traversal is bounded — and the tools enforce it.** A note is ~25 lines: identity, one line of intent, outbound edges, inbound edges. Following five hops costs a few hundred tokens. Hub nodes are where that would otherwise break down, so every tool caps what it inlines and says what it held back: a trace lists every annotated neighbour and budgets its descriptions; source evidence, including unannotated callers, is paginated with totals and continuation instructions. The blind crawl it saves you costs a dozen tool calls and thousands of lines of source — per task, every task. You still read the code; you just stop guessing which of it to read.
- **Scope is queryable.** Axes slice the graph: hand an agent the `billing` context or the `action` layer instead of the whole repo.

## The contract

Regeneration follows fixed ownership rules. They are the human–agent contract, enforced mechanically:

| Section                             | Owner                              | On regeneration                   |
| ----------------------------------- | ---------------------------------- | --------------------------------- |
| Frontmatter (identity, axes)        | derived from code                  | always rewritten                  |
| `## References`, `## Referenced by` | derived from code                  | always rewritten                  |
| `## Description`                    | human — or an agent writing as one | heading seeded empty; the text never touched, carried by alias |
| Everything else in the note         | human — or an agent writing as one | never touched                     |

Generation seeds the empty `## Description` heading in every note — the slot is the standing invitation — but the words under it are only ever yours, keyed to the alias, the one permanent name. (Plain prose is tidy-wrapped to a readable width — the words never change; a description carrying its own formatting — lists, code fences, headings — passes through byte-for-byte.) Rewrite the class, swap the taxonomy, regroup the folders — the derived sections reshape around your sentence, and your sentence stays. Docblocks are code documentation and never flow into the vault: what the map says about a class is exactly what a human chose to say about it.

A note whose class lost its `#[\EtruscanNode]` is deleted only when it contains nothing of yours; otherwise it is kept and reported (`--purge` overrides). Hand-written notes without the generation marker are never touched. Manual text travels with its note when the folder layout changes.

The scanner parses source with nikic/php-parser; it does not execute the scanned class bodies. Axis recognition currently uses Composer autoloading to identify axis subclasses. The scanner continues past unparseable files to collect diagnostics, but generation fails before writing if any file could not be parsed. An explicitly configured root that is missing is reported and makes the scan incomplete; left unset, the scan covers whichever of `app/` and `src/` exist.

## Identity and axes

`#[\EtruscanNode('alias')]` marks a class as a node — that part is fixed. The **alias is the permanent name** of a node: it keys the file, the wikilinks, and the human notes. Every other dimension is an **axis**, a lens you can reshape at any time. Swap the whole taxonomy and regenerate: the graph reorganizes around the same stable nodes without losing a note, a link, or a human's words.

Four axes ship as a default taxonomy:

| Attribute         | Frontmatter key | Question it answers                                                                 | Example values                                           |
| ----------------- | --------------- | ----------------------------------------------------------------------------------- | -------------------------------------------------------- |
| `EtruscanLayer`   | `layer`         | What *kind* of class is this, architecturally?                                      | `action`, `model`, `query`, `data`, `observer`, `policy` |
| `EtruscanDomain`  | `domain`        | Which *business area* owns it?                                                      | `booking`, `invoice`, `monitor`                          |
| `EtruscanContext` | `context`       | Which *bounded context* does it operate in? Repeatable when a class serves several. | `monitor`, `team`, `billing`                             |
| `EtruscanSlice`   | `slice`         | Which *vertical feature* does it help deliver, across layers and domains?           | `SystemSetup`, `Checkout`, `Onboarding`                  |

They are defaults, not a closed set. Any subclass of `EtruscanAxis` is an axis — no registration needed:

```php
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::IS_REPEATABLE)]
final readonly class EtruscanCriticality extends \WellDigit\Etruscan\Attributes\EtruscanAxis {}
```

`#[\EtruscanCriticality('high')]` now renders as `criticality: high` — the key is the class short name, lowercased, minus the leading `Etruscan`. Custom keys must not shadow the identity keys (`alias`, `class`, `fqcn`, `extends`, `source`); Etruscan fails loud if they do. Declared in the global namespace as above, with its folder added to your `composer.json` classmap — exactly how the bundled ones ship — a custom axis needs no import either. Declare it inside a namespace instead and annotate with that name, like any other class of yours.

## Knowledge as Code

Notes say what a class is. Everything else a team knows — what the system must do, why it was built this way, what bit someone last month, what a word means in this business — lives in **knowledge entries**: markdown files under `.etruscan/knowledge/` (`knowledge_path`, `ETRUSCAN_KNOWLEDGE`), committed and reviewed like code, and bound to the inventory items they are about. They sit beside the generated notes but are yours: generation never rewrites or removes them.

Through 1.7 the folder was `knowledge/` at the app root. A project that has entries there and sets no `knowledge_path` goes on using it, and `etruscan:check` prints the command that moves them (`mkdir -p .etruscan/knowledge && git mv knowledge/* .etruscan/knowledge/`). To keep knowledge in plain sight at the root for good, set `ETRUSCAN_KNOWLEDGE=knowledge`.

```markdown
---
id: refund-cap
type: spec            # spec, decision, finding, note, rule or term
title: A refund never exceeds the original charge
status: active
provenance: human     # human, agent-proposed or human-approved
about:
  - refund-order                    # an alias, class:FQCN, an FQCN or a unique short name
  - App\Domain\Billing\Ledger
  - config:billing.refunds.window   # a key in config/billing.php
witness:              # written by Etruscan; do not edit
  "App\Domain\Billing\Ledger": 4be1c09a7d21
  "refund-order": 9f3e2a10c4b8
---

Refunds are capped at the captured amount, never the authorised one.

## Acceptance
- a refund above the captured amount is refused
```

`php artisan etruscan:new spec "A refund never exceeds the original charge" --about=refund-order` scaffolds one (`--agent` marks it agent-proposed; a rule takes its constraint as `--from="kind: controller" --forbid="kind: model"`, or gets commented examples; a spec starts with `strict: true`, because what it describes lives in method bodies). Only two lines are ever written by Etruscan: the `witness` block and, on approval, `provenance`.

**Freshness.** The witness records each item's hash when a person last checked the words: the hash of its public surface (class header, public method signatures, public constants and enum cases with their values, and public properties), or of its whole body with `strict: true`. So a spec about `RUNS_PER_PROMPT = 3` drifts when it becomes 4, while a private change, or a changed method body, leaves it alone: use `strict: true` when the words describe what a body does. The trust line of an entry without it says so. The body is hashed as parsed, not as typed: whitespace, comments and renamed local variables do not drift a strict entry, while a changed value, operator, call or parameter name does. A `config:file.key` reference witnesses the expression `config/file.php` declares for that key, read from the file rather than loaded, so `env('REFUND_WINDOW', 14)` drifts when its default changes and never because of the environment; `config:file` witnesses the whole file. `etruscan:generate` stamps missing witnesses and never moves an existing one, except to restamp a witness taken under another hashing of the same code: after switching an entry to or from `strict`, one stamped by 1.5, whose surface left out constants, cases and properties, or a strict one stamped by 1.6, which hashed the raw source. When the code changes, the entry reads as **drifted** until a person re-reads it and runs `php artisan etruscan:verify refund-cap`; that witness change shows in the diff, so the statement is reviewed like any other. An entry naming a class that no longer exists is **broken**. `etruscan:check` reports broken references and malformed entries as errors, drifted and unstamped entries as warnings.

**Provenance.** An agent may draft knowledge, but only a person makes it trusted: an `agent-proposed` entry is served with a warning until `php artisan etruscan:approve <id>` promotes it to `human-approved`.

**Reviewing.** Knowledge is only as good as the people who read it, so the review is one command. `php artisan etruscan:review` lists every entry that waits for a person, broken first, then drifted, then unapproved, each with what to run next. For a drifted entry it asks git what changed: the commit that wrote the witness is when a person last checked the words, so the review shows the commits and line counts of the class since then (`--diff` prints the diff). `--walk` steps through the queue and acts on each answer (approve, approve and verify, verify, reject, show the diff, skip). The bulk commands take several ids or a flag: `etruscan:approve --all` (with `--verify` to re-stamp the witnesses too), `etruscan:verify --drifted`, and `etruscan:reject <id>…`, which deletes agent drafts (a person's entry only with `--force`). Every one of these lands in `.etruscan/knowledge/` as a diff you commit.

In CI, `--changed=<ref>` narrows the queue to entries whose file or code a pull request touched, `--format=github` turns it into annotations on the pull request, `--format=markdown` into a job summary, `--format=json` into data, and `--fail-on=drifted,broken` (or `unapproved`, or `any`) into a gate. `etruscan:check` prints how many entries wait and points at the review.

```yaml
- run: php artisan etruscan:check --fresh --strict
- run: php artisan etruscan:review --changed=origin/${{ github.base_ref }} --format=github
- run: php artisan etruscan:review --changed=origin/${{ github.base_ref }} --format=markdown >> "$GITHUB_STEP_SUMMARY"
```

**Through the map tools.** `lookup-node` takes a knowledge id and serves the entry with its freshness; node and inventory cards list the knowledge about the class (`id · type · title · provenance · freshness`), and `search-map` matches entry ids, titles and bodies. Every served entry ends with a trust line, for example `Trust: refund-cap · human · drifted — the code it describes changed since a person last checked it: verify in source.` Knowledge adds nothing to `map.md` and nothing to a reply that does not ask for it.

**Specs, code and tests.** A spec is bound to code through its `about` list or a `#[\EtruscanSpec('refund-cap')]` on the class or method that implements it (repeatable, several ids allowed). Its tests are the ones already tagged with its id: Pest `->group('refund-cap')`, PHPUnit `#[Group('refund-cap')]` or `@group refund-cap`, found in `tests_path`. `lookup-node` on a spec lists what implements it and where it is tested, and `etruscan:check` warns about an active spec with no bound code or no tagged test, and about a `#[\EtruscanSpec]` id that names no spec. The tag says a test exists, not that it passes; your test run says that.

**Findings from agents.** The `record-finding` tool lets an agent save what it learned the hard way (a trap, a constraint the code does not explain) as `.etruscan/knowledge/findings/<id>.md`, bound to the classes it is about and marked `agent-proposed`. It arrives in your diff like any other file; `etruscan:approve` accepts it. The `etruscan-knowledge` skill tells agents when to read knowledge, how far to trust it and when to record a finding. `etruscan:usage` lists knowledge no agent looked up in the window, as candidates to prune, merge or retitle.

**Rules.** A `type: rule` entry is an architecture constraint `etruscan:check` enforces against the references the scan found:

```markdown
---
id: domain-stays-out-of-http
type: rule
title: Domain code never reaches into the HTTP layer
from: { class: App\Domain\** }
forbid: { kind: [controller, form-request, middleware, resource] }
unless: { domain: admin }   # optional: exempt these sources
severity: error             # or warning
---

Domain classes must run the same from a queue, a command or a test, so they
never depend on a request or a controller.
```

A rule matches any reference: a type hint, a `new`, a static call. So forbid what should never be named at all. "Controllers never reference models" would fire on every route-model-bound parameter, because the scan cannot tell a read from a write. If your project already enforces layers with Pest `arch()` tests, keep those and write rules only for what they don't cover.

A selector is a map of `class` (FQCN globs, as in the manifest), `kind` or any axis; every key must match, and a list matches any of its values. A violation names both classes and the rule. A selector may span several lines, as YAML formatters write long flow maps; a value left with stray brackets or commas is reported as malformed, and a selector that matches no scanned class is reported as checking nothing, so a rule never passes silently by matching nothing. An `agent-proposed` rule only warns until `etruscan:approve` makes it enforceable. To switch a rule on in a codebase that already breaks it, run `php artisan etruscan:check --baseline` once: today's violations go to `{vault}/rules-baseline.json` (commit it), only new ones fail, and check asks you to re-run `--baseline` when fixed ones can leave the file. `lookup-node` lists the rules a class must follow, so an agent sees the constraint before it changes the code.

## Evidence: tests and history

Two more facts about each inventory item come from places the code already keeps, and both are written by `etruscan:generate` into machine-local reports:

- **Tests.** `{vault}/.reports/traces.json` lists, per class, the `*Test.php` files under `tests_path` that touch it, and tells them apart. A **dedicated** test mirrors the class by name (`SuggestionAcceptControllerTest.php` for `SuggestionAcceptController`) or declares it with `covers()` or `#[CoversClass]`. A **routed** test requests the class's route: `route('monitors.index')`, `->get('/monitors')`, `$this->json('POST', "/monitors/{$id}")` or Pest's `get('/monitors')` are matched against the app's router, so a page test named after the page still counts for its controller (`link_routes`, on by default). Any other test file that names the class only **mentions** it: a `User` model that every test creates is mentioned by a hundred files and may be tested by none. Helpers such as `tests/Pest.php` never count. All of this is a static read; no test runs.
- **Coverage.** Point `coverage_report` (`ETRUSCAN_COVERAGE`) at a Clover file (`pest --coverage-clover build/clover.xml`) and each class carries its line coverage. Point `test_coverage_report` (`ETRUSCAN_TEST_COVERAGE`) at a PHP coverage report (`pest --coverage-php build/coverage.php`), which records the tests that ran each line, and each class is tied to the test files that **executed** it, whatever they are called: the strongest link there is, and the one name matching cannot give.
- **History.** `{vault}/.reports/history.json` comes from one `git log` over the last `history_commits` commits. It is off by default. Set `history_commits` (`ETRUSCAN_HISTORY_COMMITS`) to 500 or so: how often each class was edited after it was created (the commit that adds a file is not an edit of it, so a young repository no longer makes every class look busy), when it last changed, how many people changed it, and which classes are usually edited together. Author identities are counted, never stored. Commits that touch more than 30 classes are left out of the "changes with" pairs, so a sweeping rename does not tie everything to everything. When the history is too thin to rank by (one author, fewer than 100 commits, or most changed classes created in the window) the card and `etruscan:hotspots` say so beside the numbers, because co-change still holds where counts do not.

`lookup-node` adds these as two short lines on the class's card, each only when its report exists:

```
Evidence:
tests: tests/Unit/RefundOrderTest.php, tests/Feature/RefundPageTest.php (by route) · also named by 2 other test file(s) · executed by 4 test file(s) (…) · line coverage 82.5%
history: 14 edit(s) in the last 500 commit(s), last on 2026-11-02, by 3 author(s) · usually changes with: class:App\Billing\Ledger (6)
```

`php artisan etruscan:hotspots` puts them together: the most-edited classes beside their test count (dedicated, routed or executing), coverage and the knowledge bound to them. A class that changes often and has no tests or no knowledge is where the next spec, decision or test pays off most.

## If you are an agent

This repository ships its own vault: [`.etruscan/`](.etruscan) is Etruscan's map of Etruscan. In any project that uses the package:

1. **Let the map tell you which source to read.** Search, look up the class or alias, follow the edges, then open the file at `source:` for the implementation. The map narrows a codebase to the files that matter; it does not stand in for reading them.
2. **Use `Referenced by` for impact analysis.** Before changing a class, start with its inbound references, then use `trace-node` for source evidence from unannotated callers too. Static references do not establish everything a change affects.
3. **Read the knowledge and its trust line.** A card lists the specs, decisions and findings about the class and the rules it must follow. Rely on an entry for intent when its trust line says a person stands behind it and it is `current`; when it is `drifted`, `broken` or `agent-proposed`, verify in source first. On anything checkable, the source is the authority.
4. **Treat human text as protected.** A note's `## Description`, everything below its derived sections, and every knowledge entry were written by people. Correcting words your own change has just invalidated is welcome and deserves a mention; mechanical rewriting is not. Never edit `witness` or `provenance` lines.
5. **Never edit derived sections by hand.** Change the code, the attributes or the manifest, then run `php artisan etruscan:generate`.
6. **Leave what you learned.** When you find something the code does not say (a trap, a constraint, the real reason behind odd code), call `record-finding`. It is saved as agent-proposed for a person to approve.
7. **Keep the map complete.** When you add a class that matters, make it a landmark (`#[\EtruscanNode]`), regenerate, and fill the empty `## Description` as a human would.

With [Laravel Boost](https://github.com/laravel/boost) or the Claude Code plugin, the `etruscan-navigate` skill encodes 1, 2, 4 and 5, `etruscan-knowledge` encodes 3 and 6, and `etruscan-annotate` encodes 7. When the map tools are connected, prefer them over raw file reads: one call each, measured so the team can improve the map (see below).

## Installation

```bash
composer require welldigit/etruscan
php artisan vendor:publish --tag=etruscan-config
```

### Install the agent skills into Laravel Boost

Etruscan's skills (`etruscan-annotate`, `etruscan-navigate`, `etruscan-knowledge`) and its guideline live in the package and are discovered by [Laravel Boost](https://github.com/laravel/boost) automatically — pull them into your agent config with one command:

```bash
php artisan boost:install     # first-time Boost setup — sets up Boost and picks up Etruscan
php artisan boost:update      # already using Boost? just refresh to pick up Etruscan
```

Confirm they landed with `php artisan boost:list-skills` — you should see `etruscan-annotate`, `etruscan-navigate` and `etruscan-knowledge` sourced from `welldigit/etruscan`.

**Upgrading.** `boost:update` refreshes package skills only where Boost installed them. If your project keeps skills in `.ai/skills/` (or `.claude/skills/`) as files or symlinks of its own, Boost treats the Etruscan ones as your overrides and leaves them on the old version. After a version bump, delete the three `etruscan-*` skill folders there and run `php artisan boost:update` again, or copy them from `vendor/welldigit/etruscan/resources/boost/skills/`.

No Boost, or want the skills without the Composer package at all? Pull them straight from GitHub:

```bash
php artisan boost:add-skill welldigit/etruscan --all
```

### Install the plugin into Claude Code

Claude Code loads the same skills, plus the MCP server, as a plugin:

```bash
/plugin marketplace add welldigit/etruscan
/plugin install etruscan@welldigit
```

That registers `etruscan-navigate`, `etruscan-annotate` and `etruscan-knowledge`, and connects the map
tools by running `php artisan etruscan:mcp` in your project — no `.mcp.json` to
write. Pair it with `etruscan:export` and an `@.etruscan/map.md` line in
CLAUDE.md, and an agent opens every session already knowing the shape of the
codebase.

The skills are identical to the Boost ones; a test in this repo fails if the two
copies ever drift.

## Getting started

Three steps take you from an un-annotated app to a live map.

**1. Align `scanned_folders` with your codebase — the one setting you must get right.** The scanner only ever looks inside the folders listed in `config/etruscan.php`. Left unset, it scans whichever of `app/` and `src/` exist. If your meaningful classes live elsewhere — `src/Core/…`, `app/Domain`, `packages/*/src` — set it there, or the scan finds nothing and the vault comes out empty.

```php
// config/etruscan.php
'scanned_folders' => ['app', 'src'],   // ← set to match YOUR layout (unset: app/ and src/ where they exist)
'vault_path'      => '.etruscan',      // where the notes are written (hidden by default)
```

Both are env-driven, so you can set them in `.env` without publishing the config — `ETRUSCAN_SCANNED_FOLDERS` (comma-separated) overrides the scanned folders, and `ETRUSCAN_VAULT` overrides the vault path:

```dotenv
ETRUSCAN_SCANNED_FOLDERS=app,src,packages/acme/src
ETRUSCAN_VAULT=.etruscan
```

Relative paths resolve against the application root; absolute paths are used as-is.

**2. Let an agent annotate the codebase for you.** Adding `#[\EtruscanNode]` to hundreds of classes by hand is the tedious part — so hand it to a Boost-aware agent, which ships with the `etruscan-annotate` skill for exactly this. Paste a prompt like:

> Use the **etruscan-annotate** skill to bootstrap an Etruscan map for this
> project. Read the codebase, then propose the axis taxonomy (layer / domain /
> context / …) and which classes deserve to be nodes — show me the plan as a
> table before touching any files. Once I approve, apply the `#[\EtruscanNode]`
> and axis attributes, generate the vault, then fill each note's empty
> `## Description` with a first pass where the intent is clear from the code,
> and flag the classes whose *why* only I can explain.

The agent proposes the schema, you review and tune it, then it writes the attributes across the codebase and seeds the notes. Note the last clause of the prompt: the descriptions are yours — the agent only ever writes them the way you would, into the notes, where regeneration never touches them. It seeds what the code reveals and flags what it cannot know; the classes it flags are where your one sentence of intent is worth the most. (Already annotated by hand? Skip straight to step 3.)

**3. Generate the vault.**

```bash
php artisan etruscan:generate          # add --dry-run to preview first
```

Browse `.etruscan/` in any editor, or render the graph with `php artisan etruscan:graph`. From here, the `etruscan-navigate` skill teaches an agent to read the map first and then open only the files it points at.

**4. Connect the map to your agent (MCP).**
Using [Laravel Boost](https://github.com/laravel/boost)? **Nothing to do** — Etruscan exposes its map tools inside the `laravel-boost` MCP server your agent already connects to; verify with `php artisan boost:mcp` being present in `.mcp.json`. Not using Boost? Add Etruscan's own server to your agent's MCP config:

```json
{ "mcpServers": { "etruscan": { "command": "php", "args": ["artisan", "etruscan:mcp"] } } }
```

Without either, agents still work — they read the vault files directly — but consultations are not measured.

**5. Start the knowledge.** Write the first spec or decision where it hurts most (`php artisan etruscan:hotspots` shows where the code moves fastest), bind it to the classes it is about, and regenerate to stamp its witnesses:

```bash
php artisan etruscan:new spec "A refund never exceeds the original charge" --about=refund-order
php artisan etruscan:generate
php artisan etruscan:check
```

Add `php artisan etruscan:check --fresh --strict` to CI so drifted knowledge, broken references and broken rules show up in review.

## Commands

```bash
php artisan etruscan:generate                     # scan, write notes, inventory, evidence; stamp knowledge witnesses
php artisan etruscan:generate --dry-run           # report without writing
php artisan etruscan:generate --group-by=domain        # per-run layout override
php artisan etruscan:generate --group-by=layer,domain  # nested folders, one level per axis
php artisan etruscan:generate --group-by=none          # force flat layout
php artisan etruscan:generate --purge             # also delete orphans holding human words

php artisan etruscan:check                        # drift, knowledge, specs and rules; non-zero on errors
php artisan etruscan:check --fresh --strict       # the CI gate
php artisan etruscan:check --baseline             # accept today's rule violations; only new ones fail

php artisan etruscan:new spec "Title" --about=alias  # scaffold a knowledge entry (spec, decision, finding, note, rule, term)
php artisan etruscan:review                       # the knowledge waiting for a person, and what changed since it was checked
php artisan etruscan:review --walk                # step through it: approve, verify, reject
php artisan etruscan:review --changed=origin/main --format=github  # in a pull request
php artisan etruscan:verify refund-cap plan-limits  # re-stamp after checking the words still hold (--drifted for all)
php artisan etruscan:approve refund-cap           # promote agent-proposed entries (--all; --verify also re-stamps)
php artisan etruscan:reject draft-id              # delete agent drafts nobody stands behind

php artisan etruscan:export                       # write the budgeted index for CLAUDE.md
php artisan etruscan:export --stdout              # print it instead of writing
php artisan etruscan:graph                        # self-contained HTML graph of the notes
php artisan etruscan:hotspots                     # most-edited classes with tests, coverage and knowledge
php artisan etruscan:eval                         # A/B real agent tasks with and without the map (etruscan-eval.php)
php artisan etruscan:usage                        # how agents used the map, misses, unread knowledge
php artisan etruscan:mcp                          # the MCP server (stdio)
```

## Configuration

| Key                | Env                                          | Default          | Meaning                                                                                                     |
| ------------------ | -------------------------------------------- | ---------------- | ----------------------------------------------------------------------------------------------------------- |
| `scanned_folders`  | `ETRUSCAN_SCANNED_FOLDERS` (comma-separated) | `null` (whichever of `app`, `src` exist) | Folders scanned, resolved against the app root unless already absolute; an explicit list is strict — a missing entry is reported and marks the scan incomplete |
| `vault_path`       | `ETRUSCAN_VAULT`                             | `'.etruscan'`    | Output vault directory (hidden by default), resolved against the app root unless already absolute           |
| `manifest_path`    | `ETRUSCAN_MANIFEST`                          | `'etruscan.php'` | The optional inventory manifest (rules, items, landmarks, kinds), resolved against the app root             |
| `knowledge_path`   | `ETRUSCAN_KNOWLEDGE`                         | `null` (`.etruscan/knowledge`) | Folder of knowledge entries (specs, decisions, findings, notes, rules, terms), resolved against the app root; unset, a `knowledge` folder at the root that already holds entries stays in use |
| `tests_path`       | `ETRUSCAN_TESTS`                             | `'tests'`        | Where tests tagged with a spec id (`->group('id')`, `#[Group('id')]`, `@group id`) are looked up |
| `coverage_report`  | `ETRUSCAN_COVERAGE`                          | `null`           | A Clover coverage report; when set, test traces carry line coverage per class |
| `test_coverage_report` | `ETRUSCAN_TEST_COVERAGE`                 | `null`           | A PHP coverage report (`--coverage-php`); when set, each class is tied to the test files that executed it |
| `link_routes`      | `ETRUSCAN_LINK_ROUTES`                       | `true`           | Count a test that requests a route (`route('name')`, `->get('/path')`) as a test of the route's controller |
| `serve_tools`      | `ETRUSCAN_TOOLS`                             | `true`           | Serve the map tools (standalone server and Boost); the bare arm of `etruscan:eval` turns them off |
| `history_commits`  | `ETRUSCAN_HISTORY_COMMITS`                   | `0`              | Recent commits read for history evidence; off by default, try `500` |
| `orientation_budget` | `ETRUSCAN_ORIENTATION_BUDGET`              | `1500`           | Token cap for `map.md`; over it, descriptions are clipped, then each group keeps its most important landmarks, one kind at a time. `0` turns the cap off |
| `group_by`         | `ETRUSCAN_GROUP_BY`                          | `null` (flat)    | Axis key(s) for subfolder grouping; comma-separated list or array nests folders in order                    |
| `generated_marker` | —                                            | `generated_by`   | Frontmatter key marking generated notes                                                                     |
| `generated_value`  | —                                            | `etruscan`       | Value stamped under the marker key                                                                          |
| `vocabulary`       | —                                            | `[]`             | Optional allowed values per axis; `etruscan:check` flags off-vocabulary values (see below)                  |
| `usage_tracking`   | `ETRUSCAN_USAGE_TRACKING`                    | `true`           | Record MCP map consultations to `{vault}/.reports/usage.jsonl` for `etruscan:usage`; `.reports/` is git-ignored by default, so the log stays on this machine unless you deliberately commit it |

Folder layout is a projection, not structure: `group_by` writes notes into `{vault}/{axisValue}/{alias}.md`, several keys nest folders in order, and a note missing an axis simply skips that level. Wikilinks are path-independent, so links keep working in any layout.

## Checking the map

Aliases are hand-derived and must be globally unique; axis values are free-form strings. Both invite mistakes — two classes colliding on one alias, or a `serivce` typo quietly fragmenting your taxonomy. `etruscan:check` audits for exactly these:

```bash
php artisan etruscan:check            # report problems, exit non-zero on errors
php artisan etruscan:check --strict   # treat warnings as failures too
php artisan etruscan:check --fresh --strict  # verify committed structure in CI without writing
```

It reports:

- **Generated structure** — when a vault exists, compare identity, axes, and both reference directions against a fresh scan. `--fresh` also requires notes when no vault exists. This comparison does not need the local index, so it works on a fresh checkout. Human descriptions are excluded.
- **Scan diagnostics** — unparseable PHP is an error; missing configured roots are warnings, failing under `--strict`.
- **Exported index** — if `map.md` exists, compare its content with a newly rendered export; timestamps cannot hide stale content.
- **Duplicate aliases** — two classes claiming one alias (an error; generation would also fail loud on it).
- **Unresolved attributes** — an Etruscan-named attribute that resolves to no class, which is what a missing `\` or import looks like: PHP accepts it and the class is quietly off the map (a warning, failing under `--strict`).
- **Unknown vocabulary** — for any axis listed in the `vocabulary` config, values outside the allowed set (an error, with the closest match suggested). Axes left free-form instead get a fuzzy warning when two values look like a typo of each other (`service` vs `serivce`).
- **Broken links** — `[[wikilinks]]` in your manual notes pointing at aliases that no longer exist (an error).
- **Manifest** — landmarks pointing at classes the scan did not find (an error), classes marked as a landmark on the class and in the manifest too (an error), and items and rules that match nothing (warnings).
- **Knowledge** — malformed entries and references to classes that no longer exist (errors); entries whose code changed since a person checked them, and unstamped ones (warnings).
- **Specs** — active specs with no bound code or no tagged test, and `#[\EtruscanSpec]` ids that name no spec (warnings).
- **Rules** — every reference a `type: rule` entry forbids (an error, or a warning by the rule's `severity`), minus the violations in `rules-baseline.json`.

A node with no inbound or outbound links is not flagged: plenty of legitimate leaf classes — show-controllers that only render a view, middleware, framework response classes, console commands — have neither, and there is no way to tell those apart from a genuinely missed annotation short of hand-wiring fake dependencies. Empty `## References` and `## Referenced by` are allowed.

Lock an axis down in config once its taxonomy stabilises:

```php
// config/etruscan.php
'vocabulary' => [
    'layer'  => ['action', 'model', 'service', 'query', 'data', 'observer', 'policy'],
    'domain' => ['booking', 'invoice', 'monitor'],
],
```

Errors fail the command (exit 1) so CI can gate on it; warnings only fail under `--strict`.

## The map in an agent's context

The map tools answer questions on demand. The index answers the question every
session starts with — *what is in this codebase?* — before anything is asked.

```bash
php artisan etruscan:export        # write {vault}/map.md
php artisan etruscan:export --stdout    # print it instead
php artisan etruscan:export --output=docs/map.md
```

`etruscan:export` writes one markdown file: an inventory summary (kinds and
domains), then every landmark as a single line — alias, source path, and
its description clipped to 140 characters — grouped by your `group_by` axis. It is
capped by `orientation_budget` (1,500 tokens by default): over it, descriptions are
shortened, then left out; then each group keeps full lines only for its most
important landmarks and names the next ones by alias on one line, and the file
says what was cut. The map tools serve the rest on demand.

Importance is how many classes reference a landmark, plus half of how many it
references, plus extra for a human description and more for each knowledge entry
about it. A group then takes turns between kinds: its best model, its best
service, its best action and so on before any kind's second-best. Ranked by
references alone, a large domain names its enums, exceptions and queries
(everything points at them) and hides the services where the work happens; on a
571-landmark map the turns put each domain's core service on the first lines. A
shortened index also uses a three-line header, so the budget goes to landmarks.

Once `{vault}/map.md` exists, every `etruscan:generate` refreshes it, so the
committed index moves with the notes. An export written elsewhere with `--output`
is not tracked; re-run the export yourself, and `etruscan:check` flags drift only
for the default path.

Then import it, once:

```markdown
<!-- CLAUDE.md -->
@.etruscan/map.md
```

An `@`-import is expanded at session start, so the index sits in the prompt
prefix: read at cache rates, present before the first question, and costing no
tool call at all. That is the shape the index has and a tool result does not —
it is the same for every task and changes only when the code does.

The tools remain the right way to go deeper: the index carries one clipped line
per node, and `lookup-node` carries the whole note. Use the index to decide
where to look; use the tools to look.

Two things worth knowing. The file is written to the vault root, **not** into
`.reports/` — it is the one artifact Etruscan produces that you should commit,
because it should travel with the repo. And it is deterministic: re-exporting an
unchanged map rewrites identical bytes, so it never dirties a diff. It carries no
counts either: adding a class that is not a landmark leaves it alone, unless the
class brings a new kind or domain. `etruscan:check`
warns when it has fallen behind the notes, since a stale index that is loaded
into every session is worse than none.

## MCP server

Etruscan ships its own MCP server, so agents query the map through structured tools instead of globbing markdown — one call narrows a codebase to the files worth opening:

| Tool           | What it answers                                                                    |
| -------------- | ---------------------------------------------------------------------------------- |
| `map-overview` | "What is this codebase made of?" — every node grouped by a taxonomy axis           |
| `search-map`   | "Where is X handled?" — takes a name, keywords or a whole sentence such as a task title, and ranks landmarks, unannotated classes and knowledge entries by how many of its words, and how rare ones, they match |
| `lookup-node`  | "Tell me about this class" — the full note (or the inventory card of a class with no note), the knowledge about it, the rules it must follow and its evidence; or one knowledge entry by id with its trust line |
| `trace-node`   | One reference hop from any class, landmark or not, plus paginated source evidence, including unannotated callers |
| `record-finding` | The one write: save what an agent learned as an agent-proposed finding in `.etruscan/knowledge/findings/` |

**With Laravel Boost, connection is automatic**: Etruscan registers its tools in Boost's `boost.mcp.tools.include`, so they are served by the `laravel-boost` MCP server your agent already connects to — no `.mcp.json` change. Without Boost, add Etruscan's own server to your agent's MCP config (for Claude Code, `.mcp.json` in the project root):

```json
{
  "mcpServers": {
    "etruscan": { "command": "php", "args": ["artisan", "etruscan:mcp"] }
  }
}
```

or `claude mcp add etruscan -- php artisan etruscan:mcp`. Either way the tools read the vault on disk, so regenerate after changing annotated classes and they answer from the fresh map.

**Security posture:** the server speaks stdio only — it is not an HTTP route, opens no port, and runs solely when someone with shell access starts it. The four read tools read the vault, the knowledge folder and the local reports, and hash PHP in configured roots to check freshness (aliases are looked up, never used as file paths). The only writes are the local usage log and `record-finding`, which creates one new markdown file under `.etruscan/knowledge/findings/` and never overwrites one; and the server is not registered at all when `APP_ENV=production`.

## Source evidence and freshness

Annotate the classes that deserve durable explanations. All named classes in the
configured PHP roots participate in reference discovery, whether annotated or not.
Generation also writes `.etruscan/.reports/reference-index.json`, a local,
git-ignored, rebuildable index. It does not create notes for unannotated classes.
On a new checkout, regenerate once to enable source evidence.

References are attributed to the class containing the usage, including when a
file contains several classes. Unused imports, function names, and global constant
names are excluded. Evidence identifies types, inheritance, interfaces, traits,
attributes, instantiation, static calls/properties, class constants, and
`instanceof`, with the source file and one-based line. These are static class
references, not a method call graph. Anonymous classes, non-class entry points,
dynamic class expressions, container bindings, and event wiring are not resolved.
Third-party code outside scanned roots is not indexed as a caller.

`trace-node` keeps the annotated neighbour lists and adds source evidence:

```json
{"alias": "monitor-create", "direction": "in", "evidence_limit": 20, "evidence_offset": 0}
```

`alias` also takes an FQCN or a short class name. For a class with no note the
neighbours come from the inventory; a short name several classes share returns
their full names to choose from.

The default page is 20 occurrences (maximum 50). Totals and the next offset are
explicit; one caller can have several usage occurrences. Set `evidence_limit` to
0 for note links alone. Read further pages before drawing conclusions about the
indexed callers. An empty result never proves that a change has no impact.

Map responses include a freshness status:

- **current** — scanned PHP contents, scan roots, generation marker settings, and
  the vault's generated metadata and reference lists match the local snapshot.
- **stale** — those inputs changed. Source evidence is withheld until regeneration;
  existing note results remain available and are marked stale.
- **incomplete** — generation reported an explicitly configured scan root as missing.
  Resolve the diagnostics and regenerate before relying on source evidence.
- **unknown** — the local index is absent, invalid, or from an unsupported version.
  The index is machine-local and git-ignored, so a fresh clone starts here; running
  `php artisan etruscan:generate` is safe — it rebuilds the index and leaves the
  committed notes unchanged when the map is current.

Generated notes kept for their human words after their class lost its annotation
are reported beside the status (with a count), not folded into it: they say nothing
about whether the scanned evidence is complete, so evidence is still served.

Freshness checks hash file contents, including additions and deletions, rather
than relying on modification times. They read the configured PHP tree on each
consultation but do not parse it; a trace reuses the check within that request.
The status does not verify human prose, runtime configuration, or custom axis
implementations outside the scanned roots. Keep such project axes inside the
roots and regenerate after dependency upgrades. Review human descriptions when
implementation changes; regeneration never rewrites their meaning.

`etruscan:check --fresh --strict` independently compares current source-derived
structure to committed notes without generating files or requiring the local
index. It also checks exported content. This is the CI check for map drift;
run it before regeneration when you want stale committed notes to fail CI.

## Graph view

Render the whole node graph as a single self-contained HTML page — force-directed layout, node colors by any axis, search, and a per-node panel with description, metadata, and inbound/outbound references:

```bash
php artisan etruscan:graph                                   # {vault}/.reports/graph.html
php artisan etruscan:graph --output=public/codebase.html     # custom location
```

The page embeds the graph data and has no external dependencies. Open it in any browser, online or offline, and share it with anyone — reading the map requires no repo access and no tooling. Node descriptions on the page are read from the vault notes — their only home — so generate the vault before rendering the graph.

## Measuring usefulness

Because agents reach the map through the MCP tools, usage is measured **server-side, as ground truth** — no honor system, no agent cooperation required. Every consultation is appended to `{vault}/.reports/usage.jsonl` — and `.reports/` ships its own `.gitignore`, so the log never leaves your machine unless you deliberately commit it. Then:

```bash
php artisan etruscan:usage             # the report
php artisan etruscan:usage --days=7    # recent window
php artisan etruscan:usage --json      # machine-readable, for CI or dashboards
php artisan etruscan:usage --html      # self-contained dashboard → {vault}/.reports/usage.html (--output overrides)
```

The `--html` dashboard is a single offline page like the graph view: stat cards, consultations per day with misses in red (watch them fall as you annotate), most-consulted nodes, and the annotation-candidate list — shareable with anyone, no tooling required.

The report shows what the log proves: consultations per tool, the most-consulted nodes (the ones whose descriptions earn the most polish), and — the most valuable signal — **misses**: the exact aliases and queries agents asked for that the map could not answer. Investigate misses before adding annotations: terminology, the substring matcher, stale data, and absent functionality can all cause them. Consultations and misses measure retrieval activity; proving productivity gains requires comparing completed tasks for correctness, time and total tokens, which is what `etruscan:eval` does (next section).

The report also totals the context the map actually served: characters per consultation, summed and shown as an estimated token count. The ratio is `etruscan.chars_per_token`, defaulting to 4 — a rule of thumb for English prose, and map payloads are denser than prose, so calibrate it against your own model and payloads with the recipe in the config file.

Beside it the report prints the other half of the trade, which the log cannot see: the **map footprint** — how many characters the notes cost against how many characters of source they index — and the **always-on tool surface**, the description text that sits in context on every request whether or not a tool is called. Served characters say what the map delivered; these two say how much code it covers and what it costs to keep available.

What this measures: every consultation through the MCP tools. What it cannot see: agents reading vault files directly (the skills steer them to the tools for exactly this reason). Disable recording with `ETRUSCAN_USAGE_TRACKING=false`; the tools keep answering either way. For a shared team log, edit `.etruscan/.reports/.gitignore` to un-ignore `usage.jsonl` (edit it — a deleted file is reseeded) and add `.etruscan/.reports/usage.jsonl merge=union` to `.gitattributes` so parallel branches merge cleanly.

## Measuring whether the map helps

Usage says the map is consulted; it cannot say whether agents finish tasks better for it. `etruscan:eval` measures that: it gives the same real tasks to an agent with the map and without it, and compares whether each task succeeded and what it cost.

Write the tasks in `etruscan-eval.php` at the app root (keep it out of production like any dev file):

```php
<?php

return [
    // Any headless agent; {prompt} is replaced by the task. This is the default.
    'agent' => ['claude', '-p', '{prompt}', '--output-format', 'json', '--permission-mode', 'acceptEdits'],
    'runs' => 5,            // per task and arm; agent runs vary, so use five or more
    'timeout' => 1800,      // seconds per agent run
    'link' => ['vendor', 'node_modules', '.env'],   // shared into each worktree instead of reinstalled
    'tasks' => [
        'retry-delay' => [
            'prompt' => 'Transport failures should be retried after 2 seconds like HTTP failures. Fix it and add a test.',
            'check' => 'php artisan test --filter=RetryDelay',  // exit 0 means the task succeeded
            'ref' => 'a1b2c3d',                                  // the commit to start from (default HEAD)
        ],
        // a real bug or feature from your history works best: its fix is the check
    ],
];
```

```bash
php artisan etruscan:eval --dry-run          # the schedule
php artisan etruscan:eval                    # run it
php artisan etruscan:eval --task=retry-delay --runs=1 --keep   # one run, keep the worktrees to inspect
php artisan etruscan:eval --report=.etruscan/.reports/eval/a.jsonl --report=.etruscan/.reports/eval/b.jsonl
```

Each run starts from a fresh git worktree at the task's ref, so your checkout is never touched. There are two arms by default. **map** is the project as an agent meets it every day. **bare** is the same checkout without the vault, the `@.etruscan/map.md` import, the Etruscan section of `CLAUDE.md` and `AGENTS.md`, and the Etruscan skills, with the map tools switched off (`ETRUSCAN_TOOLS=false`). Knowledge stays in both, also when it sits inside the vault, so the difference is the map alone. Arms take turns in a rotating order, and each arm's changes are committed in the worktree before the agent starts, so the diff measured is the agent's own.

The task's `check` decides success. Claude Code's JSON result gives turns, tokens (input, cache and output) and cost; any agent that prints the same keys is measured the same way, and one that prints none still gets time, success and diff size. Each run is one line in `{vault}/.reports/eval/<plan>-<time>.jsonl`, and the summary gives, per arm and per task, the pass rate and the median time, turns, tokens, cost and map tool calls, with the map arm's difference from the bare one. Medians, because one runaway session should not decide the answer; and the summary warns while a cell rests on fewer than five runs, because then a difference shows a direction, not a size.

Define your own arms under `'arms'`: each may `remove` paths, `keep` folders inside a removed one (generated notes in them still go), `strip` regex patterns from files, set `env` and add agent `args`. A third arm that removes `.etruscan/knowledge`, for example, measures what the knowledge adds on top of the map.

## Development

```bash
composer install
composer test        # Pest (via Orchestra Testbench)
composer phpstan     # PHPStan level 9 + Larastan
composer rector:dry  # automated refactoring check
composer pint:dry    # code style check
composer check       # all of the above
```

Etruscan consumes its own cooking: every class in `src/` is annotated, and [`.etruscan/`](.etruscan) is the package's own vault — regenerate it with `composer vault`, and its graph page with `composer vault:graph`. Those scripts pass absolute paths because they run through Testbench, where `base_path()` points at its own skeleton app, not this repo.

## License

MIT. See [LICENSE.md](LICENSE.md). © Petro Lashyn / [Well Digit](https://welldigit.com).
