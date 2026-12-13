<?php

declare(strict_types=1);
namespace App\Command;

use App\Service\SpellEffect2014Importer;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\{InputInterface, InputOption};
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'app:import-spell-effects-2014', description: 'Import des effets officiels 2014 ; simulation par défaut.')]
final class ImportSpellEffects2014Command extends Command
{
    public function __construct(private readonly SpellEffect2014Importer $importer) { parent::__construct(); }
    protected function configure(): void
    {
        $this->addOption('file', null, InputOption::VALUE_REQUIRED, 'Fichier JSON')->addOption('dry-run', null, InputOption::VALUE_NONE, 'Simulation')->addOption('apply', null, InputOption::VALUE_NONE, 'Autoriser les écritures');
    }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $file = $input->getOption('file');
            if (!is_string($file) || !is_readable($file) || !is_file($file)) throw new \InvalidArgumentException('Fichier JSON requis et lisible.');
            if ($input->getOption('apply') && $input->getOption('dry-run')) throw new \InvalidArgumentException('Options incompatibles.');
            $document = json_decode((string)file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($document)) throw new \InvalidArgumentException('Document invalide.');
            $report = $this->importer->run($document, (bool)$input->getOption('apply'));
            $report['mode'] = $input->getOption('apply') ? 'apply' : 'dry-run';
            $output->writeln(json_encode($report, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR), OutputInterface::OUTPUT_RAW);
            return $report['errors'] ? Command::FAILURE : Command::SUCCESS;
        } catch (\Throwable $e) { $output->writeln($e->getMessage(), OutputInterface::OUTPUT_RAW); return Command::FAILURE; }
    }
}
