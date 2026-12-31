<?php

declare(strict_types=1);

namespace voku\AgentMap\Navigate;

/**
 * What the names of one PHP file point to, and where its own declarations are used. For a page, a stylesheet or a script:
 * which files it loads, and which load it.
 *
 * @phpstan-import-type Unresolved from LoadedFiles
 * @phpstan-import-type Loader from LoadedFiles
 *
 * @phpstan-type Place array{text: string, line: int, column: int}
 * @phpstan-type Target array{id: string, file: string, line: int}
 * @phpstan-type Usage array{kind: string, file: string, line: int, source_id: string, code: string}
 * @phpstan-type Declaration array{id: string, kind: string, name: string, owner: ?string, text: string, line: int, column: int, line_end: int, usages: list<Usage>, usages_omitted: int}
 * @phpstan-type Link array{text: string, line: int, column: int, kind: string, certain: bool, targets: non-empty-list<Target>}
 */
final readonly class FileLinks
{
    public const SCHEMA_VERSION = '1.0';

    /** The map was built from this text and knows its calls. */
    public const STATUS_COMPLETE = 'complete';

    /** Something is missing, and `reason` says what. An absent link or usage proves nothing then. */
    public const STATUS_PARTIAL = 'partial';

    /**
     * @param list<Declaration> $declarations in the order of the file
     * @param list<Link> $links in the order of the file
     * @param int $outside names whose declaration the map does not hold, for example those of a library
     * @param list<Unresolved> $unresolved files that are loaded, but the text does not say which
     * @param ?list<Loader> $loadedBy null for a PHP file, where nothing looks for them
     */
    public function __construct(
        public string $file,
        public string $sha256,
        public string $status,
        public ?string $reason,
        public array $declarations,
        public array $links,
        public int $outside,
        public array $unresolved = [],
        public ?array $loadedBy = null,
    ) {
    }

    /** @return array{type: string, schema_version: string, file: string, sha256: string, status: string, reason: ?string, declarations: list<Declaration>, links: list<Link>, links_outside_map: int, unresolved: list<Unresolved>, loaded_by: ?list<Loader>} */
    public function toArray(): array
    {
        return [
            'type' => 'file_links',
            'schema_version' => self::SCHEMA_VERSION,
            'file' => $this->file,
            'sha256' => $this->sha256,
            'status' => $this->status,
            'reason' => $this->reason,
            'declarations' => $this->declarations,
            'links' => $this->links,
            'links_outside_map' => $this->outside,
            'unresolved' => $this->unresolved,
            'loaded_by' => $this->loadedBy,
        ];
    }
}
