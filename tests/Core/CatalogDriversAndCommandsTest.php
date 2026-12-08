<?php

declare(strict_types=1);

namespace Tests\Core;

use FilesystemIterator;
use Gettext\Generator\PoGenerator;
use Gettext\Loader\PoLoader;
use Gettext\Translation;
use Lsr\TextCatalog\CatalogConfig;
use Lsr\TextCatalog\Console\AddTextCatalogLocaleCommand;
use Lsr\TextCatalog\Console\CompileTextCatalogCommand;
use Lsr\TextCatalog\Console\TextCatalogStatusCommand;
use Lsr\TextCatalog\TextCatalog;
use Lsr\TextCatalog\TextCatalogCompiler;
use Lsr\TextCatalog\TextCatalogLoader;
use Lsr\TextCatalog\Translation\TextTranslator;
use Lsr\Translations\GettextEnvironment;
use Lsr\Translations\GettextTranslator;
use Lsr\Translations\Localization;
use Lsr\Translations\Php\PhpCatalogEnvironment;
use Lsr\Translations\Php\PhpTranslator;
use Lsr\Translations\SupportedLanguages;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;
use Symfony\Component\Console\Tester\CommandTester;
use Tests\Support\StripTagsSanitizer;

/** The compiled catalog through both lsr/translations drivers, and the locale and CI commands. */
final class CatalogDriversAndCommandsTest extends TestCase
{
    private string $directory;
    private string $domain;
    /** @var array<string, false|string> */
    private array $environment = [];
    private string|false $locale;

    protected function setUp(): void {
        $this->directory = sys_get_temp_dir() . '/lsr-catalog-drivers-' . bin2hex(random_bytes(8));
        // Unique per test: native gettext caches catalogs per domain for the whole process.
        $this->domain = 'catalog_' . bin2hex(random_bytes(4));
        mkdir($this->directory . '/copy', 0777, true);
        file_put_contents($this->directory . '/copy/shop.neon', <<<'NEON'
shop:
    title: 'Welcome %{name}'
    cart:
        one: '%{count} item'
        plural: '%{count} items'
    notice:
        html: '<strong>%{name}</strong> is back'
NEON);
        foreach (['LANGUAGE', 'LANG', 'LC_ALL'] as $name) {
            $this->environment[$name] = getenv($name);
        }
        $this->locale = setlocale(LC_ALL, '0');
    }

    protected function tearDown(): void {
        foreach ($this->environment as $name => $value) {
            putenv($value === false ? $name : $name . '=' . $value);
        }
        if ($this->locale !== false) {
            setlocale(LC_ALL, $this->locale);
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $file) {
            assert($file instanceof SplFileInfo);
            $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
        }
        rmdir($this->directory);
    }

    /** @return iterable<string, array{string}> */
    public static function drivers(): iterable {
        yield 'native' => ['native'];
        yield 'php' => ['php'];
    }

    #[DataProvider('drivers')]
    public function test_compiled_catalog_renders_identically_through_both_drivers(string $driver): void {
        $this->compiler(['en_US'])->addLocale('cs_CZ');
        $this->translate('cs_CZ', [
            'shop.title' => 'Vítejte %{name}',
            'shop.cart' => ['%{count} položka', '%{count} položky', '%{count} položek'],
            'shop.notice' => '<em>%{name}</em> je zpět',
        ]);
        $this->compiler(['en_US', 'cs_CZ'])->compile();
        self::assertFileExists($this->localePath('cs_CZ', 'php'));
        self::assertFileExists($this->localePath('en_US', 'php'));

        [$localization, $translator] = $this->runtime($driver);

        self::assertSame('Welcome Ada', $translator->langText('shop.title', format: ['name' => 'Ada']));
        self::assertSame('2 items', $translator->langText('shop.cart.one', 'shop.cart.plural', 2, ['count' => 2]));
        $localization->setLocale('cs');
        self::assertSame('Vítejte Ada', $translator->langText('shop.title', format: ['name' => 'Ada']));
        self::assertSame('1 položka', $translator->langText('shop.cart.one', 'shop.cart.plural', 1, ['count' => 1]));
        self::assertSame('3 položky', $translator->langText('shop.cart.one', 'shop.cart.plural', 3, ['count' => 3]));
        self::assertSame('5 položek', $translator->langText('shop.cart.one', 'shop.cart.plural', 5, ['count' => 5]));
        self::assertSame('<em>Ada</em> je zpět', $translator->langHtmlText('shop.notice', ['name' => '<b>Ada</b>']));
        $localization->setLocale('en');
        self::assertSame('Welcome Ada', $translator->langText('shop.title', format: ['name' => 'Ada']));
    }

