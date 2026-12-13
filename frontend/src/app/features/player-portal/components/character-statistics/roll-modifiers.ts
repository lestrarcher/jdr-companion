import type { ConditionalModifier } from '@core/services/character-api.service';

export type RollCategory = 'skill' | 'ability-check' | 'saving-throw';
export interface RollTarget { category: RollCategory; scopes: string[]; ability?: string; proficiencyApplied?: boolean; }

/** Read model only: no dice rolling. Each contribution is selected once, including inherited scopes. */
export function resolveRollModifiers(modifiers: readonly ConditionalModifier[], target: RollTarget) {
  const seen = new Set<string>();
  const candidates = modifiers.filter(m => {
    const category = m.type.slice(0, m.type.lastIndexOf('-'));
    const applies = (category === target.category && target.scopes.includes(m.scope))
      || (target.category === 'skill' && category === 'ability-check' && m.scope === target.ability);
    if (!applies) return false;
    const id = m.identity !== undefined ? JSON.stringify([m.identity, m.key, m.type, m.scope])
      : JSON.stringify([m.effectId ?? null, m.key, m.type, m.scope, m.source, m.value ?? null]);
    if (seen.has(id)) return false;
    seen.add(id); return true;
  });
  // Proficiency is included only once, including fractional contributions.
  const proficiency = target.proficiencyApplied ? undefined : candidates
    .filter(m => m.proficiencyContribution)
    .reduce<ConditionalModifier | undefined>((best, m) => !best || (m.value ?? 0) > (best.value ?? 0) ? m : best, undefined);
  const contributions = candidates.filter(m => !m.proficiencyContribution || m === proficiency);
  const advantages = contributions.filter(m => m.type.endsWith('-advantage'));
  const disadvantages = contributions.filter(m => m.type.endsWith('-disadvantage'));
  const bonuses = contributions.filter(m => m.type.endsWith('-bonus'));
  const state = advantages.length && disadvantages.length ? 'cancelled' : advantages.length ? 'advantage' : disadvantages.length ? 'disadvantage' : 'normal';
  const sources = (rows: ConditionalModifier[]) => [...new Set(rows.map(m => m.source))].join(', ');
  const indicatorLabel = state === 'cancelled' ? `Avantage et désavantage annulés — Avantage : ${sources(advantages)} ; Désavantage : ${sources(disadvantages)}`
    : state === 'advantage' ? `Avantage : ${sources(advantages)}` : state === 'disadvantage' ? `Désavantage : ${sources(disadvantages)}` : '';
  return { contributions, bonuses, state, indicatorLabel,
    bonus: bonuses.reduce((sum, m) => sum + (m.value ?? 0), 0),
    details: [indicatorLabel, ...bonuses.map(m => `${m.source} : ${(m.value ?? 0) >= 0 ? '+' : ''}${m.value ?? 0}`)].filter(Boolean).join(' ; '),
  };
}
