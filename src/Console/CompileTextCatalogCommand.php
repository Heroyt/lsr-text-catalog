<?php

declare(strict_types=1);

namespace Lsr\TextCatalog\Console;

use InvalidArgumentException;
use Lsr\TextCatalog\TextCatalogCompiler;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'texts:cache:compile', description: 'Compile the configured text catalog and gettext artifacts.')]
final class CompileTextCatalogCommand extends Command
{
    public function __construct(private readonly TextCatalogCompiler $compiler) {
        parent::__construct();
    }

    protected function configure(): void {
        $this->addOption('check', null, InputOption::VALUE_NONE, 'Compile and validate in memory and write nothing (for CI).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int {
        $check = $input->getOption('check') === true;
        try {
            $result = $check ? $this->compiler->check() : $this->compiler->compile();
        } catch (InvalidArgumentException | RuntimeException $exception) {
            $output->writeln('<error>' . OutputFormatter::escape($exception->getMessage()) . '</error>');
            return Command::FAILURE;
        }

        foreach ($result->missingPluralForms as $context => $categories) {
            $output->writeln(sprintf(
                '<comment>Warning: plural entry %s has no %s form; the source locale uses its plural form instead.</comment>',
                OutputFormatter::escape($context),
                implode(', ', $categories),
            ));
        }

        if ($check) {
            $output->writeln(sprintf('Checked %d text catalog entries; nothing was written.', count($result->definition->texts)));
            foreach ($result->outdatedFiles as $path) {
                if (str_ends_with($path, '.po')) {
                    $output->writeln('<comment>A compile would update ' . OutputFormatter::escape($path) . '</comment>');
                }
            }
            return Command::SUCCESS;
        }
        $output->writeln(sprintf('Compiled %d text catalog entries.', count($result->definition->texts)));
        foreach ($result->staleCleanupFailures as $path) {
            $output->writeln('<comment>Warning: unable to remove stale text catalog artifact: ' . OutputFormatter::escape($path) . '</comment>');
        }
        return Command::SUCCESS;
    }
}
