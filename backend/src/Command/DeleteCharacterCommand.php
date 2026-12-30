<?php

declare(strict_types=1);

namespace App\Command;

use App\Service\CharacterDeletion;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(
    name: 'app:character:delete',
    description: 'Supprimer définitivement des personnages et leurs dépendances.'
)]
final class DeleteCharacterCommand extends Command
{
    public function __construct(
        private readonly CharacterDeletion $deletion,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument(
                'ids',
                InputArgument::IS_ARRAY | InputArgument::OPTIONAL,
                'Identifiants des personnages'
            )
            ->addOption(
                'list',
                null,
                InputOption::VALUE_NONE,
                'Lister les personnages'
            )
            ->addOption(
                'apply',
                null,
                InputOption::VALUE_NONE,
                'Appliquer définitivement la suppression'
            );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output,
    ): int {
        $io = new SymfonyStyle($input, $output);

        try {
            $arguments = $input->getArgument('ids');
            $apply = $input->getOption('apply');
            $characters = $this->deletion->listCharacters();

            if ($input->getOption('list')) {
                if ($apply || $arguments !== []) {
                    $io->error('--list doit être utilisé seul.');

                    return Command::INVALID;
                }

                $this->displayCharacters($io, $characters);

                return Command::SUCCESS;
            }

            if ($arguments === []) {
                $io->error('Indiquez les ID des personnages ou utilisez --list.');

                return Command::INVALID;
            }

            $ids = [];

            foreach ($arguments as $argument) {
                $id = filter_var(
                    $argument,
                    FILTER_VALIDATE_INT,
                    ['options' => ['min_range' => 1]]
                );

                if ($id === false) {
                    $io->error(sprintf('ID invalide : %s', $argument));

                    return Command::INVALID;
                }

                $ids[] = $id;
            }

            $ids = array_values(array_unique($ids));
            sort($ids);

            $selected = array_filter(
                $characters,
                static fn (array $character): bool =>
                    in_array((int) $character['id'], $ids, true)
            );

            if (count($selected) !== count($ids)) {
                $io->error('Un ou plusieurs personnages sont introuvables.');

                return Command::FAILURE;
            }

            $io->title('Personnages sélectionnés');
            $this->displayCharacters($io, $selected);

            $io->section('Simulation de suppression');

            $report = $this->deletion->delete($ids);
            $this->displayReport($io, $report);

            if (!$apply) {
                $io->success(
                    'Simulation terminée. Aucune suppression enregistrée.'
                );

                $io->note('Utilisez --apply pour supprimer définitivement.');

                return Command::SUCCESS;
            }

            if (!$input->isInteractive()) {
                $io->error('Une confirmation interactive est obligatoire.');

                return Command::FAILURE;
            }

            $io->warning(
                'Cette opération est définitive. Vérifiez votre sauvegarde.'
            );

            $confirmation = $io->ask(
                'Tapez SUPPRIMER pour confirmer'
            );

            if ($confirmation !== 'SUPPRIMER') {
                $io->note('Suppression annulée.');

                return Command::SUCCESS;
            }

            $report = $this->deletion->delete($ids, true);

            $this->displayReport($io, $report);

            $io->success(sprintf(
                '%d personnage(s) supprimé(s).',
                count($ids)
            ));

            return Command::SUCCESS;
        } catch (\Throwable $exception) {
            $io->error($exception->getMessage());

            return Command::FAILURE;
        }
    }

    private function displayCharacters(
        SymfonyStyle $io,
        array $characters,
    ): void {
        $rows = [];

        foreach ($characters as $character) {
            $rows[] = [
                $character['id'],
                $character['name'],
                $character['player_name'] ?? '-',
                $character['type'],
                $character['campaign'],
            ];
        }

        $io->table(
            ['ID', 'Personnage', 'Joueur', 'Type', 'Campagne'],
            $rows
        );
    }

    private function displayReport(
        SymfonyStyle $io,
        array $report,
    ): void {
        $rows = [];

        foreach ($report as $id => $operations) {
            foreach ($operations as $operation => $count) {
                $rows[] = [$id, $operation, $count];
            }
        }

        $io->table(
            ['Personnage', 'Opération', 'Nombre'],
            $rows
        );
    }
}
