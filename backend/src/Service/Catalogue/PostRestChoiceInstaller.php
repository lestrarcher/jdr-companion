<?php

declare(strict_types=1);

namespace App\Service\Catalogue;

use App\Entity\{CharacterFeatureDefinition, PostRestChoiceDefinition, ProficiencyDefinition, ProficiencyGrantRule};
use App\Enum\ReferenceOrigin;
use Doctrine\ORM\EntityManagerInterface;

/** Explicit official catalogue, no interpretation of the text of racial traits.
 * A different existing configuration is a conflict, never overwritten silently. */
final readonly class PostRestChoiceInstaller
{
    public function __construct(private EntityManagerInterface $em) {}

    /** @return list<array{key:string, action:string, optionCount:int}> */
    public function install(array $catalogue, bool $apply = false): array
    {
        if (($catalogue['version'] ?? null) !== 1 || !is_array($catalogue['states'] ?? null)
            || !array_is_list($catalogue['states']) || !is_array($catalogue['proficiencyRules'] ?? null)
            || !array_is_list($catalogue['proficiencyRules'])) {
            throw new \DomainException('Catalogue de choix post-repos invalide.');
        }
        $run = function () use ($catalogue, $apply): array {
            if ($apply) {
                $this->em->getConnection()->executeStatement('LOCK TABLE post_rest_choice_definition, proficiency_grant_rule, proficiency_grant_rule_option IN SHARE ROW EXCLUSIVE MODE');
            }
            $report = $new = $seen = [];
            foreach ($catalogue['states'] as $row) {
                if (!is_array($row) || !is_string($row['key'] ?? null) || isset($seen[$row['key']])
                    || !is_string($row['featureSlug'] ?? null) || !is_string($row['label'] ?? null)
                    || !is_array($row['options'] ?? null)) throw new \DomainException('Choix d’état invalide ou répété.');
                $key = $row['key'];
                $seen[$key] = true;
                $feature = $this->feature($row['featureSlug']);
                $candidate = new PostRestChoiceDefinition($key, $feature, $row['label'], $row['options']);
                $existing = $this->em->find(PostRestChoiceDefinition::class, $key);
                if ($existing !== null && ($existing->getFeature()->getId() !== $feature->getId()
                    || $existing->getLabel() !== $candidate->getLabel() || $existing->identities() !== $candidate->identities())) {
                    throw new \DomainException('Choix d’état existant différent : '.$key);
                }
                $action = $existing === null ? 'create' : 'unchanged';
                if ($existing === null) {
                    $new[] = $candidate;
                } else {
                    $defaults = array_column($candidate->getOptions(), null, 'key');
                    foreach ($existing->getOptions() as $option) {
                        $default = $defaults[$option['key']];
                        // Only fill missing presentation. Explicit edits (including an empty description) survive reimports.
                        if (array_key_exists('description', $option) || !array_key_exists('description', $default)) continue;
                        $action = 'update';
                        if ($apply) $existing->updatePresentation($option['key'], $default['description'], $default['minimumCharacterLevel']);
                    }
                }
                $report[] = ['key'=>$key, 'action'=>$action, 'optionCount'=>count($candidate->getOptions())];
            }
            foreach ($catalogue['proficiencyRules'] as $row) {
                if (!is_array($row) || !is_string($row['key'] ?? null) || isset($seen[$row['key']])
                    || !is_string($row['featureSlug'] ?? null) || !is_string($row['label'] ?? null)
                    || !is_int($row['choiceCount'] ?? null) || !is_array($row['options'] ?? null) || !array_is_list($row['options'])) {
                    throw new \DomainException('Choix de maîtrises invalide ou répété.');
                }
                $key = $row['key'];
                $seen[$key] = true;
                $feature = $this->feature($row['featureSlug']);
                $candidate = (new ProficiencyGrantRule($row['label']))->setImportKey($key)
                    ->setCharacterFeatureDefinition($feature)->setChoiceCount($row['choiceCount'])->setRenewableAfterLongRest(true);
                $options = [];
                foreach ($row['options'] as $slug) {
                    if (!is_string($slug) || isset($options[$slug])) throw new \DomainException('Maîtrise répétée ou invalide.');
                    $option = $this->em->getRepository(ProficiencyDefinition::class)->findOneBy(['slug'=>$slug]);
                    if ($option === null || $option->getOrigin() !== ReferenceOrigin::Official || $option->getOwner() !== null) {
                        throw new \DomainException('Maîtrise officielle absente : '.$slug);
                    }
                    $candidate->addOption($option);
                    $options[$slug] = true;
                }
                $candidate->validateRule();
                $repository = $this->em->getRepository(ProficiencyGrantRule::class);
                $existing = $repository->findOneBy(['importKey'=>$key]);
                $expectedSlugs = array_keys($options);
                sort($expectedSlugs);
                if ($existing !== null) {
                    $actualSlugs = array_map(static fn ($option) => $option->getSlug(), $existing->getOptions()->toArray());
                    sort($actualSlugs);
                    if ($existing->getOrigin() !== ReferenceOrigin::Official || $existing->getOwner() !== null
                        || $existing->getCharacterFeatureDefinition()?->getId() !== $feature->getId() || !$existing->isRenewableAfterLongRest()
                        || $existing->getLabel() !== $candidate->getLabel() || $existing->getUnlockLevel() !== $candidate->getUnlockLevel()
                        || $existing->getChoiceCount() !== $candidate->getChoiceCount() || $actualSlugs !== $expectedSlugs) {
                        throw new \DomainException('Règle existante différente : '.$key);
                    }
                }
                foreach ($repository->findBy(['characterFeatureDefinition'=>$feature, 'renewableAfterLongRest'=>true]) as $other) {
                    if ($other !== $existing && $other->getLabel() === $candidate->getLabel()) {
                        throw new \DomainException('Règle renouvelable préexistante ambiguë : '.$key);
                    }
                }
                foreach ($new as $other) {
                    if ($other instanceof ProficiencyGrantRule && $other->getCharacterFeatureDefinition() === $feature
                        && $other->getLabel() === $candidate->getLabel()) throw new \DomainException('Règle renouvelable dupliquée : '.$key);
                }
                if ($existing === null) $new[] = $candidate;
                $report[] = ['key'=>$key, 'action'=>$existing === null ? 'create' : 'unchanged', 'optionCount'=>count($options)];
            }
            if ($apply) foreach ($new as $entity) $this->em->persist($entity);
            return $report;
        };
        return $apply ? $this->em->wrapInTransaction($run) : $run();
    }

    private function feature(string $slug): CharacterFeatureDefinition
    {
        $feature = $this->em->getRepository(CharacterFeatureDefinition::class)->findOneBy(['slug'=>$slug]);
        if ($feature === null || $feature->getOrigin() !== ReferenceOrigin::Official || $feature->getOwner() !== null || $feature->isCustom()) {
            throw new \DomainException('Capacité officielle absente : '.$slug);
        }
        return $feature;
    }
}
