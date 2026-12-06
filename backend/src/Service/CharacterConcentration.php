<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\{Character, CharacterActiveEffect, CharacterSessionState, SpellDefinition};
use Doctrine\ORM\EntityManagerInterface;

/** Caller owns the transaction and the refreshed caster character lock.
 * Exact occurrence IDs preserve independent effects, including another caster's same spell.
 * Target session payloads are never rewritten: effects are character-wide and their projections
 * refresh independently of state revisions, just like equipment changes.
 */
final readonly class CharacterConcentration
{
    public function __construct(private EntityManagerInterface $em) {}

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
        $this->requireTransaction();
        $character = $caster->getCharacter();
        $current = $character->getConcentration();
        if ($current === null || ($expectedId !== null && $current['id'] !== $expectedId)) return;
        $ids = $current['effectIds'];
        if ($ids !== []) {
            foreach ($this->em->getRepository(CharacterActiveEffect::class)->findBy(['id'=>$ids, 'sourceCharacter'=>$character], ['id'=>'ASC']) as $effect) {
                // Only versioned temporary effects can be maintained. Historical HP adjustments
                // have a different lifecycle and must never be removed through this path.
                if ($effect->getDefinitionVersion() !== null) $this->em->remove($effect);
            }
        }
        $character->setConcentration(null);
        $caster->setState($caster->getState());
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
