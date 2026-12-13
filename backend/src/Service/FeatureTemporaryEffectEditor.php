<?php

declare(strict_types=1);
namespace App\Service;

use App\Dto\TemporaryEffectDefinition;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Symfony\Component\HttpKernel\Exception\{AccessDeniedHttpException, BadRequestHttpException, ConflictHttpException, NotFoundHttpException};

final readonly class FeatureTemporaryEffectEditor
{
    public function __construct(private Connection $db, private TemporaryEffectCatalogue $catalogue) {}

    private function feature(int $id, User $actor, bool $official, bool $write = false): array
    {
        if ($official && !in_array(SpellCatalogue::ADMIN_ROLE, $actor->getRoles(), true)) throw new AccessDeniedHttpException('Administration officielle requise.');
        $row = $this->db->fetchAssociative('SELECT * FROM character_feature_definition WHERE id = ?'.($write ? ' FOR UPDATE' : ''), [$id]);
        if (!$row || ($row['origin'] === 'CUSTOM' && ($official || (int)$row['owner_id'] !== $actor->getId())) || !in_array($row['origin'], ['OFFICIAL','CUSTOM'], true)) throw new NotFoundHttpException('Capacité inaccessible.');
        if ($write && !$official && $row['origin'] === 'OFFICIAL') throw new AccessDeniedHttpException('Capacité officielle en lecture seule.');
        return $row;
    }

    private function current(int $id): array
    {
        $rows = $this->db->fetchAllAssociative('SELECT effect_key, version, payload, CASE WHEN enabled THEN 1 ELSE 0 END AS enabled FROM temporary_effect_definition WHERE feature_id = ? ORDER BY version DESC', [$id]);
        if (count(array_unique(array_column($rows, 'effect_key'))) > 1) throw new ConflictHttpException('Plusieurs identités d’effet existent pour cette capacité.');
        $latest = $rows[0] ?? null;
        return ['definition' => $latest ? json_decode($latest['payload'], true, 512, JSON_THROW_ON_ERROR) : null, 'enabled' => $latest && (int)$latest['enabled'] === 1, 'version' => $latest ? (int)$latest['version'] : 0];
    }

    public function get(int $id, User $actor, bool $official): array
    {
        $feature = $this->feature($id, $actor, $official);
        return $this->current($id) + ['editable' => $official || $feature['origin'] === 'CUSTOM'];
    }

    public function save(int $id, User $actor, bool $official, array $data): array
    {
        $result = $this->db->transactional(function () use ($id, $actor, $official, $data): array {
            $feature = $this->feature($id, $actor, $official, true);
            $current = $this->current($id);
            if (!is_int($data['expectedVersion'] ?? null) || $data['expectedVersion'] !== $current['version']) throw new ConflictHttpException('Définition modifiée : rechargez le formulaire.');
            if (!is_bool($data['enabled'] ?? null)) throw new BadRequestHttpException('État d’activation invalide.');
            $payload = $data['definition'] ?? null;
            if (!is_array($payload) || array_is_list($payload)) throw new BadRequestHttpException('Définition requise.');
            $key = $current['definition']['key'] ?? 'feature-'.$id.'-'.bin2hex(random_bytes(8));
            $payload = array_replace($payload, ['key'=>$key, 'version'=>$current['version']+1, 'sourceType'=>'class-feature', 'sourceKey'=>$feature['slug'], 'target'=>$current['definition']['target'] ?? 'self', 'manualRemoval'=>true]);
            unset($payload['spellApplication']);
            try { $definition = TemporaryEffectDefinition::fromArray($payload); }
            catch (\InvalidArgumentException $e) { throw new BadRequestHttpException($e->getMessage(), $e); }
            if ($definition->activation === null || $definition->concentration) throw new BadRequestHttpException('Seuls les effets activables sans concentration sont pris en charge.');
            if ($data['enabled']) {
                if ($feature['activation_type'] !== 'bonus_action' || !$feature['resource_definition_id']) throw new BadRequestHttpException('Une capacité en action bonus avec ressource est requise.');
                $resource = $this->db->fetchAssociative('SELECT * FROM trackable_resource_definition WHERE id=?', [$feature['resource_definition_id']]);
                if (!$resource || $resource['consumption_type'] !== 'counter' || ($definition->activation['uses'] === 'proficiency-bonus' && ($resource['maximum_type'] !== 'proficiency-bonus' || $resource['recharge_type'] !== 'long-rest'))) throw new BadRequestHttpException('Ressource incompatible avec cette activation.');
                if ($resource['origin'] !== 'OFFICIAL' && ($official || (int)$resource['owner_id'] !== $actor->getId())) throw new BadRequestHttpException('Ressource inaccessible.');
            }
            $this->db->executeStatement('UPDATE temporary_effect_definition SET enabled=false WHERE feature_id=? AND enabled=true', [$id]);
            $this->db->executeStatement('INSERT INTO temporary_effect_definition (effect_key, version, feature_id, payload, enabled) VALUES (?, ?, ?, CAST(? AS jsonb), CAST(? AS boolean))', [$key, $payload['version'], $id, json_encode($payload, JSON_THROW_ON_ERROR), $data['enabled'] ? 'true' : 'false']);
            return $this->current($id) + ['editable'=>true];
        });
        $this->catalogue->reset();
        return $result;
    }
}
