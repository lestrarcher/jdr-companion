export interface ItemConfiguration {
  id: number; equippable: boolean; equipmentSlot: string; handUsage: string | null;
  requiresAttunement: boolean; quantityMode: string; maximumCharges: number | null;
  rechargeType: string; rechargeFormula: string | null;
}
