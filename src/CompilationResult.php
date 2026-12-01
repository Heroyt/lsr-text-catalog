<?php

declare(strict_types=1);

namespace Lsr\TextCatalog;

final readonly class CompilationResult
{
    /**
     * @param list<string> $staleCleanupFailures Stale `texts/*.ts` paths that could not be removed after publication
     *     (best-effort cleanup; the new generation is published regardless).
     * @param bool $published False for {@see TextCatalogCompiler::check()}, which writes nothing.
     * @param list<string> $outdatedFiles Outputs whose contents differ from the files on disk; only computed by
     *     {@see TextCatalogCompiler::check()}.
     */
    public function __construct(
        public TextCatalogDefinition $definition,
        public ?string $generation,
        public ?string $manifestFile,
        public array $staleCleanupFailures = [],
        public bool $published = true,
        public array $outdatedFiles = [],
    ) {
    }
}
