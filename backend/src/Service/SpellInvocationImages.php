<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\{Beast, CharacterSessionState, GameSession};
use App\Enum\{CreatureType, ReferenceOrigin};
use App\Repository\BeastRepository;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Short-lived, player-bound access to thumbnails of references revealed by an invocation preview. */
final readonly class SpellInvocationImages
{
    private const LIFETIME = 900;

    public function __construct(
        private BeastRepository $beasts,
        #[Autowire('%kernel.secret%')] private string $secret,
    ) {}

    /** Only call for references that passed the preview's eligibility/visibility filters. */
    public function url(Beast $reference, CharacterSessionState $state, bool $gm): ?string
    {
        $filename = $reference->getImageFilename();
        if ($filename === null || !$reference->isAccessibleTo($state->getCharacter()->getCampaign()->getOwner())) return null;
        if ($gm || ($reference->getOrigin() === ReferenceOrigin::Official && $reference->getCreatureType() === CreatureType::Beast && $reference->getSpiritScaling() === null)) {
            return '/api/public/beasts/images/'.$filename.'/thumbnail';
        }
        // Never issue forgeable signatures when the application secret is not configured.
        if ($this->secret === '') return null;
        $expires = time() + self::LIFETIME;
        return '/api/public/characters/'.$state->getAccessToken().'/spells/invocation-images/'
            .$reference->getId().'/'.$expires.'/'.$this->signature($reference, $state, $expires).'/thumbnail';
    }

    /** Recheck participation, ownership and the exact signed image, not just a guessed reference ID. */
    public function filename(CharacterSessionState $state, int $referenceId, int $expires, string $signature): string
    {
        if ($this->secret === '' || $expires < time() || $expires > time() + self::LIFETIME
            || !$state->isParticipating() || $state->getGameSession()->getStatus() !== GameSession::STATUS_LIVE) {
            throw new NotFoundHttpException('Illustration inconnue.');
        }
        $reference = $this->beasts->find($referenceId);
        if (!$reference || $reference->getImageFilename() === null
            || !$reference->isAccessibleTo($state->getCharacter()->getCampaign()->getOwner())
            || !hash_equals($this->signature($reference, $state, $expires), $signature)) {
            throw new NotFoundHttpException('Illustration inconnue.');
        }
        return $reference->getImageFilename();
    }

    private function signature(Beast $reference, CharacterSessionState $state, int $expires): string
    {
        return hash_hmac('sha256', implode('|', [
            'invocation-thumbnail-v1', $state->getAccessToken(), $reference->getId(), $reference->getImageFilename(), $expires,
        ]), $this->secret);
    }
}
