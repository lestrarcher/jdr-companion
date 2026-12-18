<?php
declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218160000 extends AbstractMigration
{
    public function getDescription(): string { return 'Configurable common action grants for features and feats; initial 2014 rules.'; }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE character_feature_definition ADD common_action_grants JSON DEFAULT NULL');
        $this->addSql('ALTER TABLE feat ADD common_action_grants JSON DEFAULT NULL');

        $grant = static fn(string $action, int $cost = 0, string $condition = '', string $effect = ''): array =>
            ['action'=>$action, 'section'=>'bonus', 'cost'=>$cost, 'condition'=>$condition, 'effect'=>$effect];
        $encode = static fn(array $grants, bool $hideParent = false): string =>
            json_encode(['hideParent'=>$hideParent, 'grants'=>$grants], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        foreach ([
            'cunning-action' => $encode([$grant('dash'), $grant('disengage'), $grant('hide')], true),
            'racial-goblin-mpmm-nimble-escape-5' => $encode([$grant('disengage'), $grant('hide')], true),
            'thief-fast-hands' => $encode([
                $grant('object', effect: 'Utiliser un objet non magique nécessitant une action.'),
                $grant('sleight-of-hand', effect: 'Effectuer un test de Dextérité (Escamotage).'),
                $grant('thieves-tools', effect: 'Crocheter une serrure ou désamorcer un piège à l’aide des outils de voleur.'),
            ], true),
            'mastermind-master-of-tactics' => $encode([$grant('help', effect: 'Pour aider à attaquer, la cible peut se trouver jusqu’à 9 m si elle vous voit ou vous entend.')], true),
            'totem-warrior-eagle' => $encode([$grant('dash', condition: 'Être en rage et ne pas porter d’armure lourde.')], true),
        ] as $slug => $configuration) {
            $this->addSql("UPDATE character_feature_definition SET common_action_grants = CAST(? AS JSON) WHERE slug = ? AND origin = 'OFFICIAL' AND owner_id IS NULL AND custom = false", [$configuration, $slug]);
        }

        // Reuse the actual ki pool. Never replace a different resource already configured by an admin.
        foreach ([
            'patient-defense' => $encode([$grant('dodge', 1)], true),
            'step-of-the-wind' => $encode([
                $grant('dash', 1, effect: 'Distance de saut doublée pour ce tour.'),
                $grant('disengage', 1, effect: 'Distance de saut doublée pour ce tour.'),
            ], true),
        ] as $slug => $configuration) {
            $this->addSql("UPDATE character_feature_definition f SET common_action_grants = CAST(? AS JSON), resource_definition_id = r.id
                FROM trackable_resource_definition r WHERE f.slug = ? AND f.origin = 'OFFICIAL' AND f.owner_id IS NULL AND f.custom = false
                AND r.slug = 'ki-points' AND r.origin = 'OFFICIAL' AND r.owner_id IS NULL AND r.consumption_type = 'counter'
                AND (f.resource_definition_id IS NULL OR f.resource_definition_id = r.id)", [$configuration, $slug]);
        }

        foreach ([
            'shield-master' => $encode([$grant('shove', condition: 'Avoir effectué l’action Attaquer et porter un bouclier.', effect: 'Tenter de bousculer une créature à 1,5 m avec le bouclier.')]),
            'charger' => $encode([
                $grant('attack', condition: 'Avoir utilisé son action pour foncer.', effect: 'Effectuer une seule attaque d’arme de corps à corps. Après 3 m en ligne droite juste avant, ajouter 5 aux dégâts si elle touche.'),
                $grant('shove', condition: 'Avoir utilisé son action pour foncer.', effect: 'Tenter de bousculer une créature. Après 3 m en ligne droite juste avant, la repousser jusqu’à 3 m en cas de réussite.'),
            ]),
        ] as $slug => $configuration) {
            $this->addSql("UPDATE feat SET common_action_grants = CAST(? AS JSON) WHERE slug = ? AND origin = 'OFFICIAL' AND owner_id IS NULL", [$configuration, $slug]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Préserver les configurations éditées et les liens de ressources.');
    }
}
