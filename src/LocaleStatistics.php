<?php

declare(strict_types=1);

namespace Lsr\TextCatalog;

/** Translation completeness of one locale against the current NEON source copy. */
final readonly class LocaleStatistics
{
    /**
     * @param bool $configured Whether the locale is compiled (in `locales`), or only prepared (its PO exists).
     * @param int $total Active entries of the current source copy.
     * @param int $translated Complete, non-fuzzy translations.
     * @param int $fuzzy Translations flagged fuzzy (source text changed or revived).
     * @param int $missing Untranslated entries or plural forms.
     * @param int $obsolete Entries no longer in the source copy.
     */
    public function __construct(
        public string $locale,
        public bool $configured,
        public int $total,
        public int $translated,
        public int $fuzzy,
        public int $missing,
        public int $obsolete,
    ) {
    }

    public function completion(): float {
        return $this->total === 0 ? 100.0 : $this->translated * 100 / $this->total;
    }
}
