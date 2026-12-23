# Etruscan

**Etruscan keeps a Laravel project's technical documentation in git, and tells you which pages a code change has made outdated.**

Documentation written as markdown next to the code already gets versions, authors, reviews and history from git. What git cannot tell you is that a page *should* have changed and did not. Etruscan adds that part: each page is linked to the classes it describes, and when one of them changes, the page is flagged until a person has read it again.

Made by [Well Digit](https://welldigit.com) — [etruscan.dev](https://etruscan.dev). The reasoning behind it is in [docs/CONCEPT.md](docs/CONCEPT.md). Coming from 1.x? See [Upgrading](#upgrading-from-1x).

## Installation

Requires PHP 8.4 and Laravel 13.

```bash
composer require --dev welldigit/etruscan
```

There is nothing to configure when your classes live in `app/` or `src/`.

## Getting started

**1. Write a page.** Start with something a new colleague would ask about.

```bash
php artisan etruscan:new page "How billing works" --about="App\Domain\Billing\Ledger"
```

This creates `.etruscan/knowledge/pages/how-billing-works.md`, linked to the class as it is now. Write the page and commit it with the code.

**2. Change the code.** Say someone adds a parameter to a public method of `Ledger`:

```
$ php artisan etruscan:check
  1 knowledge entry waits for a person; run php artisan etruscan:review
  Knowledge [how-billing-works] has drifted: App\Domain\Billing\Ledger changed since a person last checked it. …
```

**3. Read it again.** `etruscan:review` shows what changed since the page was last checked. Correct the words if they no longer hold, then say so:

```bash
php artisan etruscan:review --diff
php artisan etruscan:verify how-billing-works
```

The check is recorded in the page itself, so it is part of the diff your team reviews.

## A page

```markdown
---
id: refund-cap
type: spec
title: A refund never exceeds the original charge
status: active
provenance: human
strict: true
about:
  - App\Domain\Billing\Actions\RefundOrder
  - Ledger                          # a short class name, when only one class has it
  - config:billing.refunds.window   # a key in config/billing.php
witness:                            # written by Etruscan; do not edit
  "App\Domain\Billing\Actions\RefundOrder": 9f3e2a10c4b8
  "Ledger": 4be1c09a7d21
  "config:billing.refunds.window": 07c2d1a9be34
---

Refunds are capped at the captured amount, never the authorised one.
```

Use whichever type fits what you are writing:

| Type | Answers | Example |
| ---- | ------- | ------- |
| `page` | How does this part of the system work? | How billing works |
| `spec` | What must it do? | A refund never exceeds the original charge |
| `decision` | Why is it shaped this way? | Balances are never stored |
| `finding` | What trap did someone hit? | The gateway repeats webhooks for three days |
| `note` | What is worth knowing about one class, too long for a comment in it? | About the ledger |
| `rule` | Which references are forbidden? | Domain code never reaches into the HTTP layer |
| `term` | What does this business word mean? | Captured amount |

What a single class is for belongs in the comment above that class. Pages are for what no single file can say.

Folders inside `.etruscan/knowledge/` are yours to arrange; `etruscan:new` puts each type in its own. Files without this frontmatter, such as a README, are left alone.

## Linking code to pages

A link can be made from either side. Both count the same, and a class linked from both sides is linked once.

**From the page**, in its `about` list: a full class name, a short one that is unique, or a config key. Best when a page describes several classes.

**From the code**, with the one attribute Etruscan has:

```php
#[\EtruscanSpec('refund-cap')]
final class RefundOrder { /* … */ }
```

Best when whoever opens the file should know the page exists. It takes the id of any entry, not only of a spec, goes on a class or a method, takes several ids and can be repeated. On a method it links the whole class. It moves along when the class is renamed.

The leading backslash is needed, unless you import the attribute: without it PHP looks for the name in the class's own namespace, and `etruscan:check` warns about it. The attribute is safe when Etruscan is a dev dependency, because PHP never loads an attribute's class unless something asks for it by reflection.

After adding a link to a page that exists, run `php artisan etruscan:verify <id>`.

## When a page is outdated

For each link the page keeps a **witness**: a hash of the code when a person last checked the words.

- By default the witness covers what callers see: the class declaration, public method signatures, public constants, enum cases and public properties, with their values. A change inside a method body does not flag the page.
- With `strict: true` it covers the whole class. Use it when the words describe what a method body does; `etruscan:new spec` sets it. Whitespace, comments, renamed local variables and Etruscan's own attribute never count.
- A `config:` link covers the expression the config file declares for that key, `env()` default included, never the value on your machine.

An entry is then in one of these states:

| State | Meaning | What to do |
| ----- | ------- | ---------- |
| current | the code is as it was when a person checked the words | nothing |
| drifted | a linked class changed, or one linked by its attribute is gone | read it, correct it, `etruscan:verify` |
| broken | the `about` list names something that does not exist | fix the list, then `etruscan:verify` |
| unstamped | a link has no witness yet | `etruscan:verify` |

**Pages drafted by agents.** An entry created with `--agent` is marked `agent-proposed` until a person runs `etruscan:approve`. `etruscan:reject` deletes a draft nobody stands behind.

## In CI

```yaml
- run: php artisan etruscan:check
- run: php artisan etruscan:review --changed=origin/${{ github.base_ref }} --format=github
```

`etruscan:check` fails on errors: broken links, malformed entries, violated rules, PHP files that do not parse. Outdated pages are warnings; add `--strict` to fail on those too.

`etruscan:review --changed` lists only the pages a pull request touches, as annotations on the pull request (`--format=markdown` for a job summary, `json` for data). To turn it into a gate, add `--fail-on=drifted,broken`. It needs the base branch in the checkout (`fetch-depth: 0`).

## Specs and tests

A `spec` is expected to have code and a test. Tag the test with the spec's id: Pest `->group('refund-cap')`, PHPUnit `#[Group('refund-cap')]` or `@group refund-cap`. `etruscan:check` warns about an active spec with no linked code or no tagged test. The tag says a test exists, not that it passes; your test run says that.

## Rules

A `rule` is an architecture constraint `etruscan:check` enforces:

```markdown
---
id: domain-stays-out-of-http
type: rule
title: Domain code never reaches into the HTTP layer
from: { class: App\Domain\** }
forbid: { kind: [controller, form-request, middleware, resource] }
unless: { class: App\Domain\Admin\** }   # optional: exempt these sources
severity: error                          # or warning
---

Domain classes must run the same from a queue, a command or a test.
```

A selector takes `class`, a pattern where `*` matches within one namespace segment and `**` across several, and `kind`, what the class is in Laravel: `model`, `controller`, `form-request`, `resource`, `job`, `event`, `listener`, `policy`, `middleware`, `command`, `provider`, `mailable`, `notification`, `action`, `exception` and so on, or else `class`, `interface`, `trait` or `enum`. When both are given, both must match.

A rule matches any reference: a type hint, a `new`, a static call. To switch one on in a codebase that already breaks it, run `php artisan etruscan:check --baseline` once and commit `rules-baseline.json` from the knowledge folder: only new violations fail. A rule an agent proposed only warns until it is approved. If your project already enforces its layers with Pest `arch()` tests, keep those.

## Commands

```bash
php artisan etruscan:new page "Title" --about=Ledger   # page, spec, decision, finding, note, rule, term
php artisan etruscan:check                             # the CI check; --strict fails on warnings too
php artisan etruscan:review                            # what waits for a person, and what changed; --diff, --walk
php artisan etruscan:verify refund-cap                 # the words hold for the code as it is now; --drifted for all
php artisan etruscan:verify --unstamped                # only stamp new links; outdated pages stay outdated
php artisan etruscan:approve refund-cap                # stand behind an agent's draft; --all, --verify
php artisan etruscan:reject draft-id                   # delete an agent's draft
php artisan etruscan:upgrade                           # once, coming from 1.x; --dry-run
```

## Configuration

Publish with `php artisan vendor:publish --tag=etruscan-config`, or set the env variables.

| Key | Env | Default | Meaning |
| --- | --- | ------- | ------- |
| `scanned_folders` | `ETRUSCAN_SCANNED_FOLDERS` | whichever of `app` and `src` exist | Where the classes are, comma-separated in the env. A folder you list that does not exist is reported |
| `knowledge_path` | `ETRUSCAN_KNOWLEDGE` | `.etruscan/knowledge` | Where the documentation is. Left unset, a `knowledge` folder at the root that already holds entries stays in use |
| `tests_path` | `ETRUSCAN_TESTS` | `tests` | Where tests tagged with a spec id are looked up |

## Coding agents

Agents read the pages like any other file; there is no server to run. The package brings a short guideline and one skill, `etruscan-knowledge`, about when to read a page, when to correct one and what to leave to people.

- [Laravel Boost](https://github.com/laravel/boost) finds both: run `php artisan boost:update`.
- Claude Code can load the skill as a plugin: `/plugin marketplace add welldigit/etruscan`, then `/plugin install etruscan@welldigit`.

## Upgrading from 1.x

2.0 removes the codebase map: landmarks and their notes, axes, the `etruscan.php` manifest, `map.md`, the graph, the MCP tools and the reports. Knowledge entries keep working.

1. Commit your work, so everything the upgrade does is one diff.
2. `composer require --dev welldigit/etruscan:^2.0`
3. `php artisan etruscan:upgrade --dry-run`, then without `--dry-run`. It
   - moves each note's description into the comment above its class;
   - turns anything else written in a note into a `note` entry about that class;
   - replaces aliases with class names in your knowledge entries, keeping outdated ones outdated;
   - removes the map attributes and their imports from the code, and deletes the generated notes;
   - keeps, and lists, notes with words about a class that no longer exists.
4. Follow the list it prints: delete `etruscan.php`, trim the published config, remove the `map.md` import, and change CI from `etruscan:generate` and `etruscan:check --fresh` to `etruscan:check`.
5. Run your formatter and tests, then `php artisan etruscan:check`.

Two things to change by hand:

- **Rules that select by an axis** (`domain`, `layer` or your own) or by a kind you defined in `etruscan.php`. Select by `class` pattern instead. The check reports a rule with an axis as an error, and one whose kind matches nothing as a warning.
- **Axis attributes of your own** (subclasses of `EtruscanAxis`). The upgrade removes the ones whose name starts with `Etruscan` from your classes; delete the attribute classes themselves, and any others.

## Development

```bash
composer check   # Rector, Pint, PHPStan, Pest, and Etruscan on its own documentation
```

## License

MIT. See [LICENSE.md](LICENSE.md).
