<?php

namespace App\Command;

use App\Sync\Message\StartSync;
use App\Sync\ShopSyncs;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Completion\CompletionInput;
use Symfony\Component\Console\Completion\CompletionSuggestions;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsCommand(name: 'app:sync', description: 'Start a sync run for a shop; the messenger worker processes its batches')]
final class SyncCommand extends Command
{
    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly ShopSyncs $syncs,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('source', InputArgument::REQUIRED, 'One of: '.implode(', ', $this->syncs->getSources()));
    }

    public function complete(CompletionInput $input, CompletionSuggestions $suggestions): void
    {
        if ($input->mustSuggestArgumentValuesFor('source')) {
            $suggestions->suggestValues($this->syncs->getSources());
        }
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $source = $input->getArgument('source');
        $this->syncs->get($source); // fails with the list of known sources

        $this->bus->dispatch(new StartSync($source));

        (new SymfonyStyle($input, $output))->success(sprintf('Started a %s sync run (an unfinished one was superseded). Run `messenger:consume async` if no worker is running.', $source));

        return Command::SUCCESS;
    }
}
