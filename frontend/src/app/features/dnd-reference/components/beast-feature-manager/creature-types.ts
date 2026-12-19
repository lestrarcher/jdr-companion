export const CREATURE_TYPES = [
  { value: 'aberration', label: 'Aberration' },
  { value: 'beast', label: 'Bête' },
  { value: 'celestial', label: 'Céleste' },
  { value: 'construct', label: 'Créature artificielle' },
  { value: 'dragon', label: 'Dragon' },
  { value: 'elemental', label: 'Élémentaire' },
  { value: 'fey', label: 'Fée' },
  { value: 'fiend', label: 'Fiélon' },
  { value: 'giant', label: 'Géant' },
  { value: 'humanoid', label: 'Humanoïde' },
  { value: 'monstrosity', label: 'Monstruosité' },
  { value: 'ooze', label: 'Vase' },
  { value: 'plant', label: 'Plante' },
  { value: 'undead', label: 'Mort-vivant' },
] as const;

export type CreatureType = typeof CREATURE_TYPES[number]['value'];

export function creatureTypeLabel(value: CreatureType): string {
  return CREATURE_TYPES.find(type => type.value === value)?.label ?? value;
}
