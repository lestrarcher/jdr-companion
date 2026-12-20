<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\Character;
use Doctrine\DBAL\Connection;
use App\Repository\BeastRepository;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Legacy player catalogue is exclusively the visible Wild Shape catalogue. */
final readonly class BeastCatalogue
{
    public function __construct(private Connection $db, private BeastRepository $beasts, private BeastSerializer $serializer) {}

    public function listForCharacter(Character $character, ?string $accessToken = null): array
    {
        $seen = array_flip(array_map('intval', $this->db->fetchFirstColumn('SELECT beast_id FROM character_seen_beast WHERE character_id = ?', [$character->getId()])));
        return array_map(
            fn ($beast) => $this->serializer->catalogue($beast, $accessToken) + ['seen' => isset($seen[$beast->getId()])],
            $this->beasts->wildShapeCatalogue($character->getCampaign()->getOwner()),
        );
    }

    public function setSeen(Character $character, int $beastId, bool $seen): void
    {
        $this->setSeenBulk($character, [$beastId], $seen);
    }

    public function setSeenBulk(Character $character, array $ids, bool $seen): int
    {
        $ids = array_values(array_unique($ids));
        if ($ids === []) return 0;
        $characterId = $character->getId();
        $ownerId = $character->getCampaign()->getOwner()->getId();
        return $this->db->transactional(function () use ($characterId, $ownerId, $ids, $seen): int {
            // Validate and lock every reference before writing any observation.
            // A concurrent reclassification or deletion cannot race this operation.
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $valid = $this->db->fetchFirstColumn(
                "SELECT id FROM beast WHERE id IN (".$placeholders.") AND creature_type = 'beast' AND spirit_scaling IS NULL
                 AND (origin = 'OFFICIAL' OR (origin = 'CUSTOM' AND owner_id = ?))
                 ORDER BY id FOR SHARE",
                [...$ids, $ownerId],
            );
            if (count($valid) !== count($ids)) throw new NotFoundHttpException('Une ou plusieurs bêtes sont indisponibles.');
            foreach ($ids as $id) {
                if ($seen) $this->db->executeStatement('INSERT INTO character_seen_beast (character_id, beast_id) VALUES (:character, :beast) ON CONFLICT DO NOTHING', ['character' => $characterId, 'beast' => $id]);
                else $this->db->executeStatement('DELETE FROM character_seen_beast WHERE character_id = :character AND beast_id = :beast', ['character' => $characterId, 'beast' => $id]);
            }
            return count($ids);
        });
    }
}
