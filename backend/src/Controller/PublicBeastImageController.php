<?php

declare(strict_types=1);

namespace App\Controller;

use App\Repository\BeastRepository;
use App\Entity\{Beast, User};
use App\Enum\{CreatureType, ReferenceOrigin};
use App\Service\{PlayerCharacterAccess, SpellInvocationImages};
use App\Service\MediaStorageService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\Routing\Attribute\Route;

final class PublicBeastImageController extends AbstractController
{
    public function __construct(private readonly BeastRepository $beasts, private readonly MediaStorageService $storage) {}

    #[Route('/public/beasts/images/{filename}/thumbnail', name: 'api_public_beast_thumbnail', requirements: ['filename' => '[a-f0-9]{32}\.(?:jpg|png|webp|gif)'], methods: ['GET'])]
    public function thumbnail(string $filename): BinaryFileResponse
    {
        $beast = $this->requireImage($filename);
        return $this->thumbnailResponse($filename, $this->isPublic($beast));
    }

    #[Route('/public/characters/{accessToken}/beasts/images/{filename}/thumbnail', requirements: ['accessToken' => '[a-f0-9]{64}', 'filename' => '[a-f0-9]{32}\.(?:jpg|png|webp|gif)'], methods: ['GET'])]
    public function playerThumbnail(string $accessToken, string $filename, PlayerCharacterAccess $access): BinaryFileResponse
    {
        $character = $access->requireParticipating($accessToken)->getCharacter();
        $beast = $this->beasts->findOneBy(['imageFilename' => $filename]);
        if (!$beast || $beast->getCreatureType() !== CreatureType::Beast || $beast->getSpiritScaling() !== null || !$beast->isAccessibleTo($character->getCampaign()->getOwner())) {
            throw $this->createNotFoundException('Illustration inconnue.');
        }
        return $this->thumbnailResponse($filename, false);
    }

    #[Route('/public/characters/{accessToken}/spells/invocation-images/{referenceId}/{expires}/{signature}/thumbnail', requirements: [
        'accessToken' => '[a-f0-9]{64}', 'referenceId' => '\d+', 'expires' => '\d+', 'signature' => '[a-f0-9]{64}',
    ], methods: ['GET'])]
    public function invocationThumbnail(string $accessToken, int $referenceId, int $expires, string $signature, PlayerCharacterAccess $access, SpellInvocationImages $images): BinaryFileResponse
    {
        $filename = $images->filename($access->requireParticipating($accessToken), $referenceId, $expires, $signature);
        return $this->thumbnailResponse($filename, false);
    }

    private function thumbnailResponse(string $filename, bool $public): BinaryFileResponse
    {
        try { $path = $this->storage->beastThumbnail($filename); }
        catch (\InvalidArgumentException|\RuntimeException) { throw $this->createNotFoundException('Miniature indisponible.'); }
        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', 'image/webp');
        $response->headers->set('Cache-Control', $public ? 'public, max-age=31536000, immutable' : 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        return $response;
    }

    #[Route('/public/beasts/images/{filename}', name: 'api_public_beast_image', requirements: ['filename' => '[a-f0-9]{32}\.(?:jpg|png|webp|gif)'], methods: ['GET'])]
    public function show(string $filename): BinaryFileResponse
    {
        $beast = $this->requireImage($filename);
        try { $path = $this->storage->beastPath($filename); }
        catch (\InvalidArgumentException|\RuntimeException) { throw $this->createNotFoundException('Fichier introuvable.'); }
        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', match (pathinfo($filename, PATHINFO_EXTENSION)) {
            'jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'gif' => 'image/gif',
        });
        $response->headers->set('Cache-Control', $this->isPublic($beast) ? 'public, max-age=31536000, immutable' : 'private, no-store');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        return $response;
    }

    private function isPublic(Beast $beast): bool
    {
        return $beast->getOrigin() === ReferenceOrigin::Official && $beast->getCreatureType() === CreatureType::Beast && $beast->getSpiritScaling() === null;
    }

    private function requireImage(string $filename): Beast
    {
        $beast = $this->beasts->findOneBy(['imageFilename' => $filename]);
        if (!$beast || (!$this->isPublic($beast) && (!($this->getUser() instanceof User) || !$beast->isAccessibleTo($this->getUser())))) {
            throw $this->createNotFoundException('Illustration inconnue.');
        }
        return $beast;
    }
}
