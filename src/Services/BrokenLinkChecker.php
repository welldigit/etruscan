<?php

declare(strict_types=1);

namespace WellDigit\Etruscan\Services;

use Illuminate\Support\Facades\File;
use WellDigit\Etruscan\Enums\CheckCategory;
use WellDigit\Etruscan\Enums\CheckSeverity;
use WellDigit\Etruscan\Payloads\CheckFinding;
use WellDigit\Etruscan\Payloads\NoteContent;
use WellDigit\Etruscan\Utilities\EtruscanConfig;

#[\EtruscanNode('broken-link-checker')]
#[\EtruscanLayer('service')]
#[\EtruscanContext('check')]
final readonly class BrokenLinkChecker
{
    public function __construct(private FrontmatterParser $frontmatterParser) {}

    /**
     * Scans every vault note for [[wikilinks]] whose target is not a known
     * node alias — these live in manual notes (generated links always resolve)
     * and typically break when an alias is renamed or a node is removed.
     * Knowledge kept inside the vault is not a note: its links are the
     * author's own and may name other entries.
     *
     * @param  list<NoteContent>  $notes
     * @return list<CheckFinding>
     */
    public function __invoke(string $vaultPath, array $notes): array
    {
        if (! File::isDirectory($vaultPath)) {
            return [];
        }

        $knownAliases = [];

        foreach ($notes as $noteContent) {
            $knownAliases[$noteContent->alias] = true;
        }

        $findings = [];
        $reported = [];
        $knowledgePrefix = $this->realPath(EtruscanConfig::knowledgePath()).DIRECTORY_SEPARATOR;

        foreach (File::allFiles($vaultPath) as $file) {
            if ($file->getExtension() !== 'md') {
                continue;
            }

            $relativePath = str_replace(DIRECTORY_SEPARATOR, '/', $file->getRelativePathname());

            $content = File::get($file->getPathname());

            if (str_starts_with($this->realPath($file->getPathname()), $knowledgePrefix) && ! $this->isGenerated($content)) {
                continue;
            }

            if (preg_match_all('/\[\[([^\]]+)\]\]/', $content, $matches) === false) {
                continue;
            }

            foreach ($matches[1] as $rawTarget) {
                // wikilinks may carry a display alias or heading: [[alias|Label]], [[alias#section]]
                $target = trim((string) strtok($rawTarget, '|#'));

                if ($target === '' || isset($knownAliases[$target])) {
                    continue;
                }

                $key = $relativePath.'|'.$target;

                if (isset($reported[$key])) {
                    continue;
                }

                $reported[$key] = true;

                $findings[] = new CheckFinding(
                    category: CheckCategory::BrokenLink,
                    severity: CheckSeverity::Error,
                    message: sprintf('Note [%s] links to [[%s]], which is not a known node.', $relativePath, $target),
                );
            }
        }

        return $findings;
    }

    private function realPath(string $path): string
    {
        return realpath($path) ?: $path;
    }

    private function isGenerated(string $content): bool
    {
        return array_key_exists(EtruscanConfig::markerKey(), ($this->frontmatterParser)($content)['frontmatter'] ?? []);
    }
}
