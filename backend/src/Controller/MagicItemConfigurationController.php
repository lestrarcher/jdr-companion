<?php

declare(strict_types=1);

namespace App\Controller;

use App\Entity\{MagicItem, CharacterMagicItem};
use App\Enum\{ReferenceOrigin, MagicItemRechargeType};
use App\Service\MagicItemRechargeService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{JsonResponse, Request};
use Symfony\Component\Routing\Attribute\Route;

final class MagicItemConfigurationController extends AbstractController
{
    public static function present(MagicItem $item): array
    {
        return ['id' => $item->getId(), 'equippable' => $item->isEquippable(),
            'equipmentSlot' => $item->getEquipmentSlot(), 'handUsage' => $item->getHandUsage(),
            'requiresAttunement' => $item->requiresAttunement(), 'quantityMode' => $item->getQuantityMode(),
            'maximumCharges' => $item->getMaximumCharges(), 'rechargeType' => $item->getRechargeType()->value,
            'rechargeFormula' => $item->getRechargeFormula()];
    }

    #[Route('/campaigns/{campaignId}/magic-items/{itemId}/{section}', name: 'api_custom_item_configuration', requirements: ['campaignId' => '\d+', 'itemId' => '\d+', 'section' => 'equipment|charges'], methods: ['PUT'])]
    public function custom(int $campaignId, int $itemId, string $section, Request $request, EntityManagerInterface $em): JsonResponse
    {
        $item = $em->find(MagicItem::class, $itemId);
        if (!$item || $item->getOrigin() !== ReferenceOrigin::Custom || $item->getCampaign()?->getId() !== $campaignId || $item->getOwner()?->getId() !== $item->getCampaign()->getOwner()->getId()) throw $this->createNotFoundException();
        $this->denyAccessUnlessGranted(\App\Security\Voter\CampaignVoter::MANAGE, $item->getCampaign());
        return $this->save($item, $section, $request, $em);
    }

    #[Route('/dnd/items/{itemId}/{section}', name: 'api_reference_item_configuration', requirements: ['itemId' => '\d+', 'section' => 'equipment|charges'], methods: ['PUT'])]
    public function configure(int $itemId, string $section, Request $request, EntityManagerInterface $em): JsonResponse
    {
        $this->denyAccessUnlessGranted('ROLE_REFERENCE_ADMIN');
        $item = $em->find(MagicItem::class, $itemId);
        if (!$item || $item->getOrigin() !== ReferenceOrigin::Official || $item->getOwner() !== null || $item->getCampaign() !== null) throw $this->createNotFoundException();
        return $this->save($item, $section, $request, $em);
    }

    private function save(MagicItem $item, string $section, Request $request, EntityManagerInterface $em): JsonResponse
    {
        try { $data = $request->toArray(); } catch (\Symfony\Component\HttpFoundation\Exception\JsonException) {
            return $this->json(['message' => 'Objet JSON requis.'], 400);
        }
        $fields = $section === 'equipment' ? ['equippable', 'equipmentSlot', 'handUsage', 'requiresAttunement'] : ['maximumCharges', 'rechargeType', 'rechargeFormula'];
        if (array_diff($fields, array_keys($data)) || array_diff(array_keys($data), $fields)) return $this->json(['message' => 'Champs de configuration invalides.'], 422);
        $before = self::present($item);
        $owned = $em->getRepository(CharacterMagicItem::class)->findBy(['magicItem' => $item]);
        try {
            if ($section === 'equipment') {
                if (!is_bool($data['equippable']) || !is_bool($data['requiresAttunement']) || !is_string($data['equipmentSlot']) || ($data['handUsage'] !== null && !is_string($data['handUsage']))) throw new \InvalidArgumentException('Équipement invalide.');
                foreach ($owned as $instance) {
                    if ($instance->isEquipped() && (!$data['equippable'] || $data['equipmentSlot'] !== $before['equipmentSlot'] || $data['handUsage'] !== $before['handUsage'])) throw new \DomainException('Déséquipez les exemplaires concernés avant cette modification.');
                    if ($instance->isAttuned() && !$data['requiresAttunement'] && $before['requiresAttunement']) throw new \DomainException('Retirez les harmonisations existantes avant cette modification.');
                }
                $item->setRequiresAttunement($data['requiresAttunement']);
                $item->classify($item->getCategory(), $item->isMagical(), $data['equippable'], $data['equipmentSlot'], $data['handUsage']);
            } else {
                $max = $data['maximumCharges'];
                $type = is_string($data['rechargeType']) ? MagicItemRechargeType::tryFrom($data['rechargeType']) : null;
                $formula = $data['rechargeFormula'];
                if (($max !== null && (!is_int($max) || $max < 1 || $max > 2147483647)) || !$type || ($formula !== null && (!is_string($formula) || strlen($formula) > 50))) throw new \InvalidArgumentException('Charges invalides.');
                $formula = $formula === null ? null : strtolower(preg_replace('/\s+/', '', $formula));
                if ($formula === '') $formula = null;
                if (($max === null && $type !== MagicItemRechargeType::None) || ($type === MagicItemRechargeType::None && $formula !== null)) throw new \InvalidArgumentException('Recharge incohérente.');
                if ($formula !== null) MagicItemRechargeService::roll($formula);
                if ($owned && $max === null && $before['maximumCharges'] !== null) throw new \DomainException('Impossible de supprimer la réserve d’un objet déjà attribué.');
                $item->setMaximumCharges($max)->setRechargeType($type)->setRechargeFormula($formula);
                $item->classify($item->getCategory(), $item->isMagical(), $item->isEquippable(), $item->getEquipmentSlot(), $item->getHandUsage());
            }
            foreach ($item->getSpellGrants() as $grant) {
                if (($grant->getActivation() === 'equipped' && !$item->isEquippable()) || ($grant->getActivation() === 'attuned' && !$item->requiresAttunement()) || ($grant->getCostMode() === 'charges' && ($item->getMaximumCharges() ?? 0) < $grant->costAtLevel($grant->getMaxCastingLevel() ?? $grant->getCastingLevel()))) throw new \DomainException('Configuration incompatible avec un sort octroyé.');
            }
            foreach ($owned as $instance) {
                if ($item->getQuantityMode() === 'individual' && $instance->getQuantity() > 1) throw new \DomainException('Un exemplaire empilé doit être séparé avant cette modification.');
                if ($section === 'charges' && $item->hasCharges()) {
                    $next = min($item->getMaximumCharges(), $instance->getCurrentCharges() ?? 0);
                    if ($next !== $instance->getCurrentCharges()) $instance->setCurrentCharges($next);
                }
            }
        } catch (\DomainException $error) { return $this->json(['message' => $error->getMessage()], 409); }
        catch (\InvalidArgumentException $error) { return $this->json(['message' => $error->getMessage()], 422); }
        $em->flush();
        return $this->json(self::present($item));
    }
}
