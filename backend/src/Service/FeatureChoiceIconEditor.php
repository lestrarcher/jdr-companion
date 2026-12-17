<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\{PostRestChoiceDefinition, User};
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\{AccessDeniedHttpException, BadRequestHttpException, NotFoundHttpException};

final readonly class FeatureChoiceIconEditor
{
    public function __construct(private Connection $db, private ReferenceIconLibrary $icons) {}

    private function feature(int $id, User $actor, bool $write): array
    {
        $row = $this->db->fetchAssociative("SELECT * FROM character_feature_definition WHERE id=? AND ((origin='OFFICIAL' AND owner_id IS NULL) OR (origin='CUSTOM' AND owner_id=?))", [$id, $actor->getId()]);
        if (!$row) throw new NotFoundHttpException('Capacité inaccessible.');
        if ($write && $row['origin'] === 'OFFICIAL' && !in_array(SpellCatalogue::ADMIN_ROLE, $actor->getRoles(), true)) {
            throw new AccessDeniedHttpException('Administration officielle requise.');
        }
        return $row;
    }

    public function get(int $featureId, User $actor): array
    {
        $feature = $this->feature($featureId, $actor, false);
        // Official mappings may only depend on globally visible options.
        $options = $this->db->fetchAllAssociative("SELECT o.key, f.name, g.name AS \"groupName\", g.key AS \"groupKey\" FROM feature_choice_option o JOIN feature_choice_group g ON g.key=o.group_key JOIN character_feature_definition f ON f.id=o.feature_id WHERE (g.owner_id IS NULL OR g.owner_id=:owner) AND ((f.origin='OFFICIAL' AND f.owner_id IS NULL) OR (f.origin='CUSTOM' AND f.owner_id=:owner)) ORDER BY g.name,f.name,o.key", ['owner'=>$feature['origin'] === 'OFFICIAL' ? null : $actor->getId()]);
        $rows = $this->db->fetchAllAssociative('SELECT option_key, icon_id FROM feature_choice_icon WHERE feature_id=? ORDER BY option_key', [$featureId]);
        $icons = $this->icons->many(array_column($rows, 'icon_id'));
        $definitions = $this->db->fetchAllAssociative('SELECT choice_key,label,options FROM post_rest_choice_definition WHERE feature_id=? ORDER BY choice_key', [$featureId]);
        $postRestIcons = $this->icons->postRestOptions(array_column($definitions, 'choice_key'));
        $postRestGroups = array_map(static function (array $definition) use ($postRestIcons): array {
            $key = $definition['choice_key'];
            return ['key'=>$key, 'label'=>$definition['label'], 'options'=>array_map(static function (array $option) use ($postRestIcons, $key): array {
                $icon = $postRestIcons[$key][$option['key']] ?? null;
                return $option + ['iconId'=>$icon['id'] ?? null, 'icon'=>$icon];
            }, json_decode($definition['options'], true, 512, JSON_THROW_ON_ERROR))];
        }, $definitions);
        return ['postRestGroups'=>$postRestGroups, 'options'=>$options, 'mappings'=>array_map(static fn ($row) => [
            'optionKey'=>$row['option_key'], 'iconId'=>(int)$row['icon_id'], 'icon'=>$icons[$row['icon_id']] ?? null,
        ], $rows)];
    }

    /** Upsert one association, or remove it with iconId=null; all other mappings survive. */
    public function save(int $featureId, User $actor, array $data): array
    {
        return $this->db->transactional(function () use ($featureId, $actor, $data): array {
            $this->feature($featureId, $actor, true);
            if (array_key_exists('description', $data) || array_key_exists('minimumCharacterLevel', $data)) {
                if (array_diff(array_keys($data), ['choiceKey','optionKey','description','minimumCharacterLevel'])
                    || !is_string($data['choiceKey'] ?? null) || !is_string($data['optionKey'] ?? null)
                    || !is_string($data['description'] ?? null) || !is_int($data['minimumCharacterLevel'] ?? null)) {
                    throw new BadRequestHttpException('Clés de choix, description et niveau de personnage requis.');
                }
                $definition = $this->db->fetchAssociative('SELECT options FROM post_rest_choice_definition WHERE feature_id=? AND choice_key=? FOR UPDATE', [$featureId, $data['choiceKey']]);
                if (!$definition) throw new BadRequestHttpException('Choix post-repos inaccessible ou inconnu.');
                try {
                    $options = PostRestChoiceDefinition::withPresentation(
                        json_decode($definition['options'], true, 512, JSON_THROW_ON_ERROR),
                        $data['optionKey'], $data['description'], $data['minimumCharacterLevel']);
                } catch (\InvalidArgumentException $error) {
                    throw new BadRequestHttpException($error->getMessage(), $error);
                }
                $this->db->update('post_rest_choice_definition', ['options'=>json_encode($options, JSON_THROW_ON_ERROR)], ['choice_key'=>$data['choiceKey']]);
                return $this->get($featureId, $actor);
            }
            if (array_diff(array_keys($data), ['optionKey','iconId','choiceKey']) || !is_string($data['optionKey'] ?? null) || !array_key_exists('iconId', $data)) {
                throw new BadRequestHttpException('optionKey et iconId requis.');
            }
            if (array_key_exists('choiceKey', $data)) {
                if (!is_string($data['choiceKey'])) throw new BadRequestHttpException('Clé de choix post-repos invalide.');
                $definition = $this->db->fetchAssociative('SELECT options FROM post_rest_choice_definition WHERE feature_id=? AND choice_key=? FOR SHARE', [$featureId, $data['choiceKey']]);
                if (!$definition || !in_array($data['optionKey'], array_column(json_decode($definition['options'], true, 512, JSON_THROW_ON_ERROR), 'key'), true)) {
                    throw new BadRequestHttpException('Option post-repos inaccessible ou inconnue.');
                }
                $iconId = $this->icons->validate($data['iconId']);
                if ($iconId === null) {
                    $this->db->delete('post_rest_choice_icon', ['choice_key'=>$data['choiceKey'], 'option_key'=>$data['optionKey']]);
                } else {
                    $this->db->executeStatement('INSERT INTO post_rest_choice_icon (choice_key,option_key,icon_id) VALUES (?,?,?) ON CONFLICT (choice_key,option_key) DO UPDATE SET icon_id=EXCLUDED.icon_id', [$data['choiceKey'],$data['optionKey'],$iconId]);
                }
                return $this->get($featureId, $actor);
            }
            $view = $this->get($featureId, $actor);
            if (!in_array($data['optionKey'], array_column($view['options'], 'key'), true)) throw new BadRequestHttpException('Option inaccessible ou inconnue.');
            $iconId = $this->icons->validate($data['iconId']);
            if ($iconId === null) {
                $this->db->delete('feature_choice_icon', ['feature_id'=>$featureId, 'option_key'=>$data['optionKey']]);
            } else {
                $this->db->executeStatement('INSERT INTO feature_choice_icon (feature_id,option_key,icon_id) VALUES (?,?,?) ON CONFLICT (feature_id,option_key) DO UPDATE SET icon_id=EXCLUDED.icon_id', [$featureId,$data['optionKey'],$iconId]);
            }
            return $this->get($featureId, $actor);
        });
    }
}
