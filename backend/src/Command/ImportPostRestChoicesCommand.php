<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\Catalogue\PostRestChoiceInstaller;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:dnd:import-post-rest-choices', description: 'Configure les choix officiels post-repos (simulation par défaut).')]
final class ImportPostRestChoicesCommand extends Command
{
    public function __construct(private readonly PostRestChoiceInstaller $installer, private readonly string $projectDir)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('apply', null, InputOption::VALUE_NONE, 'Installer les définitions et présentations absentes sans écraser les personnalisations.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        try {
            $catalogue = json_decode(file_get_contents($this->projectDir.'/data/reference/dnd-2014-post-rest-choices.json'), true, 512, JSON_THROW_ON_ERROR);
            $apply = (bool) $input->getOption('apply');
            $rows = $this->installer->install($catalogue, $apply);
            $io->table(['Clé','Action','Options'], array_map(static fn ($row) => [$row['key'],$row['action'],$row['optionCount']], $rows));
            $io->success($apply ? 'Catalogue installé.' : 'Simulation : aucune écriture.');
            return Command::SUCCESS;
        } catch (\Throwable $error) {
            $io->error($error->getMessage());
            return Command::FAILURE;
        }
    }
}
