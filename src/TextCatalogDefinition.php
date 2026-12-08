<?php

declare(strict_types=1);

namespace Lsr\TextCatalog;

use OutOfBoundsException;

/**
 * @phpstan-type PluralForms array{zero?: non-empty-string, one: non-empty-string, two?: non-empty-string, few?: non-empty-string, many?: non-empty-string, plural: non-empty-string}
 */
final readonly class TextCatalogDefinition
{
    /**
     * Leaves of a plural group in CLDR order. `plural` is the CLDR `other` category and the gettext msgid_plural;
     * `one` and `plural` are required, the others are optional.
     */
    public const array PLURAL_FORMS = ['zero', 'one', 'two', 'few', 'many', 'plural'];

    /**
     * @param array<non-empty-string, non-empty-string> $texts
     * @param array<non-empty-string, true> $htmlKeys
     * @param array<non-empty-string, PluralForms> $plurals Text keys of each plural group's forms, by form.
     * @param array<non-empty-string, non-empty-string> $sourceFiles
     */
    public function __construct(
        public array $texts,
        public array $htmlKeys,
        public array $plurals,
        public array $sourceFiles,
    ) {
    }

    public function text(string $key): string {
        return $this->texts[$key] ?? throw new OutOfBoundsException('Unknown text catalog key "' . $key . '".');
    }

    public function has(string $key): bool {
        return isset($this->texts[$key]);
    }

    public function isHtml(string $key): bool {
        return isset($this->htmlKeys[$key]);
    }
}
