@php
    $etruscanKnowledge = \WellDigit\Etruscan\Utilities\SourcePathRelativizer::relativize(\WellDigit\Etruscan\Utilities\EtruscanConfig::knowledgePath());
@endphp
## Etruscan (welldigit/etruscan)

This project keeps its technical documentation as markdown in `{{ $etruscanKnowledge }}/`, each page linked to the code it describes: by class name in the page's `about` list, or by `#[\EtruscanSpec('page-id')]` on the class or method.

- When a class carries `#[\EtruscanSpec('page-id')]`, read that page before changing the class. To find other pages about a class, search `{{ $etruscanKnowledge }}/` for its name.
- When your change makes a page wrong, correct the page in the same change. `php artisan etruscan:check` lists the pages whose code moved.
- Pages say what is intended and why. On anything checkable (validation, authorization, limits), the source is the authority.
- Never edit `witness` or `provenance` lines, and leave `etruscan:verify`, `etruscan:approve` and `etruscan:reject` to people. The `etruscan-knowledge` skill covers writing pages.
