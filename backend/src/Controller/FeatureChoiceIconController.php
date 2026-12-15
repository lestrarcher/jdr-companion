<?php
declare(strict_types=1);
namespace App\Controller;

use App\Entity\User;
use App\Service\FeatureChoiceIconEditor;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/reference/features/{featureId}/choice-icons', requirements: ['featureId'=>'\d+'])]
final class FeatureChoiceIconController extends AbstractController
{
    #[Route('', name: 'api_feature_choice_icons_get', methods: ['GET'])]
    public function get(int $featureId, FeatureChoiceIconEditor $editor): JsonResponse
    {
        return $this->json($editor->get($featureId, $this->actor()));
    }

    #[Route('', name: 'api_feature_choice_icons_save', methods: ['PUT'])]
    public function save(int $featureId, Request $request, FeatureChoiceIconEditor $editor): JsonResponse
    {
        if ($request->getContentTypeFormat() !== 'json') throw new BadRequestHttpException('Contenu JSON requis.');
        try { $data = json_decode($request->getContent(), false, 512, JSON_THROW_ON_ERROR); }
        catch (\JsonException $error) { throw new BadRequestHttpException('JSON invalide.', $error); }
        if (!$data instanceof \stdClass) throw new BadRequestHttpException('Objet JSON requis.');
        return $this->json($editor->save($featureId, $this->actor(), (array)$data));
    }

    private function actor(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) throw $this->createAccessDeniedException();
        return $user;
    }
}
