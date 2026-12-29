<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\EquipmentPack;
use App\Entity\MagicItem;
use App\Enum\ReferenceOrigin;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(
    name: 'app:seed-equipment-packs',
    description: 'Importe les packs d’équipement D&D 2014'
)]
final class SeedEquipmentPacksCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $em
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'dry-run',
            null,
            InputOption::VALUE_NONE,
            'Vérifie les packs sans écriture'
        );
        $this->addOption(
            'file', null, InputOption::VALUE_REQUIRED,
            'Fichier JSON de packs à importer',
            dirname(__DIR__, 2).'/data/equipment-packs-2014.json'
        );
    }

    protected function execute(
        InputInterface $input,
        OutputInterface $output
    ): int {
        $dryRun = (bool) $input->getOption('dry-run');

        try {
            $path = (string) $input->getOption('file');
            if (!is_file($path) || !is_readable($path)) {
                throw new \RuntimeException('Fichier JSON inaccessible : '.$path);
            }

            $rows = json_decode(
                (string) file_get_contents($path),
                true,
                512,
                JSON_THROW_ON_ERROR
            );

            if (!is_array($rows) || !array_is_list($rows) || $rows === []) {
                throw new \RuntimeException('Liste de packs invalide.');
            }

            $counts = $this->em->wrapInTransaction(
                function () use ($rows, $dryRun, $output): array {
                    $db = $this->em->getConnection();

                    $db->executeStatement(
                        'LOCK TABLE magic_item IN SHARE MODE'
                    );

                    $db->executeStatement(
                        'LOCK TABLE equipment_pack, equipment_pack_item
                         IN SHARE ROW EXCLUSIVE MODE'
                    );

                    $scope = [
                        'origin' => ReferenceOrigin::Official,
                        'owner' => null,
                        'campaign' => null,
                    ];

                    $catalogue = [];

                    foreach (
                        $this->em->getRepository(MagicItem::class)
                            ->findBy($scope) as $item
                    ) {
                        $key = $item->getImportKey();

                        if ($key !== null && $key !== '') {
                            $catalogue[$key][] = $item;
                        }
                    }

                    $existing = [];

                    foreach (
                        $this->em->getRepository(EquipmentPack::class)
                            ->findBy($scope) as $pack
                    ) {
                        $existing[$pack->getImportKey()][] = $pack;
                    }

                    $seen = [];
                    $plan = [];

                    foreach ($rows as $row) {
                        if (
                            !is_array($row)
                            || !is_string($row['importKey'] ?? null)
                            || !is_string($row['name'] ?? null)
                            || !array_key_exists('description', $row)
                            || (
                                $row['description'] !== null
                                && !is_string($row['description'])
                            )
                            || !is_array($row['items'] ?? null)
                            || !array_is_list($row['items'])
                            || $row['items'] === []
                        ) {
                            throw new \RuntimeException(
                                'Définition de pack invalide.'
                            );
                        }

                        $key = $row['importKey'];

                        if (isset($seen[$key])) {
                            throw new \RuntimeException(
                                'Pack dupliqué : '.$key
                            );
                        }

                        $seen[$key] = true;

                        $candidate = new EquipmentPack(
                            $key,
                            $row['name'],
                            $row['description']
                        );

                        foreach ($row['items'] as $order => $line) {
                            if (
                                !is_array($line)
                                || !is_string($line['importKey'] ?? null)
                                || !is_int($line['quantity'] ?? null)
                                || $line['quantity'] < 1
                                || $line['quantity'] > 9999
                            ) {
                                throw new \RuntimeException(
                                    'Ligne invalide dans '.$key
                                );
                            }

                            $itemKey = $line['importKey'];
                            $matches = $catalogue[$itemKey] ?? [];

                            if (count($matches) !== 1) {
                                throw new \RuntimeException(
                                    'Référence absente ou ambiguë : '
                                    .$itemKey.' dans '.$key
                                );
                            }

                            $item = $matches[0];

                            if ($item->isMagical()) {
                                throw new \RuntimeException(
                                    'Objet magique interdit dans '.$key
                                );
                            }

                            $candidate->addItem(
                                $item,
                                $line['quantity'],
                                $order
                            );
                        }

                        $candidate->validate();

                        $matches = $existing[$key] ?? [];

                        if (count($matches) > 1) {
                            throw new \RuntimeException(
                                'Pack existant ambigu : '.$key
                            );
                        }

                        $current = $matches[0] ?? null;

                        if ($current !== null) {
                            $current->validate();

                            if (
                                $this->signature($current)
                                !== $this->signature($candidate)
                            ) {
                                throw new \RuntimeException(
                                    'Pack existant différent : '.$key
                                );
                            }
                        }

                        $plan[] = [$candidate, $current];
                    }

                    $counts = [
                        'created' => 0,
                        'unchanged' => 0,
                    ];

                    // Toutes les définitions sont validées
                    // avant la première écriture.
                    foreach ($plan as [$candidate, $current]) {
                        if ($current !== null) {
                            ++$counts['unchanged'];
                            continue;
                        }

                        ++$counts['created'];

                        $output->writeln(
                            'created : '.$candidate->getImportKey()
                        );

                        if (!$dryRun) {
                            $this->em->persist($candidate);
                        }
                    }

                    return $counts;
                }
            );
        } catch (\Exception $exception) {
            $output->writeln(
                '<error>Import annulé : '
                .$exception->getMessage().'</error>'
            );

            return Command::FAILURE;
        }

        $output->writeln(sprintf(
            '%sPacks créés : %d ; inchangés : %d.',
            $dryRun ? '[Simulation] ' : '',
            $counts['created'],
            $counts['unchanged']
        ));

        return Command::SUCCESS;
    }

    private function signature(EquipmentPack $pack): array
    {
        return [
            'name' => $pack->getName(),
            'description' => $pack->getDescription(),
            'items' => array_map(
                static fn ($line): array => [
                    'importKey' => $line->getItem()->getImportKey(),
                    'quantity' => $line->getQuantity(),
                    'displayOrder' => $line->getDisplayOrder(),
                ],
                $pack->getItems()
            ),
        ];
    }
}
