<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Component\HttpKernel\Exception\{BadRequestHttpException, ConflictHttpException, NotFoundHttpException};

/** Personal assignments; no definition creation and no runtime state mutation. */
final class CustomReferenceResourceRuleService
{
    private const SOURCES = [
        'class' => ['character_class', 'character_class_id'],
        'subclass' => ['character_subclass', 'character_subclass_id'],
        'race' => ['character_race', 'character_race_id'],
        'feat' => ['feat', 'feat_id'],
    ];
    private const FIELDS = ['resourceDefinitionId', 'sourceType', 'sourceId', 'unlockLevel', 'maximumBonus'];

    public function __construct(private readonly Connection $db) {}

    public function editorList(User $actor,bool $official,?int $targetId=null): array
    {
        if ($official) $this->editorAdmin($actor);
        $rows=$this->db->fetchAllAssociative("SELECT * FROM trackable_resource_rule WHERE (origin='OFFICIAL' AND owner_id IS NULL)".($official?'':" OR (origin='CUSTOM' AND owner_id=:owner)").' ORDER BY id',$official?[]:['owner'=>$actor->getId()]);
        $result=[];
        foreach($rows as $row) {
            if ($targetId!==null && (int)$row['resource_definition_id']!==$targetId) continue;
            if ($this->serialize($row)!==null) $result[]=$this->editorView($row,$official);
        }
        return ['rules'=>$result];
    }

    private function editorAdmin(User $actor): void
    {
        if (!in_array(SpellCatalogue::ADMIN_ROLE,$actor->getRoles(),true)) throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException('Administration officielle requise.');
    }

    private function editorView(array $row,bool $official): array
    {
        $data=$this->data($row); $view=$this->serialize($row);
        $out=['id'=>(int)$row['id'],'origin'=>$row['origin'],'editable'=>$official?$row['origin']==='OFFICIAL':$row['origin']==='CUSTOM',
            'sourceType'=>$data['sourceType'],'sourceId'=>$data['sourceId'],'sourceName'=>$view['source']['name'],
            'unlockLevel'=>$data['unlockLevel'],'maximumBonus'=>$data['maximumBonus'],'maximumOverride'=>$row['maximum_override']===null?null:(int)$row['maximum_override']];

        return $out + ['rechargeTypeOverride' => $row['recharge_type_override'] ?? null];
    }

    public function saveEditor(?int $id,array $payload,User $actor,bool $official,bool $delete=false): ?array
    {
        if ($official) $this->editorAdmin($actor);
        return $this->write(function() use($id,$payload,$actor,$official,$delete) {
            $this->lockUsage();
            $row=$id===null?null:$this->db->fetchAssociative('SELECT * FROM trackable_resource_rule WHERE id=? FOR UPDATE',[$id]);
            if ($id!==null) {
                if (!$row || ($row['origin']==='CUSTOM' && (int)$row['owner_id']!==$actor->getId()) || ($official && $row['origin']!=='OFFICIAL') || $this->serialize($row)===null) throw new NotFoundHttpException('Attribution indisponible.');
                if (!$official && $row['origin']!=='CUSTOM') throw new \Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException('Attribution officielle en lecture seule.');
            }
            if ($delete) {
                if (!$row) throw new NotFoundHttpException();
                if ($this->editorUsed($row)) throw new ConflictHttpException('Attribution utilisée.');
                $this->db->delete('trackable_resource_rule',['id'=>$id]); return null;
            }
            $extra=array_key_exists('maximumOverride',$payload)?$payload['maximumOverride']:($row?($row['maximum_override']===null?null:(int)$row['maximum_override']):null);
            if ($extra!==null && !$this->integer($extra,0,2147483647)) throw new BadRequestHttpException('Paramètre maximumOverride invalide.');
            unset($payload['maximumOverride']);
            $recharge = array_key_exists('rechargeTypeOverride', $payload) ? $payload['rechargeTypeOverride'] : ($row['recharge_type_override'] ?? null);
            if ($recharge !== null && (!is_string($recharge) || \App\Enum\ResourceRechargeType::tryFrom($recharge) === null)) throw new BadRequestHttpException('Recharge de palier invalide.');
            unset($payload['rechargeTypeOverride']);
            $data=$this->validate($payload,$row?$this->data($row):null,$actor);
            if ($row) foreach(['resourceDefinitionId','sourceType','sourceId'] as $key) if ($data[$key]!==$this->data($row)[$key]) throw new ConflictHttpException('Identité de relation immuable.');
            if ($official && ($this->reference('trackable_resource_definition',$data['resourceDefinitionId'],null)===null || $this->reference(self::SOURCES[$data['sourceType']][0],$data['sourceId'],null)===null)) throw new BadRequestHttpException('Une attribution officielle exige des dépendances officielles.');
            $columns=$this->columns($data)+['maximum_override'=>$extra, 'recharge_type_override'=>$recharge];
            if ($row) {
                if (($data!==$this->data($row) || $extra!==($row['maximum_override']===null?null:(int)$row['maximum_override']) || $recharge!==($row['recharge_type_override'] ?? null)) && $this->editorUsed($row)) throw new ConflictHttpException('Attribution utilisée.');
                $this->db->update('trackable_resource_rule',$columns,['id'=>$id]);
            } else {
                $this->db->insert('trackable_resource_rule',$columns+['origin'=>$official?'OFFICIAL':'CUSTOM','owner_id'=>$official?null:$actor->getId(),'maximum_override'=>$extra]);
                $id=(int)$this->db->lastInsertId();
            }
            return $this->editorView($this->db->fetchAssociative('SELECT * FROM trackable_resource_rule WHERE id=?',[$id]),$official);
        });
    }

