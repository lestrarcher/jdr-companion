import type { CreatureGroupKind, CreatureTextRule, SpiritCombatSnapshot, ControlledCreatureProfile } from './controlled-creature.model';

export interface InvocationRuleOption {
  key: string;
  label: string;
  quantity: number;
  maximumChallengeRating: string | null;
  challengeRatingPerLevel: number;
  creatureTypes: string[];
  requiredSubtypes: string[];
  referenceSlugs: string[];
  action?: 'create' | 'renew' | 'skip';
  minimumCastingLevel?: number;
  casterDamageBonus?: boolean;
  mountType?: 'celestial' | 'fey' | 'fiend';
  profileMode?: 'catalogue' | 'spirit';
  quantityMode?: 'exact' | 'up-to' | 'budget';
  quantityPerLevel?: number;
  sizeCosts?: Record<string, number>;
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
  creatureIds?: number[];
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
  selectionCost?: number;
  currentHitPoints?: number;
  groupName?: string;
  casterAttackDamageBonus?: number;
  shepherd?: ControlledCreatureProfile['shepherd'];
  spirit?: SpiritCombatSnapshot;
  features?: ControlledCreatureProfile['features'];
  traits?: CreatureTextRule[];
  naturalWeapons?: ControlledCreatureProfile['naturalWeapons'];
  actions?: CreatureTextRule[];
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
  notice?: string;
  options: {action?: InvocationRuleOption['action']; key:string; label:string; quantity:number; maximumChallengeRating:string|null; profileMode?: 'catalogue' | 'spirit'; quantityMode?: InvocationRuleOption['quantityMode']; references: InvocationReference[]}[];
  selection: ({referenceId:number; quantity:number; maximumHitPoints:number[]} | {creatureId:number})[] | null;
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
    readonly creatureIds?: readonly number[];
    readonly entries: readonly { readonly referenceId: number; readonly quantity: number; readonly rolledHitPoints?: readonly number[] }[];
  };
}
