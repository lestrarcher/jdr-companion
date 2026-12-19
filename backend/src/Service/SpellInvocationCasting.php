<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\{CharacterSessionState, ControlledCreature, ControlledCreatureGroup};
use App\Enum\{ControlledCreatureControl, ControlledCreatureKind};
use App\Repository\{BeastRepository, ControlledCreatureGroupRepository};
use Symfony\Component\HttpKernel\Exception\{ConflictHttpException, UnprocessableEntityHttpException};

/** Preparation only: caller owns the refreshed character/session locks and the cast transaction. */
final readonly class SpellInvocationCasting
{
    public function __construct(
        private SpellInvocationConfiguration $configuration,
        private BeastRepository $beasts,
        private ControlledCreatureGroupRepository $groups,
        private ControlledCreatureProfiles $profiles,
    ) {}

    public function prepare(CharacterSessionState $session,array $command,array $validation,string $castId,bool $gm=false): ?ControlledCreatureGroup
    {
        $character = $session->getCharacter();
        $owner = $character->getCampaign()->getOwner();
        // Lock the definition until the cast commits: a stale preview can never silently cast a different rule.
        $config = $this->configuration->forCaster($validation['source']['spellId'],$owner,true);
        $rule = $config['rule'];
        $intent = $command['invocation'] ?? null;
        if ($rule === null) {
            if ($intent !== null) throw new ConflictHttpException('invocation_rule_changed');
            return null;
        }
        if ($intent === null) throw new UnprocessableEntityHttpException('invocation_selection_required');
        if ($intent['fingerprint'] !== $config['fingerprint']) throw new ConflictHttpException('invocation_rule_changed');
        if ($rule['selectionMode'] === 'gm' && !$gm) throw new UnprocessableEntityHttpException('invocation_gm_selection_required');

        $selection = $intent['selection'];
        $options = SpellInvocationRule::resolve($rule,$config['baseLevel'],$validation['castingLevel']);
        $option = null;
        foreach ($options as $candidate) if ($candidate['key'] === $selection['optionKey']) $option = $candidate;
        if ($option === null) throw new UnprocessableEntityHttpException('invalid_invocation_option');
        $ids = array_column($selection['entries'],'referenceId');
        sort($ids,SORT_NUMERIC);
        $references = $this->beasts->lockControlledReferences($owner,$ids);
        $resolved = SpellInvocationRule::validateSelection($option,$selection,$references);
        if ($this->groups->activeCount($character) >= ControlledCreatureCommands::MAX_GROUPS
            || $this->groups->activeCreatureCount($character) + $option['quantity'] > ControlledCreatureCommands::MAX_ACTIVE_CREATURES) {
            throw new UnprocessableEntityHttpException('Limite technique de créatures actives atteinte.');
        }

        $byId = []; $snapshots = [];
        foreach ($references as $reference) {
            $byId[$reference->getId()] = $reference;
            $snapshots[$reference->getId()] = $this->profiles->capture($reference);
        }
        // Group creation IDs are character-wide, while cast request IDs are session-scoped.
        // Generate a separate UUID; the cast receipt, not this identifier, guarantees replay safety.
        $uuid = bin2hex(random_bytes(16));
        $uuid[12] = '4'; $uuid[16] = '8';
        $groupRequest = substr($uuid,0,8).'-'.substr($uuid,8,4).'-'.substr($uuid,12,4).'-'.substr($uuid,16,4).'-'.substr($uuid,20);
        $name = $config['name'];
        $group = new ControlledCreatureGroup($character,mb_substr($name,0,160),ControlledCreatureKind::from($rule['kind']),
            mb_substr($name,0,200),$rule['durationMinutes'],$groupRequest,hash('sha256',json_encode($command,JSON_THROW_ON_ERROR)), $snapshots);
        $group->linkSpell($validation['source']['key'],$castId,$config['concentration'] ? $castId : null,
            $validation['castingLevel'],$rule['concentrationEnd'],$rule['zeroHp']);
        foreach ($resolved as $entry) {
            $id = $entry['referenceId']; $reference = $byId[$id];
            foreach ($entry['maximumHitPoints'] as $index=>$maximum) {
                $base = $reference->getName() ?? $reference->getSlug();
                $suffix = $entry['quantity'] > 1 ? ' '.($index+1) : '';
                $group->addCreature(new ControlledCreature($group,$reference,mb_substr($base,0,160-mb_strlen($suffix)).$suffix,
                    null,null,$maximum,ControlledCreatureControl::Player));
            }
        }
        return $group;
    }
}
