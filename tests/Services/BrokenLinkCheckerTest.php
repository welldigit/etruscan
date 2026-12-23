<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Payloads\NoteContent;
use WellDigit\Etruscan\Services\BrokenLinkChecker;

beforeEach(function () {
    $this->vaultPath = sys_get_temp_dir().'/etruscan-broken-'.uniqid();
});

afterEach(function () {
    File::deleteDirectory($this->vaultPath);
});

test('a wikilink to an unknown alias is reported with its file', function () {
    File::ensureDirectoryExists($this->vaultPath);
    File::put($this->vaultPath.'/note.md', "---\nalias: note\n---\n\nSee [[gone]] and [[known]].\n");

    $findings = app(BrokenLinkChecker::class)($this->vaultPath, [
        new NoteContent(alias: 'known', frontmatter: [], links: [], referencedBy: []),
        new NoteContent(alias: 'note', frontmatter: [], links: [], referencedBy: []),
    ]);

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->message)->toContain('gone')
        ->and($findings[0]->message)->toContain('note.md');
});

test('display and anchor wikilink forms resolve against the known aliases', function () {
    File::ensureDirectoryExists($this->vaultPath);
    File::put($this->vaultPath.'/note.md', "See [[known|Nice label]] and [[known#a-heading]].\n");

    $findings = app(BrokenLinkChecker::class)($this->vaultPath, [
        new NoteContent(alias: 'known', frontmatter: [], links: [], referencedBy: []),
    ]);

    expect($findings)->toBe([]);
});

test('a missing vault directory yields no findings', function () {
    expect(app(BrokenLinkChecker::class)($this->vaultPath, []))->toBe([]);
});

test('links in knowledge kept inside the vault are left alone, while a generated note in the same folder is still checked', function () {
    config()->set('etruscan.knowledge_path', $this->vaultPath.'/knowledge');
    File::ensureDirectoryExists($this->vaultPath.'/knowledge/specs');
    File::put($this->vaultPath.'/knowledge/specs/cap.md', "---\nid: cap\ntype: spec\n---\n\nSee [[another-entry]].\n");
    File::put($this->vaultPath.'/knowledge/note.md', "---\nalias: note\ngenerated_by: etruscan\n---\n\nSee [[gone]].\n");

    $findings = app(BrokenLinkChecker::class)($this->vaultPath, []);

    expect($findings)->toHaveCount(1)
        ->and($findings[0]->message)->toContain('gone');
});
