<?php

declare(strict_types=1);

namespace App\Controller;

use App\Service\{CharacterPostRestChoices, CharacterSessionStateSynchronizer, PlayerCharacterAccess};
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/public/characters/{accessToken}/post-rest-choices', requirements: ['accessToken' => '[a-f0-9]{64}'])]
final class PlayerPostRestChoicesController extends AbstractController
{
    public function __construct(
        private readonly PlayerCharacterAccess $access,
        private readonly CharacterPostRestChoices $choices,
        private readonly EntityManagerInterface $em,
    ) {}

    #[Route('', name: 'api_public_character_post_rest_choices', methods: ['GET'])]
    public function show(string $accessToken): JsonResponse
    {
        $session = $this->access->requireParticipating($accessToken);
        return $this->json($this->choices->view($session->getCharacter(),
            CharacterSessionStateSynchronizer::extractProgressionValues($session->getState())));
    }

    #[Route('', name: 'api_public_character_post_rest_choices_confirm', methods: ['POST'])]
    public function confirm(string $accessToken, Request $request): JsonResponse
    {
        $session = $this->access->requireParticipating($accessToken);
        if ($request->getContentTypeFormat() !== 'json' || !str_starts_with(ltrim($request->getContent()), '{')) {
            throw new BadRequestHttpException('Objet JSON requis.');
        }
        try {
            $data = $request->toArray();
        } catch (\JsonException | \Symfony\Component\HttpFoundation\Exception\JsonException $error) {
            throw new BadRequestHttpException('JSON invalide.', $error);
        }
        if (count($data) !== 3 || !is_string($data['token'] ?? null)
            || preg_match('/^[a-f0-9]{64}$/D', $data['token']) !== 1
            || !is_array($data['states'] ?? null) || count($data['states']) > 100
            || !is_array($data['proficiencies'] ?? null) || count($data['proficiencies']) > 100) {
            throw new BadRequestHttpException('Confirmation post-repos invalide.');
        }

        return $this->em->getConnection()->transactional(function () use ($session, $data): JsonResponse {
            PlayerCharacterAccess::lockForMutation($this->em, $session);
            $character = $session->getCharacter();
            $progressions = CharacterSessionStateSynchronizer::extractProgressionValues($session->getState());
            try {
                $this->choices->confirm($character, $data['token'], $data['states'], $data['proficiencies'], $progressions);
            } catch (\DomainException $error) {
                throw new BadRequestHttpException($error->getMessage(), $error);
            }
            $this->em->flush();
            return $this->json($this->choices->view($character, $progressions));
        });
    }
}
