export interface ItemConfiguration {
  id: number; campaignId?: number | null; equippable: boolean; equipmentSlot: string; handUsage: string | null;
  requiresAttunement: boolean; quantityMode: string; maximumCharges: number | null;
  rechargeType: string; rechargeFormula: string | null;
}

export function itemEndpoint(item: {id: number; campaignId?: number | null}): string {
  return item.campaignId == null ? `/api/dnd/items/${item.id}` : `/api/campaigns/${item.campaignId}/magic-items/${item.id}`;
}
