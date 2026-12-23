# Etruscan: the concept

This document is the whole idea in one place: what Etruscan is for, how it works, how its pieces are organized, and how a team and its agents should use it. The [README](../README.md) is the reference for every command and setting.

## In one paragraph

A codebase holds two kinds of knowledge. **Structure** (what classes exist and what references what) is in the source, and any tool can re-derive it. **Intent** (what the system must do, why it is built this way, what a word means in this business, what must never happen) is not in the source at all, and usually lives only in people's heads. Etruscan keeps both next to the code, in the repository. A **Code Inventory** derives the structure: every class, classified and linked. **Knowledge as Code** holds the intent: reviewed markdown entries bound to the classes they describe and checked for drift. **Evidence** from tests and git history tells you how far each class is tested and how it moves. People and coding agents read all of it through a small budgeted index and a few bounded tools, so an agent finds the right files and the team's intent without crawling the codebase, and without the package noticeably raising its token use.

## The problem it solves

- **Agents rebuild the same picture on every task.** Without a map, an agent greps, opens and reads until it has a working model of the code, then throws it away. The next task starts from zero.
- **Intent cannot be recovered from code.** No amount of reading tells an agent that refunds must never exceed the captured amount, or that controllers in this project never write models directly. If nobody wrote it down, nobody can follow it.
- **Written knowledge rots silently.** Wikis, ADR folders and comments describe the code as it was. Nothing tells the reader that the class they describe has changed since.
- **Many projects have no specs at all, or specs scattered across tools.** There is no single, reviewable place where a team's knowledge about the code lives, bound to the code.

## The four parts

### 1. Code Inventory: what exists (derived)

Every named class, interface, trait and enum in the scanned folders becomes an **item** with a typed id such as `class:App\Models\Invoice`. For each item Etruscan records:

- its **kind**: what it is in Laravel (model, controller, form request, job, event, listener, policy, middleware, command, action, exception and more), resolved statically from its parent chain, interfaces, traits, namespace and name;
- its **axes**: free-form classification such as `domain`, `layer`, `context` and `slice`;
- its **references**: the other items it uses, from static analysis;
- two **hashes**: one of its public surface (class header and public method signatures) and one of its whole body;
- the **spec ids** it declares with `#[\EtruscanSpec]`.

Nothing is executed and nothing is written by hand. Classification comes from two places, each with its own job:

- **Attributes** in the code: `#[\EtruscanNode('alias')]`, `#[\EtruscanDomain('billing')]` and so on. They hold anything about one class, landmarks first of all, so it moves with a rename and goes with a delete. Code that speaks about itself has the last word.
- **The manifest**, `etruscan.php` at the app root: the general rules. `rules` give axes by class-name pattern (`App\Domain\Billing\**`) and `kinds` teach the resolver your own base classes. `items` and `landmarks` do the attributes' job for scanned classes you cannot edit. A class marked as a landmark in both places fails `etruscan:check`.

The inventory is written to `{vault}/.reports/inventory.json`. It is machine-local and rebuilt on every generation, and its schema has no PHP-specific shapes, so other language adapters can produce the same file later.

### 2. Landmarks and the map: where to look (derived, plus one human sentence)

Most classes need no prose. The ones that do are **landmarks**: a class with `#[\EtruscanNode]` (or, when you cannot edit it, one listed under `landmarks` in the manifest). Each landmark gets a markdown **note** in `.etruscan/`: identity, axes, references in both directions, and a `## Description` that only a person (or an agent writing as one) fills in. Regeneration rewrites the derived sections and never touches the human words.

`etruscan:export` writes `.etruscan/map.md`, the **orientation index**: an inventory summary (kinds and domains, no counts, so an ordinary new class leaves the file alone) and one line per landmark, capped at 1,500 tokens by default. A project imports it into `CLAUDE.md` with `@.etruscan/map.md`, so every session starts knowing the shape of the codebase. When the index would exceed the budget it shortens itself in steps and says what it cut. On a large map it keeps the most important landmarks of each group (referenced by many, using many, described, or the subject of knowledge), taking turns between kinds so that a domain shows its models, services and actions rather than only the enums and exceptions everything points at.