    /** @return iterable<string, array{string, non-empty-string, string, array<int, string>}> */
    public static function sourcePlurals(): iterable {
        $czech = "        one: '%{count} stránka'\n        few: '%{count} stránky'\n        plural: '%{count} stránek'\n";
        $czechCounts = [1 => '1 stránka', 2 => '2 stránky', 4 => '4 stránky', 5 => '5 stránek', 0 => '0 stránek'];
        $slovenian = "        one: '%{count} datoteka'\n        two: '%{count} datoteki'\n        few: '%{count} datoteke'\n        plural: '%{count} datotek'\n";
        $slovenianCounts = [
            1 => '1 datoteka', 2 => '2 datoteki', 3 => '3 datoteke', 5 => '5 datotek',
            0 => '0 datotek', 101 => '101 datoteka', 102 => '102 datoteki', 104 => '104 datoteke',
        ];
        foreach (['native', 'php'] as $driver) {
            yield 'Czech source, ' . $driver => [$driver, 'cs_CZ', $czech, $czechCounts];
            yield 'Slovenian source, ' . $driver => [$driver, 'sl_SI', $slovenian, $slovenianCounts];
        }
    }

    /**
     * @param non-empty-string $locale
     * @param array<int, string> $expected Rendered text by count.
     */
    #[DataProvider('sourcePlurals')]
    public function test_source_plural_categories_render_through_both_drivers(string $driver, string $locale, string $forms, array $expected): void {
        file_put_contents($this->directory . '/copy/shop.neon', "shop:\n    files:\n" . $forms);
        $this->compiler([$locale], $locale)->compile();

        [, $translator] = $this->runtime($driver, $locale);

        foreach ($expected as $count => $text) {
            self::assertSame($text, $translator->langText('shop.files.one', 'shop.files.plural', $count, ['count' => $count]));
        }
    }

    public function test_check_validates_without_writing_and_lists_po_files_a_compile_would_update(): void {
        $command = new CommandTester(new CompileTextCatalogCommand($this->compiler(['en_US'])));

        self::assertSame(0, $command->execute(['--check' => true]));
        self::assertSame([], $this->files());
        self::assertStringContainsString('Checked 4 text catalog entries; nothing was written.', $command->getDisplay());
        self::assertStringContainsString('A compile would update ' . $this->localePath('en_US', 'po'), $command->getDisplay());

        $this->compiler(['en_US'])->compile();
        $before = $this->files();
        self::assertSame([], $this->compiler(['en_US'])->check()->outdatedFiles);
        file_put_contents($this->directory . '/copy/shop.neon', "shop:\n    title: 'Hello %{name}'\n");
        $result = $this->compiler(['en_US'])->check();
        self::assertFalse($result->published);
        self::assertContains($this->localePath('en_US', 'po'), $result->outdatedFiles);
        self::assertSame($before, $this->files());

        // A missing translation fails the check, still without writing.
        $this->compiler(['en_US'])->addLocale('cs_CZ');
        $before = $this->files();
        $failing = new CommandTester(new CompileTextCatalogCommand($this->compiler(['en_US', 'cs_CZ'])));
        self::assertSame(1, $failing->execute(['--check' => true]));
        self::assertStringContainsString('cs_CZ: missing text catalog translation "shop.title"', $failing->getDisplay());
        self::assertSame($before, $this->files());
    }

    public function test_locale_add_writes_an_untranslated_po_from_the_current_source_and_refuses_overwrites(): void {
        $command = new CommandTester(new AddTextCatalogLocaleCommand($this->compiler(['en_US'])));

        self::assertSame(0, $command->execute(['locale' => 'cs_CZ']));
        self::assertStringContainsString('Created ' . $this->localePath('cs_CZ', 'po') . '.', $command->getDisplay());
        $po = new PoLoader()->loadFile($this->localePath('cs_CZ', 'po'));
        self::assertSame([3, '(n == 1) ? 0 : ((n >= 2 && n <= 4) ? 1 : 2)'], $po->getHeaders()->getPluralForm());
        self::assertSame('cs_CZ', $po->getHeaders()->getLanguage());
        self::assertCount(3, $po);
        self::assertSame('%{count} items', $po->find('shop.cart', '%{count} item')?->getPlural());
        self::assertFalse($po->find('shop.title', 'Welcome %{name}')?->isTranslated());
        // Nothing else is published.
        self::assertSame([$this->localePath('cs_CZ', 'po')], array_keys($this->files()));

        self::assertSame(1, $command->execute(['locale' => 'cs_CZ']));
        self::assertStringContainsString('cs_CZ: the PO file already exists', $command->getDisplay());
        self::assertSame(1, $command->execute(['locale' => 'en_US']));
        self::assertStringContainsString('en_US is the source locale', $command->getDisplay());
        self::assertSame(1, $command->execute(['locale' => '../evil']));
    }

