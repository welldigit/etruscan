# Etruscan: the concept

**Etruscan keeps a Laravel project's technical documentation in git, and tells you which pages a code change has made outdated.**

## The problem

Technical documentation goes stale in silence. The code moves on, the page does not, and nobody knows until someone relies on it. After that happens a few times people stop reading the documentation, and then they stop writing it.

Keeping documentation as markdown in the repository solves half of this. Git gives every change an author, a date and a reason; the pages at tag `v2.3` describe the code at `v2.3`; and a change to a page is reviewed in the same pull request as the change to the code. But git records how a page changed, not that a page should have changed and did not.

## The idea

Tie each page to the code it describes, and remember what that code looked like when a person last checked the words.

```
 page ──── linked to ────▶ class or config key
  │                              │
  └── witness: hash of the code  │ the code changes, the hash no longer matches
      at the last check   ◀──────┘
                 │
                 ▼
     the page is outdated until a person reads it again
```

Three things follow.

- **The question is small.** Not "is our documentation up to date?", which nobody can answer, but "this change touches these two pages, do they still hold?"
- **It asks a person.** Etruscan never decides that words are right. It knows that the code moved, shows what changed, and records in the page who checked, through the commit.
- **It does not depend on anyone remembering.** The check runs in CI, on every pull request.

## What goes in a page

What the code cannot say: how the parts fit together, what must stay true, why it is built this way, what a business word means, which trap cost someone a day. What one class is for goes in the comment above that class. API references and schemas are generated, not written.

Few pages that people need beat many that nobody reads. A large set of documentation goes stale whatever the tool.

## Choices worth explaining

**Links work from both sides.** A page can list its classes, and a class can name its page with `#[\EtruscanSpec('id')]`. The list suits a page about ten classes. The attribute suits a class whose reader must know the page exists, and it moves along with a rename. When a class linked by its attribute is deleted, the link would vanish with it, so the witness remembers, and the page is flagged.

**By default only the public surface counts.** If every edit in a method body flagged a page, people would learn to wave the flags through, and a check that is waved through is worse than none. Pages that do describe behaviour say `strict: true`, and even then formatting, comments and local names do not count.

**The state lives in the page.** There is no database, index or service. A witness is a line of frontmatter, so checking a page shows in the diff, is reviewed like any other change, and merges like any other file.

**Agents may draft, people approve.** A draft by an agent is marked until a person stands behind it.

## What was tried and removed

Through 1.x Etruscan also generated a map of the codebase: a note for every important class, sorted by domain and layer, with its references, an index loaded into every agent session, and tools to search it. The parts that describe structure repeated what the code already says, and what agents can find by reading it, at the price of attributes on every class and generated files in every diff. The part that held up was the words people wrote, and knowing when those stopped being true. 2.0 keeps that part.