    private function editorUsed(array $row): bool
    {
        if ($row['origin']==='CUSTOM') return $this->countCharacters($row)>0;
        $data=$this->data($row);
        $condition=match($data['sourceType']) {
            'class'=>'EXISTS (SELECT 1 FROM character_class_level l WHERE l.character_id=c.id AND l.character_class_id=:source)',
            'subclass'=>'EXISTS (SELECT 1 FROM character_class_level l WHERE l.character_id=c.id AND l.subclass_id=:source)',
            'race'=>'c.race_id IN (WITH RECURSIVE races AS (SELECT id FROM character_race WHERE id=:source UNION SELECT r.id FROM character_race r JOIN races p ON r.parent_race_id=p.id) SELECT id FROM races)',
            'feat'=>'EXISTS (SELECT 1 FROM character_feat f JOIN character_build b ON b.id=f.build_id WHERE b.character_id=c.id AND f.feat_id=:source)',

        };
        return (bool)$this->db->fetchOne('SELECT 1 FROM "character" c WHERE '.$condition.' LIMIT 1',['source'=>$data['sourceId']]);
    }


    public function list(User $owner): array
    {
        $rules = [];
        foreach ($this->db->fetchAllAssociative(
            "SELECT * FROM trackable_resource_rule WHERE origin = 'CUSTOM' AND owner_id = ? ORDER BY id",
            [$owner->getId()],
        ) as $row) {
            $rule = $this->serialize($row);
            if ($rule !== null) $rules[] = $rule;
        }
        return $rules;
    }

    public function get(int $id, User $owner): array
    {
        return $this->serialize($this->owned($id, $owner)) ?? throw new NotFoundHttpException('Attribution introuvable.');
    }

    public function create(array $payload, User $owner): array
    {
        return $this->write(function () use ($payload, $owner): array {
            $this->lockUsage();
            $data = $this->validate($payload, null, $owner);
            $this->db->insert('trackable_resource_rule', $this->columns($data) + [
                'origin' => 'CUSTOM', 'owner_id' => $owner->getId(), 'maximum_override' => null,
            ]);
            return $this->get((int) $this->db->lastInsertId(), $owner);
        });
    }

    public function patch(int $id, array $payload, User $owner): array
    {
        return $this->write(function () use ($id, $payload, $owner): array {
            $this->get($id, $owner);
            $this->lockUsage();
            $row = $this->owned($id, $owner, true);
            $current = $this->data($row);
            $data = $this->validate($payload, $current, $owner);
            if ($data !== $current) {
                if ($this->countCharacters($row) > 0) throw new ConflictHttpException('Cette attribution est utilisée : sa structure est figée.');
                $this->db->update('trackable_resource_rule', $this->columns($data), ['id' => $id]);
            }
            return $this->get($id, $owner);
        });
    }

