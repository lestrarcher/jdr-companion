import type { CharacterFeatSummary, CharacterFeatureSummary } from '@core/services/character-api.service';
import { GRANT_ACTIONS, GRANT_SECTIONS } from '@core/models/common-action-grant.model';
import { TURN_SECTIONS } from './turn-rules';
import type { GrantedActionSource, TurnRule, TurnSection } from './turn-rules';

const sections: Record<string, string> = {
  action: 'action', bonus_action: 'bonus', reaction: 'reaction',
  free_action: 'free', special: 'special',
};

const EXTRA_RULES: TurnRule[] = [
  { id: 'sleight-of-hand', name: 'Escamotage', description: 'Effectuer un test de Dextérité (Escamotage) si la situation le permet.' },
  { id: 'thieves-tools', name: 'Outils de voleur', description: 'Utiliser les outils de voleur selon la situation et les règles applicables.' },
];
const ALL_RULES = [...TURN_SECTIONS[0].rules, ...EXTRA_RULES];

/** All available grants are sourced from the character profile, never from feature names or slugs. */
export function grantedTurnSections(
  features: readonly CharacterFeatureSummary[],
  feats: readonly CharacterFeatSummary[] = [],
): TurnSection[] {
  const sources = [
    ...features.filter(f => f.visible).map(f => ({ key: 'feature:' + f.id, name: f.name, config: f.commonActionGrants, resource: f.resource })),
    ...feats.map(f => ({ key: 'feat:' + f.featId, name: f.name, config: f.commonActionGrants, resource: null })),
  ];
  const bySection = new Map<string, Map<string, GrantedActionSource[]>>();
  for (const source of sources) {
    for (const grant of source.config?.grants ?? []) {
      if (!GRANT_SECTIONS.some(s => s.id === grant.section) || !GRANT_ACTIONS.some(a => a.id === grant.action)) continue;
      const rules = bySection.get(grant.section) ?? new Map<string, GrantedActionSource[]>();
      const options = rules.get(grant.action) ?? [];
      if (options.some(option => option.key === source.key)) continue;
      options.push({ ...grant, key: source.key, name: source.name, resource: grant.cost > 0 ? source.resource : null });
      rules.set(grant.action, options);
      bySection.set(grant.section, rules);
    }
  }
  return TURN_SECTIONS.map(section => {
    const grants = bySection.get(section.id);
    if (!grants?.size) return section;
    const rules = section.rules.map(rule => {
      const options = grants.get(rule.id);
      if (!options) return rule;
      grants.delete(rule.id);
      return { ...rule, grants: options };
    });
    for (const [id, options] of grants) {
      const base = ALL_RULES.find(rule => rule.id === id);
      if (!base) continue;
      const name = GRANT_ACTIONS.find(action => action.id === id)?.name ?? base.name;
      rules.push({ ...base, name, grants: options, grantedOnly: true });
    }
    return { ...section, rules };
  });
}

export function groupTurnFeatures(features: readonly CharacterFeatureSummary[]): Record<string, CharacterFeatureSummary[]> {
  const result: Record<string, CharacterFeatureSummary[]> = { action: [], bonus: [], reaction: [], free: [], special: [] };
  const seen = new Set<number>();
  for (const feature of features) {
    const section = Object.prototype.hasOwnProperty.call(sections, feature.activationType) ? sections[feature.activationType] : undefined;
    // Do not conceal an activation control for a separate temporary effect.
    if (feature.commonActionGrants?.hideParent && !feature.temporaryEffect &&
        feature.commonActionGrants.grants.some(grant => GRANT_ACTIONS.some(a => a.id === grant.action) && GRANT_SECTIONS.some(s => s.id === grant.section))) continue;
    if (feature.slug === 'circle-of-the-moon-lunar-healing') continue; // Dedicated wild-shape action.
    if (!feature.visible || !section || seen.has(feature.id)) continue;
    seen.add(feature.id);
    result[section].push(feature);
  }
  for (const group of Object.values(result)) group.sort((a, b) => a.name.localeCompare(b.name, 'fr'));
  return result;
}
