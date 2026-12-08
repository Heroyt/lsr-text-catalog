<?php

declare(strict_types=1);

namespace Tests\Core;

use FilesystemIterator;
use Gettext\Generator\PoGenerator;
use Gettext\Loader\MoLoader;
use Gettext\Loader\PoLoader;
use Gettext\Translation;
use Gettext\Translations;
use InvalidArgumentException;
use JsonException;
use Lsr\TextCatalog\CatalogConfig;
use Lsr\TextCatalog\Console\CompileTextCatalogCommand;
use Lsr\TextCatalog\TextCatalog;
use Lsr\TextCatalog\TextCatalogCompiler;
use Lsr\TextCatalog\TextCatalogLoader;
use OutOfBoundsException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use stdClass;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class TextCatalogTest extends TestCase
{
    private string $temporaryDirectory;

    protected function setUp(): void {
        $this->temporaryDirectory = sys_get_temp_dir() . '/lsr-text-catalog-' . bin2hex(random_bytes(8));
        mkdir($this->temporaryDirectory . '/texts', 0777, true);
    }

    protected function tearDown(): void {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->temporaryDirectory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            $file->isDir() && ! $file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->temporaryDirectory);
    }

    public function test_loader_normalizes_only_allowlisted_entities_and_preserves_lookup_placeholders(): void {
        $this->writeSource('shelf.neon', <<<'NEON'
shelf:
    title: 'Reading&nbsp;room&#160;open&#xA0;today&#xa0;only &copy;'
    greeting: 'Welcome %{reader.name}.'
    rich:
        html: 'Read the <strong>instructions</strong>.'
    books:
        one: '%{count} book'
        plural: '%{count} books'
NEON);
        $definition = $this->loader()->load();
        self::assertSame("Reading\u{00A0}room\u{00A0}open\u{00A0}today\u{00A0}only &copy;", $definition->text('shelf.title'));
        self::assertSame('Welcome %{reader.name}.', $definition->text('shelf.greeting'));
        self::assertTrue($definition->isHtml('shelf.rich'));
        self::assertFalse($definition->isHtml('shelf.title'));
        self::assertSame(['one' => 'shelf.books.one', 'plural' => 'shelf.books.plural'], $definition->plurals['shelf.books']);
        self::assertFalse($definition->has('shelf.books'));
    }

    public function test_recursive_namespaces_and_file_roots_keep_editorial_keys_distinct(): void {
        $this->writeSource('shelf.neon', "shelf:\n    title: Public shelf\n");
        $this->writeSource('staff/shelf.neon', "shelf:\n    title: Staff shelf\n");
        $this->writeSource('staff/archive/shelf.neon', "shelf:\n    title: Archived shelf\n");
        self::assertSame([
            'shelf.title' => 'Public shelf',
            'staff.archive.shelf.title' => 'Archived shelf',
            'staff.shelf.title' => 'Staff shelf',
        ], $this->loader()->load()->texts);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidSources(): iterable {
        yield 'wrong root' => ['shelf.neon', "other:\n    title: Read\n"];
        yield 'extra root' => ['shelf.neon', "shelf:\n    title: Read\nother:\n    title: Write\n"];
        yield 'dotted root' => ['shelf.neon', "shelf.title: Read\n"];
        yield 'dotted child' => ['shelf.neon', "shelf:\n    card.title: Read\n"];
        yield 'dotted directory' => ['staff.old/shelf.neon', "shelf:\n    title: Read\n"];
        yield 'hyphenated filename' => ['shelf-list.neon', "shelfList:\n    title: Read\n"];
        yield 'directory repeated in root' => ['staff/shelf.neon', "staff:\n    shelf:\n        title: Read\n"];
        yield 'numeric value' => ['shelf.neon', "shelf:\n    title: 42\n"];
        yield 'empty value' => ['shelf.neon', "shelf:\n    title: ''\n"];
        yield 'list value' => ['shelf.neon', "shelf:\n    title: [Read, Write]\n"];
        yield 'incomplete plural' => ['shelf.neon', "shelf:\n    books:\n        one: Book\n"];
        yield 'mixed html section' => ['shelf.neon', "shelf:\n    card:\n        html: '<strong>Read</strong>'\n        title: Read\n"];
        yield 'plural placeholder mismatch' => ['shelf.neon', "shelf:\n    books:\n        one: '%{count} book'\n        plural: '%{total} books'\n"];
        yield 'plural without one' => ['shelf.neon', "shelf:\n    books:\n        few: '%{count} books'\n        plural: '%{count} books'\n"];
        yield 'plural with CLDR other' => ['shelf.neon', "shelf:\n    books:\n        one: Book\n        other: Books\n        plural: Books\n"];
        yield 'plural with html' => ['shelf.neon', "shelf:\n    books:\n        one: Book\n        plural: Books\n        html: '<em>Books</em>'\n"];
        yield 'few placeholder mismatch' => ['shelf.neon', "shelf:\n    books:\n        one: '%{count} book'\n        few: 'A few books'\n        plural: '%{count} books'\n"];
        yield 'numeric few' => ['shelf.neon', "shelf:\n    books:\n        one: Book\n        few: 3\n        plural: Books\n"];
        yield 'numeric html' => ['shelf.neon', "shelf:\n    card:\n        html: 1\n"];
    }

    #[DataProvider('invalidSources')]
    public function test_loader_rejects_invalid_source_shapes(string $path, string $contents): void {
        $this->writeSource($path, $contents);
        $this->expectException(InvalidArgumentException::class);
        $this->loader()->load();
    }

    public function test_flat_and_recursive_files_cannot_define_the_same_context(): void {
        $this->writeSource('staff.neon', "staff:\n    shelf:\n        title: One\n");
        $this->writeSource('staff/shelf.neon', "shelf:\n    title: Two\n");
        $this->expectException(InvalidArgumentException::class);
        $this->loader()->load();
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeHtml(): iterable {
        yield 'script' => ['<script>alert(1)</script>'];
        yield 'event attribute' => ['<strong onclick="alert(1)">Read</strong>'];
        yield 'javascript target' => ['<a href="javascript:alert(1)">Read</a>'];
        yield 'protocol relative target' => ['<a href="//unsafe.example/book">Read</a>'];
        yield 'encoded scheme' => ['<a href="jav&#x61;script:alert(1)">Read</a>'];
        yield 'insecure scheme' => ['<a href="http://example.test/book">Read</a>'];
        yield 'root marker does not bypass validation' => ['<a data-catalog-root href="https://example.test">Read</a>'];
        yield 'malformed closing tag' => ['<strong>Read</em>'];
    }

    #[DataProvider('unsafeHtml')]
    public function test_loader_rejects_unsafe_or_malformed_html(string $html): void {
        $this->writeSource('shelf.neon', "shelf:\n    rich:\n        html: '" . $html . "'\n");
        $this->expectException(InvalidArgumentException::class);
        $this->loader()->load();
    }

    public function test_html_validation_accepts_explicit_safe_links_and_placeholder_targets(): void {
        $html = '<a href="https://example.test/book" rel="noopener" target="_blank">Read</a>'
            . '<a href="/books">Browse</a><a href="#index">Index</a><a href="?page=2">Next</a>'
            . '<a href="mailto:reader@example.test">Mail</a><a href="tel:+1234">Call</a>'
            . '<a href="%{url}"><em>Open</em></a>';
        $this->writeSource('shelf.neon', "shelf:\n    rich:\n        html: '" . $html . "'\n");
        self::assertSame($html, $this->loader()->load()->text('shelf.rich'));
    }

    public function test_empty_source_tree_is_an_error_not_an_empty_catalog(): void {
        $this->expectException(RuntimeException::class);
        $this->loader()->load();
    }

    public function test_lookup_memoizes_source_without_compilation_and_unknown_keys_throw(): void {
        $this->writeSource('shelf.neon', "shelf:\n    title: First edition\n");
        $catalog = new TextCatalog($this->loader(), $this->temporaryDirectory . '/missing/cache.php', false);
        self::assertSame('First edition', $catalog->text('shelf.title'));
        $this->writeSource('shelf.neon', "shelf:\n    title: Second edition\n");
        self::assertSame(['shelf.title' => 'First edition'], $catalog->all());
        self::assertFileDoesNotExist($this->temporaryDirectory . '/missing/cache.php');
        self::assertFalse($catalog->has('shelf.missing'));
        $this->expectException(OutOfBoundsException::class);
        $catalog->text('shelf.missing');
    }

    public function test_compiled_lookup_is_explicit_and_missing_cache_falls_back_to_sources(): void {
        $this->writeSource('shelf.neon', "shelf:\n    title: First edition\n");
        $config = $this->config();
        $this->compiler($config)->compile();
        $this->writeSource('shelf.neon', "shelf:\n    title: Second edition\n");
        self::assertSame('First edition', (new TextCatalog(new TextCatalogLoader('/unused'), $config->cacheFile, true))->text('shelf.title'));
        self::assertSame('Second edition', (new TextCatalog($this->loader(), $config->cacheFile, false))->text('shelf.title'));
        self::assertSame('Second edition', (new TextCatalog($this->loader(), $config->cacheFile . '.missing', true))->text('shelf.title'));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function corruptCaches(): iterable {
        yield 'missing structure' => [['texts' => []]];
        yield 'non-string text' => [['texts' => ['shelf.title' => 42], 'htmlKeys' => [], 'plurals' => []]];
        yield 'missing HTML reference' => [['texts' => ['shelf.title' => 'Read'], 'htmlKeys' => ['shelf.missing' => true], 'plurals' => []]];
        yield 'invalid HTML membership' => [['texts' => ['shelf.title' => 'Read'], 'htmlKeys' => ['shelf.title' => false], 'plurals' => []]];
        yield 'plural references another context' => [[
            'texts' => ['shelf.books.one' => 'Book', 'shelf.books.plural' => 'Books'],
            'htmlKeys' => [],
            'plurals' => ['shelf.readers' => ['one' => 'shelf.books.one', 'plural' => 'shelf.books.plural']],
        ]];
        yield 'unknown plural form' => [[
            'texts' => ['shelf.books.one' => 'Book', 'shelf.books.other' => 'Books', 'shelf.books.plural' => 'Books'],
            'htmlKeys' => [],
            'plurals' => ['shelf.books' => ['one' => 'shelf.books.one', 'other' => 'shelf.books.other', 'plural' => 'shelf.books.plural']],
        ]];
        yield 'plural form references another key' => [[
            'texts' => ['shelf.books.one' => 'Book', 'shelf.books.few' => 'Books', 'shelf.books.plural' => 'Books'],
            'htmlKeys' => [],
            'plurals' => ['shelf.books' => ['one' => 'shelf.books.one', 'few' => 'shelf.books.plural', 'plural' => 'shelf.books.plural']],
        ]];
    }

    /** @param array<string, mixed> $cache */
    #[DataProvider('corruptCaches')]
    public function test_lookup_rejects_corrupt_compiled_cache_without_silent_source_fallback(array $cache): void {
        $this->writeSource('shelf.neon', "shelf:\n    title: Read\n");
        $cacheFile = $this->temporaryDirectory . '/cache.php';
        file_put_contents($cacheFile, "<?php\nreturn " . var_export($cache, true) . ";\n");
        $catalog = new TextCatalog($this->loader(), $cacheFile, true);
        $this->expectException(RuntimeException::class);
        $catalog->text('shelf.title');
    }

    public function test_compiler_emits_contextual_gettext_with_locale_plural_count_and_portable_references(): void {
        $this->writeSource('staff/archive/shelf.neon', <<<'NEON'
shelf:
    greeting: 'Vítejte %{name}.'
    rich:
        html: 'Přečtěte si <strong>pokyny</strong>.'
    books:
        one: '%{count} kniha'
        plural: '%{count} knihy'
NEON);
        $config = $this->config(['cs_CZ'], 'cs_CZ');
        $result = $this->compiler($config)->compile();
        $template = (new PoLoader())->loadFile($config->potFile);
        $greeting = $template->find('staff.archive.shelf.greeting', 'Vítejte %{name}.');
        self::assertNotNull($greeting);
        self::assertSame(['texts/staff/archive/shelf.neon' => []], $greeting->getReferences()->toArray());
        $mo = (new MoLoader())->loadFile($this->localePath('cs_CZ', 'mo'));
        self::assertSame(3, $mo->getHeaders()->getPluralForm()[0] ?? null);
        self::assertSame('Vítejte %{name}.', $mo->find('staff.archive.shelf.greeting', 'Vítejte %{name}.')?->getTranslation());
        $plural = $mo->find('staff.archive.shelf.books', '%{count} kniha');
        self::assertNotNull($plural);
        self::assertSame('%{count} knihy', $plural->getPlural());
        self::assertSame(['%{count} knihy', '%{count} knihy'], $plural->getPluralTranslations());
        self::assertNull($mo->find('staff.archive.shelf.books.one', '%{count} kniha'));
        $lookup = new TextCatalog(new TextCatalogLoader('/unused'), $config->cacheFile, true);
        self::assertTrue($lookup->isHtml('staff.archive.shelf.rich'));
        self::assertSame($result->definition->texts, $lookup->all());
    }

    public function test_mapping_with_category_names_but_without_one_or_plural_stays_ordinary_keys(): void {
        $this->writeSource('shelf.neon', "shelf:\n    size:\n        few: Few books\n        many: Many books\n");
        $definition = $this->loader()->load();
        self::assertSame(['shelf.size.few' => 'Few books', 'shelf.size.many' => 'Many books'], $definition->texts);
        self::assertSame([], $definition->plurals);
    }

    public function test_czech_source_fills_msgstr_by_cldr_category_and_compiled_lookup_keeps_every_form(): void {
        $this->writeSource('shelf.neon', <<<'NEON'
shelf:
    pages:
        one: '%{count} stránka'
        few: '%{count} stránky'
        plural: '%{count} stránek'
NEON);
        $config = $this->config(['cs_CZ'], 'cs_CZ');
        // A Plural-Forms rule of another shape must not reorder the generated source msgstr.
        $stale = Translations::create('library', 'cs_CZ');
        $stale->getHeaders()->setPluralForm(3, '(n == 1) ? 0 : (n >= 5 || n == 0) ? 2 : 1');
        $this->writePo('cs_CZ', $stale);

        $result = $this->compiler($config)->compile();

        self::assertSame([], $result->missingPluralForms);
        self::assertSame(
            ['one' => 'shelf.pages.one', 'few' => 'shelf.pages.few', 'plural' => 'shelf.pages.plural'],
            $result->definition->plurals['shelf.pages'],
        );
        foreach (['po' => new PoLoader(), 'mo' => new MoLoader()] as $extension => $loader) {
            $translations = $loader->loadFile($this->localePath('cs_CZ', $extension));
            self::assertSame([3, '(n == 1) ? 0 : ((n >= 2 && n <= 4) ? 1 : 2)'], $translations->getHeaders()->getPluralForm());
            $pages = $translations->find('shelf.pages', '%{count} stránka');
            self::assertNotNull($pages);
            self::assertSame('%{count} stránek', $pages->getPlural());
            self::assertSame('%{count} stránka', $pages->getTranslation());
            self::assertSame(['%{count} stránky', '%{count} stránek'], $pages->getPluralTranslations());
        }
        $pot = (new PoLoader())->loadFile($config->potFile);
        self::assertNull($pot->find('shelf.pages.few', '%{count} stránky'));
        $cached = new TextCatalog(new TextCatalogLoader('/unused'), $config->cacheFile, true);
        self::assertSame('%{count} stránky', $cached->text('shelf.pages.few'));
    }

    public function test_source_locale_without_a_declared_form_falls_back_to_plural_and_reports_it(): void {
        $this->writeSource('shelf.neon', "shelf:\n    pages:\n        one: '%{count} stránka'\n        plural: '%{count} stránek'\n");
        $compiler = $this->compiler($this->config(['cs_CZ'], 'cs_CZ'));

        self::assertSame(['shelf.pages' => ['few']], $compiler->check()->missingPluralForms);
        $command = new CommandTester(new CompileTextCatalogCommand($compiler));
        self::assertSame(Command::SUCCESS, $command->execute([]));
        self::assertStringContainsString(
            'Warning: plural entry shelf.pages has no few form; the source locale uses its plural form instead.',
            $command->getDisplay(),
        );
        $pages = (new MoLoader())->loadFile($this->localePath('cs_CZ', 'mo'))->find('shelf.pages', '%{count} stránka');
        self::assertSame(['%{count} stránek', '%{count} stránek'], $pages?->getPluralTranslations());
    }

    public function test_english_source_has_no_missing_forms_and_rejects_a_form_it_never_uses(): void {
        $this->writeSource('shelf.neon', "shelf:\n    books:\n        one: '%{count} book'\n        plural: '%{count} books'\n");
        self::assertSame([], $this->compiler($this->config())->compile()->missingPluralForms);

        $this->writeSource('shelf.neon', "shelf:\n    books:\n        one: '%{count} book'\n        few: '%{count} books'\n        plural: '%{count} books'\n");
        $before = $this->artifactBytes();
        try {
            $this->compiler($this->config())->compile();
            self::fail('An English source cannot declare a few form.');
        } catch (RuntimeException $exception) {
            self::assertSame(
                'en_US: plural entry "shelf.books" declares the few form, which the source locale never uses (its forms: one, plural).',
                $exception->getMessage(),
            );
        }
        self::assertSame($before, $this->artifactBytes());
    }

    public function test_slovenian_source_orders_two_and_few_by_the_gettext_formula(): void {
        $this->writeSource('shelf.neon', <<<'NEON'
shelf:
    files:
        one: '%{count} datoteka'
        two: '%{count} datoteki'
        few: '%{count} datoteke'
        plural: '%{count} datotek'
NEON);
        $this->compiler($this->config(['sl_SI'], 'sl_SI'))->compile();
        $mo = (new MoLoader())->loadFile($this->localePath('sl_SI', 'mo'));
        self::assertSame(4, $mo->getHeaders()->getPluralForm()[0] ?? null);
        $files = $mo->find('shelf.files', '%{count} datoteka');
        self::assertNotNull($files);
        self::assertSame('%{count} datoteka', $files->getTranslation());
        self::assertSame(['%{count} datoteki', '%{count} datoteke', '%{count} datotek'], $files->getPluralTranslations());
    }

    public function test_frontend_ships_source_plurals_only_for_a_source_locale_beyond_one_and_other(): void {
        $this->writeSource('shelf.neon', <<<'NEON'
shelf:
    title: Knihovna
    pages:
        one: '%{count} stránka'
        few: '%{count} stránky'
        plural: '%{count} stránek'
NEON);
        $this->compiler($this->config(['cs_CZ'], 'cs_CZ'))->compile();
        $directory = $this->temporaryDirectory . '/frontend';
        $export = 'export const sourcePlurals = {"%{count} stránka":{"shelf.pages":["%{count} stránka","%{count} stránky","%{count} stránek"]}} satisfies CatalogMessages;' . "\n";
        foreach (['catalog.ts' => 'RuntimeCatalogGroups', 'catalog.compiled.ts' => 'CompiledCatalogGroups'] as $module => $groupsType) {
            $contents = (string) file_get_contents($directory . '/' . $module);
            self::assertStringStartsWith("import type { CatalogMessages, {$groupsType} } from 'lsr-text-catalog/types';\n", $contents);
            self::assertStringContainsString("as const;\n" . $export . 'export const catalogGroups = ', $contents);
        }
        self::assertSame(['shelf.ts'], $this->frontendFiles('texts'));

        $this->writeSource('shelf.neon', "shelf:\n    pages:\n        one: '%{count} page'\n        plural: '%{count} pages'\n");
        $this->compiler($this->config())->compile();
        foreach (['catalog.ts', 'catalog.compiled.ts'] as $module) {
            self::assertStringNotContainsString('sourcePlurals', (string) file_get_contents($directory . '/' . $module));
        }
    }

    public function test_manifest_hashes_exact_artifacts_and_uses_canonical_unicode_json_with_object_records(): void {
        $source = "Čtení/path\u{2028}next\u{2029}last";
        $this->writeSource('shelf.neon', "shelf:\n    title: '" . $source . "'\n");
        $config = $this->config();
        $result = $this->compiler($config)->compile();
        self::assertNotNull($result->manifestFile);
        $manifest = json_decode((string) file_get_contents($result->manifestFile), flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $manifest);
        self::assertInstanceOf(stdClass::class, $manifest->texts);
        self::assertInstanceOf(stdClass::class, $manifest->htmlKeys);
        self::assertInstanceOf(stdClass::class, $manifest->plurals);
        self::assertSame(['shelf.title' => $source], (array) $manifest->texts);
        self::assertSame([], (array) $manifest->htmlKeys);
        self::assertSame([], (array) $manifest->plurals);
        self::assertSame(2, $manifest->formatVersion);
        self::assertSame('library', $manifest->domain);
        self::assertSame('en_US', $manifest->sourceLocale);
        self::assertSame(['en_US'], $manifest->locales);
        self::assertSame('catalog.ts', $manifest->artifacts->runtime->path);
        self::assertSame('catalog.compiled.ts', $manifest->artifacts->compiled->path);
        $runtimeHash = hash_file('sha256', $config->frontendDirectory . '/catalog.ts');
        $compiledHash = hash_file('sha256', $config->frontendDirectory . '/catalog.compiled.ts');
        $groupHash = hash_file('sha256', $config->frontendDirectory . '/texts/shelf.ts');
        self::assertSame($runtimeHash, $manifest->artifacts->runtime->sha256);
        self::assertSame($compiledHash, $manifest->artifacts->compiled->sha256);
        self::assertInstanceOf(stdClass::class, $manifest->artifacts->groups);
        self::assertSame(['shelf'], array_keys((array) $manifest->artifacts->groups));
        self::assertSame('texts/shelf.ts', $manifest->artifacts->groups->shelf->source->path);
        self::assertSame($groupHash, $manifest->artifacts->groups->shelf->source->sha256);
        self::assertInstanceOf(stdClass::class, $manifest->artifacts->groups->shelf->translations);
        self::assertSame([], (array) $manifest->artifacts->groups->shelf->translations);
        $canonical = '{"artifacts":{"compiled":{"path":"catalog.compiled.ts","sha256":"' . $compiledHash
            . '"},"groups":{"shelf":{"source":{"path":"texts/shelf.ts","sha256":"' . $groupHash
            . '"},"translations":{}}},"runtime":{"path":"catalog.ts","sha256":"' . $runtimeHash
            . '"}},"domain":"library","formatVersion":2,"htmlKeys":{},"locales":["en_US"],"plurals":{},'
            . '"sourceLocale":"en_US","texts":{"shelf.title":"' . $source . '"}}';
        self::assertSame(hash('sha256', $canonical), $manifest->generation);
        self::assertSame($manifest->generation, $result->generation);
        self::assertSame($result->generation, $this->compiler($config)->compile()->generation);
        self::assertSame(['catalog.build.json', 'catalog.compiled.ts', 'catalog.ts', 'texts'], $this->frontendFiles());
        self::assertSame(['shelf.ts'], $this->frontendFiles('texts'));
        self::assertSame(
            "import type { CatalogSourceTexts } from 'lsr-text-catalog/types';\n\n"
            . 'export default {"title":"' . $source . "\"} satisfies CatalogSourceTexts;\n",
            file_get_contents($config->frontendDirectory . '/texts/shelf.ts'),
        );
    }

    public function test_frontend_groups_are_split_per_root_key_and_non_source_locale(): void {
        $this->writeSource('game.neon', <<<'NEON'
game:
    title: Play
    count:
        one: '%{count} game'
        plural: '%{count} games'
NEON);
        $this->writeSource('shop.neon', "shop:\n    cart: Cart\n");
        $this->writeCzechPo();
        $config = $this->config(['en_US', 'cs_CZ']);
        $result = $this->compiler($config)->compile();
        $directory = (string) $config->frontendDirectory;

        self::assertSame(['catalog.build.json', 'catalog.compiled.ts', 'catalog.ts', 'texts'], $this->frontendFiles());
        // The source locale contributes no translation module.
        self::assertSame(['game.cs_CZ.ts', 'game.ts', 'shop.cs_CZ.ts', 'shop.ts'], $this->frontendFiles('texts'));

        $header = "import type { CatalogSourceTexts } from 'lsr-text-catalog/types';\n\n";
        self::assertSame(
            $header . 'export default {"count.one":"%{count} game","count.plural":"%{count} games","title":"Play"} satisfies CatalogSourceTexts;' . "\n",
            file_get_contents($directory . '/texts/game.ts'),
        );
        self::assertSame(
            $header . 'export default {"cart":"Cart"} satisfies CatalogSourceTexts;' . "\n",
            file_get_contents($directory . '/texts/shop.ts'),
        );
        $messagesHeader = "import type { CatalogMessages } from 'lsr-text-catalog/types';\n\n";
        // The plural context is the parent key, which belongs to the same group; entries are ordered by msgid.
        self::assertSame(
            $messagesHeader . 'export default {"%{count} game":{"game.count":["%{count} hra","%{count} hry","%{count} her"]},"Play":{"game.title":"Hrát"}} satisfies CatalogMessages;' . "\n",
            file_get_contents($directory . '/texts/game.cs_CZ.ts'),
        );
        self::assertSame(
            $messagesHeader . 'export default {"Cart":{"shop.cart":"Košík"}} satisfies CatalogMessages;' . "\n",
            file_get_contents($directory . '/texts/shop.cs_CZ.ts'),
        );

        self::assertSame(
            "import type { RuntimeCatalogGroups } from 'lsr-text-catalog/types';\n\n"
            . 'export type TextKey = "game.count.one" | "game.count.plural" | "game.title" | "shop.cart";' . "\n"
            . "export type HtmlTextKey = never;\n"
            . 'export type TextGroup = "game" | "shop";' . "\n"
            . "export const htmlTextKeys = [] as readonly TextKey[];\n"
            . "export const sourceLocale = \"en_US\" as const;\n"
            . "export const locales = [\"en_US\",\"cs_CZ\"] as const;\n"
            . "export const catalogGroups = {\n"
            . "    \"game\": {\n"
            . "        source: () => import('./texts/game.js'),\n"
            . "        translations: {\n"
            . "            \"cs_CZ\": () => import('./texts/game.cs_CZ.js'),\n"
            . "        },\n"
            . "    },\n"
            . "    \"shop\": {\n"
            . "        source: () => import('./texts/shop.js'),\n"
            . "        translations: {\n"
            . "            \"cs_CZ\": () => import('./texts/shop.cs_CZ.js'),\n"
            . "        },\n"
            . "    },\n"
            . "} satisfies RuntimeCatalogGroups<TextGroup>;\n",
            file_get_contents($directory . '/catalog.ts'),
        );
        self::assertSame(
            "import type { CompiledCatalogGroups } from 'lsr-text-catalog/types';\n\n"
            . 'export type TextKey = "game.count.one" | "game.count.plural" | "game.title" | "shop.cart";' . "\n"
            . "export type HtmlTextKey = never;\n"
            . 'export type TextGroup = "game" | "shop";' . "\n"
            . "export const sourceLocale = \"en_US\" as const;\n"
            . "export const locales = [\"en_US\",\"cs_CZ\"] as const;\n"
            . "export const catalogGroups = {\n"
            . "    \"game\": {\n"
            . "        translations: {\n"
            . "            \"cs_CZ\": () => import('./texts/game.cs_CZ.js'),\n"
            . "        },\n"
            . "    },\n"
            . "    \"shop\": {\n"
            . "        translations: {\n"
            . "            \"cs_CZ\": () => import('./texts/shop.cs_CZ.js'),\n"
            . "        },\n"
            . "    },\n"
            . "} satisfies CompiledCatalogGroups<TextGroup>;\n\n"
            . "// Authoring declaration: value uses must be expanded by the textCatalog Vite plugin.\n"
            . "export declare function text(key: TextKey): string;\n",
            file_get_contents($directory . '/catalog.compiled.ts'),
        );

        $manifest = json_decode((string) file_get_contents((string) $result->manifestFile), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        $expectedArtifacts = [];
        foreach (['game', 'shop'] as $group) {
            $expectedArtifacts[$group] = [
                'source' => ['path' => 'texts/' . $group . '.ts', 'sha256' => hash_file('sha256', $directory . '/texts/' . $group . '.ts')],
                'translations' => ['cs_CZ' => [
                    'path' => 'texts/' . $group . '.cs_CZ.ts',
                    'sha256' => hash_file('sha256', $directory . '/texts/' . $group . '.cs_CZ.ts'),
                ]],
            ];
        }
        self::assertSame(['en_US', 'cs_CZ'], $manifest['locales']);
        self::assertSame($expectedArtifacts, $manifest['artifacts']['groups']);

        // The generation digest covers everything except itself, including the group artifact digests.
        $withoutGeneration = json_decode((string) file_get_contents((string) $result->manifestFile), flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $withoutGeneration);
        unset($withoutGeneration->generation);
        self::assertSame($manifest['generation'], hash('sha256', $this->canonicalize($withoutGeneration)));
        self::assertSame($result->generation, $manifest['generation']);
    }

    public function test_case_colliding_groups_fail_without_publishing_anything(): void {
        $this->writeSource('fooBar/item.neon', "item:\n    title: One\n");
        $this->writeSource('foobar.neon', "foobar:\n    title: Two\n");
        try {
            $this->compiler($this->config())->compile();
            self::fail('Groups differing only by letter case must block publication.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('letter case', $exception->getMessage());
            self::assertSame([], $this->artifactBytes());
            self::assertFileDoesNotExist($this->temporaryDirectory . '/frontend/catalog.build.json');
        }
    }

    public function test_root_leaf_key_equal_to_its_group_is_stored_under_the_empty_string(): void {
        $this->writeSource('title.neon', "title: Heading\n");
        $this->writeSource('game.neon', "game:\n    title: Play\n");
        $config = $this->config();
        $this->compiler($config)->compile();
        $header = "import type { CatalogSourceTexts } from 'lsr-text-catalog/types';\n\n";
        self::assertSame(
            $header . 'export default {"":"Heading"} satisfies CatalogSourceTexts;' . "\n",
            file_get_contents($config->frontendDirectory . '/texts/title.ts'),
        );
        self::assertSame(
            $header . 'export default {"title":"Play"} satisfies CatalogSourceTexts;' . "\n",
            file_get_contents($config->frontendDirectory . '/texts/game.ts'),
        );
    }

    public function test_case_only_group_rename_publishes_the_exact_new_file_name(): void {
        $config = $this->config();
        $directory = (string) $config->frontendDirectory;
        $renames = [
            // Identical bytes under the new name must still rename the entry.
            ['fooBar', 'foobar', 'One', 'One'],
            ['foobar', 'fooBar', 'One', 'Two'],
        ];
        $this->writeSource('fooBar.neon', "fooBar:\n    title: One\n");
        $this->compiler($config)->compile();
        self::assertSame(['fooBar.ts'], $this->frontendFiles('texts'));
        foreach ($renames as [$from, $to, , $text]) {
            unlink($this->temporaryDirectory . '/texts/' . $from . '.neon');
            $this->writeSource($to . '.neon', $to . ":\n    title: " . $text . "\n");
            $result = $this->compiler($config)->compile();

            self::assertSame([$to . '.ts'], $this->frontendFiles('texts'));
            self::assertSame([], $result->staleCleanupFailures);
            $manifest = json_decode((string) file_get_contents($directory . '/catalog.build.json'), flags: JSON_THROW_ON_ERROR);
            self::assertInstanceOf(stdClass::class, $manifest);
            self::assertSame([$to], array_keys((array) $manifest->artifacts->groups));
            self::assertSame('texts/' . $to . '.ts', $manifest->artifacts->groups->{$to}->source->path);
            self::assertSame(hash_file('sha256', $directory . '/texts/' . $to . '.ts'), $manifest->artifacts->groups->{$to}->source->sha256);
            self::assertSame([], $this->leftoverTemporaryFiles());
        }
    }

    public function test_case_only_locale_rename_publishes_the_exact_new_translation_file_name(): void {
        $this->writeSource('game.neon', "game:\n    title: Play\n");
        $directory = $this->temporaryDirectory . '/frontend';
        foreach (['cs_CZ', 'cs_cz'] as $locale) {
            $this->writeCzechPo($locale);
            $result = $this->compiler($this->config(['en_US', $locale]))->compile();

            self::assertSame(['game.' . $locale . '.ts', 'game.ts'], $this->frontendFiles('texts'));
            self::assertSame([], $result->staleCleanupFailures);
            $manifest = json_decode((string) file_get_contents($directory . '/catalog.build.json'), flags: JSON_THROW_ON_ERROR);
            self::assertInstanceOf(stdClass::class, $manifest);
            $translation = $manifest->artifacts->groups->game->translations->{$locale};
            self::assertSame('texts/game.' . $locale . '.ts', $translation->path);
            self::assertSame(hash_file('sha256', $directory . '/texts/game.' . $locale . '.ts'), $translation->sha256);
            self::assertSame([], $this->leftoverTemporaryFiles());
        }
    }

    public function test_locales_with_at_sign_and_dots_produce_matching_file_names_specifiers_and_manifest_entries(): void {
        $this->writeSource('game.neon', "game:\n    title: Play\n");
        foreach (['sr@latin' => 'Igraj', 'de_DE.UTF-8' => 'Spielen'] as $locale => $translated) {
            // gettext's language table does not know these identifiers, so only the header is set.
            $po = Translations::create('library');
            $po->getHeaders()->setLanguage((string) $locale);
            $po->add(Translation::create('game.title', 'Play')->translate($translated));
            $this->writePo($locale, $po);
        }
        $config = $this->config(['en_US', 'sr@latin', 'de_DE.UTF-8']);
        $directory = (string) $config->frontendDirectory;
        $result = $this->compiler($config)->compile();

        self::assertSame(['game.de_DE.UTF-8.ts', 'game.sr@latin.ts', 'game.ts'], $this->frontendFiles('texts'));
        self::assertSame(
            "import type { CatalogMessages } from 'lsr-text-catalog/types';\n\n"
            . 'export default {"Play":{"game.title":"Igraj"}} satisfies CatalogMessages;' . "\n",
            file_get_contents($directory . '/texts/game.sr@latin.ts'),
        );
        foreach (['catalog.ts', 'catalog.compiled.ts'] as $module) {
            $contents = (string) file_get_contents($directory . '/' . $module);
            self::assertStringContainsString(
                "        translations: {\n"
                . "            \"sr@latin\": () => import('./texts/game.sr@latin.js'),\n"
                . "            \"de_DE.UTF-8\": () => import('./texts/game.de_DE.UTF-8.js'),\n"
                . "        },\n",
                $contents,
            );
        }
        $manifest = json_decode((string) file_get_contents((string) $result->manifestFile), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        self::assertSame(['en_US', 'sr@latin', 'de_DE.UTF-8'], $manifest['locales']);
        self::assertSame(
            [
                'sr@latin' => [
                    'path' => 'texts/game.sr@latin.ts',
                    'sha256' => hash_file('sha256', $directory . '/texts/game.sr@latin.ts'),
                ],
                'de_DE.UTF-8' => [
                    'path' => 'texts/game.de_DE.UTF-8.ts',
                    'sha256' => hash_file('sha256', $directory . '/texts/game.de_DE.UTF-8.ts'),
                ],
            ],
            $manifest['artifacts']['groups']['game']['translations'],
        );
    }

    public function test_locales_differing_only_by_case_fail_without_publishing_anything(): void {
        $this->writeSource('game.neon', "game:\n    title: Play\n");
        $this->writeCzechPo('cs_CZ');
        $this->writeCzechPo('cs_cz');
        $before = $this->artifactBytes();
        try {
            $this->compiler($this->config(['en_US', 'cs_CZ', 'cs_cz']))->compile();
            self::fail('Locales differing only by letter case must block publication.');
        } catch (RuntimeException $exception) {
            self::assertStringContainsString('letter case', $exception->getMessage());
            self::assertSame($before, $this->artifactBytes());
            self::assertFileDoesNotExist($this->temporaryDirectory . '/frontend/catalog.build.json');
            self::assertFileDoesNotExist($this->temporaryDirectory . '/cache/catalog.php');
        }
    }

    public function test_unchanged_artifacts_are_not_rewritten_and_changed_groups_only_touch_affected_files(): void {
        $this->writeSource('game.neon', "game:\n    title: Play\n");
        $this->writeSource('shop.neon', "shop:\n    cart: Cart\n");
        $config = $this->config();
        $directory = (string) $config->frontendDirectory;
        $this->compiler($config)->compile();
        $past = time() - 3600;
        foreach (array_keys($this->artifactMtimes()) as $path) {
            touch($path, $past);
        }
        $inodes = $this->artifactInodes();
        $before = $this->artifactBytes();

        $this->compiler($config)->compile();
        self::assertSame(array_fill_keys(array_keys($before), $past), $this->artifactMtimes());
        self::assertSame($inodes, $this->artifactInodes());
        self::assertSame($before, $this->artifactBytes());

        $this->writeSource('shop.neon', "shop:\n    cart: Basket\n");
        $this->compiler($config)->compile();
        $mtimes = $this->artifactMtimes();
        $rewritten = array_keys(array_filter($mtimes, static fn (int $mtime): bool => $mtime !== $past));
        sort($rewritten, SORT_STRING);
        $expected = [
            $config->cacheFile,
            $directory . '/catalog.build.json',
            $directory . '/texts/shop.ts',
            $this->temporaryDirectory . '/languages/en_US/LC_MESSAGES/library.mo',
            $this->temporaryDirectory . '/languages/en_US/LC_MESSAGES/library.php',
            $this->temporaryDirectory . '/languages/en_US/LC_MESSAGES/library.po',
            $config->potFile,
        ];
        sort($expected, SORT_STRING);
        self::assertSame($expected, $rewritten);
        self::assertStringContainsString('Basket', (string) file_get_contents($directory . '/texts/shop.ts'));
    }

    public function test_failed_stale_cleanup_is_reported_without_failing_compilation(): void {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('Directory permissions do not restrict the superuser.');
        }
        $this->writeSource('game.neon', "game:\n    title: Play\n");
        $this->writeSource('shop.neon', "shop:\n    cart: Cart\n");
        $config = $this->config();
        $texts = (string) $config->frontendDirectory . '/texts';
        $this->compiler($config)->compile();
        unlink($this->temporaryDirectory . '/texts/shop.neon');

        chmod($texts, 0555);
        try {
            $tester = new CommandTester(new CompileTextCatalogCommand($this->compiler($config)));
            $exitCode = $tester->execute([]);
            clearstatcache();
            self::assertSame(Command::SUCCESS, $exitCode);
            self::assertStringContainsString('Compiled 1 text catalog entries.', $tester->getDisplay());
            self::assertStringContainsString('Warning: unable to remove stale text catalog artifact: ' . $texts . '/shop.ts', $tester->getDisplay());
            self::assertFileExists($texts . '/shop.ts');
            // The new generation is live: the manifest no longer references the removed group.
            $manifest = json_decode((string) file_get_contents((string) $config->frontendDirectory . '/catalog.build.json'), flags: JSON_THROW_ON_ERROR);
            self::assertInstanceOf(stdClass::class, $manifest);
            self::assertSame(['game'], array_keys((array) $manifest->artifacts->groups));

            $result = $this->compiler($config)->compile();
            self::assertSame([$texts . '/shop.ts'], $result->staleCleanupFailures);
        } finally {
            chmod($texts, 0755);
        }
        self::assertSame([], $this->compiler($config)->compile()->staleCleanupFailures);
        self::assertSame(['game.ts'], $this->frontendFiles('texts'));
    }

    public function test_removed_groups_and_locales_delete_only_their_stale_text_modules_after_publication(): void {
        $this->writeSource('game.neon', "game:\n    title: Play\n");
        $this->writeSource('shop.neon', "shop:\n    cart: Cart\n");
        $this->writeCzechPo();
        $texts = $this->temporaryDirectory . '/frontend/texts';
        $this->compiler($this->config(['en_US', 'cs_CZ']))->compile();
        self::assertSame(['game.cs_CZ.ts', 'game.ts', 'shop.cs_CZ.ts', 'shop.ts'], $this->frontendFiles('texts'));
        file_put_contents($texts . '/legacy.ts', 'stale');
        file_put_contents($texts . '/notes.txt', 'keep');
        mkdir($texts . '/nested');
        file_put_contents($texts . '/nested/keep.ts', 'keep');

        unlink($this->temporaryDirectory . '/texts/shop.neon');
        $this->compiler($this->config(['en_US', 'cs_CZ']))->compile();
        self::assertSame(['game.cs_CZ.ts', 'game.ts', 'nested', 'notes.txt'], $this->frontendFiles('texts'));
        self::assertFileExists($texts . '/nested/keep.ts');

        $this->compiler($this->config())->compile();
        self::assertSame(['game.ts', 'nested', 'notes.txt'], $this->frontendFiles('texts'));
    }

    public function test_php_only_compilation_supports_custom_pot_path_without_frontend_artifacts(): void {
        $this->writeSource('shelf.neon', "shelf:\n    title: Read\n");
        $pot = $this->temporaryDirectory . '/editorial/source.pot';
        $config = $this->config(frontend: false, potFile: $pot);
        $result = $this->compiler($config)->compile();
        self::assertNull($result->generation);
        self::assertNull($result->manifestFile);
        self::assertFileDoesNotExist($this->temporaryDirectory . '/frontend/catalog.ts');
        self::assertFileDoesNotExist($this->temporaryDirectory . '/languages/library.pot');
        self::assertNotNull((new PoLoader())->loadFile($pot)->find('shelf.title', 'Read'));
        self::assertSame('Read', (new TextCatalog(new TextCatalogLoader('/unused'), $config->cacheFile, true))->text('shelf.title'));
    }

    public function test_source_locale_refreshes_without_fuzzy_and_preserves_translator_headers(): void {
        $this->writeSource('shelf.neon', "shelf:\n    title: First edition\n");
        $compiler = $this->compiler($this->config());
        $compiler->compile();
        $po = (new PoLoader())->loadFile($this->localePath('en_US', 'po'));
        $po->getHeaders()->set('Last-Translator', 'Reader <reader@example.test>');
        $po->getHeaders()->set('X-Editorial-Review', 'approved');
        (new PoGenerator())->generateFile($po, $this->localePath('en_US', 'po'));
        $this->writeSource('shelf.neon', "shelf:\n    title: Second edition\n");
        $compiler->compile();
        $updated = (new PoLoader())->loadFile($this->localePath('en_US', 'po'));
        self::assertSame('Reader <reader@example.test>', $updated->getHeaders()->get('Last-Translator'));
        self::assertSame('approved', $updated->getHeaders()->get('X-Editorial-Review'));
        self::assertNull($updated->find('shelf.title', 'First edition'));
        $translation = $updated->find('shelf.title', 'Second edition');
        self::assertNotNull($translation);
        self::assertSame('Second edition', $translation->getTranslation());
        self::assertFalse($translation->getFlags()->has('fuzzy'));
    }

    public function test_non_source_translator_values_comments_and_plural_rules_survive_successful_merge(): void {
        $this->writeSource('shelf.neon', "shelf:\n    books:\n        one: '%{count} book'\n        plural: '%{count} books'\n");
        $po = Translations::create('library', 'cs_CZ');
        $po->getHeaders()->set('Last-Translator', 'Reader');
        $po->getHeaders()->setPluralForm(3, '(n==1) ? 0 : (n>=2 && n<=4) ? 1 : 2');
        $entry = Translation::create('shelf.books', '%{count} book');
        $entry->setPlural('%{count} books')->translate('%{count} kniha')->translatePlural('%{count} knihy', '%{count} knih');
        $entry->getComments()->add('Reviewed by a librarian.');
        $po->add($entry);
        $this->writePo('cs_CZ', $po);
        $this->compiler($this->config(['en_US', 'cs_CZ']))->compile();
        $merged = (new PoLoader())->loadFile($this->localePath('cs_CZ', 'po'));
        $translation = $merged->find('shelf.books', '%{count} book');
        self::assertNotNull($translation);
        self::assertSame('%{count} kniha', $translation->getTranslation());
        self::assertSame(['%{count} knihy', '%{count} knih'], $translation->getPluralTranslations());
        self::assertSame(['Reviewed by a librarian.'], $translation->getComments()->toArray());
        self::assertSame('Reader', $merged->getHeaders()->get('Last-Translator'));
        self::assertSame([3, '(n==1) ? 0 : (n>=2 && n<=4) ? 1 : 2'], $merged->getHeaders()->getPluralForm());
        $compiled = (new MoLoader())->loadFile($this->localePath('cs_CZ', 'mo'));
        self::assertSame(['%{count} knihy', '%{count} knih'], $compiled->find('shelf.books', '%{count} book')?->getPluralTranslations());
    }

    public function test_a_plural_count_other_than_cldr_fails_without_publishing_because_the_php_driver_could_not_follow_it(): void {
        $this->writeSource('shelf.neon', "shelf:\n    books:\n        one: '%{count} book'\n        plural: '%{count} books'\n");
        $this->compiler($this->config())->compile();
        $po = Translations::create('library', 'cs_CZ');
        $po->getHeaders()->setPluralForm(4, '(n == 1) ? 0 : (n == 2) ? 1 : (n == 3) ? 2 : 3');
        $entry = Translation::create('shelf.books', '%{count} book');
        $entry->setPlural('%{count} books')->translate('%{count} kniha')->translatePlural('%{count} knihy', '%{count} knih', '%{count} svazků');
        $po->add($entry);
        $this->writePo('cs_CZ', $po);
        $before = $this->artifactBytes();

        try {
            $this->compiler($this->config(['en_US', 'cs_CZ']))->compile();
            self::fail('A plural count the PHP catalog cannot express must prevent publication.');
        } catch (RuntimeException $exception) {
            self::assertSame('cs_CZ: the catalog declares 4 plural forms, CLDR (gettext/languages) has 3.', $exception->getMessage());
            self::assertSame($before, $this->artifactBytes());
        }
    }

    public function test_failed_validation_preserves_all_existing_po_and_generated_outputs_then_recovers(): void {
        $this->writeSource('shelf.neon', "shelf:\n    greeting: 'Welcome %{name}.'\n");
        $this->compiler($this->config())->compile();
        $po = Translations::create('library', 'cs_CZ');
        $entry = Translation::create('shelf.greeting', 'Welcome %{name}.');
        $entry->translate('Vítejte %{wrong}.');
        $po->add($entry);
        $this->writePo('cs_CZ', $po);
        $before = $this->artifactBytes();
        $compiler = $this->compiler($this->config(['en_US', 'cs_CZ']));
        try {
            $compiler->compile();
            self::fail('An invalid translated placeholder must prevent publication.');
        } catch (RuntimeException) {
            self::assertSame($before, $this->artifactBytes());
        }
        $entry->translate('Vítejte %{name}.');
        $this->writePo('cs_CZ', $po);
        $compiler->compile();
        $compiled = (new MoLoader())->loadFile($this->localePath('cs_CZ', 'mo'));
        self::assertSame('Vítejte %{name}.', $compiled->find('shelf.greeting', 'Welcome %{name}.')?->getTranslation());
    }

    public function test_frontend_encoding_failure_preserves_gettext_outputs_and_translator_po(): void {
        $this->writeSource('shelf.neon', "shelf:\n    title: Read\n");
        $this->compiler($this->config())->compile();
        $po = Translations::create('library', 'cs_CZ');
        $entry = Translation::create('shelf.title', 'Read');
        $entry->translate("Read \xFF");
        $po->add($entry);
        $this->writePo('cs_CZ', $po);
        $before = $this->artifactBytes();
        try {
            $this->compiler($this->config(['en_US', 'cs_CZ']))->compile();
            self::fail('Invalid UTF-8 must fail JSON generation before any output is replaced.');
        } catch (JsonException) {
            self::assertSame($before, $this->artifactBytes());
        }
    }

    public function test_changed_non_source_msgid_requires_review_without_rewriting_translator_po(): void {
        $this->writeSource('shelf.neon', "shelf:\n    title: Read now\n");
        $po = Translations::create('library', 'cs_CZ');
        $entry = Translation::create('shelf.title', 'Read now');
        $entry->translate('Čtěte nyní');
        $po->add($entry);
        $this->writePo('cs_CZ', $po);
        $compiler = $this->compiler($this->config(['en_US', 'cs_CZ']));
        $compiler->compile();
        $before = $this->artifactBytes();
        $this->writeSource('shelf.neon', "shelf:\n    title: Read later\n");
        try {
            $compiler->compile();
            self::fail('Changed source copy must require non-source translator review.');
        } catch (RuntimeException) {
            self::assertSame($before, $this->artifactBytes());
        }
        $cached = new TextCatalog(new TextCatalogLoader('/unused'), $this->config()->cacheFile, true);
        self::assertSame('Read now', $cached->text('shelf.title'));
    }

    public function test_removed_translations_become_obsolete_and_revival_requires_review_without_mutation(): void {
        $this->writeSource('shelf.neon', "shelf:\n    title: Read\n    subtitle: Learn\n");
        $po = Translations::create('library', 'cs_CZ');
        $title = Translation::create('shelf.title', 'Read');
        $title->translate('Čtěte');
        $subtitle = Translation::create('shelf.subtitle', 'Learn');
        $subtitle->translate('Učte se');
        $po->add($title)->add($subtitle);
        $this->writePo('cs_CZ', $po);
        $compiler = $this->compiler($this->config(['en_US', 'cs_CZ']));
        $compiler->compile();
        $this->writeSource('shelf.neon', "shelf:\n    title: Read\n");
        $compiler->compile();
        $obsolete = (new PoLoader())->loadFile($this->localePath('cs_CZ', 'po'))->find('shelf.subtitle', 'Learn');
        self::assertNotNull($obsolete);
        self::assertTrue($obsolete->isDisabled());
        self::assertSame('Učte se', $obsolete->getTranslation());
        self::assertNull((new MoLoader())->loadFile($this->localePath('cs_CZ', 'mo'))->find('shelf.subtitle', 'Learn'));
        $before = $this->artifactBytes();
        $this->writeSource('shelf.neon', "shelf:\n    title: Read\n    subtitle: Learn\n");
        try {
            $compiler->compile();
            self::fail('Revived translator copy must be reviewed before publication.');
        } catch (RuntimeException) {
            self::assertSame($before, $this->artifactBytes());
        }
    }

    public function test_incomplete_initial_locale_does_not_publish_even_pot_or_source_po(): void {
        $this->writeSource('shelf.neon', "shelf:\n    title: Read\n");
        try {
            $this->compiler($this->config(['en_US', 'cs_CZ']))->compile();
            self::fail('Missing translations must prevent initial publication.');
        } catch (RuntimeException) {
            self::assertSame([], $this->artifactBytes());
        }
    }

    public function test_missing_locale_specific_plural_form_blocks_publication(): void {
        $this->writeSource('shelf.neon', "shelf:\n    books:\n        one: '%{count} book'\n        plural: '%{count} books'\n");
        $po = Translations::create('library', 'cs_CZ');
        $entry = Translation::create('shelf.books', '%{count} book');
        $entry->setPlural('%{count} books')->translate('%{count} kniha')->translatePlural('%{count} knihy');
        $po->add($entry);
        $this->writePo('cs_CZ', $po);
        $before = $this->artifactBytes();
        try {
            $this->compiler($this->config(['en_US', 'cs_CZ']))->compile();
            self::fail('Every locale-specific plural form must be translated.');
        } catch (RuntimeException) {
            self::assertSame($before, $this->artifactBytes());
        }
    }

    public function test_staging_failure_does_not_delete_or_replace_preexisting_outputs(): void {
        $this->writeSource('shelf.neon', "shelf:\n    title: First edition\n");
        $config = $this->config();
        $compiler = $this->compiler($config);
        $compiler->compile();
        $cache = (string) file_get_contents($config->cacheFile);
        unlink($config->cacheFile);
        mkdir($config->cacheFile);
        $before = $this->artifactBytes();
        $this->writeSource('shelf.neon', "shelf:\n    title: Second edition\n");
        try {
            $compiler->compile();
            self::fail('A directory at an output path must block publication.');
        } catch (RuntimeException) {
            self::assertSame($before, $this->artifactBytes());
            self::assertDirectoryExists($config->cacheFile);
        }
        rmdir($config->cacheFile);
        file_put_contents($config->cacheFile, $cache);
        $compiler->compile();
        self::assertSame('Second edition', (new TextCatalog(new TextCatalogLoader('/unused'), $config->cacheFile, true))->text('shelf.title'));
    }

    public function test_aliased_output_paths_are_rejected_before_any_replacement(): void {
        $this->writeSource('shelf.neon', "shelf:\n    title: Read\n");
        $this->compiler($this->config())->compile();
        $before = $this->artifactBytes();
        $config = $this->config(potFile: $this->temporaryDirectory . '/cache/../cache/catalog.php');
        try {
            $this->compiler($config)->compile();
            self::fail('Outputs resolving to the same file must not overwrite one another.');
        } catch (RuntimeException) {
            self::assertSame($before, $this->artifactBytes());
        }
    }

    private function canonicalize(mixed $value): string {
        $flags = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;
        if ($value instanceof stdClass) {
            $members = (array) $value;
            ksort($members, SORT_STRING);
            $encoded = [];
            foreach ($members as $key => $member) {
                $encoded[] = json_encode((string) $key, $flags) . ':' . $this->canonicalize($member);
            }
            return '{' . implode(',', $encoded) . '}';
        }
        if (is_array($value)) {
            return '[' . implode(',', array_map($this->canonicalize(...), $value)) . ']';
        }
        return json_encode($value, $flags);
    }

    /** @return list<string> Sorted entry names of the frontend directory (or one of its subdirectories). */
    private function frontendFiles(string $subdirectory = ''): array {
        $directory = $this->temporaryDirectory . '/frontend' . ($subdirectory === '' ? '' : '/' . $subdirectory);
        $names = array_values(array_filter(
            (array) scandir($directory),
            static fn (mixed $name): bool => is_string($name) && ! in_array($name, ['.', '..', 'catalog.build.lock'], true),
        ));
        sort($names, SORT_STRING);
        return $names;
    }

    private function writeCzechPo(string $locale = 'cs_CZ'): void {
        $po = Translations::create('library', $locale);
        $po->getHeaders()->setPluralForm(3, '(n == 1) ? 0 : (n >= 2 && n <= 4) ? 1 : 2');
        $title = Translation::create('game.title', 'Play');
        $title->translate('Hrát');
        $count = Translation::create('game.count', '%{count} game');
        $count->setPlural('%{count} games')->translate('%{count} hra')->translatePlural('%{count} hry', '%{count} her');
        $cart = Translation::create('shop.cart', 'Cart');
        $cart->translate('Košík');
        $po->add($title)->add($count)->add($cart);
        $this->writePo($locale, $po);
    }

    private function writeSource(string $relativePath, string $contents): void {
        $path = $this->temporaryDirectory . '/texts/' . $relativePath;
        if ( ! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, $contents);
    }

    private function loader(): TextCatalogLoader {
        return new TextCatalogLoader($this->temporaryDirectory . '/texts');
    }

    /** @param non-empty-list<non-empty-string> $locales */
    private function config(array $locales = ['en_US'], string $sourceLocale = 'en_US', bool $frontend = true, ?string $potFile = null): CatalogConfig {
        return new CatalogConfig(
            sourceDirectory: $this->temporaryDirectory . '/texts',
            cacheFile: $this->temporaryDirectory . '/cache/catalog.php',
            languageDirectory: $this->temporaryDirectory . '/languages',
            sourceRoot: $this->temporaryDirectory,
            domain: 'library',
            locales: $locales,
            sourceLocale: $sourceLocale,
            frontendDirectory: $frontend ? $this->temporaryDirectory . '/frontend' : null,
            potFile: $potFile,
        );
    }

    private function compiler(CatalogConfig $config): TextCatalogCompiler {
        return new TextCatalogCompiler($this->loader(), $config);
    }

    private function localePath(string $locale, string $extension): string {
        return $this->temporaryDirectory . '/languages/' . $locale . '/LC_MESSAGES/library.' . $extension;
    }

    private function writePo(string $locale, Translations $translations): void {
        $path = $this->localePath($locale, 'po');
        if ( ! is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        (new PoGenerator())->generateFile($translations, $path);
    }

    /** @return array<string, string> */
    private function artifactBytes(): array {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->temporaryDirectory, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && in_array($file->getExtension(), ['php', 'pot', 'po', 'mo', 'ts', 'json'], true)) {
                $files[$file->getPathname()] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files, SORT_STRING);
        return $files;
    }

    /** @return array<string, int> */
    private function artifactMtimes(): array {
        clearstatcache();
        $mtimes = [];
        foreach (array_keys($this->artifactBytes()) as $path) {
            $mtimes[$path] = (int) filemtime($path);
        }
        return $mtimes;
    }

    /** @return array<string, int> */
    private function artifactInodes(): array {
        clearstatcache();
        $inodes = [];
        foreach (array_keys($this->artifactBytes()) as $path) {
            $inodes[$path] = (int) fileinode($path);
        }
        return $inodes;
    }

    /** @return list<string> Staging, backup and moved-aside files left behind by publication. */
    private function leftoverTemporaryFiles(): array {
        $leftovers = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->temporaryDirectory, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && in_array($file->getExtension(), ['tmp', 'bak', 'old'], true)) {
                $leftovers[] = $file->getPathname();
            }
        }
        sort($leftovers, SORT_STRING);
        return $leftovers;
    }
}
