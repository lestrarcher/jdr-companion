<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\{Beast, ControlledCreature, ControlledCreatureGroup};
use App\Enum\{ControlledCreatureControl, ControlledCreatureKind};

/** Player projection deliberately redacts mechanics and HP when control belongs to the MJ. */
final class ControlledCreatureSerializer
{
    public function __construct(private readonly ControlledCreatureSpellProfiles $spells) {}

    public static function playerCanSee(ControlledCreature $creature): bool
    {
        return $creature->getControl() === ControlledCreatureControl::Player
            && $creature->getReference()->isAccessibleTo($creature->getCreatureGroup()->getCharacter()->getCampaign()->getOwner());
    }

    /** For MJ, token is null. For player, token is always supplied by the participating session. */
    public function group(ControlledCreatureGroup $group, ?string $token = null, bool $live = true): array
    {
        $gm = $token === null;
        $profiles = [];
        $creatures = [];
        foreach ($group->getCreatures() as $creature) {
            $reference = $creature->getReference();
            $referenceId = $reference->getId();
            $visible = $gm || self::playerCanSee($creature);
            $editable = !$group->isEnded() && !$creature->isEnded() && ($gm || ($live && $visible));
            if ($visible && !isset($profiles[$referenceId])) {
                $profile = $group->profileFor($referenceId);
                // Groups created before spells were snapshotted retain their stats and HP.
                // Supply only grants on the already captured features, still attached and visible.
                if (!array_key_exists('spells', $profile)) {
                    $profile['spells'] = $this->spells->forReference($reference, $profile['features'] ?? []);
                }
                $profiles[$referenceId] = $profile + [
                    'imageUrl'=>$reference->getImageFilename() === null ? null : (
                        $gm
                        ? '/api/public/beasts/images/'.$reference->getImageFilename().'/thumbnail'
                        : '/api/public/characters/'.$token.'/controlled-creatures/'.$group->getId().'/images/'.$referenceId.'/thumbnail'
                    ),
                ];
            }
            $creatures[] = [
                'id'=>$creature->getId(), 'referenceId'=>$visible ? $referenceId : null,
                'name'=>$creature->getName(), 'appearance'=>$creature->getAppearance(),
                'personality'=>$visible ? $creature->getPersonality() : null,
                'presence'=>$creature->getPresence()->value, 'control'=>$creature->getControl()->value,
                'hitPoints'=>$visible ? ['current'=>$creature->getCurrentHitPoints(), 'maximum'=>$creature->getMaximumHitPoints(), 'temporary'=>$creature->getTemporaryHitPoints()] : null,
                'canEdit'=>$editable,
                'canSetPresence'=>$editable && ($group->getKind() === ControlledCreatureKind::Mount
                    ? $creature->getPresence() === \App\Enum\ControlledCreaturePresence::Present
                    : ($gm || in_array($group->getKind(), [ControlledCreatureKind::Companion, ControlledCreatureKind::Familiar], true))),
                'canSetControl'=>$editable && $gm,
                'canEnd'=>$editable,
            ] + ($visible && $group->getRenewalSpellId() !== null ? ['controlRenewalCount'=>$creature->getControlRenewalCount()] : []);
        }
        return [
            'id'=>$group->getId(), 'name'=>$group->getName(), 'kind'=>$group->getKind()->value,
            'revision'=>$group->getRevision(),
            'source'=>['type'=>$group->getSourceType(),'label'=>$group->getSourceLabel(),'key'=>$group->getSourceKey(),'castId'=>$group->getCastId(),'castingLevel'=>$group->getCastingLevel()],
            'concentrationId'=>$group->getConcentrationId(),
            'concentrationActive'=>$group->getConcentrationId() !== null
                && ($group->getCharacter()->getConcentration()['id'] ?? null) === $group->getConcentrationId(),
            'concentrationEndPolicy'=>$group->getConcentrationEndPolicy(),
            'zeroHpPolicy'=>$group->getZeroHpPolicy(),
            'durationMinutes'=>$group->getDurationMinutes(),
            'renewableControl'=>$group->getRenewalSpellId() !== null,
            'createdAt'=>$group->getCreatedAt()->format(DATE_ATOM),
            'endedAt'=>$group->getEndedAt()?->format(DATE_ATOM),
            'profiles'=>array_values($profiles),
            'creatures'=>$creatures,
            'canEnd'=>!$group->isEnded() && ($gm || ($live && $group->canPlayerEnd() && count(array_filter($creatures, fn ($creature)=>!$creature['canEnd'] && $creature['presence'] !== 'ended')) === 0)),
        ];
    }

    public function referenceOption(Beast $reference): array
    {
        $block = $reference->getStatBlock();
        return [
            'id'=>$reference->getId(), 'slug'=>$reference->getSlug(),
            'name'=>$reference->getName() ?? $reference->getSlug(),
            'creatureType'=>$reference->getCreatureType()->value, 'creatureSubtypes'=>$reference->getCreatureSubtypes(),
            'challengeRating'=>$reference->getChallengeRating(),
            'armorClass'=>$block['armorClass'], 'hitPoints'=>$block['hitPoints'], 'hitDice'=>$block['hitDice'] ?? null,
            'imageUrl'=>$reference->getImageFilename() ? '/api/public/beasts/images/'.$reference->getImageFilename().'/thumbnail' : null,
        ];
    }
}
