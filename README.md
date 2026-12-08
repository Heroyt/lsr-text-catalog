# LSR Text Catalog

`lsr/text-catalog` provides standalone NEON source-copy loading, source lookup, gettext compilation, and optional Nette/Symfony Console integration. Namespace: `Lsr\TextCatalog\`.

The independently versioned [JavaScript package](https://github.com/Heroyt/lsr-text-catalog-js) provides optional Vue/gettext helpers and Vite integration.

## Installation

Install with Composer from [Packagist](https://packagist.org/packages/lsr/text-catalog):

```sh
composer require lsr/text-catalog
```

The standard Packagist installation needs no custom Composer repository. To use the optional Vue/Vite integration, install the independently versioned [`lsr-text-catalog`](https://www.npmjs.com/package/lsr-text-catalog) npm package as well.

**Upgrading to 0.5:** plural groups may declare the CLDR forms `zero`, `two`, `few` and `many` next to `one`/`plural`; existing catalogs compile unchanged. A source locale whose plural rule has more categories than `one`/`other` (Czech, Polish, Slovenian, …) now fills its PO, MO and PHP catalogs per category and always gets the CLDR `Plural-Forms` header; compilation warns about each plural group that lacks a form the source locale uses (for a Czech source, add the `few` leaves it names). Frontend modules of such a source gain `sourcePlurals`: upgrade `lsr-text-catalog` npm to `0.3` to render them, `0.2` keeps the `one`/`plural` fallback. Compiled caches and the manifest's `plurals` list every declared form, so recompile after upgrading.

**Upgrading to 0.4:** with `lsr/translations` installed (now `^0.2`; `<0.2` conflicts), every compile also writes `<languageDirectory>/<locale>/LC_MESSAGES/<domain>.php`, the catalog of the `php` driver; ignore it like the MO files. A target PO whose `Plural-Forms` declares another number of forms than CLDR now fails compilation, because the `php` driver could not follow it. In Laravel, `TextTranslator` is a scoped binding.

**Upgrading to 0.3:** frontend artifacts move to format 2 (per-group/per-locale lazy modules), readable only by `lsr-text-catalog` npm `0.2`. Upgrade both packages together and regenerate; PHP-only consumers are unaffected. Application steps are in the npm package's [upgrade guide](https://github.com/Heroyt/lsr-text-catalog-js#upgrading-from-01-artifact-format-1).

## Requirements

- PHP `>=8.5`, `ext-dom`, `ext-libxml`, `nette/neon ^3.4`, `gettext/gettext ^5.7`, and `gettext/languages ^2.12` (the CLDR plural rules).
- No mandatory LSR framework, container, native gettext, Node, Vue, Redis, or application bootstrap dependency.
- Optional DI: install `nette/di ^3.2`.
- Optional command: install `symfony/console ^7.4 || ^8.0`; `lsr/console ^0.2` can discover the registered service.
- Optional translation adapter: install [`lsr/translations ^0.2`](https://github.com/Heroyt/lsr-translations) with its `native` (`ext-gettext`) or `php` driver; the application, its framework adapter or `lsr/translations` configures locale, domain binding and encoding.
- Optional Laravel integration: `laravel/framework ^12.0 || ^13.0`; older Laravel versions conflict.

For local package development, use a Composer `path` repository with `options.symlink: true` and an explicit development version constraint. Consumer applications should normally use released packages rather than local links.

## Standalone compilation

```php
use Lsr\TextCatalog\CatalogConfig;
use Lsr\TextCatalog\TextCatalog;
use Lsr\TextCatalog\TextCatalogCompiler;
use Lsr\TextCatalog\TextCatalogLoader;

$root = __DIR__;
$config = new CatalogConfig(
    sourceDirectory: $root . '/copy',
    cacheFile: $root . '/var/catalog.php',
    languageDirectory: $root . '/languages',
    sourceRoot: $root,
    domain: 'example',
    locales: ['en_US'], // bootstrap with the source locale; add target locales after preparing their PO files
    sourceLocale: 'en_US',
    frontendDirectory: $root . '/generated', // null for PHP-only consumers
    // potFile: $root . '/languages/example.pot', // this is the default
);
$loader = new TextCatalogLoader($config->sourceDirectory);
$result = new TextCatalogCompiler($loader, $config)->compile();

$catalog = new TextCatalog($loader, $config->cacheFile, useCompiledCache: true);
echo $catalog->text('example.title');
```

A source file such as `copy/example.neon`:

```neon
example:
    title: 'Welcome %{name}'
    count:
        one: '%{count} item'
        plural: '%{count} items'
    rich:
        html: '<strong>%{name}</strong>'
