import { EffectVisual } from '../../../../shared/components/reference-icon-picker/reference-icon-picker';
export interface EffectEntry extends Partial<EffectVisual> {
 key: string; version: number; enabled: boolean; sourceType: 'feature' | 'spell' | 'standalone'; sourceId: number | null; sourceName: string;
 definition: EffectDefinition;
 hasLinkedHistory?: boolean;
}
export interface EffectDefinition {
 [key: string]: unknown;
 name: string; durationLabel: string; target: string; concentration?: boolean;
 activation?: {type: string; uses: string; recharge: string; classSlug?: string; unlimitedAtLevel?: number};
 modifiers: Record<string, any>[]; equipmentConditions: string[]; manualEndConditions?: string[]; informationalBenefits?: string[];
 endOnShortRest: boolean; endOnLongRest: boolean; stackingPolicy?: string;
 spellApplication?: {importKey: string; baseLevel: number; maximumTargets: number; additionalTargetsPerLevel: number};
}
