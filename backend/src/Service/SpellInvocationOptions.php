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
        private CharacterSpellCastCommandValidator $validator,
        private BeastRepository $beasts,
        private TemporaryEffectRestrictions $temporaryRestrictions,
        private SpellInvocationImages $images,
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
        $options = SpellInvocationRule::resolve($rule,$config['baseLevel'],$validation['castingLevel']);
        $allowedToChoose = $gm || $rule['selectionMode']==='player';
        // Never expose non-admissible reference IDs, allowlists, or private images from the MJ's bestiary.
        $references = $allowedToChoose ? $this->beasts->controlledReferences($owner) : [];
        $publicOptions = [];
        foreach ($options as $option) {
            $matching = array_values(array_filter($references, static fn(Beast $reference): bool => SpellInvocationRule::allows($option,$reference)));
            // FP fractions are exact eighths; equal ratings retain the catalogue's alphabetical order.
            usort($matching, static fn(Beast $a, Beast $b): int =>
                (SpellInvocationRule::challengeUnits($b->getChallengeRating()) ?? -1)
                <=> (SpellInvocationRule::challengeUnits($a->getChallengeRating()) ?? -1));
            $publicOptions[] = [
                ...array_intersect_key($option,array_flip(['key','label','quantity','maximumChallengeRating'])),
                'references'=>array_map(fn(Beast $reference): array => $this->reference($reference, $session, $gm),$matching),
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
            $selected = SpellInvocationRule::validateSelection($resolved[0],$selection,$references);
        } elseif (array_key_exists('expectedFingerprint',$payload)) throw new UnprocessableEntityHttpException('Version de règle sans sélection.');
        return ['fingerprint'=>$config['fingerprint'],'sourceKey'=>$validation['source']['key'],'castingLevel'=>$validation['castingLevel'],
            'kind'=>$rule['kind'],'durationMinutes'=>$rule['durationMinutes'],'selectionMode'=>$rule['selectionMode'],
            'concentrationEnd'=>$rule['concentrationEnd'],'zeroHp'=>$rule['zeroHp'],'canChoose'=>$allowedToChoose,'options'=>$publicOptions,'selection'=>$selected];
    }

    private function reference(Beast $reference, CharacterSessionState $session, bool $gm): array
    {
        $stats = $reference->getStatBlock();
        return ['id'=>$reference->getId(),'name'=>$reference->getName() ?? $reference->getSlug(),
            'creatureType'=>$reference->getCreatureType()->value,'creatureSubtypes'=>$reference->getCreatureSubtypes(),
            'challengeRating'=>$reference->getChallengeRating(),'armorClass'=>$stats['armorClass'],'hitPoints'=>$stats['hitPoints'],'hitDice'=>$stats['hitDice'] ?? null,
            'imageUrl'=>$this->images->url($reference, $session, $gm)];
    }
}
