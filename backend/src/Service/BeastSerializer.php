<?php
declare(strict_types=1);
namespace App\Service;
use App\Entity\{Beast, BeastHabitat, BeastFeature, BeastNaturalWeapon};
use App\Enum\{CreatureType, ReferenceOrigin};

final class BeastSerializer
{
    public function catalogue(Beast $beast, ?string $accessToken = null): array
    {
        return ['id' => $beast->getId(), 'slug' => $beast->getSlug(), 'name' => $beast->getName(), 'origin' => $beast->getOrigin()->value, 'ownerId' => $beast->getOwner()?->getId(),
            'creatureType' => $beast->getCreatureType()->value, 'creatureSubtypes' => $beast->getCreatureSubtypes(), 'familiarEligibility' => $beast->getFamiliarEligibility(),
            'spiritScaling' => $beast->getSpiritScaling(), 'challengeRating' => $beast->getChallengeRating(), 'sourceUrl' => $beast->getSourceUrl(),
            'imageUrl' => $beast->getImageFilename() ? ($accessToken !== null && ($beast->getOrigin() !== ReferenceOrigin::Official || $beast->getCreatureType() !== CreatureType::Beast) ? '/api/public/characters/'.$accessToken.'/beasts/images/' : '/api/public/beasts/images/').$beast->getImageFilename().'/thumbnail' : null,
            'statBlock' => $beast->getStatBlock(),
            'naturalWeapons' => array_values(array_map(fn (BeastNaturalWeapon $w) => $w->toArray(), $beast->getNaturalWeapons()->toArray())),
            'features' => array_values(array_map(fn (BeastFeature $f) => ['id' => $f->getDefinition()->getId(), 'name' => $f->getDefinition()->getName(), 'description' => $f->getDefinition()->getDescription()], array_filter($beast->getFeatures()->toArray(), fn (BeastFeature $f) => $f->getDefinition()->isVisible() && ReferenceVisibility::allows($f->getDefinition(), $beast->getOwner())))),
            'habitats' => array_values(array_map(fn (BeastHabitat $h) => $h->getHabitat(), $beast->getHabitats()->toArray()))];
    }
    public function detail(Beast $beast): array
    {
        return $this->catalogue($beast) + ['imageFilename' => $beast->getImageFilename(), 'customized' => $beast->isCustomized(),
            'featureIds' => array_values(array_map(fn (BeastFeature $f) => $f->getDefinition()->getId(), array_filter($beast->getFeatures()->toArray(), fn (BeastFeature $f) => ReferenceVisibility::allows($f->getDefinition(), $beast->getOwner()))))];
    }
}