    public function delete(int $id, User $owner): void
    {
        $this->write(function () use ($id, $owner): void {
            $this->get($id, $owner);
            $this->lockUsage();
            $row = $this->owned($id, $owner, true);
            if ($this->countCharacters($row) > 0) throw new ConflictHttpException('Cette attribution est utilisée et ne peut pas être supprimée.');
            $this->db->delete('trackable_resource_rule', ['id' => $id]);
        });
    }

    /** Read-only diagnostic using the same policy as PATCH/DELETE. */
    public function usageCount(int $id, User $owner): int
    {
        return $this->countCharacters($this->owned($id, $owner));
    }

    private function write(callable $operation): mixed
    {
        try {
            return $this->db->transactional($operation);
        } catch (UniqueConstraintViolationException $error) {
            throw new ConflictHttpException('Cette attribution existe déjà.', $error);
        }
    }

    private function lockUsage(): void
    {
        // Same parent-first prefix as Resource/Feature CRUD. Acquisition and campaign
        // writes cannot race the usage check. No runtime writer needs to be changed.
        $this->db->executeStatement('LOCK TABLE trackable_resource_definition,
            trackable_resource_rule, character_class, character_subclass, character_race, feat,
            campaign, "character", character_class_level, character_build, character_feat IN SHARE ROW EXCLUSIVE MODE');
    }

    private function owned(int $id, User $owner, bool $lock = false): array
    {
        $row = $this->db->fetchAssociative(
            "SELECT * FROM trackable_resource_rule WHERE id = ? AND origin = 'CUSTOM' AND owner_id = ?".($lock ? ' FOR UPDATE' : ''),
            [$id, $owner->getId()],
        );
        if ($row === false || $this->serialize($row) === null) throw new NotFoundHttpException('Attribution introuvable.');
        return $row;
    }

    private function countCharacters(array $row): int
    {
        $data = $this->data($row);
        // UNION (not ALL) also terminates if a corrupt racial ancestry contains a cycle.
        $prefix = $data['sourceType'] === 'race' ? 'WITH RECURSIVE races(id) AS (
            SELECT id FROM character_race WHERE id = :source
            UNION SELECT r.id FROM character_race r JOIN races p ON r.parent_race_id = p.id) ' : '';
        $condition = match ($data['sourceType']) {
            'class' => 'EXISTS (SELECT 1 FROM character_class_level a WHERE a.character_id = c.id AND a.character_class_id = :source)',
            'subclass' => 'EXISTS (SELECT 1 FROM character_class_level a WHERE a.character_id = c.id AND a.subclass_id = :source)',
            'race' => 'c.race_id IN (SELECT id FROM races)',
            'feat' => 'EXISTS (SELECT 1 FROM character_feat a JOIN character_build b ON b.id = a.build_id WHERE b.character_id = c.id AND a.feat_id = :source)',
        };
        return (int) $this->db->fetchOne($prefix.'SELECT count(*) FROM "character" c
            JOIN campaign p ON p.id = c.campaign_id WHERE p.owner_id = :owner AND '.$condition,
            ['owner' => $row['owner_id'], 'source' => $data['sourceId']],
        );
    }

