<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Service\StartingEquipmentEditor;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\HttpKernel\Exception\{BadRequestHttpException, HttpExceptionInterface};
use Symfony\Component\Routing\Attribute\Route;

#[Route('/reference/{scope}/starting-equipment/editor', requirements: ['scope' => 'custom|official'])]
final class StartingEquipmentEditorController extends AbstractController
{
    public function __construct(private readonly StartingEquipmentEditor $editor) {}

    #[Route('', name: 'api_starting_equipment_editor_list', methods: ['GET'])]
    public function list(string $scope, Request $request): JsonResponse
    {
        return $this->respond(fn () => $this->editor->catalogue($this->actor(), $scope === 'official', $this->campaignId($request)));
    }

    #[Route('', name: 'api_starting_equipment_editor_save', methods: ['PUT'])]
    public function save(string $scope, Request $request): JsonResponse
    {
        if ($scope !== 'custom') throw $this->createAccessDeniedException('Les configurations officielles sont en consultation.');
        return $this->respond(fn () => ['configuration' => $this->editor->save($this->actor(), $this->campaignId($request), $this->payload($request))]);
    }

    #[Route('', name: 'api_starting_equipment_editor_delete', methods: ['DELETE'])]
    public function delete(string $scope, Request $request): JsonResponse
    {
        if ($scope !== 'custom') throw $this->createAccessDeniedException('Les configurations officielles sont en consultation.');
        return $this->respond(function () use ($request): array {
            $this->editor->delete($this->actor(), $this->campaignId($request), $this->payload($request));
            return ['deleted' => true];
        });
    }

    private function actor(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) throw $this->createAccessDeniedException();
        return $user;
    }

    private function campaignId(Request $request): ?int
    {
        $value = $request->query->get('campaignId');
        if ($value === null) return null;
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) throw new BadRequestHttpException('Campagne invalide.');
        return $id;
    }

    private function payload(Request $request): array
    {
        if ($request->getContentTypeFormat() !== 'json') throw new BadRequestHttpException('Objet JSON requis.');
        try {
            $raw = $request->getContent();
            if (!(json_decode($raw, false, 512, JSON_THROW_ON_ERROR) instanceof \stdClass)) {
                throw new BadRequestHttpException('Objet JSON requis.');
            }
            return json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw new BadRequestHttpException('JSON invalide.', $error);
        }
    }

    private function respond(callable $action): JsonResponse
    {
        try {
            return $this->json($action());
        } catch (HttpExceptionInterface $error) {
            return $this->json(['message' => $error->getMessage()], $error->getStatusCode());
        } catch (\DomainException|\InvalidArgumentException $error) {
            return $this->json(['message' => $error->getMessage()], 400);
        } catch (UniqueConstraintViolationException) {
            return $this->json(['message' => 'Une configuration existe déjà. Recharge le référentiel.'], 409);
        }
    }
}