### 3. Knowledge as Code: what must be true and why (human-owned)

Knowledge lives in `.etruscan/knowledge/` as markdown files with a small frontmatter. Each entry has an `id`, a `type`, a `title`, a `status`, a `provenance`, and an `about` list naming the inventory items it describes (by alias, `class:` id, FQCN or unique short name).

| Type | What it holds | Example |
| ---- | ------------- | ------- |
| `spec` | What the system must do, with acceptance cases | A refund never exceeds the captured amount |
| `decision` | What was decided, the alternatives, and why | We charge on capture, not on authorization |
| `finding` | Something learned the hard way | Retrying `Ledger::post` without a key posts twice |
| `note` | What a class is for, longer than a description | How the plan-limit guard counts seats |
| `rule` | A constraint `etruscan:check` enforces | Controllers never reference models directly |
| `term` | What a business word means and where it lives | "Seat": a billable user on a team plan |

Three mechanisms make this knowledge trustworthy instead of just present.

**Witnesses and freshness.** When `etruscan:generate` first sees an entry, it records a **witness** for each item in `about`: the item's surface hash (or its body hash, for an entry marked `strict: true`, taken from the parsed code so formatting, comments and local renames do not count). An entry can also be about a config key, `config:billing.refunds.window`, whose witness is the expression the config file declares for it. From then on, every check compares the witness with the current hash:

- `current`: the code is as it was when a person last checked the words (without `strict: true`, its signatures and constants are; new specs start strict);
- `drifted`: the code changed since; a person re-reads the entry and runs `etruscan:verify <id>` to re-stamp it;
- `broken`: the entry names a class that no longer exists (usually a rename);
- `unstamped`: a witness is still missing; the next generation adds it;
- `unbound`: the entry names no class (normal for terms and rules).

Generation only ever fills in missing witnesses. Moving one is a person's statement that the words still hold, and it shows up in the diff like any other change.

**Provenance.** An entry is `human`, `agent-proposed` or `human-approved`. Agents may write knowledge (through the `record-finding` tool), but only a person makes it trusted, with `etruscan:approve <id>`. Every entry the tools serve ends with a **trust line**, for example `Trust: refund-cap · human · drifted — the code it describes changed since a person last checked it: verify in source.` An agent reads that line before repeating the claim.

**The review loop.** Witnesses and provenance are worth only as much as the people who act on them, so acting is one command. `etruscan:review` is the queue: every broken, drifted or unapproved entry, with what to run next, and for a drifted one the commits and diff of the class since the commit that wrote its witness, which is when a person last checked the words. `--walk` steps through it; `approve --all`, `verify --drifted` and `reject` work in bulk. In a pull request, `review --changed=<base>` narrows the queue to the entries the change touched, and `--format=github`, `markdown` or `json` put it where reviewers look. Every decision is a diff under `.etruscan/knowledge/`.

**Links to code and tests.** A spec is bound to code through its `about` list or a `#[\EtruscanSpec('refund-cap')]` on a class or method. Its tests are the ones the team already tags with its id: Pest `->group('refund-cap')`, PHPUnit `#[Group('refund-cap')]` or `@group refund-cap`. Looking up a spec shows what implements it and where it is tested; `etruscan:check` warns about an active spec with no code or no test.

**Rules** turn knowledge into a gate. A `type: rule` entry has `from`, `forbid` and an optional `unless` selector, each a small map over `class` patterns, `kind` and axes:

```yaml
from: { class: App\Domain\** }
forbid: { kind: [controller, form-request, middleware] }
unless: { domain: admin }
```

