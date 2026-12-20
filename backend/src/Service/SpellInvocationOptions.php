<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\{Beast, CharacterSessionState, GameSession};
use App\Repository\BeastRepository;
use Symfony\Component\HttpKernel\Exception\{AccessDeniedHttpException, ConflictHttpException, NotFoundHttpException, UnprocessableEntityHttpException};

/** Read-only selection preview. The actual cast must repeat this validation under write locks. */
final readonly class SpellInvocationOptions
{
    public function __construct(
        private SpellInvocationConfiguration $configuration,
        private PactInvocationAccess $pacts,
        private CharacterSpellCastCommandValidator $validator,
        private BeastRepository $beasts,
        private TemporaryEffectRestrictions $temporaryRestrictions,
        private SpellInvocationImages $images,
        private ControlledCreatureProfiles $profiles,
        private SpellInvocationRenewal $renewal,
        private SpellMountBond $mounts,
    ) {}

    public function preview(CharacterSessionState $session,array $payload,bool $gm=false): array
    {
        $required = ['sourceKey','method','castingLevel'];
        $castFields = [...$required,'progressionCost','metamagic','metamagics'];
        if (array_diff($required,array_keys($payload)) || array_diff(array_keys($payload),[...$castFields,'selection','expectedFingerprint'])) {
            throw new UnprocessableEntityHttpException('Commande de prévisualisation invalide.');
        }
        if (!$session->isParticipating() || $session->getGameSession()->getCampaign()->getId() !== $session->getCharacter()->getCampaign()->getId()) {
            throw new NotFoundHttpException('Personnage indisponible.');
        }
        if ($session->getGameSession()->getStatus() !== GameSession::STATUS_LIVE) throw new ConflictHttpException('Cette session n’est pas ouverte.');
        $state = $session->getState(); $character = $session->getCharacter();
        if (is_array($state[WildShapeSessionService::KEY]['active'] ?? null)
            || $this->temporaryRestrictions->blocks($character,$state,'spellcasting')) throw new UnprocessableEntityHttpException('Le personnage ne peut pas lancer ce sort.');
        // Same eligibility and exact source/method/level as the real cast. No receipt is created.
        $command = array_intersect_key($payload,array_flip($castFields)) + [
            'revision'=>$session->getRevision(),'requestId'=>'00000000-0000-4000-8000-000000000000',
        ];
        $validation = $this->validator->validate($character,$state,$command);
        if ($validation['valid'] !== true) throw new UnprocessableEntityHttpException($validation['reason'] ?? 'Lancement indisponible.');
        $owner = $character->getCampaign()->getOwner();
        $config = $this->configuration->forCaster($validation['source']['spellId'],$owner);
        if ($config['rule'] === null) throw new UnprocessableEntityHttpException('Ce sort ne possède pas de règle d’invocation.');
        $rule = $config['rule'];
        $options = SpellInvocationRule::resolve($rule,$config['baseLevel'],$validation['castingLevel'],
            $rule['kind'] === 'familiar' && $this->pacts->hasChainPact($character), $validation['spellStatistics'] ?? [], ShepherdInvocation::druidLevel($character));
        $allowedToChoose = $gm || $rule['selectionMode']==='player';
        if ($rule['kind'] === 'mount' && ($bound = $this->mounts->bound($character)) !== null) {
            $option = $allowedToChoose ? $this->mounts->option($bound,$validation['source']['spellId'],$session,$gm) : null;
            $selected = null;
            if (array_key_exists('selection',$payload)) {
                if (!$allowedToChoose) throw new AccessDeniedHttpException('La sélection des créatures appartient au MJ.');
                if (!is_array($payload['selection']) || ($payload['expectedFingerprint'] ?? null) !== $config['fingerprint']) throw new ConflictHttpException('La règle a changé. Rechargez les choix.');
                $creature = $this->mounts->validateRecall($bound,$validation['source']['spellId'],$payload['selection']);
                $selected = [['referenceId'=>$creature->getReference()->getId(),'quantity'=>1,'maximumHitPoints'=>[$creature->getMaximumHitPoints()]]];
            } elseif (array_key_exists('expectedFingerprint',$payload)) throw new UnprocessableEntityHttpException('Version de règle sans sélection.');
            return ['fingerprint'=>$config['fingerprint'],'sourceKey'=>$validation['source']['key'],'castingLevel'=>$validation['castingLevel'],
                'kind'=>'mount','durationMinutes'=>null,'selectionMode'=>$rule['selectionMode'],'concentrationEnd'=>'none','zeroHp'=>'manual',
                'canChoose'=>$allowedToChoose,'options'=>$option === null ? [] : [$option],'selection'=>$selected,
                'notice'=>$option === null ? 'Un destrier est déjà lié. Libérez le lien précédent avant de changer de sort.' : 'Le même destrier revient avec ses PV maximum, sans nouveau jet.'];
        }
        // Never expose non-admissible reference IDs, allowlists, or private images from the MJ's bestiary.
        $references = $allowedToChoose ? $this->beasts->controlledReferences($owner) : [];
        $renewable = $allowedToChoose && array_filter($options,static fn(array $o): bool => ($o['action'] ?? 'create') === 'renew')
            ? $this->renewal->candidates($character,$validation['source']['spellId']) : [];
        $publicOptions = [];
        foreach ($options as $option) {
            $action = $option['action'] ?? 'create';
            if ($action !== 'create') {
                $matching = $action === 'renew' ? array_values(array_filter($renewable,static fn($c): bool => SpellInvocationRenewal::allows($option,$c))) : [];
                $publicOptions[] = array_intersect_key($option,array_flip(['key','label','quantity','maximumChallengeRating','quantityMode','action']))
                    + ['references'=>array_map(fn($c): array => $this->renewalReference($c,$session,$gm),$matching)];
                continue;
            }
            $matching = array_values(array_filter($references, static fn(Beast $reference): bool => SpellInvocationRule::allows($option,$reference)));
            // FP fractions are exact eighths; equal ratings retain the catalogue's alphabetical order.
            usort($matching, static fn(Beast $a, Beast $b): int =>
                ($option['quantityMode'] ?? 'exact') === 'budget'
                    ? SpellInvocationRule::selectionCost($option,$b) <=> SpellInvocationRule::selectionCost($option,$a)
                    : (SpellInvocationRule::challengeUnits($b->getChallengeRating()) ?? -1)
                      <=> (SpellInvocationRule::challengeUnits($a->getChallengeRating()) ?? -1));
            $publicOptions[] = [
                ...array_intersect_key($option,array_flip(['key','label','quantity','maximumChallengeRating','profileMode','quantityMode'])),
                'references'=>array_map(fn(Beast $reference): array => $this->reference($reference, $session, $gm, $option),$matching),
            ];
        }
        $selected = null;
        if (array_key_exists('selection',$payload)) {
            if (!$allowedToChoose) throw new AccessDeniedHttpException('La sélection des créatures appartient au MJ.');
            if (!is_array($payload['selection']) || !is_string($payload['expectedFingerprint'] ?? null)) throw new UnprocessableEntityHttpException('Sélection ou version de règle invalide.');
            if ($payload['expectedFingerprint'] !== $config['fingerprint']) throw new ConflictHttpException('La règle a changé. Rechargez les choix.');
            $selection = SpellInvocationRule::normalizeSelection($payload['selection']);
            $resolved = array_values(array_filter($options, static fn(array $option): bool => $option['key']===$selection['optionKey']));
            if (count($resolved)!==1) throw new UnprocessableEntityHttpException('Option d’invocation indisponible.');
            $action = $resolved[0]['action'] ?? 'create';
            if ($action === 'renew') {
                $selected = array_map(static fn($c): array => ['creatureId'=>$c->getId()],
                    SpellInvocationRenewal::validate($resolved[0],$selection,$renewable));
            } elseif ($action === 'skip') {
                if ($selection['entries'] !== [] || isset($selection['creatureIds'])) throw new UnprocessableEntityHttpException('Cette option ne crée aucune créature.');
                $selected = [];
            } else $selected = SpellInvocationRule::validateSelection($resolved[0],$selection,$references);
        } elseif (array_key_exists('expectedFingerprint',$payload)) throw new UnprocessableEntityHttpException('Version de règle sans sélection.');
        return ['fingerprint'=>$config['fingerprint'],'sourceKey'=>$validation['source']['key'],'castingLevel'=>$validation['castingLevel'],
            'kind'=>$rule['kind'],'durationMinutes'=>$rule['durationMinutes'],'selectionMode'=>$rule['selectionMode'],
            'concentrationEnd'=>$rule['concentrationEnd'],'zeroHp'=>$rule['zeroHp'],'canChoose'=>$allowedToChoose,'options'=>$publicOptions,'selection'=>$selected];
    }

    private function renewalReference(\App\Entity\ControlledCreature $creature,CharacterSessionState $session,bool $gm): array
    {
        $group = $creature->getCreatureGroup(); $reference = $creature->getReference();
        $profile = $group->profileFor($reference->getId());
        return ['id'=>$creature->getId(),'name'=>$creature->getName(),'groupName'=>$group->getName(),
            'creatureType'=>$profile['creatureType'],'creatureSubtypes'=>$profile['creatureSubtypes'] ?? [],
            'challengeRating'=>$profile['challengeRating'] ?? null,'armorClass'=>$profile['statBlock']['armorClass'],
            'hitPoints'=>$creature->getMaximumHitPoints(),'currentHitPoints'=>$creature->getCurrentHitPoints(),'hitDice'=>null,
            'imageUrl'=>$reference->getImageFilename() === null ? null : ($gm
                ? '/api/public/beasts/images/'.$reference->getImageFilename().'/thumbnail'
                : '/api/public/characters/'.$session->getAccessToken().'/controlled-creatures/'.$group->getId().'/images/'.$reference->getId().'/thumbnail')];
    }

    private function reference(Beast $reference, CharacterSessionState $session, bool $gm, array $option): array
    {
        $stats = $reference->getStatBlock();
        $detail = [];
        if (($option['profileMode'] ?? 'catalogue') === 'spirit') {
            $profile = SpiritScaling::snapshot($this->profiles->capture($reference),$reference->getSpiritScaling(),$option['castingLevel'],$option['spellStatistics']);
            $stats = $profile['statBlock'];
            $detail = ['spirit'=>$profile['spirit'],
                'features'=>$profile['features'], 'traits'=>$this->textRules($stats['traits'] ?? null),
                'naturalWeapons'=>$profile['naturalWeapons'], 'actions'=>$this->textRules($stats['actions'] ?? null)];
        }
        if ($option['casterDamageBonus'] ?? false) {
            $profile = InvocationCasterBonus::snapshot($this->profiles->capture($reference),$option['casterModifier']);
            $detail = ['casterAttackDamageBonus'=>$option['casterModifier'],'naturalWeapons'=>$profile['naturalWeapons']];
        }
        $benefits = ShepherdInvocation::benefits($option,$reference,$stats);
        if ($benefits !== null) {
            $stats['hitPoints'] = ShepherdInvocation::maximum($stats['hitPoints'],$benefits);
            $detail['shepherd'] = $benefits;
        }
        return ['id'=>$reference->getId(),'name'=>$reference->getName() ?? $reference->getSlug(),
            'creatureType'=>$option['mountType'] ?? $reference->getCreatureType()->value,'creatureSubtypes'=>isset($option['mountType']) ? [] : $reference->getCreatureSubtypes(),
            'challengeRating'=>isset($detail['spirit']) ? null : $reference->getChallengeRating(),'armorClass'=>$stats['armorClass'],'hitPoints'=>$stats['hitPoints'],'hitDice'=>$stats['hitDice'] ?? null,
            'imageUrl'=>$this->images->url($reference, $session, $gm)] + $detail
            + (($option['quantityMode'] ?? 'exact') === 'budget' ? ['selectionCost'=>SpellInvocationRule::selectionCost($option,$reference)] : []);
    }
    private function textRules(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }
}
