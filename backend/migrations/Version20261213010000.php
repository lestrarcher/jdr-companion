<?php
declare(strict_types=1);
namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213010000 extends AbstractMigration
{
    public function getDescription(): string { return 'Snapshot source-dependent consumable effects and seed the official 2014 Bardic Inspiration definition.'; }
    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE character_active_effect ADD grant_snapshot JSON DEFAULT NULL');
        // Never overwrite an administrator's definition or any historical version.
        $this->addSql("INSERT INTO temporary_effect_definition (effect_key, version, feature_id, payload, enabled)
            SELECT 'bardic-inspiration', 1, f.id, CAST(? AS jsonb), true FROM character_feature_definition f
            WHERE f.slug='bardic-inspiration' AND f.origin='OFFICIAL'
            AND NOT EXISTS (SELECT 1 FROM temporary_effect_definition e WHERE e.effect_key='bardic-inspiration' OR e.feature_id=f.id)", [json_encode(self::definition(), JSON_THROW_ON_ERROR)]);
    }
    public static function definition(): array
    {
        return [
            'key'=>'bardic-inspiration', 'version'=>1, 'name'=>'Inspiration bardique', 'sourceType'=>'class-feature', 'sourceKey'=>'bardic-inspiration',
            'target'=>'other-character', 'durationLabel'=>'10 minutes (durée indicative)', 'stackingGroup'=>'bardic-inspiration', 'stackingPolicy'=>'reject',
            'manualRemoval'=>true, 'endOnShortRest'=>false, 'endOnLongRest'=>false, 'equipmentConditions'=>[], 'modifiers'=>[],
            'activation'=>['type'=>'bonus_action', 'uses'=>'resource', 'recharge'=>'long-rest'],
            'informationalBenefits'=>[
                'Vous disposez d’un dé d’inspiration {die}. Ajoutez son résultat à un test de caractéristique, un jet d’attaque ou un jet de sauvegarde.',
                'Décidez après le lancer du d20, mais avant l’annonce de la réussite ou de l’échec. Après utilisation du dé, consommez cet effet. Une seule inspiration bardique peut être détenue à la fois.',
            ],
            'manualEndConditions'=>['Consommer après utilisation du dé, sauf exception indiquée ci-dessus.', 'Retirer au bout de 10 minutes ; aucune expiration automatique.'],
            'grant'=>[
                'sourceClass'=>'bard', 'dieSteps'=>[['level'=>1,'sides'=>6],['level'=>5,'sides'=>8],['level'=>10,'sides'=>10],['level'=>15,'sides'=>12]],
                'manualChecks'=>['Action bonus : le bénéficiaire est à 18 m au plus et peut vous entendre. La portée et l’audition sont vérifiées manuellement.'],
                'sourceFeatureBenefits'=>[
                    'college-of-valor-combat-inspiration'=>['Inspiration au combat : vous pouvez aussi ajouter ce dé aux dégâts d’une arme, ou utiliser votre réaction pour l’ajouter à votre CA contre une attaque, après son jet mais avant de connaître son résultat.'],
                    'unfailing-inspiration'=>['Inspiration infaillible : si le jet de caractéristique, d’attaque ou de sauvegarde auquel vous ajoutez le dé échoue malgré cela, conservez cette inspiration ; ne la consommez pas.'],
                ],
            ],
        ];
    }
    public function down(Schema $schema): void { $this->throwIrreversibleMigrationException('Les attributions et leurs paramètres historiques doivent être conservés.'); }
}
