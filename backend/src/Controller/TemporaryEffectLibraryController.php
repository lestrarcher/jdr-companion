<?php

declare(strict_types=1);
namespace App\Controller;

use App\Entity\User;
use App\Service\SpellCatalogue;
use App\Service\ReferenceIconLibrary;
use App\Dto\TemporaryEffectDefinition;
use Symfony\Component\HttpKernel\Exception\{BadRequestHttpException, ConflictHttpException};
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class TemporaryEffectLibraryController extends AbstractController
{
    #[Route('/reference/temporary-effects/feature-search', name: 'api_temporary_effect_feature_search', methods: ['GET'])]
    public function searchFeatures(Request $request, Connection $db): JsonResponse
    {
        $actor = $this->getUser();
        if (!$actor instanceof User) throw $this->createAccessDeniedException();
        $query = trim($request->query->getString('q'));
        if (mb_strlen($query) < 2) return $this->json(['items' => []]);
        $rows = $db->fetchAllAssociative(
            "SELECT slug, name, origin FROM character_feature_definition
             WHERE (origin = 'OFFICIAL' OR (origin = 'CUSTOM' AND owner_id = :owner))
             AND strpos(lower(name), lower(:query)) > 0
             ORDER BY name, slug LIMIT 50",
            ['owner' => $actor->getId(), 'query' => mb_substr($query, 0, 100)]
        );
        return $this->json(['items' => $rows]);
    }

    #[Route('/reference/{scope}/temporary-effects/editor', name: 'api_temporary_effect_library', requirements: ['scope'=>'custom|official'], methods: ['GET'])]
    public function list(string $scope, Connection $db): JsonResponse
    {
        $actor = $this->getUser();
        if (!$actor instanceof User) throw $this->createAccessDeniedException();
        $sql = <<<'SQL'
SELECT DISTINCT ON (e.effect_key) e.effect_key, e.version, e.payload,
       CASE WHEN e.enabled THEN 1 ELSE 0 END AS enabled,
       CASE WHEN EXISTS (SELECT 1 FROM temporary_effect_definition h WHERE h.effect_key=e.effect_key AND (h.spell_id IS NOT NULL OR h.feature_id IS NOT NULL)) THEN 1 ELSE 0 END AS linked_history,
       e.feature_id, e.spell_id, COALESCE(f.name, s.name) AS source_name
FROM temporary_effect_definition e
LEFT JOIN character_feature_definition f ON f.id = e.feature_id
LEFT JOIN spell_definition s ON s.id = e.spell_id
WHERE COALESCE(f.origin, s.origin) = :origin
SQL;
        $params = ['origin' => $scope === 'official' ? 'OFFICIAL' : 'CUSTOM'];
        if ($scope === 'custom') {
            $sql = str_replace('WHERE COALESCE(f.origin, s.origin) = :origin', 'WHERE (COALESCE(f.origin, s.origin) = :origin AND COALESCE(f.owner_id, s.owner_id) = :owner) OR (e.feature_id IS NULL AND e.spell_id IS NULL AND e.owner_id = :owner)', $sql);
            $params['owner'] = $actor->getId();
        }
        if ($scope === 'official') $sql .= ' OR (e.feature_id IS NULL AND e.spell_id IS NULL AND e.owner_id IS NULL)';
        $sql .= ' ORDER BY e.effect_key, e.version DESC';
        $items = [];
        foreach ($db->fetchAllAssociative($sql, $params) as $row) {
            $definition = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
            $items[] = [
                'key' => $row['effect_key'], 'version' => (int)$row['version'],
                'enabled' => (int)$row['enabled'] === 1,
                'hasLinkedHistory' => (int)$row['linked_history'] === 1,
                'sourceType' => $row['feature_id'] !== null ? 'feature' : ($row['spell_id'] !== null ? 'spell' : 'standalone'),
                'sourceId' => $row['feature_id'] === null && $row['spell_id'] === null ? null : (int)($row['feature_id'] ?? $row['spell_id']),
                'sourceName' => $row['source_name'] ?? 'Effet indépendant', 'definition' => $definition,
            ];
        }
        $visuals = (new ReferenceIconLibrary($db))->effects(array_column($items, 'key'));
        foreach ($items as &$item) $item += $visuals[$item['key'].':'.$item['version']] ?? [];
        unset($item);
        $names = [];
        $slugs = [];
        foreach ($items as $item) {
            foreach ($item['definition']['modifiers'] ?? [] as $modifier) {
                foreach ($modifier['conditions'] ?? [] as $condition) {
                    if (preg_match('/^(?:not-)?feature:(.+)$/', $condition, $matches)) $slugs[$matches[1]] = true;
                }
            }
        }
        foreach (array_keys($slugs) as $slug) {
            $name = $db->fetchOne("SELECT name FROM character_feature_definition WHERE slug = :slug AND (origin = 'OFFICIAL' OR (origin = 'CUSTOM' AND owner_id = :owner))", ['slug' => $slug, 'owner' => $actor->getId()]);
            if ($name !== false) $names[$slug] = $name;
        }
        return $this->json(['items' => $items, 'featureNames' => (object) $names, 'canEdit' => $scope === 'custom' || in_array(SpellCatalogue::ADMIN_ROLE, $actor->getRoles(), true)]);
    }
    private function actor(): User
    {
        $actor = $this->getUser();
        if (!$actor instanceof User) throw $this->createAccessDeniedException();
        return $actor;
    }

    #[Route('/reference/{scope}/temporary-effects/editor/{key}/icon', requirements: ['scope'=>'custom|official'], methods: ['PATCH'])]
    public function saveIcon(string $scope, string $key, Request $request, Connection $db, ReferenceIconLibrary $icons): JsonResponse
    {
        $actor = $this->actor();
        if ($scope === 'official' && !in_array(SpellCatalogue::ADMIN_ROLE, $actor->getRoles(), true)) throw $this->createAccessDeniedException();
        $data = $request->toArray();
        if (array_diff(array_keys($data), ['iconId', 'expectedIconId', 'expectedVersion']) || !array_key_exists('iconId', $data) || !array_key_exists('expectedIconId', $data) || !is_int($data['expectedVersion'] ?? null)) throw new BadRequestHttpException('Icône et version attendues requises.');
        $visual = $db->transactional(function () use ($scope, $key, $data, $db, $icons, $actor): array {
            // Same identity lock as mechanical edits and association changes.
            $identity = $db->fetchAssociative('SELECT id, icon_id FROM temporary_effect_definition WHERE effect_key=? AND version=1 FOR UPDATE', [$key]);
            if (!$identity) throw $this->createNotFoundException();
            $row = $db->fetchAssociative("SELECT e.version, COALESCE(f.origin, s.origin, CASE WHEN e.owner_id IS NULL THEN 'OFFICIAL' ELSE 'CUSTOM' END) AS origin, COALESCE(f.owner_id, s.owner_id, e.owner_id) AS owner_id FROM temporary_effect_definition e LEFT JOIN character_feature_definition f ON f.id=e.feature_id LEFT JOIN spell_definition s ON s.id=e.spell_id WHERE e.effect_key=? ORDER BY e.version DESC LIMIT 1", [$key]);
            if ($row['origin'] !== strtoupper($scope) || ($scope === 'custom' && (int)$row['owner_id'] !== $actor->getId())) throw $this->createNotFoundException();
            $previous = $identity['icon_id'] === null ? null : (int)$identity['icon_id'];
            if ((int)$row['version'] !== $data['expectedVersion'] || $previous !== $data['expectedIconId']) throw new ConflictHttpException('Icône ou définition modifiée : rechargez la bibliothèque.');
            $id = $icons->validate($data['iconId']);
            $db->update('temporary_effect_definition', ['icon_id'=>$id], ['id'=>$identity['id']]);
            return $icons->effects([$key])[$key.':'.$row['version']];
        });
        return $this->json($visual);
    }

    private function persistDraft(Connection $db, ?int $owner, array $payload, string $key, int $version): array
    {
        $payload = array_replace($payload, ['key'=>$key, 'version'=>$version, 'sourceType'=>'standalone', 'sourceKey'=>$key, 'stackingGroup'=>$key, 'manualRemoval'=>true]);
        unset($payload['spellApplication']);
        try { TemporaryEffectDefinition::fromArray($payload); }
        catch (\InvalidArgumentException $e) { throw new BadRequestHttpException($e->getMessage(), $e); }
        $db->executeStatement('INSERT INTO temporary_effect_definition (effect_key, version, owner_id, payload, enabled) VALUES (?, ?, ?, CAST(? AS jsonb), false)', [$key, $version, $owner, json_encode($payload, JSON_THROW_ON_ERROR)]);
        return ['key'=>$key, 'version'=>$version, 'enabled'=>false, 'sourceType'=>'standalone', 'sourceId'=>null, 'sourceName'=>'Effet indépendant', 'definition'=>$payload];
    }

    #[Route('/reference/{scope}/temporary-effects/editor', name: 'api_temporary_effect_create', requirements: ['scope'=>'custom|official'], methods: ['POST'])]
    public function create(string $scope, Request $request, Connection $db): JsonResponse
    {
        $actor = $this->actor();
        if ($scope === 'official' && !in_array(SpellCatalogue::ADMIN_ROLE, $actor->getRoles(), true)) throw $this->createAccessDeniedException();
        $owner = $scope === 'official' ? null : $actor->getId();
        $data = $request->toArray();
        $name = $data['name'] ?? null;
        if (!is_string($name) || trim($name) === '') throw new BadRequestHttpException('Nom requis.');
        $key = ($scope === 'official' ? 'official-' : 'custom-').bin2hex(random_bytes(16));
        $payload = ['name'=>trim($name), 'target'=>'self', 'durationLabel'=>'À définir', 'stackingPolicy'=>'reject', 'endOnShortRest'=>false, 'endOnLongRest'=>false, 'equipmentConditions'=>[], 'modifiers'=>[]];
        if (isset($data['duplicateKey'])) {
            if ($scope === 'official') throw new BadRequestHttpException('La duplication crée une copie personnalisée.');
            if (!is_string($data['duplicateKey']) || !is_int($data['expectedVersion'] ?? null)) throw new BadRequestHttpException('Source invalide.');
            $row = $db->fetchAssociative("SELECT e.payload, e.version FROM temporary_effect_definition e LEFT JOIN character_feature_definition f ON f.id=e.feature_id LEFT JOIN spell_definition s ON s.id=e.spell_id WHERE e.effect_key=:key AND (COALESCE(f.origin,s.origin)='OFFICIAL' OR (COALESCE(f.origin,s.origin)='CUSTOM' AND COALESCE(f.owner_id,s.owner_id)=:owner) OR (e.feature_id IS NULL AND e.spell_id IS NULL AND (e.owner_id=:owner OR e.owner_id IS NULL))) ORDER BY e.version DESC LIMIT 1", ['key'=>$data['duplicateKey'], 'owner'=>$actor->getId()]);
            if (!$row) throw $this->createNotFoundException('Effet inaccessible.');
            if ((int)$row['version'] !== $data['expectedVersion']) throw new ConflictHttpException('Source modifiée : rechargez la bibliothèque.');
            $payload = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
            $payload['stackingPolicy'] ??= $payload['sourceType'] === 'class-feature' ? 'reject' : 'coexist';
            $payload['name'] = trim($name);
        }
        return $this->json($this->persistDraft($db, $owner, $payload, $key, 1), 201);
    }

    #[Route('/reference/{scope}/temporary-effects/editor/{key}', name: 'api_temporary_effect_draft_save', requirements: ['scope'=>'custom|official'], methods: ['PUT'])]
    public function saveDraft(string $scope, string $key, Request $request, Connection $db): JsonResponse
    {
        $actor = $this->actor();
        if ($scope === 'official' && !in_array(SpellCatalogue::ADMIN_ROLE, $actor->getRoles(), true)) throw $this->createAccessDeniedException();
        $owner = $scope === 'official' ? null : $actor->getId();
        $data = $request->toArray();
        $result = $db->transactional(function () use ($key, $owner, $data, $db): array {
            // Lock the immutable first version to serialize concurrent edits.
            $first = $db->fetchOne('SELECT id FROM temporary_effect_definition WHERE effect_key=? AND version=1 AND owner_id IS NOT DISTINCT FROM CAST(? AS integer) AND feature_id IS NULL AND spell_id IS NULL FOR UPDATE', [$key, $owner]);
            if (!$first) throw $this->createNotFoundException('Effet inaccessible.');
            if ($db->fetchOne('SELECT 1 FROM temporary_effect_definition WHERE effect_key=? AND (spell_id IS NOT NULL OR feature_id IS NOT NULL) LIMIT 1', [$key])) throw new ConflictHttpException('Cet effet est déjà associé.');
            $version = (int)$db->fetchOne('SELECT MAX(version) FROM temporary_effect_definition WHERE effect_key=?', [$key]);
            if (($data['expectedVersion'] ?? null) !== $version) throw new ConflictHttpException('Définition modifiée : rechargez le formulaire.');
            if (($data['enabled'] ?? null) !== false || !is_array($data['definition'] ?? null)) throw new BadRequestHttpException('Brouillon invalide.');
            return $this->persistDraft($db, $owner, $data['definition'], $key, $version+1);
        });
        return $this->json($result + ((new ReferenceIconLibrary($db))->effects([$result['key']])[$result['key'].':'.$result['version']] ?? []));
    }
    #[Route('/reference/official/temporary-effects/editor/{key}/spell', name: 'api_temporary_effect_associate_spell', methods: ['POST'])]
    public function associateSpell(string $key, Request $request, Connection $db, \App\Service\TemporaryEffectCatalogue $catalogue): JsonResponse
    {
        $actor = $this->actor();
        if (!in_array(SpellCatalogue::ADMIN_ROLE, $actor->getRoles(), true)) throw $this->createAccessDeniedException();
        $data = $request->toArray();
        foreach (['spellId', 'expectedVersion', 'maximumTargets', 'additionalTargetsPerLevel'] as $field) {
            if (!is_int($data[$field] ?? null)) throw new BadRequestHttpException('Paramètre invalide : '.$field);
        }
        $result = $db->transactional(function () use ($db, $key, $data): array {
            $first = $db->fetchOne('SELECT id FROM temporary_effect_definition WHERE effect_key=? AND version=1 AND owner_id IS NULL AND feature_id IS NULL FOR UPDATE', [$key]);
            if (!$first) throw $this->createNotFoundException('Effet indépendant officiel inaccessible.');
            $row = $db->fetchAssociative('SELECT * FROM temporary_effect_definition WHERE effect_key=? ORDER BY version DESC LIMIT 1', [$key]);
            if ((int)$row['version'] !== $data['expectedVersion'] || $row['spell_id'] !== null || $row['feature_id'] !== null || $row['owner_id'] !== null) throw new ConflictHttpException('Effet modifié ou déjà associé.');
            $spell = $db->fetchAssociative("SELECT *, CASE WHEN concentration THEN 1 ELSE 0 END AS needs_concentration, CASE WHEN multiple_targets THEN 1 ELSE 0 END AS has_multiple_targets FROM spell_definition WHERE id=? AND origin='OFFICIAL' AND edition='2014' FOR UPDATE", [$data['spellId']]);
            if (!$spell || !$spell['import_key']) throw $this->createNotFoundException('Sort officiel inaccessible.');
            if ($db->fetchOne('SELECT 1 FROM temporary_effect_definition e WHERE e.spell_id=? AND NOT EXISTS (SELECT 1 FROM temporary_effect_definition newer WHERE newer.effect_key=e.effect_key AND newer.version>e.version) LIMIT 1', [$data['spellId']])) throw new ConflictHttpException('Ce sort possède déjà une définition.');
            if (in_array($spell['import_key'], ['aidedd-2014:aide', 'aidedd-2014:festin-des-heros'], true)) throw new ConflictHttpException('Ce sort utilise déjà un moteur spécifique.');
            $this->validateSpellTargeting($spell, $data['maximumTargets'], $data['additionalTargetsPerLevel']);
            $payload = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
            $concentration = (int)$spell['needs_concentration'] === 1;
            $payload = array_replace($payload, ['version'=>(int)$row['version']+1, 'sourceType'=>'spell', 'sourceKey'=>$spell['import_key'], 'target'=>$spell['target_type'] === 'self' ? 'self' : 'character', 'concentration'=>$concentration, 'durationLabel'=>$spell['duration'], 'stackingPolicy'=>$concentration ? 'coexist' : ($payload['stackingPolicy'] ?? 'replace'), 'spellApplication'=>['importKey'=>$spell['import_key'], 'baseLevel'=>(int)$spell['level'], 'maximumTargets'=>$data['maximumTargets'], 'additionalTargetsPerLevel'=>$data['additionalTargetsPerLevel']]]);
            unset($payload['activation']);
            try { TemporaryEffectDefinition::fromArray($payload); }
            catch (\InvalidArgumentException $e) { throw new BadRequestHttpException($e->getMessage(), $e); }
            $db->executeStatement('INSERT INTO temporary_effect_definition (effect_key, version, spell_id, payload, enabled) VALUES (?, ?, ?, CAST(? AS jsonb), true)', [$key, $payload['version'], $data['spellId'], json_encode($payload, JSON_THROW_ON_ERROR)]);
            return ['key'=>$key, 'version'=>$payload['version'], 'enabled'=>true, 'sourceType'=>'spell', 'sourceId'=>$data['spellId'], 'sourceName'=>$spell['name'], 'definition'=>$payload];
        });
        $catalogue->reset();
        return $this->json($result + ((new ReferenceIconLibrary($db))->effects([$result['key']])[$result['key'].':'.$result['version']] ?? []));
    }

    #[Route('/reference/official/temporary-effects/editor/{key}/spell', name: 'api_temporary_effect_spell_save', methods: ['PUT'])]
    public function saveSpell(string $key, Request $request, Connection $db, \App\Service\TemporaryEffectCatalogue $catalogue): JsonResponse
    {
        return $this->saveAssociatedSpell($key, $request, $db, $catalogue, false);
    }

    #[Route('/reference/official/temporary-effects/editor/{key}/spell', name: 'api_temporary_effect_spell_targeting_save', methods: ['PATCH'])]
    public function saveSpellTargeting(string $key, Request $request, Connection $db, \App\Service\TemporaryEffectCatalogue $catalogue): JsonResponse
    {
        return $this->saveAssociatedSpell($key, $request, $db, $catalogue, true);
    }

    private function validateSpellTargeting(array $spell, int $maximum, int $extra): void
    {
        try { \App\Service\SpellEffectTargeting::validate($spell, $maximum, $extra); }
        catch (\InvalidArgumentException $e) { throw new BadRequestHttpException($e->getMessage(), $e); }
    }

    private function saveAssociatedSpell(string $key, Request $request, Connection $db, \App\Service\TemporaryEffectCatalogue $catalogue, bool $targetingOnly): JsonResponse
    {
        $actor = $this->actor();
        if (!in_array(SpellCatalogue::ADMIN_ROLE, $actor->getRoles(), true)) throw $this->createAccessDeniedException();
        $data = $request->toArray();
        if ($targetingOnly) {
            $fields = ['expectedVersion', 'spellId', 'maximumTargets', 'additionalTargetsPerLevel'];
            if (array_diff(array_keys($data), $fields)) throw new BadRequestHttpException('Paramètres de ciblage invalides.');
            foreach ($fields as $field) if (!is_int($data[$field] ?? null)) throw new BadRequestHttpException('Paramètre invalide : '.$field);
        } elseif (!is_int($data['expectedVersion'] ?? null) || !is_array($data['definition'] ?? null) || array_diff(array_keys($data), ['expectedVersion', 'definition'])) throw new BadRequestHttpException('Définition et version requises.');
        $result = $db->transactional(function () use ($db, $key, $data, $targetingOnly): array {
            // Serialize edits, association and dissociation on the same immutable identity.
            if (!$db->fetchOne('SELECT id FROM temporary_effect_definition WHERE effect_key=? AND version=1 AND owner_id IS NULL AND feature_id IS NULL FOR UPDATE', [$key])) throw $this->createNotFoundException('Effet officiel inaccessible.');
            $row = $db->fetchAssociative('SELECT *, CASE WHEN enabled THEN 1 ELSE 0 END AS is_enabled FROM temporary_effect_definition WHERE effect_key=? ORDER BY version DESC LIMIT 1', [$key]);
            if ((int)$row['version'] !== $data['expectedVersion'] || $row['spell_id'] === null || $row['feature_id'] !== null || $row['owner_id'] !== null) throw new ConflictHttpException('Définition ou association modifiée : rechargez le formulaire.');
            if ($targetingOnly && (int)$row['spell_id'] !== $data['spellId']) throw new ConflictHttpException('Association modifiée : rechargez le formulaire.');
            $spell = $db->fetchAssociative("SELECT *, CASE WHEN multiple_targets THEN 1 ELSE 0 END AS has_multiple_targets FROM spell_definition WHERE id=? AND origin='OFFICIAL' AND edition='2014' FOR UPDATE", [$row['spell_id']]);
            if (!$spell) throw $this->createNotFoundException('Sort officiel inaccessible.');
            $previous = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
            $payload = $targetingOnly ? $previous : $data['definition'];
            if ($targetingOnly) {
                $this->validateSpellTargeting($spell, $data['maximumTargets'], $data['additionalTargetsPerLevel']);
                if (!isset($payload['spellApplication']) || $payload['spellApplication']['baseLevel'] !== (int)$spell['level']) throw new BadRequestHttpException('Politique de ciblage absente ou niveau de base incohérent.');
                $payload['spellApplication']['maximumTargets'] = $data['maximumTargets'];
                $payload['spellApplication']['additionalTargetsPerLevel'] = $data['additionalTargetsPerLevel'];
            }
            $mutable = ['name', 'informationalBenefits', 'modifiers', 'equipmentConditions', 'manualEndConditions', 'endOnShortRest', 'endOnLongRest'];
            foreach (array_unique([...array_keys($previous), ...array_keys($payload)]) as $field) {
                if (in_array($field, $mutable, true) || $targetingOnly && $field === 'spellApplication') continue;
                $old = $previous[$field] ?? null;
                $new = $payload[$field] ?? null;
                // JSON objects have no meaningful property order (PostgreSQL JSONB sorts them).
                if (is_array($old)) ksort($old);
                if (is_array($new)) ksort($new);
                if (array_key_exists($field, $previous) !== array_key_exists($field, $payload) || $old !== $new) throw new BadRequestHttpException('Paramètre hérité ou protégé : '.$field);
            }
            $payload['version'] = (int)$row['version'] + 1;
            try { TemporaryEffectDefinition::fromArray($payload); }
            catch (\InvalidArgumentException $e) { throw new BadRequestHttpException($e->getMessage(), $e); }
            $db->executeStatement('UPDATE temporary_effect_definition SET enabled=false WHERE effect_key=? AND enabled=true', [$key]);
            $enabled = (int)$row['is_enabled'] === 1;
            $db->executeStatement('INSERT INTO temporary_effect_definition (effect_key, version, spell_id, payload, enabled) VALUES (?, ?, ?, CAST(? AS jsonb), CAST(? AS boolean))', [$key, $payload['version'], $row['spell_id'], json_encode($payload, JSON_THROW_ON_ERROR), $enabled ? 'true' : 'false']);
            return ['key'=>$key, 'version'=>$payload['version'], 'enabled'=>$enabled, 'hasLinkedHistory'=>true, 'sourceType'=>'spell', 'sourceId'=>(int)$row['spell_id'], 'sourceName'=>$spell['name'], 'definition'=>$payload];
        });
        $catalogue->reset();
        return $this->json($result + ((new ReferenceIconLibrary($db))->effects([$result['key']])[$result['key'].':'.$result['version']] ?? []));
    }

    #[Route('/reference/official/temporary-effects/editor/{key}/spell', name: 'api_temporary_effect_dissociate_spell', methods: ['DELETE'])]
    public function dissociateSpell(string $key, Request $request, Connection $db, \App\Service\TemporaryEffectCatalogue $catalogue): JsonResponse
    {
        $actor = $this->actor();
        if (!in_array(SpellCatalogue::ADMIN_ROLE, $actor->getRoles(), true)) throw $this->createAccessDeniedException();
        $data = $request->toArray();
        if (!is_int($data['spellId'] ?? null) || !is_int($data['expectedVersion'] ?? null)) throw new BadRequestHttpException('Sort et version requis.');
        $result = $db->transactional(function () use ($db, $key, $data): array {
            // Same lock order as association: immutable identity first, then the official spell.
            $first = $db->fetchOne('SELECT id FROM temporary_effect_definition WHERE effect_key=? AND version=1 AND owner_id IS NULL AND feature_id IS NULL FOR UPDATE', [$key]);
            if (!$first) throw $this->createNotFoundException('Effet officiel inaccessible.');
            $row = $db->fetchAssociative('SELECT * FROM temporary_effect_definition WHERE effect_key=? ORDER BY version DESC LIMIT 1', [$key]);
            if ((int)$row['version'] !== $data['expectedVersion'] || $row['spell_id'] === null || (int)$row['spell_id'] !== $data['spellId'] || $row['feature_id'] !== null || $row['owner_id'] !== null) {
                throw new ConflictHttpException('Association modifiée : rechargez le formulaire.');
            }
            if (!$db->fetchOne("SELECT id FROM spell_definition WHERE id=? AND origin='OFFICIAL' AND edition='2014' FOR UPDATE", [$data['spellId']])) throw $this->createNotFoundException('Sort officiel inaccessible.');
            // Keep historical payloads and spell references readable by active occurrences.
            $db->executeStatement('UPDATE temporary_effect_definition SET enabled=false WHERE effect_key=? AND enabled=true', [$key]);
            $payload = json_decode($row['payload'], true, 512, JSON_THROW_ON_ERROR);
            return $this->persistDraft($db, null, $payload, $key, (int)$row['version']+1) + ['hasLinkedHistory'=>true];
        });
        $catalogue->reset();
        return $this->json($result + ((new ReferenceIconLibrary($db))->effects([$result['key']])[$result['key'].':'.$result['version']] ?? []));
    }

    #[Route('/reference/{scope}/temporary-effects/editor/{key}', name: 'api_temporary_effect_draft_delete', requirements: ['scope'=>'custom|official'], methods: ['DELETE'])]
    public function deleteDraft(string $scope, string $key, Request $request, Connection $db): JsonResponse
    {
        $actor = $this->actor();
        if ($scope === 'official' && !in_array(SpellCatalogue::ADMIN_ROLE, $actor->getRoles(), true)) throw $this->createAccessDeniedException();
        $owner = $scope === 'official' ? null : $actor->getId();
        $expected = $request->query->getInt('expectedVersion');
        $db->transactional(function () use ($db, $owner, $key, $expected): void {
            $first = $db->fetchOne('SELECT id FROM temporary_effect_definition WHERE effect_key=? AND version=1 AND owner_id IS NOT DISTINCT FROM CAST(? AS integer) FOR UPDATE', [$key, $owner]);
            if (!$first) throw $this->createNotFoundException('Effet inaccessible.');
            $rows = $db->fetchAllAssociative('SELECT version, owner_id, feature_id, spell_id, CASE WHEN enabled THEN 1 ELSE 0 END AS enabled FROM temporary_effect_definition WHERE effect_key=? ORDER BY version DESC FOR UPDATE', [$key]);
            if ((int)$rows[0]['version'] !== $expected) throw new ConflictHttpException('Définition modifiée : rechargez la bibliothèque.');
            foreach ($rows as $row) {
                if (($row['owner_id'] === null ? null : (int)$row['owner_id']) !== $owner || $row['feature_id'] !== null || $row['spell_id'] !== null || (int)$row['enabled'] !== 0) {
                    throw new ConflictHttpException('Cet effet ne peut pas être supprimé.');
                }
            }
            if ($db->fetchOne('SELECT 1 FROM character_active_effect WHERE effect_type=? LIMIT 1', [$key])) {
                throw new ConflictHttpException('Cet effet est référencé par un personnage.');
            }
            $db->executeStatement('DELETE FROM temporary_effect_definition WHERE effect_key=? AND owner_id IS NOT DISTINCT FROM CAST(? AS integer)', [$key, $owner]);
        });
        return $this->json(['deleted' => true]);
    }
}