`etruscan:check` reports every reference from a class the rule governs to a class it forbids. To switch a rule on in a codebase that already breaks it, run `etruscan:check --baseline` once: today's violations are accepted into `.etruscan/rules-baseline.json`, only new ones fail, and check says when fixed ones can leave the file. Looking up a class lists the rules it must follow, so an agent sees the constraint before editing.

### 4. Evidence: how the code is tested and how it moves (derived)

- **Test traces**: per class, the test files dedicated to it (they mirror its name or declare it with `covers()`), the ones that reach it through a route (`route('name')` or a request path, matched against the app's router), the ones that merely mention it, its line coverage from a Clover report (`coverage_report`), and the test files that executed it from a PHP coverage report (`test_coverage_report`), which ties tests to code by what ran rather than by name.
- **History**: from one `git log` over recent commits (`history_commits`, off by default; opt in once the repository has history worth reading): how often each class was edited after it was created, when it last changed, how many people changed it, and which classes are usually edited together. Author identities are counted, never stored. When the history is too thin to rank by (one author, few commits, most classes new), cards and hotspots say so beside the numbers instead of serving noise as signal.

Both appear as two short lines on a class's card, and together in `etruscan:hotspots`, which lists the most-changed classes beside their tests, coverage and knowledge. A class that changes often and has no tests or no knowledge is where the next spec or test pays off most.

## Principles

1. **Derived is never hand-written; declared is never derived.** Structure, kinds, references, witnesses and evidence come from code, tests and git. Intent comes from people. Each section of each file has one owner, and regeneration enforces it.
2. **Knowledge is code.** It is plain markdown in the repository: diffed, reviewed, branched and merged with the change it describes. No external service, no database, no vector store.
3. **Trust is explicit.** Every piece of knowledge carries who wrote it and whether the code has moved since. Nothing is served as fact without that line.
4. **Drift is detected, not prevented.** Etruscan cannot keep words true; it tells you, precisely and in CI, when they might not be.
5. **Token-neutral by design.** The always-loaded index is capped, every reply is bounded and says what it held back, and knowledge appears only when a question reaches it. The package should not make an agent's prompt noticeably bigger.
6. **Local-first and safe.** Reports stay on the machine (`.reports/` is git-ignored). The MCP server speaks stdio only, is never registered in production, and its one write tool creates a new file for review and never overwrites one.
7. **Laravel and PHP first, neutral underneath.** Kinds and wiring are Laravel's; the inventory and knowledge formats are language-neutral, so other ecosystems (Rust, Go) can be added as adapters later.

## How it works

### The generation pipeline (`php artisan etruscan:generate`)

```
scan PHP (nikic/php-parser, nothing executed)
  └─ class facts: name, declaration, parent, interfaces, traits, attributes, references, surface, spec ids
classify
  └─ kinds (lineage, namespace, name) + manifest rules/items/landmarks/kinds + attributes
write
  ├─ .etruscan/<alias>.md              notes for landmarks (derived sections; human words kept)
  ├─ .reports/reference-index.json     source evidence for trace-node and freshness
  ├─ .reports/inventory.json           every item
  ├─ .reports/traces.json              tests and coverage per item
  └─ .reports/history.json             git history per item
stamp
  └─ .etruscan/knowledge/**.md         missing witnesses only
export (etruscan:export)
  └─ .etruscan/map.md                  budgeted orientation index
```

### The check (`php artisan etruscan:check`)

One command audits everything against a fresh scan, without writing anything (except `--baseline`): stale notes and index, scan problems, duplicate aliases, unresolved attributes, off-vocabulary axes, broken wikilinks, manifest entries that point at nothing, malformed or broken knowledge, drifted and unstamped entries, spec coverage gaps, and rule violations outside the baseline. Errors fail the command; `--strict` fails on warnings too. `--fresh --strict` is the CI gate.

### Serving (MCP tools and skills)

| Tool | Use it for |
| ---- | ---------- |
| `map-overview` | The whole map grouped by an axis |
| `search-map` | Turning a word, or a whole task title, into aliases, unannotated classes and knowledge entries |
| `lookup-node` | One class (note or inventory card) with its knowledge, rules and evidence; or one knowledge entry by id |
| `trace-node` | One hop of references from any class plus paginated source evidence, including unannotated callers |
| `record-finding` | Saving what an agent learned, as agent-proposed |

The tools run inside the Laravel Boost MCP server when Boost is installed, or through `php artisan etruscan:mcp` otherwise. Three skills, shipped for Boost and the Claude Code plugin, teach agents the habits: `etruscan-navigate` (read the map first), `etruscan-annotate` (grow the map), `etruscan-knowledge` (read the trust line, record findings, tag specs and tests).

## How it is organized

### In your project

```
app/ (or src/)                 your code; optional #[\Etruscan…] attributes
etruscan.php                   optional manifest: rules, items, landmarks, kinds
tests/                         your tests; ->group('spec-id') links them to specs
.etruscan/                     committed
  <alias>.md                   one note per landmark
  map.md                       the orientation index (import it in CLAUDE.md)
  knowledge/                   written by people, never by generation
    specs/  decisions/  findings/  notes/  rules/  terms/
  rules-baseline.json          accepted rule violations (only if you use --baseline)
  .reports/                    git-ignored, machine-local, rebuilt by generate
    inventory.json  reference-index.json  traces.json  history.json  usage.jsonl
config/etruscan.php            optional; every setting also has an env variable
```

Folders under `.etruscan/knowledge/` are a convention (`etruscan:new` follows it); the `type` field is what counts.

### In the package

| Area | Main classes |
| ---- | ------------ |
| Scan | `CodebaseScanner`, `ClassFactVisitor`, `KindResolver` |
| Inventory | `ManifestLoader`, `InventoryClassifier`, `InventoryIndex`, `ItemResolver` |
| Notes and index | `NodeGraphBuilder`, `VaultWriter`, `MapDigestRenderer` |
| Knowledge | `FrontmatterParser`, `KnowledgeBase`, `KnowledgeFreshness`, `KnowledgeStamper`, `KnowledgeWriter`, `KnowledgeChecker`, `SpecTestIndex` |
| Rules | `RuleSelector`, `Rule`, `RuleChecker`, `RuleBaseline` |
| Evidence | `TestTraceIndex`, `HistoryIndex` |
| Serving | MCP tools in `src/Mcp/Tools`, `KnowledgeLens`, `EvidenceLens` |
| Review | `KnowledgeReviewQueue`, `WitnessHistory` |
| Evaluation | `EvalPlanLoader`, `EvalRunner`, `EvalSummary` |
| Commands | `generate`, `check`, `export`, `graph`, `new`, `review`, `verify`, `approve`, `reject`, `hotspots`, `usage`, `eval`, `mcp` |

The package maps itself: every class in `src/` is a landmark, and `.etruscan/` is Etruscan's own map.

## How to use it

### Adopting it in an existing project

1. **Install and point it at your code.** `composer require welldigit/etruscan`, then set `scanned_folders` if your classes are not in `app/` or `src/`.
2. **Generate.** `php artisan etruscan:generate`. The inventory and evidence work immediately, with no annotations at all.
3. **Classify.** Add an `etruscan.php` with a few `rules` for your domains and layers, and put `#[\EtruscanNode('alias')]` on your most important classes. Regenerate.
4. **Orient agents.** `php artisan etruscan:export` and add `@.etruscan/map.md` to `CLAUDE.md`. With Laravel Boost the tools are already connected; otherwise add `php artisan etruscan:mcp` to your MCP config.
5. **Write the first knowledge where it pays.** Run `php artisan etruscan:hotspots`, pick the classes that change most and have the least behind them, and write one spec or decision for each with `etruscan:new`. Tag the tests that prove each spec with `->group('<id>')`.
6. **Gate it in CI.** Add `php artisan etruscan:check --fresh --strict`. When you add your first rule, run `--baseline` once and commit the file.

For a project with no specs at all, start with decisions and terms: they take minutes to write and are what agents most often get wrong.

### The daily loop

**For people**

- Change code as usual; run `etruscan:generate` before committing.
- Run `etruscan:review --walk` when check says entries wait. For a drifted entry, read the words beside the diff it shows; if they still hold, verify; if not, edit them and then verify.
- Review `.etruscan/knowledge/` changes in pull requests like code. Approve good agent findings (`etruscan:approve`, several ids or `--all`); reject the rest (`etruscan:reject`).
- Write a decision when you make one, a spec when you start a feature, a rule when a review comment repeats itself.

**For agents**

- Read `map.md` to orient, then `search-map` and `lookup-node` to find the class and its knowledge, rules and evidence, then open the source.
- Trust an entry for intent only when its trust line says `human` or `human-approved` and `current`; verify everything else in source.
- Check `Referenced by` and `trace-node` before changing a class; respect the rules listed on its card.
- Record non-obvious discoveries with `record-finding`; never edit witnesses or provenance.

**In CI**

- `etruscan:check --fresh --strict` fails on a stale map, broken knowledge, spec gaps (as warnings, failing under `--strict`) and new rule violations.
- `etruscan:review --changed=<base> --format=github` annotates the pull request with the entries its change drifted or left unapproved; `--fail-on` makes that a gate if the team wants one.

### Measuring whether it helps

- `etruscan:usage` reports what agents asked the tools, what they could not find (misses are the best guide to what to annotate or write next), how much context the map served, and which knowledge no agent ever looked up (candidates to prune, merge or retitle).
- `etruscan:hotspots` shows where knowledge and tests are thinnest relative to how much the code moves.
- To prove productivity, compare completed tasks with and without the map for correctness, time and total tokens; usage numbers alone measure activity, not value. `etruscan:eval` does this: each task in `etruscan-eval.php` runs in a fresh git worktree once with the map and once without it (no vault, no map import or Etruscan guidance, tools off), the task's own check decides success, and the summary compares medians of time, turns, tokens and cost per arm and per task.

## What it is not

- **Not a source of truth about behaviour.** On anything checkable, the source is the authority. Knowledge says what to look for and why.
- **Not a call graph or runtime trace.** References are static; dynamic calls, container bindings and event wiring are not resolved. Test traces say a test names a class, not which lines it ran (coverage adds that, when you provide it).
- **Not a replacement for tests.** A spec tag says a test exists, not that it passes.
- **Not a documentation site.** It is a working map for people and agents inside the repository.

## Where it can go next

- **Adapters for other languages.** The inventory and knowledge formats are neutral; a Rust or Go scanner can write the same `inventory.json` and reuse knowledge, checks and tools.
- **Richer rules.** Allow-lists and layer orderings on top of `from`/`forbid`/`unless`.

## Glossary

| Term | Meaning |
| ---- | ------- |
| Item | One class, interface, trait or enum in the inventory, with a typed id such as `class:App\Models\Invoice` |
| Kind | What an item is in its framework: model, controller, job and so on |
| Axis | A classification dimension such as `domain` or `layer` |
| Landmark | An item worth a human sentence; it gets a note |
| Note | The markdown file for a landmark in `.etruscan/` |
| Manifest | `etruscan.php`: classification without attributes |
| Knowledge entry | A markdown file in `.etruscan/knowledge/` bound to items through `about` |
| Witness | The hash of an item when a person last checked an entry's words |
| Freshness | Whether an entry's witnesses still match the code: current, drifted, broken, unstamped, unbound |
| Provenance | Who stands behind an entry: human, agent-proposed, human-approved |
| Trust line | The line ending every served entry, naming its provenance and freshness |
| Baseline | Rule violations accepted for now, so only new ones fail |
| Evidence | Test traces, coverage and git history per item |
| Orientation index | `map.md`, the budgeted summary loaded into every agent session |
