<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\{BadRequestHttpException, ConflictHttpException, NotFoundHttpException};

/** Manage custom proficiency grants attached to an official or custom feature. */
final readonly class FeatureLanguageEditorService
{
    public function __construct(private Connection $db) {}

    public function get(int $featureId, User $owner): array
    {
        $this->assertFeature($featureId, $owner);
        $rules = $this->db->fetchAllAssociative('SELECT id, label, choice_count AS "choiceCount" FROM language_grant_rule WHERE character_feature_definition_id=? AND owner_id=? ORDER BY id', [$featureId, $owner->getId()]);
        foreach ($rules as &$rule) {
            $rule['id'] = (int) $rule['id'];
            $rule['choiceCount'] = (int) $rule['choiceCount'];
            $rule['options'] = $this->db->fetchAllAssociative('SELECT p.id, p.name, p.slug, p.category FROM language_grant_rule_language_definition o JOIN language_definition p ON p.id=o.language_definition_id WHERE o.language_grant_rule_id=? ORDER BY p.category, p.name', [$rule['id']]);
        }
        unset($rule);
        return $rules;
    }

    public function definitions(User $owner): array
    {
        return $this->db->fetchAllAssociative("SELECT id, name, slug, category FROM language_definition WHERE (origin='OFFICIAL' AND owner_id IS NULL) OR (origin='CUSTOM' AND owner_id=?) ORDER BY category, name", [$owner->getId()]);
    }

    public function save(int $featureId, User $owner, array $data): array
    {
        $this->assertFeature($featureId, $owner);
        $label = $data['label'] ?? null;
        $count = $data['choiceCount'] ?? null;
        $options = $data['optionIds'] ?? null;
        $id = $data['id'] ?? null;
        if (!is_string($label) || trim($label)==='' || mb_strlen($label)>120 || !is_int($count) || $count<0 || !is_array($options) || !array_is_list($options) || !$options || count($options)>100 || ($id!==null && !is_int($id))) {
            throw new BadRequestHttpException('Règle de langue invalide.');
        }
                foreach ($options as $option) if (!is_int($option) || $option<1) throw new BadRequestHttpException('Identifiant de langue invalide.');
        if (count(array_unique($options))!==count($options) || $count>count($options)) throw new BadRequestHttpException('Nombre de choix ou options invalides.');
        return $this->db->transactional(function () use ($featureId, $owner, $label, $count, $options, $id): array {
            $this->db->executeStatement('LOCK TABLE language_grant_rule IN SHARE ROW EXCLUSIVE MODE');
            $this->assertFeature($featureId, $owner);
            $visible = (int) $this->db->fetchOne("SELECT count(*) FROM language_definition WHERE id IN (".implode(',',array_fill(0,count($options),'?')).") AND ((origin='OFFICIAL' AND owner_id IS NULL) OR (origin='CUSTOM' AND owner_id=?))", [...$options,$owner->getId()]);
            if ($visible!==count($options)) throw new BadRequestHttpException('Langue inaccessible.');
            if ($id !== null) {
                $row = $this->db->fetchAssociative('SELECT id FROM language_grant_rule WHERE id=? AND character_feature_definition_id=? AND owner_id=? FOR UPDATE', [$id,$featureId,$owner->getId()]);
                if (!$row) throw new NotFoundHttpException('Règle introuvable.');
                if ($this->db->fetchOne('SELECT 1 FROM character_language_choice WHERE source_key=(SELECT import_key FROM language_grant_rule WHERE id=?) LIMIT 1', [$id])) throw new ConflictHttpException('Des personnages ont déjà choisi cette langue : modification bloquée.');
                $this->db->update('language_grant_rule', ['label'=>trim($label),'choice_count'=>$count], ['id'=>$id]);
                $this->db->delete('language_grant_rule_language_definition', ['language_grant_rule_id'=>$id]);
            } else {
                $id = (int) $this->db->fetchOne(
                    'INSERT INTO language_grant_rule (label, choice_count, character_feature_definition_id, owner_id, origin, unlock_level, import_key) VALUES (?, ?, ?, ?, ?, ?, ?) RETURNING id',
                    [trim($label), $count, $featureId, $owner->getId(), 'CUSTOM', 1, 'feature-language-'.bin2hex(random_bytes(16))]
                );
            }
            foreach ($options as $option) $this->db->insert('language_grant_rule_language_definition', ['language_grant_rule_id'=>$id,'language_definition_id'=>$option]);
            return ['id'=>$id,'label'=>trim($label),'choiceCount'=>$count,'optionIds'=>$options];
        });
    }

    public function delete(int $featureId, int $ruleId, User $owner): void
    {
        $this->assertFeature($featureId, $owner);
        $this->db->transactional(function () use ($featureId, $ruleId, $owner): void {
            $row = $this->db->fetchAssociative('SELECT id FROM language_grant_rule WHERE id=? AND character_feature_definition_id=? AND owner_id=? FOR UPDATE', [$ruleId, $featureId, $owner->getId()]);
            if (!$row) throw new NotFoundHttpException('Règle introuvable.');
            if ($this->db->fetchOne('SELECT 1 FROM character_language_choice WHERE source_key=(SELECT import_key FROM language_grant_rule WHERE id=?) LIMIT 1', [$ruleId])) {
                throw new ConflictHttpException('Des personnages utilisent cette règle : suppression bloquée.');
            }
            $this->db->delete('language_grant_rule_language_definition', ['language_grant_rule_id' => $ruleId]);
            $this->db->delete('language_grant_rule', ['id' => $ruleId]);
        });
    }

    private function assertFeature(int $id, User $owner): void
    {
        if (!$this->db->fetchOne("SELECT 1 FROM character_feature_definition WHERE id=? AND ((origin='OFFICIAL' AND owner_id IS NULL) OR (origin='CUSTOM' AND owner_id=?))", [$id,$owner->getId()])) throw new NotFoundHttpException('Capacité inaccessible.');
    }
}
