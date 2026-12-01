<?php

declare(strict_types=1);

namespace Lsr\TextCatalog\Console;

use InvalidArgumentException;
use Lsr\TextCatalog\TextCatalogCompiler;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'texts:locale:add', description: 'Create the PO file of a new locale from the current source copy.')]
final class AddTextCatalogLocaleCommand extends Command
{
    public function __construct(private readonly TextCatalogCompiler $compiler) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->addArgument('locale', InputArgument::REQUIRED, 'Gettext locale, for example de_DE.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $locale = $input->getArgument('locale');
        if ( ! is_string($locale)) {
            throw new InvalidArgumentException('The locale argument must be a string.');
        }
        try {
            $path = $this->compiler->addLocale($locale);
        } catch (InvalidArgumentException | RuntimeException $exception) {
            $output->writeln('<error>' . OutputFormatter::escape($exception->getMessage()) . '</error>');
            return Command::FAILURE;
        }
        $output->writeln('Created ' . OutputFormatter::escape($path) . '.');
        $output->writeln(sprintf(
            'Translate it (texts:status shows progress), then add %s to the compiled locales.',
            OutputFormatter::escape($locale),
        ));
        return Command::SUCCESS;
    }
}
