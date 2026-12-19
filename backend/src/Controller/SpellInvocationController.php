<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\User;
use App\Repository\{CharacterSessionStateRepository, GameSessionRepository};
use App\Security\Voter\CampaignVoter;
use App\Service\{PlayerCharacterAccess, SpellInvocationConfiguration, SpellInvocationOptions, CharacterSpellCastExecutor, SpellCastReceipts};
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\HttpKernel\Exception\{BadRequestHttpException, HttpExceptionInterface};
use Symfony\Component\Routing\Attribute\Route;

final class SpellInvocationController extends AbstractController
{
    #[Route('/reference/{scope}/spells/{id}/invocation-rule', requirements:['scope'=>'official|custom','id'=>'\d+'],methods:['GET'])]
    public function rule(string $scope,int $id,SpellInvocationConfiguration $configuration): JsonResponse
    {
        return $this->respond(fn()=> $configuration->editor($id,$this->owner(),$scope==='official'));
    }

    #[Route('/reference/{scope}/spells/{id}/invocation-rule', requirements:['scope'=>'official|custom','id'=>'\d+'],methods:['PUT'])]
    public function update(string $scope,int $id,Request $request,SpellInvocationConfiguration $configuration): JsonResponse
    {
        return $this->respond(fn()=> $configuration->save($id,$this->owner(),$scope==='official',$this->payload($request)));
    }

    #[Route('/public/characters/{accessToken}/spells/invocation-options',requirements:['accessToken'=>'[a-f0-9]{64}'],methods:['POST'])]
    public function player(string $accessToken,Request $request,PlayerCharacterAccess $access,SpellInvocationOptions $options): JsonResponse
    {
        return $this->respond(fn()=> $options->preview($access->requireParticipating($accessToken),$this->payload($request)));
    }

    #[Route('/sessions/{sessionId}/characters/{characterId}/spells/invocation-options',requirements:['sessionId'=>'\d+','characterId'=>'\d+'],methods:['POST'])]
    public function gm(int $sessionId,int $characterId,Request $request,GameSessionRepository $sessions,CharacterSessionStateRepository $states,SpellInvocationOptions $options): JsonResponse
    {
        return $this->respond(function () use ($sessionId,$characterId,$request,$sessions,$states,$options): array {
            $session = $sessions->find($sessionId) ?? throw $this->createNotFoundException('Session introuvable.');
            $this->denyAccessUnlessGranted(CampaignVoter::MANAGE,$session->getCampaign());
            $state = $states->findOneBy(['gameSession'=>$session,'character'=>$characterId]) ?? throw $this->createNotFoundException('Personnage indisponible.');
            if ($state->getCharacter()->getCampaign()->getId() !== $session->getCampaign()->getId()) throw $this->createNotFoundException('Personnage indisponible.');
            return $options->preview($state,$this->payload($request),true);
        });
    }

    /** An authenticated campaign MJ can select and cast on behalf of the participating character. */
    #[Route('/sessions/{sessionId}/characters/{characterId}/spells/invocation-cast',requirements:['sessionId'=>'\d+','characterId'=>'\d+'],methods:['POST'])]
    public function gmCast(int $sessionId,int $characterId,Request $request,GameSessionRepository $sessions,CharacterSessionStateRepository $states,CharacterSpellCastExecutor $executor): JsonResponse
    {
        return $this->respond(function () use ($sessionId,$characterId,$request,$sessions,$states,$executor): array {
            $session = $sessions->find($sessionId) ?? throw $this->createNotFoundException('Session introuvable.');
            $this->denyAccessUnlessGranted(CampaignVoter::MANAGE,$session->getCampaign());
            $state = $states->findOneBy(['gameSession'=>$session,'character'=>$characterId]) ?? throw $this->createNotFoundException('Personnage indisponible.');
            if ($state->getCharacter()->getCampaign()->getId() !== $session->getCampaign()->getId()) throw $this->createNotFoundException('Personnage indisponible.');
            try { $command = SpellCastReceipts::normalizeCommand($this->payload($request)); }
            catch (\InvalidArgumentException $error) { throw new BadRequestHttpException('Commande de lancement invalide.',$error); }
            if (!isset($command['invocation'])) throw new BadRequestHttpException('Sélection d’invocation requise.');
            $result = $executor->execute($state,$command,true);
            return array_intersect_key($result,array_flip(['cast','revision','replayed']));
        });
    }

    private function owner(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User) throw $this->createAccessDeniedException();
        return $user;
    }
    private function payload(Request $request): array
    {
        try { $data = $request->toArray(); }
        catch (\Symfony\Component\HttpFoundation\Exception\JsonException) { throw new BadRequestHttpException('JSON invalide.'); }
        if (array_is_list($data)) throw new BadRequestHttpException('Objet JSON attendu.');
        return $data;
    }
    private function respond(callable $operation): JsonResponse
    {
        try { return $this->json($operation()); }
        catch (HttpExceptionInterface $error) { return $this->json(['message'=>$error->getMessage()],$error->getStatusCode()); }
    }
}
