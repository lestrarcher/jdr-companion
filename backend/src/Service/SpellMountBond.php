<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\{Character, CharacterSessionState, ControlledCreature, ControlledCreatureGroup};
use App\Repository\ControlledCreatureGroupRepository;
use Symfony\Component\HttpKernel\Exception\UnprocessableEntityHttpException;

/** A single lifetime bond shared by both steed spells; recalling never creates a new occurrence. */
final readonly class SpellMountBond
{
    public function __construct(private ControlledCreatureGroupRepository $groups) {}

    public function bound(Character $character): ?ControlledCreatureGroup
    {
        return $this->groups->activeMount($character);
    }

    private function eligible(ControlledCreatureGroup $group,int $spellId): ?ControlledCreature
    {
        if ($group->getMountSpellId() !== $spellId || $group->isEnded() || $group->getCreatures()->count() !== 1) return null;
        $creature = $group->getCreatures()->first();
        return $creature instanceof ControlledCreature && !$creature->isEnded() && ControlledCreatureSerializer::playerCanSee($creature) ? $creature : null;
    }

    public function option(ControlledCreatureGroup $group,int $spellId,CharacterSessionState $session,bool $gm): ?array
    {
        $creature = $this->eligible($group,$spellId);
        if ($creature === null) return null;
        $reference = $creature->getReference();
        $profile = $group->profileFor($reference->getId());
        return ['key'=>'recall-mount-'.$group->getId(),'label'=>'Rappeler le destrier lié','quantity'=>1,'maximumChallengeRating'=>null,
            'references'=>[['id'=>$reference->getId(),'name'=>$creature->getName(),'creatureType'=>$profile['creatureType'],
                'creatureSubtypes'=>$profile['creatureSubtypes'] ?? [],'challengeRating'=>$profile['challengeRating'] ?? null,
                'armorClass'=>$profile['statBlock']['armorClass'],'hitPoints'=>$creature->getMaximumHitPoints(),
                'currentHitPoints'=>$creature->getCurrentHitPoints(),'hitDice'=>null,
                'imageUrl'=>$reference->getImageFilename() === null ? null : ($gm
                    ? '/api/public/beasts/images/'.$reference->getImageFilename().'/thumbnail'
                    : '/api/public/characters/'.$session->getAccessToken().'/controlled-creatures/'.$group->getId().'/images/'.$reference->getId().'/thumbnail')]]];
    }

    public function validateRecall(ControlledCreatureGroup $group,int $spellId,array $selection): ControlledCreature
    {
        $creature = $this->eligible($group,$spellId);
        if ($creature === null) throw new UnprocessableEntityHttpException('Libérez le lien précédent avant de choisir un autre destrier.');
        $selection = SpellInvocationRule::normalizeSelection($selection);
        if ($selection !== ['optionKey'=>'recall-mount-'.$group->getId(),'entries'=>[
            ['referenceId'=>$creature->getReference()->getId(),'quantity'=>1],
        ]]) throw new UnprocessableEntityHttpException('Le choix du destrier lié a changé. Rechargez les choix.');
        return $creature;
    }

    public static function snapshot(array $profile,string $type): array
    {
        $profile['creatureType'] = $type;
        $profile['creatureSubtypes'] = [];
        if (($profile['statBlock']['abilities']['int'] ?? 0) <= 5) {
            $profile['statBlock']['abilities']['int'] = 6;
            $languages = $profile['statBlock']['languages'] ?? [];
            if (is_string($languages)) $languages = $languages === '' ? [] : [$languages];
            $profile['statBlock']['languages'] = [...(is_array($languages) ? $languages : []),'Comprend une langue du lanceur (à choisir en jeu)'];
        }
        $profile['statBlock']['traits'] = [...($profile['statBlock']['traits'] ?? []),
            ['name'=>'Lien avec le lanceur','description'=>'Communication télépathique jusqu’à 1,5 km. En selle, les sorts qui ne ciblent que le lanceur peuvent aussi affecter le destrier. La monture disparaît à 0 PV ou sur renvoi ; seul le sort la rappelle.']];
        return $profile;
    }
}