    private function validate(array $payload, ?array $current, User $owner): array
    {
        if (array_diff(array_keys($payload), self::FIELDS) !== []) throw new BadRequestHttpException('Le payload contient un champ inconnu ou interdit.');
        $data = array_replace(array_fill_keys(self::FIELDS, null), ['maximumBonus' => 0], $current ?? [], $payload);
        if (!is_string($data['sourceType']) || !isset(self::SOURCES[$data['sourceType']])) throw new BadRequestHttpException('Type de source invalide.');
        if ($current !== null && $data['sourceType'] !== $current['sourceType']) {
            // A new family must identify its own source explicitly. Never reuse an ID
            // belonging to another table. Require the new family's level explicitly.
            if (!array_key_exists('sourceId', $payload)) throw new BadRequestHttpException('La nouvelle source doit être identifiée.');
            $data['unlockLevel'] = $payload['unlockLevel'] ?? null;
        }
        foreach (['resourceDefinitionId', 'sourceId'] as $key) {
            if (!$this->integer($data[$key], 1, 2147483647)) throw new BadRequestHttpException('Les références doivent être des entiers positifs.');
        }
        if (!$this->integer($data['unlockLevel'], 1, 20)) throw new BadRequestHttpException('Le niveau doit être un entier entre 1 et 20.');
        // The entity rejects negatives; zero grants access without increasing the maximum.
        if (!$this->integer($data['maximumBonus'], 0, 2147483647)) throw new BadRequestHttpException('Le bonus doit être un entier entre 0 et 2147483647.');
        if ($this->reference('trackable_resource_definition', $data['resourceDefinitionId'], $owner->getId()) === null) {
            throw new BadRequestHttpException('La ressource sélectionnée est indisponible.');
        }
        if ($this->reference(self::SOURCES[$data['sourceType']][0], $data['sourceId'], $owner->getId()) === null) {
            throw new BadRequestHttpException('La source sélectionnée est indisponible.');
        }
        return $data;
    }

    private function integer(mixed $value, int $minimum, int $maximum): bool
    {
        return is_int($value) && $value >= $minimum && $value <= $maximum;
    }

    /** DBAL equivalent of ReferenceVisibility::allows, including dependency ownership.
     * Tables/columns come exclusively from internal constants; fresh reads avoid stale
     * ORM entities after a relation update in the same process. Never change parents.
     */
    private function reference(string $table, int $id, ?int $owner, array $visited = []): ?array
    {
        $key = $table.':'.$id;
        if (isset($visited[$key])) return null;
        $visited[$key] = true;
        $row = $this->db->fetchAssociative('SELECT * FROM '.$table.' WHERE id = ?', [$id]);
        if ($row === false) return null;
        if ($row['origin'] === 'OFFICIAL') {
            if ($row['owner_id'] !== null) return null;
            $dependencyOwner = null;
        } elseif ($row['origin'] === 'CUSTOM' && $owner !== null && (int) $row['owner_id'] === $owner) {
            $dependencyOwner = $owner;
        } else {
            return null;
        }
        $dependency = match ($table) {
            'character_subclass' => ['character_class', 'character_class_id'],
            'character_race' => ['character_race', 'parent_race_id'],
            default => null,
        };
        if ($dependency !== null && $row[$dependency[1]] !== null
            && $this->reference($dependency[0], (int) $row[$dependency[1]], $dependencyOwner, $visited) === null) return null;
        return ['id' => (int) $row['id'], 'name' => $row['name'], 'slug' => $row['slug'], 'origin' => $row['origin']];
    }

    private function data(array $row): array
    {
        foreach (self::SOURCES as $type => [, $column]) {
            if ($row[$column] !== null) {
                return ['resourceDefinitionId' => (int) $row['resource_definition_id'], 'sourceType' => $type,
                    'sourceId' => (int) $row[$column], 'unlockLevel' => (int) $row['unlock_level'],
                    'maximumBonus' => (int) $row['maximum_bonus']];
            }
        }
        throw new \LogicException('Attribution sans source.');
    }

    private function columns(array $data): array
    {
        $columns = ['resource_definition_id' => $data['resourceDefinitionId'],
            'unlock_level' => $data['unlockLevel'], 'maximum_bonus' => $data['maximumBonus']];
        foreach (self::SOURCES as $type => [, $column]) $columns[$column] = $data['sourceType'] === $type ? $data['sourceId'] : null;
        return $columns;
    }

    private function serialize(array $row): ?array
    {
        $data = $this->data($row);
        $owner = (int) $row['owner_id'];
        $resource = $this->reference('trackable_resource_definition', $data['resourceDefinitionId'], $owner);
        $source = $this->reference(self::SOURCES[$data['sourceType']][0], $data['sourceId'], $owner);
        if ($resource === null || $source === null) return null;
        return ['id' => (int) $row['id'], 'resourceDefinition' => $resource,
            'source' => ['type' => $data['sourceType']] + $source,
            'unlockLevel' => $data['unlockLevel'], 'maximumBonus' => $data['maximumBonus']];
    }
}
