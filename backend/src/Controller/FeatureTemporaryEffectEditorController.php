<?php

declare(strict_types=1);
namespace App\Controller;

use App\Entity\User;
use App\Service\FeatureTemporaryEffectEditor;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\HttpKernel\Exception\{BadRequestHttpException, HttpExceptionInterface};
use Symfony\Component\Routing\Attribute\Route;

#[Route('/reference/{scope}/features/editor/{id}/temporary-effect', requirements: ['scope'=>'custom|official', 'id'=>'\d+'])]
final class FeatureTemporaryEffectEditorController extends AbstractController
{
    public function __construct(private readonly FeatureTemporaryEffectEditor $editor) {}
    private function actor(): User
    {
        $actor = $this->getUser();
        if (!$actor instanceof User) throw $this->createAccessDeniedException();
        return $actor;
    }
    private function respond(callable $operation): JsonResponse
    {
        try { return $this->json($operation()); }
        catch (HttpExceptionInterface $e) { return $this->json(['message'=>$e->getMessage()], $e->getStatusCode()); }
    }
    #[Route('', name: 'api_feature_temporary_effect_get', methods: ['GET'])]
    public function get(string $scope, int $id): JsonResponse
    {
        return $this->respond(fn()=> $this->editor->get($id, $this->actor(), $scope === 'official'));
    }
    #[Route('', name: 'api_feature_temporary_effect_save', methods: ['PUT'])]
    public function save(string $scope, int $id, Request $request): JsonResponse
    {
        return $this->respond(function () use ($scope, $id, $request) {
            $actor = $this->actor();
            if ($request->getContentTypeFormat() !== 'json') throw new BadRequestHttpException('Objet JSON requis.');
            try { $data = json_decode($request->getContent(), true, 512, JSON_THROW_ON_ERROR); }
            catch (\JsonException $e) { throw new BadRequestHttpException('JSON invalide.', $e); }
            if (!is_array($data) || array_is_list($data)) throw new BadRequestHttpException('Objet JSON requis.');
            return $this->editor->save($id, $actor, $scope === 'official', $data);
        });
    }
}
