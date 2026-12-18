<?php

declare(strict_types=1);

namespace App\Service;

use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

final readonly class CommonActionIconCatalogue
{
    /** Finite shared visual slots, never character or owner data. */
    public const GROUPS = [
        'Action' => [
            'action-attack' => 'Attaquer',
            'action-dash' => 'Foncer',
            'action-disengage' => 'Se désengager',
            'action-dodge' => 'Esquiver',
            'action-help' => 'Aider',
            'action-hide' => 'Se cacher',
            'action-ready' => 'Se tenir prêt',
            'action-search' => 'Chercher',
            'action-object' => 'Utiliser un objet',
        ],
        'Action bonus' => [
            'bonus-two-weapons' => 'Combat à deux armes',
            'bonus-dash' => 'Foncer (action bonus)',
            'bonus-disengage' => 'Se désengager (action bonus)',
            'bonus-hide' => 'Se cacher (action bonus)',
            'bonus-dodge' => 'Esquiver (action bonus)',
            'bonus-help' => 'Aider (action bonus)',
            'bonus-object' => 'Utiliser un objet (action bonus)',
            'bonus-attack' => 'Attaquer (action bonus)',
            'bonus-shove' => 'Bousculade (action bonus)',
            'bonus-drink-potion' => 'Boire une potion (action bonus)',
            'bonus-search' => 'Chercher (action bonus)',
            'bonus-ready' => 'Se tenir prêt (action bonus)',
            'bonus-sleight-of-hand' => 'Escamotage (action bonus)',
            'bonus-thieves-tools' => 'Outils de voleur (action bonus)',
            'bonus-revert' => 'Reprendre sa forme normale',
        ],
        'Attaques et manœuvres' => [
            'attack-grapple' => 'Agripper',
            'attack-shove' => 'Bousculer',
            'attack-unarmed' => 'Attaque à mains nues',
            'attack-improvised' => 'Attaque improvisée',
        ],
        'Déplacement' => [
            'movement-jump' => 'Sauter',
            'movement-difficult' => 'Terrain difficile',
            'movement-climb-swim' => 'Escalader et nager',
            'movement-crawl' => 'Ramper',
            'movement-stand' => 'Se relever',
            'movement-drag' => 'Déplacer une créature agrippée',
            'movement-split' => 'Fractionner son déplacement',
        ],
        'Réaction' => [
            'reaction-opportunity' => 'Attaque d’opportunité',
            'reaction-ready-trigger' => 'Déclencher une action préparée',
        ],
        'Autres' => ['speech-speak' => 'Communiquer', 'action-sleight-of-hand' => 'Escamotage', 'action-thieves-tools' => 'Outils de voleur'],
        'En-têtes' => [
            'section-action' => 'Action',
            'section-bonus' => 'Action bonus',
            'section-speech' => 'Parler',
            'section-movement' => 'Se déplacer',
            'section-free' => 'Actions libres',
            'section-special' => 'Déclenchements spéciaux',
            'section-reaction' => 'Réaction',
        ],
    ];

    public function __construct(private Connection $db, private ReferenceIconLibrary $icons) {}

    public static function definition(string $key): ?array
    {
        foreach (self::GROUPS as $group => $entries) {
            if (isset($entries[$key])) return ['key'=>$key, 'name'=>$entries[$key], 'group'=>$group];
        }
        return null;
    }

    private function visual(array $definition, ?array $row): array
    {
        $icon = $row === null ? null : ReferenceIconLibrary::serialize($row);
        return $definition + ['iconId'=>$icon['id'] ?? null, 'iconName'=>$icon['name'] ?? null, 'iconUrl'=>$icon['url'] ?? null];
    }

    public function all(): array
    {
        $rows = [];
        foreach ($this->db->fetchAllAssociative('SELECT a.action_key, i.* FROM common_action_icon a JOIN reference_icon i ON i.id=a.icon_id') as $row) {
            $rows[$row['action_key']] = $row;
        }
        $items = [];
        foreach (self::GROUPS as $group => $entries) {
            foreach ($entries as $key => $name) {
                $items[] = $this->visual(['key'=>$key, 'name'=>$name, 'group'=>$group], $rows[$key] ?? null);
            }
        }
        return $items;
    }

    public function set(string $key, mixed $iconId): array
    {
        $definition = self::definition($key);
        if ($definition === null) throw new NotFoundHttpException('Action commune inconnue.');
        return $this->db->transactional(function (Connection $db) use ($key, $iconId, $definition): array {
            $id = $this->icons->validate($iconId);
            if ($id === null) {
                $db->delete('common_action_icon', ['action_key'=>$key]);
                return $this->visual($definition, null);
            }
            $db->executeStatement('INSERT INTO common_action_icon (action_key, icon_id) VALUES (?,?) ON CONFLICT (action_key) DO UPDATE SET icon_id=EXCLUDED.icon_id', [$key, $id]);
            $row = $db->fetchAssociative('SELECT * FROM reference_icon WHERE id=?', [$id]);
            return $this->visual($definition, $row ?: null);
        });
    }
}
