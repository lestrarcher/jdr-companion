export type CreatureGroupKind = 'companion' | 'familiar' | 'mount' | 'summon' | 'controlled';
export type CreaturePresence = 'present' | 'absent' | 'ended';
export type CreatureControl = 'player' | 'gm' | 'independent';

export interface ControlledCreatureReference {
  id: number;
  slug: string;
  name: string | null;
  creatureType: string;
  creatureSubtypes: string[];
  challengeRating: string | null;
  imageUrl: string | null;
}
export interface ControlledCreatureOption extends ControlledCreatureReference {
  armorClass: number;
  hitPoints: number;
  hitDice: string | null;
}
export interface CreatureTextRule {
  name?: string;
  translatedName?: string;
  description?: string;
  translatedDescription?: string;
  desc?: string;
}
export interface ControlledCreatureSpell {
  grantId: number;
  featureId: number;
  id: number;
  name: string;
  level: number;
  castingAbility: string | null;
  castingTime: string;
  range: string;
  duration: string;
  concentration: boolean;
  description: string;
  higherLevels: string | null;
  usage: {kind: 'at-will'} | {kind: 'limited'; maximum: number; recharge: string | null} | {kind: 'configured'} | null;
}
export interface SpiritCombatSnapshot {
  castingLevel: number;
  attackCount: number | null;
  spellAttackBonus: number | null;
  spellSaveDc: number | null;
}
export interface ShepherdInvocationBenefits {
  bonusHitPoints: number;
  guardianHealing: number | null;
}
export interface ControlledCreatureProfile extends ControlledCreatureReference {
  spirit?: SpiritCombatSnapshot;
  casterAttackDamageBonus?: number;
  shepherd?: ShepherdInvocationBenefits;
  statBlock: {
    armorClass: number;
    hitPoints: number;
    hitDice?: string | null;
    size?: string;
    abilities: Record<string, number>;
    speed: Record<string, number>;
    senses?: Record<string, number | string>;
    actions?: CreatureTextRule[];
    traits?: CreatureTextRule[];
    [key: string]: unknown;
  };
  naturalWeapons: {
    name: string;
    attackBonus: number | null;
    damageComponents: {dice: string; type: string | null}[];
    description: string;
  }[];
  features: {id: number; name: string; description: string | null}[];
  spells?: ControlledCreatureSpell[];
}
export interface ControlledCreature {
  id: number;
  referenceId: number | null;
  name: string;
  appearance: string | null;
  personality: string | null;
  presence: CreaturePresence;
  control: CreatureControl;
  hitPoints: {current: number; maximum: number; temporary: number} | null;
  canEdit: boolean;
  controlRenewalCount?: number;
  canSetControl: boolean;
  canSetPresence: boolean;
  canEnd: boolean;
}
/** Compact MJ dashboard row, independent from the full stat-block read. */
export interface ControlledCreatureSummary {
  id: number;
  groupId: number;
  groupName: string;
  name: string;
  presence: CreaturePresence;
  control: CreatureControl;
  hitPoints: NonNullable<ControlledCreature['hitPoints']>;
  imageUrl: string | null;
}

export interface ControlledCreatureGroup {
  id: number;
  name: string;
  kind: CreatureGroupKind;
  revision: number;
  source: {type: string; label: string; key: string | null; castId: string | null; castingLevel: number | null};
  concentrationId: string | null;
  concentrationActive?: boolean;
  renewableControl?: boolean;
  concentrationEndPolicy?: 'none' | 'manual' | 'end' | 'release';
  zeroHpPolicy?: 'manual' | 'end';
  durationMinutes: number | null;
  createdAt: string;
  endedAt: string | null;
  profiles: ControlledCreatureProfile[];
  creatures: ControlledCreature[];
  canEnd: boolean;
}
export interface ControlledCreatureEntry {
  referenceId: number;
  quantity: number;
  name?: string;
  appearance?: string;
  personality?: string;
  control: CreatureControl;
  rolledHitPoints?: number[];
}
export interface ControlledCreatureCreation {
  requestId: string;
  name: string;
  kind: CreatureGroupKind;
  sourceLabel: string;
  durationMinutes?: number;
  entries: ControlledCreatureEntry[];
}
export type ControlledCreatureAction =
  | {action: 'damage' | 'heal' | 'temporary-hp'; amount: number}
  | {action: 'rename'; name: string}
  | {action: 'set-presence'; presence: Exclude<CreaturePresence,'ended'>}
  | {action: 'set-control'; control: CreatureControl}
  | {action: 'end'};