```

Keys combine the relative directory/file namespace with nested NEON keys. Directory names and file basenames use camelCase; each file contains exactly one root matching its basename (`example.neon` → `example`). Source text is nonempty and validated; rich text requires an explicit `html` leaf. A mapping with a `one` or `plural` leaf is a plural group: `one` (the gettext msgid) and `plural` (the msgid_plural and the CLDR `other` category) are required, the CLDR categories `zero`, `two`, `few` and `many` are optional, and every form uses the same placeholders. `html`, `one`, and `plural` are structural names, not ordinary nested key segments; a plural group allows no other leaves (CLDR `other` is spelled `plural`).

A source language with more plural categories declares them as leaves, for example Czech `few` for 2–4:

```neon
pages:
    count:
        one: '%{count} stránka'
        few: '%{count} stránky'
        plural: '%{count} stránek'
```

The source locale's PO, MO and PHP catalogs fill `msgstr[n]` in the order of the locale's CLDR `Plural-Forms` rule from gettext's language table (`one, few, other` for Czech, `one, two, few, other` for Slovenian), and compilation always writes that rule into the source PO. A category the group does not declare falls back to `plural`: compilation succeeds, lists the gaps in `CompilationResult::$missingPluralForms` (context → categories), and `texts:cache:compile` prints a warning per group, with `--check` too. A form the source locale never selects (`few` in an English source) fails compilation. The rules count integers, so decimal-only categories such as Czech `many` do not apply. Target locales translate every `msgstr` of their own `Plural-Forms` in the PO, as before; `TextTranslator::langText()` still takes the `.one` and `.plural` keys and gettext selects the form.

`TextCatalogDefinition` exposes `texts`, `htmlKeys`, `plurals`, and `sourceFiles`. `TextCatalog` exposes source lookup and HTML membership; it never translates, interpolates, checks freshness, or compiles during lookup. It memoizes the selected definition. Compiled PHP caches are trusted executable build output. Compile during deployment, and restart/reset application-owned service lifetimes as needed when replacing a catalog.

`CompilationResult` contains the definition and, when frontend generation is enabled, the generation digest and manifest path, plus `staleCleanupFailures` (a list of stale `texts/*.ts` paths that could not be removed; empty by default). Compilation maintains POT/PO catalogs and emits MO, PHP cache, and optional frontend artifacts. With `lsr/translations ^0.2` installed it also emits each locale's PHP catalog (`<domain>.php` next to `<domain>.mo`) for the `php` driver; its plural rule comes from CLDR, so a PO whose `Plural-Forms` count differs from CLDR fails compilation. Translation contexts are semantic keys; plural contexts are the parent key. Existing translator content is merged rather than replaced with empty translations. Every configured locale must have complete, non-fuzzy active translations, including all required plural forms, and each translation must preserve the source placeholder set. The source locale is populated from canonical NEON copy.

Bootstrap with only the source locale to generate the POT. Prepare a target locale with `addLocale('cs_CZ')` (`texts:locale:add cs_CZ`): it writes `<locale>/LC_MESSAGES/<domain>.po` with every current entry untranslated and the CLDR `Plural-Forms`, and refuses to overwrite an existing PO or to create the source locale's. Translate it, follow progress with `statistics()` (`texts:status`), then add the locale to `locales`. Missing or fuzzy translations, missing plural forms and placeholder mismatches fail compilation before any outputs are published; a failed compile does not publish a starter target PO.

`check()` (`texts:cache:compile --check`) runs the whole compilation and validation in memory and writes nothing, not even the lock file; its result has `published: false` and lists in `outdatedFiles` the outputs whose bytes differ from disk, for example committed PO files that a compile would rewrite. `statistics()` returns one `LocaleStatistics` per configured locale and per prepared locale (a PO file of the domain whose locale is not in `locales` yet): active entries, translated, fuzzy, missing and obsolete counts, and `completion()` in percent.

All content is validated and rendered before publication. Outputs are staged, the manifest is replaced last, and handled publication failures restore replaced outputs. Do not treat this as a distributed transaction across processes or machines; npm validates artifact digests and rejects an incomplete generation.

## Frontend artifact contract

With `frontendDirectory` enabled, compilation emits artifact **format 2**. Texts and translations are split per *group* (the root catalog key, i.e. the part of a key before its first `.`; a key without a dot is its own group) and per locale, so applications load only what they render:

- `catalog.ts`: `TextKey`, `HtmlTextKey`, `TextGroup`, HTML membership, locale configuration and `catalogGroups`, a map of lazy `import()` loaders for each group's source texts and per-locale translations. When the source locale has plural categories beyond `one` and `other`, it also exports `sourcePlurals`: the source locale's plural `msgstr` arrays (msgid → context → forms in `Plural-Forms` order), which `lsr-text-catalog` npm `0.3` gives to gettext so the source locale renders the same forms as PHP.
- `catalog.compiled.ts`: the same types, locale configuration, `sourcePlurals` and `catalogGroups` without source loaders, plus a declaration-only `text` macro.
- `texts/<group>.ts`: runtime source texts of one group. Keys are stored **relative to the group**: key `game.count.one` in group `game` is stored as `count.one`, and a root leaf whose key equals its group (key `title` in group `title`) is stored under the empty string `""`. Consumers re-add the group prefix (`<group>.<key>`, or just `<group>` for `""`) to recover the semantic key.
- `texts/<group>.<locale>.ts`: contextual translations of one group for one **non-source** locale. The source locale ships no translation modules because the gettext msgid already is the source text.
- `catalog.build.json`: format version **2**, configuration identity, source/HTML/plural snapshot (each plural lists the text keys of all its declared forms), SHA-256 digests of every artifact (including each group module under `artifacts.groups`) and a deterministic generation digest. It is published last as the commit marker.

Generated modules load `texts/*` through dynamic `import()` (written with `.js` specifiers that TypeScript and Vite resolve to the generated `.ts` files), so bundlers emit them as separate lazy chunks. Groups are camelCase and never contain `.`, so `<group>.ts` and `<group>.<locale>.ts` cannot collide. Locale identifiers may contain `.` and `@` (for example `sr@latin`, `de_DE.UTF-8`); they are used verbatim in file names, loader specifiers and manifest entries. Compilation fails without publishing anything when two generated `texts/` paths differ only by letter case (for example groups `fooBar` and `foobar`, or locales `cs_CZ` and `cs_cz`), because consumers may run on case-insensitive filesystems.

Publication skips every output whose existing bytes are identical (its mtime and inode stay untouched), so recompiling an unchanged catalog, or changing one group, only rewrites the affected files plus the manifest and catalog modules as needed. When a previously published file differs from the new name only by letter case (for example after renaming group `fooBar` to `foobar`), the old entry is replaced so the file carries the exact new name even on case-insensitive filesystems. After a successful publish, stale `texts/*.ts` files from removed groups or locales are deleted on a best-effort basis: only regular `.ts` files directly inside `texts/` are touched, a file that is the new generation's file under another letter case is never deleted, and a failing deletion does not fail compilation. Paths that could not be removed are returned in `CompilationResult::$staleCleanupFailures`, and `texts:cache:compile` prints a warning line per path while still exiting successfully.

Generated types import `lsr-text-catalog/types`; generated files belong to the consumer. They are ordinary TypeScript files visible to `tsc`/`vue-tsc` before Vite runs. Declaration-only compiled macros require the compiled Vite transform; they are not callable JavaScript fallbacks. Regenerate frontend artifacts when upgrading the compiler or npm package rather than hand-editing generated import paths.

Generation hashing uses recursively key-sorted JSON with compact separators and unescaped Unicode, slashes and line terminators, excluding `generation` itself. Artifact digests cover exact bytes. The npm reader accepts format 2 and rejects missing/unknown versions (including the former format 1), mismatched configuration, malformed references, tampering and mixed generations. Package versions remain independent of the artifact format.

## Optional DI and console integration

```neon
extensions:
    textCatalog: Lsr\TextCatalog\Di\TextCatalogExtension

textCatalog:
    sourceDirectory: %appDir%/copy
    cacheFile: %appDir%/var/catalog.php
    languageDirectory: %appDir%/languages
    sourceRoot: %appDir%
    domain: example
    locales: [en_US, cs_CZ]
    sourceLocale: en_US
    frontendDirectory: %appDir%/generated
    useCompiledCache: true
    command: true
    translator: true
    sanitizer: @htmlSanitizer
```

The extension registers the same config, loader, lookup and compiler services. `command: true` adds the commands **`texts:cache:compile`** (`CompileTextCatalogCommand`, with `--check`), **`texts:locale:add <locale>`** (`AddTextCatalogLocaleCommand`) and **`texts:status`** (`TextCatalogStatusCommand`). Register them with Symfony Console directly or let `lsr/console` discover them in the consumer container. The consumer owns its actual `bin/console`; the package does not bootstrap an application. Command descriptions and diagnostics require no catalog keys. Compilation errors produce a failure exit status.

`translator: true` (requires `lsr/translations`) registers `TextTranslator` as `textCatalog.translator`. It uses the container's `Lsr\Translations\MessageTranslator` service when one exists and otherwise registers a native `GettextTranslator` as `textCatalog.messageTranslator`. `sanitizer` is an optional service reference or statement for the HTML sanitizer. In LSR applications, add the catalog domain to Core's `translations.domains` and keep `languageDirectory` equal to `LANGUAGE_DIR` so Core binds the domain whenever it switches the language. Core translates with the native driver.

## Translation and HTML

`Lsr\TextCatalog\Translation\TextTranslator` is an injected adapter, not a global helper autoload. It translates through any [`lsr/translations`](https://github.com/Heroyt/lsr-translations) `MessageTranslator`:

```php
$translator = new Lsr\TextCatalog\Translation\TextTranslator(
    $catalog,
    new Lsr\Translations\GettextTranslator('example'),
    domain: 'example',
    sanitizeHtml: $applicationSanitizer,
);

$label = $translator->langText('example.title', format: ['name' => 'Ada']);
$count = $translator->langText(
    'example.count.one', 'example.count.plural', 3, ['count' => 3],
);
$html = $translator->langHtmlText('example.rich', ['name' => $untrustedName]);
```

The semantic key is the gettext context; plural keys use their parent key. The translator reads the active locale of its driver: select it with `Lsr\Translations\Localization` or a framework adapter, and bind the catalog domain to `languageDirectory` in the driver's environment (`GettextEnvironment` or `PhpCatalogEnvironment`, both have `withDomain()`). Named `%{name}` interpolation and numeric `sprintf` arguments are supported; mixed numeric/named argument sets are rejected. Plain strings remain unescaped data: use the consumer's normal escaped rendering.

HTML eligibility is checked, translation/interpolation runs, and **then** the application sanitizer processes the final output. Missing sanitizer rejects HTML calls. Source HTML validation is not a replacement for output sanitization. The package supplies no no-op sanitizer or application-specific policy. Native gettext locale/domain state is process-global: long-running applications must serialize/reset it appropriately, and threaded runtimes need the `php` driver, whose locale lives in a per-request `PhpCatalogEnvironment`.

## Laravel

Laravel 12 and 13 discover `Lsr\TextCatalog\Laravel\TextCatalogServiceProvider` automatically. Publish and adjust the configuration:

```sh
php artisan vendor:publish --tag=text-catalog-config
```

| Key | Default |
| --- | --- |
| `source_directory` | `resource_path('text-catalog')` |
| `cache_file` | `base_path('bootstrap/cache/text-catalog.php')` |
| `language_directory` | `lang_path('gettext')` |
| `source_root` | `base_path()` |
| `domain` | `catalog` |
| `locales` / `source_locale` | `['en_US']` / `en_US` |
| `frontend_directory` / `pot_file` | `null` |
| `use_compiled_cache` | `true` |
| `sanitizer` | `null`, or a container-resolvable callable class/binding |

The provider registers the catalog services and the Artisan commands:

```sh
php artisan texts:cache:compile           # compile and publish
php artisan texts:cache:compile --check   # CI: validate, write nothing
php artisan texts:locale:add de_DE        # prepare a new locale's PO
php artisan texts:status                  # completeness per locale
```

Compile during the build or deployment pipeline, not during requests. A Vite `compile()` callback can run `php artisan texts:cache:compile`.

With `lsr/translations` installed (its provider mirrors Laravel's locale into the configured driver), the provider also binds `TextTranslator` (scoped, like the translator it wraps), binds the catalog domain to `language_directory` in the environment of the configured driver (`GettextEnvironment` under `native`, `PhpCatalogEnvironment` under `php`), and adds Blade directives:

```blade
<h1>@langText('example.title', format: ['name' => $user->name])</h1>
<p>@langText('example.count.one', 'example.count.plural', $count, ['count' => $count])</p>
<div>@langHtmlText('example.rich', ['name' => $user->name])</div>
```

`@langText` escapes its output. `@langHtmlText` echoes the configured sanitizer's output raw and fails without a sanitizer. Add every target locale to both `text-catalog.locales` and `lsr-translations.supported_languages`.

## Development and verification

```sh
composer install
composer validate --strict --no-check-publish
composer phpstan
composer test
composer cs
composer cs:fix # applies formatting; composer cbf is the conventional alias
```

Coding standards are defined in [.php-cs-fixer.php](.php-cs-fixer.php), covering `src`, `tests`, and the configuration itself. PHPStan runs at level 8. Tests use synthetic catalogs, translations, directories and containers.

## Agent skill

Use the [lsr-text-catalog skill](https://github.com/Heroyt/lsr-skills/tree/master/skills/lsr-text-catalog) for source-copy ownership, compiler/build integration, translation adapters and the optional Vue/Vite companion.

```sh
npx skills add Heroyt/lsr-skills --skill lsr-text-catalog
```

The skill is guidance, not a runtime dependency; installing it does not install or publish either package.

## License and maintenance

[MIT](LICENSE), copyright (c) 2026 Tomáš Vojík. Source and issue tracking: [Heroyt/lsr-text-catalog](https://github.com/Heroyt/lsr-text-catalog). Composer manifest versions match their Git release tags; they are independent of npm versions and artifact format versions.

Packagist registration and distribution through the LSR Satis repository are separate release operations. Creating a Git tag does not publish metadata to either channel.
