<?php

declare(strict_types=1);

namespace Lsr\TextCatalog\Console;

use InvalidArgumentException;
use Lsr\TextCatalog\TextCatalogCompiler;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'texts:status', description: 'Show the translation completeness of every configured and prepared locale.')]
final class TextCatalogStatusCommand extends Command
{
    public function __construct(private readonly TextCatalogCompiler $compiler) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        try {
            $statistics = $this->compiler->statistics();
        } catch (InvalidArgumentException | RuntimeException $exception) {
            $output->writeln('<error>' . OutputFormatter::escape($exception->getMessage()) . '</error>');
            return Command::FAILURE;
        }
        $table = new Table($output);
        $table->setHeaders(['Locale', 'Compiled', 'Entries', 'Translated', 'Fuzzy', 'Missing', 'Obsolete', 'Complete']);
        foreach ($statistics as $locale) {
            $table->addRow([
                $locale->locale,
                $locale->configured ? 'yes' : 'prepared',
                $locale->total,
                $locale->translated,
                $locale->fuzzy,
                $locale->missing,
                $locale->obsolete,
                sprintf('%.1f %%', floor($locale->completion() * 10) / 10),
            ]);
        }
        $table->render();
        return Command::SUCCESS;
    }
}
