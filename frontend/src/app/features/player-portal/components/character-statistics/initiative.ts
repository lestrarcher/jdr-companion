import type { ConditionalModifier } from '@core/services/character-api.service';
import { resolveRollModifiers } from './roll-modifiers';
/** Permanent D&D 5e (2014) initiative modifiers. */
export function calculateInitiative(
  modifiers: Partial<Record<'dexterity' | 'wisdom' | 'intelligence' | 'charisma', number>>,
  proficiencyBonus: number,
  featSlugs: readonly string[],
  featureSlugs: readonly string[],
  contributions: readonly ConditionalModifier[] = [],
  proficiencyApplied = false,
): number | null {
  if (modifiers.dexterity === undefined) return null;
  const feats = new Set(featSlugs);
  const features = new Set(featureSlugs);
  const roll = resolveRollModifiers(contributions, {category: 'ability-check', scopes: ['initiative'], proficiencyApplied});
  return modifiers.dexterity
    + (feats.has('alert') ? 5 : 0)
    + roll.bonus
    + (features.has('gloom-stalker-dread-ambusher') ? (modifiers.wisdom ?? 0) : 0)
    + (features.has('war-magic-tactical-wit') ? (modifiers.intelligence ?? 0) : 0)
    + (features.has('swashbuckler-rakish-audacity') ? (modifiers.charisma ?? 0) : 0);
}
