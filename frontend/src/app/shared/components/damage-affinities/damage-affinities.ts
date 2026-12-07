import { Component, computed, input } from '@angular/core';

export const DAMAGE_TYPES = {
  acid: {label: 'Acide', icon: 'droplet-fill', color: '#b5db65'},
  bludgeoning: {label: 'Contondant', icon: 'hammer', color: '#c4a688'},
  cold: {label: 'Froid', icon: 'snow', color: '#83d7ef'},
  fire: {label: 'Feu', icon: 'fire', color: '#ff9864'},
  force: {label: 'Force', icon: 'stars', color: '#df95ef'},
  lightning: {label: 'Foudre', icon: 'lightning-charge-fill', color: '#f5dc77'},
  necrotic: {label: 'Nécrotique', icon: 'heartbreak-fill', color: '#a6b284'},
  piercing: {label: 'Perforant', icon: 'pin-fill', color: '#d3c4b0'},
  poison: {label: 'Poison', icon: 'radioactive', color: '#6ed49d'},
  psychic: {label: 'Psychique', icon: 'eye-fill', color: '#e18ebc'},
  radiant: {label: 'Radiant', icon: 'sun-fill', color: '#f5ecb4'},
  slashing: {label: 'Tranchant', icon: 'slash-lg', color: '#a9bace'},
  thunder: {label: 'Tonnerre', icon: 'soundwave', color: '#ab9de8'},
} as const;
export type DamageType = keyof typeof DAMAGE_TYPES;
export type DamageAffinityKind = 'resistance' | 'immunity' | 'vulnerability';
export interface DamageAffinity { type: DamageType; kind: DamageAffinityKind; source?: string; condition?: string | null; }
export function isDamageType(value: string | undefined): value is DamageType {
  return value !== undefined && Object.hasOwn(DAMAGE_TYPES, value);
}

/** Presentation only. Distinct affinities are displayed, never applied or resolved here. */
@Component({
  selector: 'app-damage-affinities',
  templateUrl: './damage-affinities.html',
  styleUrl: './damage-affinities.scss',
})
export class DamageAffinities {
  readonly affinities = input.required<readonly DamageAffinity[]>();
  protected readonly cards = computed(() => {
    const groups = new Map<string, {affinity: DamageAffinity; sources: Set<string>}>();
    for (const affinity of this.affinities()) {
      const key = `${affinity.kind}:${affinity.type}`;
      const group = groups.get(key) ?? {affinity, sources: new Set<string>()};
      if (affinity.source || affinity.condition) group.sources.add([affinity.source, affinity.condition ? `(${affinity.condition})` : ''].filter(Boolean).join(' '));
      groups.set(key, group);
    }
    return [...groups].map(([key, {affinity, sources}]) => {
      const labels = {resistance: 'Résistance', immunity: 'Immunité', vulnerability: 'Vulnérabilité'};
      const explanations = {resistance: 'Dégâts réduits de moitié.', immunity: 'Aucun dégât de ce type.', vulnerability: 'Dégâts doublés.'};
      const type = DAMAGE_TYPES[affinity.type];
      return {key, ...type, kind: affinity.kind,
        marker: affinity.kind === 'resistance' ? 'arrow-up' : affinity.kind === 'vulnerability' ? 'arrow-down' : 'shield-fill',
        title: `${labels[affinity.kind]} : ${type.label}. ${explanations[affinity.kind]}${sources.size ? ' Source : ' + [...sources].join(', ') : ''}`};
    });
  });
}
