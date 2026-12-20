<?php

declare(strict_types=1);

namespace App\Service;

/** Server-owned, session-scoped receipts. No eviction, mutation, transaction or replay execution.
 * Retain for the session state's lifetime. JSON grows with accepted casts; a future size
 * limit must refuse NEW commands, never evict receipts and silently permit identifier reuse.
 */
final class SpellCastReceipts
{
    public const STATE_KEY = 'spellCastReceipts';

    public static function normalizeUuid(mixed $id): string
    {
        if (!is_string($id) || !preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/i', $id)) {
            throw new \InvalidArgumentException('invalid_request_id');
        }
        return strtolower($id);
    }

    /** Syntax only; deliberately independent of current spell eligibility. */
    public static function normalizeCommand(array $command): array
    {
        $required = ['revision','requestId','sourceKey','method','castingLevel'];
        if (array_diff($required, array_keys($command))
            || array_diff(array_keys($command), [...$required, 'targetCharacterIds', 'hitPointRoll', 'metamagic', 'metamagics', 'progressionCost', 'invocation'])
            || !is_int($command['revision']) || $command['revision'] < 1
            || !is_string($command['sourceKey']) || $command['sourceKey'] === '' || strlen($command['sourceKey']) > 255
            || !in_array($command['method'], ['standard-slot','pact-slot','cantrip','ritual','resource','arcanum','item-charges','item-limited','scroll','progression'], true)
            || !is_int($command['castingLevel']) || $command['castingLevel'] < 0 || $command['castingLevel'] > 9) {
            throw new \InvalidArgumentException('invalid_command');
        }
        $normalized = ['revision'=>$command['revision'], 'requestId'=>self::normalizeUuid($command['requestId']),
            'sourceKey'=>$command['sourceKey'], 'method'=>$command['method'], 'castingLevel'=>$command['castingLevel']];
        if (array_key_exists('progressionCost', $command)) {
            if ($command['method'] !== 'progression' || !is_int($command['progressionCost']) || $command['progressionCost'] < 1 || $command['progressionCost'] > 2147483647) throw new \InvalidArgumentException('invalid_progression_cost');
            $normalized['progressionCost']=$command['progressionCost'];
        }
        if (array_key_exists('targetCharacterIds', $command)) {
            $ids = $command['targetCharacterIds'];
            if (!is_array($ids) || !array_is_list($ids) || count($ids) > 12) {
                throw new \InvalidArgumentException('invalid_targets');
            }
            foreach ($ids as $id) {
                if (!is_int($id) || $id < 1 || $id > 2147483647) throw new \InvalidArgumentException('invalid_targets');
            }
            if (count(array_unique($ids)) !== count($ids)) throw new \InvalidArgumentException('duplicate_targets');
            sort($ids, SORT_NUMERIC);
            $normalized['targetCharacterIds'] = $ids;
        }
        if (array_key_exists('hitPointRoll', $command)) {
            if (!isset($normalized['targetCharacterIds']) || !is_int($command['hitPointRoll'])
                || $command['hitPointRoll'] < 2 || $command['hitPointRoll'] > 20) {
                throw new \InvalidArgumentException('invalid_hit_point_roll');
            }
            $normalized['hitPointRoll'] = $command['hitPointRoll'];
        }
        if (array_key_exists('metamagic', $command)) {
            if (!is_string($command['metamagic']) || !preg_match('/\Ametamagic-[a-z-]{1,80}\z/', $command['metamagic'])) {
                throw new \InvalidArgumentException('invalid_metamagic');
            }
            $normalized['metamagic'] = $command['metamagic'];
        }
        if (array_key_exists('metamagics', $command)) {
            $keys = $command['metamagics'];
            if (isset($normalized['metamagic']) || !is_array($keys) || !array_is_list($keys) || count($keys) > 2) throw new \InvalidArgumentException('invalid_metamagics');
            foreach ($keys as $key) {
                if (!is_string($key) || !preg_match('/\Ametamagic-[a-z-]{1,80}\z/', $key)) throw new \InvalidArgumentException('invalid_metamagic');
            }
            if (count(array_unique($keys)) !== count($keys)
                || (count($keys) === 2 && !in_array('metamagic-empowered-spell', $keys, true))) throw new \InvalidArgumentException('invalid_metamagic_combination');
            sort($keys, SORT_STRING);
            // Keep historical single-option receipts replayable, regardless of request spelling.
            if (count($keys) === 1) $normalized['metamagic'] = $keys[0];
            elseif ($keys !== []) $normalized['metamagics'] = $keys;
        }
        if (array_key_exists('invocation',$command)) {
            $invocation = $command['invocation'];
            if (!is_array($invocation) || !self::keys($invocation,['fingerprint','selection'])
                || !is_string($invocation['fingerprint']) || !preg_match('/\A[a-f0-9]{64}\z/',$invocation['fingerprint'])
                || !is_array($invocation['selection'])) throw new \InvalidArgumentException('invalid_invocation');
            try { $selection = SpellInvocationRule::normalizeSelection($invocation['selection']); }
            catch (\Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException $error) {
                throw new \InvalidArgumentException('invalid_invocation',0,$error);
            }
            $normalized['invocation'] = ['fingerprint'=>$invocation['fingerprint'],'selection'=>$selection];
        }
        return $normalized;
    }

