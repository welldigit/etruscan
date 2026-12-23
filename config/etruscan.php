<?php

declare(strict_types=1);

return [

    /*
    | Folders holding the classes your pages can be about, relative to the
    | application root (absolute paths are also accepted). Left unset (null),
    | Etruscan reads whichever of `app/` and `src/` exist. An explicit list
    | is strict: a missing folder is reported. Set it with a comma-separated
    | ETRUSCAN_SCANNED_FOLDERS env, e.g. app,src,packages/acme/src.
    */

    'scanned_folders' => env('ETRUSCAN_SCANNED_FOLDERS'),

    /*
    | Where the documentation lives: markdown files, each linked to the code
    | it is about. Left unset (null), that is `.etruscan/knowledge`; a project
    | that still keeps its entries in `knowledge` at the application root, the
    | default through 1.7, goes on using that folder until they are moved.
    */

    'knowledge_path' => env('ETRUSCAN_KNOWLEDGE'),

    /*
    | Where the tests live. A test tagged with a spec id — Pest's
    | ->group('refund-cap'), PHPUnit's #[Group('refund-cap')] or @group —
    | counts as that spec's test in etruscan:check.
    */

    'tests_path' => env('ETRUSCAN_TESTS', 'tests'),

];
