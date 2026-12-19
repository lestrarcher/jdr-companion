import type { CreatureGroupKind } from './controlled-creature.model';

export interface InvocationRuleOption {
  key: string;
  label: string;
  quantity: number;
  maximumChallengeRating: string | null;
  challengeRatingPerLevel: number;
  creatureTypes: string[];
  requiredSubtypes: string[];
  referenceSlugs: string[];
}
export interface SpellInvocationRule {
  kind: CreatureGroupKind;
  selectionMode: 'player' | 'gm';
  durationMinutes: number | null;
  concentrationEnd: 'none' | 'manual' | 'end' | 'release';
  zeroHp: 'manual' | 'end';
  quantityTiers: {level: number; multiplier: number}[];
  options: InvocationRuleOption[];
}
export interface SpellInvocationConfiguration {
  spellId: number;
  baseLevel: number;
  concentration: boolean;
  editable: boolean;
  fingerprint: string;
  rule: SpellInvocationRule | null;
  invalid: boolean;
}
export interface SpellInvocationSelection {
  optionKey: string;
  entries: {referenceId: number; quantity: number; rolledHitPoints?: number[]}[];
}
export interface InvocationReference {
  id: number;
  name: string;
  creatureType: string;
  creatureSubtypes: string[];
  challengeRating: string | null;
  armorClass: number;
  hitPoints: number;
  hitDice: string | null;
  imageUrl: string | null;
}
export interface SpellInvocationPreview {
  fingerprint: string;
  sourceKey: string;
  castingLevel: number;
  kind: CreatureGroupKind;
  durationMinutes: number | null;
  selectionMode: SpellInvocationRule['selectionMode'];
  concentrationEnd: SpellInvocationRule['concentrationEnd'];
  zeroHp: SpellInvocationRule['zeroHp'];
  canChoose: boolean;
  options: {key:string; label:string; quantity:number; maximumChallengeRating:string|null; references: InvocationReference[]}[];
  selection: {referenceId:number; quantity:number; maximumHitPoints:number[]}[] | null;
}

export interface SpellInvocationIntent {
  sourceKey: string;
  method: string;
  castingLevel: number;
  progressionCost?: number;
  metamagics?: string[];
}
export interface SpellInvocationCastChoice {
  readonly fingerprint: string;
  readonly selection: {
    readonly optionKey: string;
    readonly entries: readonly { readonly referenceId: number; readonly quantity: number; readonly rolledHitPoints?: readonly number[] }[];
  };
}