    public static function create(array $command, array $cast): array
    {
        $command = self::normalizeCommand($command);
        $id = $command['requestId']; unset($command['requestId']);
        $receipt = ['version'=>isset($command['invocation']) ? ($command['invocation']['selection']['entries'] === [] ? 7 : 6) : ($command['method']==='progression' ? 5 : (isset($command['metamagics']) ? 4 : (isset($command['metamagic']) ? 3 : (isset($command['targetCharacterIds']) ? 2 : 1)))), 'command'=>$command, 'cast'=>$cast];
        self::validateState([self::STATE_KEY=>[$id=>$receipt]]);
        return $receipt;
    }

    /** Returns the untouched map; malformed data is never silently treated as absent. */
    public static function validateState(array $state): array
    {
        if (!array_key_exists(self::STATE_KEY, $state)) return [];
        $receipts = $state[self::STATE_KEY];
        if (!is_array($receipts)) throw new \UnexpectedValueException('malformed_spell_cast_receipts');
        foreach ($receipts as $id=>$receipt) {
            try {
                if (self::normalizeUuid($id) !== $id || !is_array($receipt)
                    || !self::keys($receipt, ['version','command','cast'])) throw new \InvalidArgumentException();
                if (!in_array($receipt['version'], [1, 2, 3, 4, 5, 6, 7], true)) throw new \UnexpectedValueException('unsupported_spell_cast_receipt_version');
                if (!is_array($receipt['command']) || array_key_exists('requestId', $receipt['command'])) throw new \InvalidArgumentException();
                if ($receipt['version'] === 1 && !self::keys($receipt['command'], ['revision','sourceKey','method','castingLevel'])) throw new \InvalidArgumentException();
                if ($receipt['version'] === 2 && !array_key_exists('targetCharacterIds', $receipt['command'])) throw new \InvalidArgumentException();
                if (!in_array($receipt['version'],[5,6,7],true) && ($receipt['version'] === 3) !== array_key_exists('metamagic', $receipt['command'])) throw new \InvalidArgumentException();
                if (!in_array($receipt['version'],[5,6,7],true) && ($receipt['version'] === 4) !== array_key_exists('metamagics', $receipt['command'])) throw new \InvalidArgumentException();
                $command = self::normalizeCommand($receipt['command'] + ['requestId'=>$id]);
                if ($receipt['version'] === 4 && !isset($command['metamagics'])) throw new \InvalidArgumentException();
                if (in_array($receipt['version'],[6,7],true) !== isset($command['invocation'])) throw new \InvalidArgumentException();
                $selection = $command['invocation']['selection'] ?? null;
                if ($selection !== null && ($receipt['version']===7) !== ($selection['entries']===[])) throw new \InvalidArgumentException();
                $invocationKey = $selection === null ? null : ($selection['entries'] !== [] ? 'invocationGroupId' : (isset($selection['creatureIds']) ? 'invocationRenewedCreatureIds' : 'invocationSkipped'));
                if (!in_array($receipt['version'],[6,7],true) && ($receipt['version']===5) !== ($command['method']==='progression')) throw new \InvalidArgumentException();
                $cast = $receipt['cast'];
                if (!is_array($cast) || !self::keys($cast, ['source','method','castingLevel','poolSlug','cost', ...(isset($command['metamagics']) ? ['metamagics'] : (isset($command['metamagic']) ? ['metamagic'] : [])), ...($invocationKey !== null ? [$invocationKey] : [])])
                    || !is_array($cast['source']) || !self::keys($cast['source'], ['key','spellId','policyId','sourceType'])
                    || $cast['source']['key'] !== $command['sourceKey']
                    || !is_int($cast['source']['spellId']) || $cast['source']['spellId'] < 1
                    || ($cast['source']['policyId'] !== null && (!is_int($cast['source']['policyId']) || $cast['source']['policyId'] < 1))
                    || !in_array($cast['source']['sourceType'], ['class','subclass','feature','item'], true)
                    || $cast['method'] !== $command['method'] || $cast['castingLevel'] !== $command['castingLevel']) throw new \InvalidArgumentException();
                if ($invocationKey === 'invocationGroupId' && (!is_int($cast['invocationGroupId']) || $cast['invocationGroupId'] < 1)) throw new \InvalidArgumentException();
                if ($invocationKey === 'invocationRenewedCreatureIds' && $cast[$invocationKey] !== $selection['creatureIds']) throw new \InvalidArgumentException();
                if ($invocationKey === 'invocationSkipped' && $cast[$invocationKey] !== true) throw new \InvalidArgumentException();
                $metas = isset($command['metamagics']) ? $cast['metamagics'] : (isset($command['metamagic']) ? [$cast['metamagic']] : []);
                $keys = $command['metamagics'] ?? (isset($command['metamagic']) ? [$command['metamagic']] : []);
                if (!is_array($metas) || !array_is_list($metas) || count($metas) !== count($keys)) throw new \InvalidArgumentException();
                foreach ($metas as $index => $meta) {
                    if (!is_array($meta) || !self::keys($meta, ['key','poolSlug','cost'])
                        || $meta['key'] !== $keys[$index] || $meta['poolSlug'] !== 'sorcery-points'
                        || !is_int($meta['cost']) || $meta['cost'] < 1 || $meta['cost'] > 2147483647) throw new \InvalidArgumentException();
                }
                $method=$cast['method']; $level=$cast['castingLevel'];
                // Historical facts only: never consult current catalogue configuration.
                if (in_array($method, ['item-charges', 'item-limited', 'scroll'], true)) {
                    if ($cast['source']['sourceType'] !== 'item' || $cast['poolSlug'] !== null
                        || !is_int($cast['cost']) || $cast['cost'] < 1 || $level < 0 || $level > 9) {
                        throw new \InvalidArgumentException();
                    }
                    continue;
                }
                if ($method === 'progression') {
                    if ($cast['source']['sourceType']!=='feature' || $cast['poolSlug']!==null || !is_int($cast['cost']) || $cast['cost']<1 || $cast['cost']>2147483647 || (isset($command['progressionCost']) && $cast['cost']>$command['progressionCost'])) throw new \InvalidArgumentException();
                    continue;
                }
                if ($method === 'resource') {
                    if ($cast['source']['sourceType'] !== 'feature'
                        || !is_int($cast['cost']) || $cast['cost'] < 1 || $cast['cost'] > 2147483647
                        || !is_string($cast['poolSlug']) || $cast['poolSlug'] === ''
                        || str_starts_with($cast['poolSlug'], 'spell-slot-') || $cast['poolSlug'] === 'warlock-pact-slots') {
                        throw new \InvalidArgumentException();
                    }
                    continue;
                }
                $slot=in_array($method,['standard-slot','pact-slot','arcanum'],true);
                $slug=match ($method) {'standard-slot'=>'spell-slot-'.$level, 'pact-slot'=>'warlock-pact-slots', 'arcanum'=>'mystic-arcanum-'.$level.'-use', default=>null};
                if ($cast['cost'] !== ($slot?1:0) || $cast['poolSlug'] !== $slug
                    || ($method==='arcanum' && ($level<6 || $cast['source']['sourceType']!=='class'))
                    || ($method==='cantrip' ? $level!==0 : $level<1)
                    || ($method==='pact-slot' && $level>5)) throw new \InvalidArgumentException();
            } catch (\InvalidArgumentException $error) {
                throw new \UnexpectedValueException('malformed_spell_cast_receipts', 0, $error);
            }
        }
        return $receipts;
    }

    /** @return 'missing'|'identical'|'conflict' */
    public static function compare(array $state, array $command): string
    {
        $command=self::normalizeCommand($command);
        $receipts=self::validateState($state);
        $id=$command['requestId']; unset($command['requestId']);
        if (!array_key_exists($id,$receipts)) return 'missing';
        $historical = self::normalizeCommand($receipts[$id]['command'] + ['requestId'=>$id]);
        unset($historical['requestId']);
        if ($historical !== $command) return 'conflict';
        return 'identical';
    }

    private static function keys(array $value, array $keys): bool
    {
        return !array_diff($keys,array_keys($value)) && !array_diff(array_keys($value),$keys);
    }
}