    public function test_status_reports_configured_and_prepared_locales(): void {
        $compiler = $this->compiler(['en_US', 'cs_CZ']);
        $compiler->addLocale('cs_CZ');
        $compiler->addLocale('de_DE');
        $this->translate('cs_CZ', ['shop.title' => 'Vítejte %{name}', 'shop.cart' => ['%{count} položka', '', '']]);
        $po = new PoLoader()->loadFile($this->localePath('de_DE', 'po'));
        $po->find('shop.title', 'Welcome %{name}')?->translate('Willkommen %{name}')->getFlags()->add('fuzzy');
        new PoGenerator()->generateFile($po, $this->localePath('de_DE', 'po'));

        $statistics = [];
        foreach ($compiler->statistics() as $locale) {
            $statistics[$locale->locale] = [$locale->configured, $locale->total, $locale->translated, $locale->fuzzy, $locale->missing, $locale->obsolete];
        }
        self::assertSame([
            'en_US' => [true, 3, 3, 0, 0, 0],
            'cs_CZ' => [true, 3, 1, 0, 2, 0],
            'de_DE' => [false, 3, 0, 1, 2, 0],
        ], $statistics);

        $command = new CommandTester(new TextCatalogStatusCommand($compiler));
        self::assertSame(0, $command->execute([]));
        self::assertMatchesRegularExpression('/cs_CZ\s+\|\s+yes\s+\|\s+3\s+\|\s+1\s+\|\s+0\s+\|\s+2\s+\|\s+0\s+\|\s+33\.3 %/', $command->getDisplay());
        self::assertMatchesRegularExpression('/de_DE\s+\|\s+prepared/', $command->getDisplay());
        self::assertSame([], array_filter(array_keys($this->files()), static fn (string $path): bool => str_ends_with($path, '.mo')));
    }

    /** @param non-empty-list<non-empty-string> $locales */
    private function compiler(array $locales, string $sourceLocale = 'en_US'): TextCatalogCompiler {
        return new TextCatalogCompiler(
            new TextCatalogLoader($this->directory . '/copy'),
            new CatalogConfig(
                sourceDirectory: $this->directory . '/copy',
                cacheFile: $this->directory . '/cache/catalog.php',
                languageDirectory: $this->directory . '/languages',
                sourceRoot: $this->directory,
                domain: $this->domain,
                locales: $locales,
                sourceLocale: $sourceLocale,
            ),
        );
    }

    /** @param array<string, string|list<string>> $translations Context => translation or plural forms. */
    private function translate(string $locale, array $translations): void {
        $po = new PoLoader()->loadFile($this->localePath($locale, 'po'));
        foreach ($po as $entry) {
            assert($entry instanceof Translation);
            $translation = $translations[(string) $entry->getContext()] ?? null;
            if (is_array($translation)) {
                $entry->translate($translation[0])->translatePlural(...array_slice($translation, 1));
            } elseif ($translation !== null) {
                $entry->translate($translation);
            }
        }
        new PoGenerator()->generateFile($po, $this->localePath($locale, 'po'));
    }

    /** @return array{Localization, TextTranslator} */
    private function runtime(string $driver, string $defaultLocale = 'en_US'): array {
        $languages = new SupportedLanguages(['en_US', 'cs_CZ', 'sl_SI']);
        $catalog = new TextCatalog(new TextCatalogLoader($this->directory . '/copy'), $this->directory . '/cache/catalog.php', true);
        $languageDirectory = $this->directory . '/languages';
        if ($driver === 'native') {
            $systemLocale = $defaultLocale === 'en_US' ? 'cs_CZ' : $defaultLocale;
            if ( ! extension_loaded('gettext') || setlocale(LC_MESSAGES, $systemLocale . '.UTF-8', $systemLocale) === false) {
                self::markTestSkipped('The native driver needs ext-gettext and the ' . $systemLocale . ' locale.');
            }
            $localization = new Localization($languages, new GettextEnvironment($this->domain, $languageDirectory), $defaultLocale);
            return [$localization, new TextTranslator($catalog, new GettextTranslator($this->domain), $this->domain, new StripTagsSanitizer())];
        }
        $environment = new PhpCatalogEnvironment($this->domain, $languageDirectory);
        return [
            new Localization($languages, $environment, $defaultLocale),
            new TextTranslator($catalog, new PhpTranslator($environment, $this->domain), $this->domain, new StripTagsSanitizer()),
        ];
    }

    private function localePath(string $locale, string $extension): string {
        return $this->directory . '/languages/' . $locale . '/LC_MESSAGES/' . $this->domain . '.' . $extension;
    }

    /** @return array<string, string> Generated and translator files (not the NEON sources). */
    private function files(): array {
        $files = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($this->directory, FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            assert($file instanceof SplFileInfo);
            if ($file->isFile() && in_array($file->getExtension(), ['php', 'pot', 'po', 'mo', 'ts', 'json'], true)) {
                $files[$file->getPathname()] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($files, SORT_STRING);
        return $files;
    }
}
