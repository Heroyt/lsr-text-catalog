<?php

declare(strict_types=1);

namespace Lsr\TextCatalog;

use RuntimeException;

/** @phpstan-import-type PluralForms from TextCatalogDefinition */
final class TextCatalog
{
    private ?TextCatalogDefinition $definition = null;

    public function __construct(
        private readonly TextCatalogLoader $loader,
        private readonly string $cacheFile,
        private readonly bool $useCompiledCache,
    ) {
    }

    public function text(string $key): string {
        return $this->definition()->text($key);
    }

    public function has(string $key): bool {
        return $this->definition()->has($key);
    }

    public function isHtml(string $key): bool {
        return $this->definition()->isHtml($key);
    }

    /** @return array<non-empty-string, non-empty-string> */
    public function all(): array {
        return $this->definition()->texts;
    }

    private function definition(): TextCatalogDefinition {
        if ($this->definition !== null) {
            return $this->definition;
        }

        if ($this->useCompiledCache && is_file($this->cacheFile)) {
            return $this->definition = $this->loadCompiledCache();
        }

        return $this->definition = $this->loader->load();
    }

    private function loadCompiledCache(): TextCatalogDefinition {
        $cache = (static fn (string $file): mixed => require $file)($this->cacheFile);
        if (
            ! is_array($cache)
            || ! is_array($cache['texts'] ?? null)
            || ! is_array($cache['htmlKeys'] ?? null)
            || ! is_array($cache['plurals'] ?? null)
        ) {
            throw new RuntimeException('Compiled text catalog cache has an invalid structure: ' . $this->cacheFile);
        }

        foreach ($cache['texts'] as $key => $text) {
            if ( ! is_string($key) || $key === '' || ! is_string($text) || $text === '') {
                throw new RuntimeException('Compiled text catalog cache contains an invalid entry: ' . $this->cacheFile);
            }
        }

        foreach ($cache['htmlKeys'] as $key => $flag) {
            if ( ! is_string($key) || $key === '' || $flag !== true || ! isset($cache['texts'][$key])) {
                throw new RuntimeException('Compiled text catalog cache contains an invalid HTML key: ' . $this->cacheFile);
            }
        }

        foreach ($cache['plurals'] as $context => $forms) {
            if ( ! is_string($context) || $context === '' || ! is_array($forms) || ! isset($forms['one'], $forms['plural'])) {
                throw new RuntimeException('Compiled text catalog cache contains an invalid plural entry: ' . $this->cacheFile);
            }
            foreach ($forms as $form => $key) {
                if (
                    ! in_array($form, TextCatalogDefinition::PLURAL_FORMS, true)
                    || $key !== $context . '.' . $form
                    || ! isset($cache['texts'][$key])
                ) {
                    throw new RuntimeException('Compiled text catalog cache contains an invalid plural entry: ' . $this->cacheFile);
                }
            }
        }

        /** @var array<non-empty-string, non-empty-string> $texts */
        $texts = $cache['texts'];
        /** @var array<non-empty-string, true> $htmlKeys */
        $htmlKeys = $cache['htmlKeys'];
        /** @var array<non-empty-string, PluralForms> $plurals */
        $plurals = $cache['plurals'];

        return new TextCatalogDefinition($texts, $htmlKeys, $plurals, []);
    }
}
