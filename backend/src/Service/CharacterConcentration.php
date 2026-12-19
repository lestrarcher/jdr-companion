<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\{Character, CharacterActiveEffect, CharacterSessionState, SpellDefinition};
use Doctrine\ORM\EntityManagerInterface;
use App\Repository\ControlledCreatureGroupRepository;

/** Caller owns the transaction and the refreshed caster character lock.
 * Exact occurrence IDs preserve independent effects, including another caster's same spell.
 * Target session payloads are never rewritten: effects are character-wide and their projections
 * refresh independently of state revisions, just like equipment changes.
 */
final readonly class CharacterConcentration
{
    public function __construct(private EntityManagerInterface $em, private ControlledCreatureGroupRepository $creatures) {}

    public function start(CharacterSessionState $caster, SpellDefinition $spell, string $castId, array $effects): void
    {
        $this->requireTransaction();
        $this->end($caster);
        $ids = [];
        foreach ($effects as $effect) {
            if (!$effect instanceof CharacterActiveEffect || $effect->getId() === null
                || $effect->getSourceCharacter()->getId() !== $caster->getCharacter()->getId()) {
                throw new \LogicException('Concentration requires persisted occurrences belonging to the caster.');
            }
            $ids[] = $effect->getId();
        }
        $caster->getCharacter()->setConcentration(['id'=>$castId, 'spellId'=>$spell->getId(), 'name'=>$spell->getName(), 'effectIds'=>$ids]);
        $caster->setState($caster->getState());
    }

    /** A stale/repeated termination must never end a newer concentration. */
    public function end(CharacterSessionState $caster, ?string $expectedId = null): void
    {
        if ($this->endCharacter($caster->getCharacter(),$expectedId)) $caster->setState($caster->getState());
    }

    /** Character-wide variant for the MJ, without assuming that a specific session is live. */
    public function endCharacter(Character $character, ?string $expectedId = null): bool
    {
        $this->requireTransaction();
        $current = $character->getConcentration();
        if ($current === null || ($expectedId !== null && $current['id'] !== $expectedId)) return false;
        $ids = $current['effectIds'];
        if ($ids !== []) {
            foreach ($this->em->getRepository(CharacterActiveEffect::class)->findBy(['id'=>$ids, 'sourceCharacter'=>$character], ['id'=>'ASC']) as $effect) {
                // Only versioned temporary effects can be maintained. Historical HP adjustments
                // have a different lifecycle and must never be removed through this path.
                if ($effect->getDefinitionVersion() !== null) $this->em->remove($effect);
            }
        }
        foreach ($this->creatures->activeForConcentration($character, $current['id']) as $group) {
            $group->onConcentrationEnd();
        }
        $character->setConcentration(null);
        return true;
    }

    public static function summary(Character $character): ?array
    {
        $current = $character->getConcentration();
        return $current === null ? null : array_intersect_key($current, array_flip(['id', 'spellId', 'name']));
    }

    private function requireTransaction(): void
    {
        if (!$this->em->getConnection()->isTransactionActive()) throw new \LogicException('Concentration requires a transaction.');
    }
}
