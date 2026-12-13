import { DamageAffinities, DamageAffinity, isDamageType } from '../../../../shared/components/damage-affinities/damage-affinities';
import { buildStats } from './skill-bonus';
import { resolveRollModifiers } from './roll-modifiers';
import { NgTemplateOutlet } from '@angular/common';
import { RollIndicators } from './roll-indicators';
import { calculateInitiative } from './initiative';
import { Component, computed, input, signal } from '@angular/core';
import { CharacterAbilityScore, CharacterArmorClass, CharacterMovement, CharacterFeatSummary, CharacterFeatureSummary, CharacterTraining } from '@core/services/character-api.service';

type Ability = 'strength' | 'dexterity' | 'constitution' | 'intelligence' | 'wisdom' | 'charisma';
type Skill = { slug: string; name: string; ability: Ability };
type Stat = Skill & { bonus: number; proficient: boolean; expertise: boolean };
type Ordering = 'alphabetical' | 'ability';

const ABILITIES: Ability[] = ['strength', 'dexterity', 'constitution', 'intelligence', 'wisdom', 'charisma'];
const NAMES: Record<Ability, string> = {
  strength: 'Force', dexterity: 'Dextérité', constitution: 'Constitution',
  intelligence: 'Intelligence', wisdom: 'Sagesse', charisma: 'Charisme',
};
const SKILLS: Skill[] = [
  { slug: 'acrobatics', name: 'Acrobaties', ability: 'dexterity' },
  { slug: 'animal-handling', name: 'Dressage', ability: 'wisdom' },
  { slug: 'arcana', name: 'Arcanes', ability: 'intelligence' },
  { slug: 'athletics', name: 'Athlétisme', ability: 'strength' },
  { slug: 'deception', name: 'Tromperie', ability: 'charisma' },
  { slug: 'history', name: 'Histoire', ability: 'intelligence' },
  { slug: 'insight', name: 'Intuition', ability: 'wisdom' },
  { slug: 'intimidation', name: 'Intimidation', ability: 'charisma' },
  { slug: 'investigation', name: 'Investigation', ability: 'intelligence' },
  { slug: 'medicine', name: 'Médecine', ability: 'wisdom' },
  { slug: 'nature', name: 'Nature', ability: 'intelligence' },
  { slug: 'perception', name: 'Perception', ability: 'wisdom' },
  { slug: 'performance', name: 'Représentation', ability: 'charisma' },
  { slug: 'persuasion', name: 'Persuasion', ability: 'charisma' },
  { slug: 'religion', name: 'Religion', ability: 'intelligence' },
  { slug: 'sleight-of-hand', name: 'Escamotage', ability: 'dexterity' },
  { slug: 'stealth', name: 'Discrétion', ability: 'dexterity' },
  { slug: 'survival', name: 'Survie', ability: 'wisdom' },
];
const SAVES: Skill[] = ABILITIES.map(ability => ({
  slug: `saving-throw-${ability}`, name: NAMES[ability], ability,
}));
const compare = (a: Stat, b: Stat) => a.name.localeCompare(b.name, 'fr');
const STORAGE_KEY = 'jdr-companion-character-statistics-ordering';

function initialOrdering(): Ordering {
  try {
    if (typeof localStorage !== 'undefined') {
      return localStorage.getItem(STORAGE_KEY) === 'ability' ? 'ability' : 'alphabetical';
    }
  } catch { /* Storage may be disabled in private browsing. */ }
  return 'alphabetical';
}

@Component({
  selector: 'app-character-statistics',
  standalone: true,
  imports: [NgTemplateOutlet, RollIndicators, DamageAffinities],
  templateUrl: './character-statistics.html',
  styleUrl: './character-statistics.scss',
})
export class CharacterStatistics {
  readonly damageAffinities = input<NonNullable<import('@core/services/character-api.service').CharacterProfile['damageAffinities']>>([]);
  protected readonly affinityCards = computed(() => this.damageAffinities().flatMap((row): DamageAffinity[] =>
    isDamageType(row.damageType) ? [{type: row.damageType, kind: row.kind, source: row.source, condition: row.condition}] : []));
  readonly conditionalModifiers = input<import('@core/services/character-api.service').ConditionalModifier[]>([]);
  readonly constitutionSave = computed(() => this.saves().find(stat => stat.ability === 'constitution')!);
  readonly concentrationBonuses = computed(() => resolveRollModifiers(this.conditionalModifiers(), {category: 'saving-throw', scopes: ['constitution:concentration']}).bonuses);
  readonly concentrationBonus = computed(() => this.constitutionSave().bonus + this.concentrationBonuses().reduce((sum, m) => sum + (m.value ?? 0), 0));
  readonly concentrationSources = computed(() => ['JdS de Constitution : ' + this.format(this.constitutionSave().bonus),
    resolveRollModifiers(this.conditionalModifiers(), {category: 'saving-throw', scopes: ['constitution', 'constitution:concentration']}).details].filter(Boolean).join(' ; '));
  rollDetails(stat: Skill & {proficient?: boolean}) {
    return resolveRollModifiers(this.conditionalModifiers(), {category: stat.slug.startsWith('saving-throw-') ? 'saving-throw' : 'skill',
      proficiencyApplied: stat.proficient, scopes: [stat.slug.startsWith('saving-throw-') ? stat.ability : stat.slug], ability: stat.ability});
  }
  abilityCheck(ability: string) {
    const roll = resolveRollModifiers(this.conditionalModifiers(), {category: 'ability-check', scopes: [ability]});
    return {...roll, bonus: (this.abilities().find(a => a.ability === ability)?.modifier ?? 0) + roll.bonus};
  }
  armorContributionLabel(part: NonNullable<CharacterArmorClass['contributions']>[number]): string {
    if (part.kind === 'ability') return 'Bonus ' + part.label.replace(' retenue', '');
    if (part.kind === 'base' && part.source === 'Sans armure') return 'Base';
    return part.source || part.label;
  }

  readonly armorClass = input<CharacterArmorClass | null>(null);
  readonly movement = input<CharacterMovement | null>(null);
  readonly movementModes = computed(() => {
    const movement = this.movement();
    if (!movement) return [];
    const labels: Record<string, string> = { swim: 'Nage', fly: 'Vol', climb: 'Escalade', burrow: 'Fouissement' };
    return Object.entries(movement.movementSpeeds ?? {})
      .filter((entry): entry is [string, number] => typeof entry[1] === 'number' && entry[1] > 0)
      .map(([mode, speed]) => ({ mode, label: labels[mode] ?? mode, speed }));
  });
  readonly abilities = input.required<CharacterAbilityScore[]>();
  readonly training = input<CharacterTraining | null>(null);
  readonly beastProficiencies = input<unknown>(null);
  readonly feats = input<CharacterFeatSummary[]>([]);
  readonly features = input<CharacterFeatureSummary[]>([]);
  readonly proficiencyBonus = input(0);
  readonly mode = input<'summary' | 'detail'>('detail');
  readonly ordering = signal<Ordering>(initialOrdering());

  readonly initiativeDetails = computed(() => resolveRollModifiers(this.conditionalModifiers(), {category: 'ability-check', scopes: ['initiative']}).details);
  readonly initiative = computed(() => calculateInitiative(
    Object.fromEntries(this.abilities().map(ability => [ability.ability, ability.modifier])),
    this.proficiencyBonus(),
    this.feats().map(feat => feat.slug),
    this.features().map(feature => feature.slug),
    this.conditionalModifiers(),
  ));
  readonly basePassivePerception = computed(() => {
    if (!this.abilities().some(a => a.ability === 'wisdom')) return null;
    const perception = this.skills().find(skill => skill.slug === 'perception');
    return perception ? 10 + perception.bonus + (this.feats().some(feat => feat.slug === 'observant') ? 5 : 0) : null;
  });
  readonly orderedAbilities = computed(() => ABILITIES
    .map(key => this.abilities().find(score => score.ability === key))
    .filter((score): score is CharacterAbilityScore => !!score));
  readonly saves = computed(() => this.build(SAVES, 'SAVING_THROW'));
  readonly skills = computed(() => this.build(SKILLS, 'SKILL'));
  readonly trainedSaves = computed(() => this.saves().filter(stat => stat.proficient).sort(compare));
  readonly summarySaves = computed(() => this.saves().filter(stat => stat.proficient || stat.ability === 'constitution'
    || this.conditionalModifiers().some(m => m.type.startsWith('saving-throw-') && m.scope === stat.ability)).sort(compare));
  readonly summarySkills = computed(() => this.skills().filter(stat => stat.proficient
    || this.rollDetails(stat).contributions.length > 0).sort(compare));
  readonly trainedSkills = computed(() => this.skills().filter(stat => stat.proficient).sort(compare));
  readonly alphabeticalSaves = computed(() => [...this.saves()].sort(compare));
  readonly alphabeticalSkills = computed(() => [...this.skills()].sort(compare));
  readonly otherTraining = computed(() => {
    const proficiencies = this.training()?.proficiencies ?? [];
    const categories = [
      { type: 'WEAPON', title: 'Armes', icon: '⚔' },
      { type: 'ARMOR', title: 'Armures', icon: '⬡' },
      { type: 'TOOL', title: 'Outils', icon: '⚒' },
    ];
    return [
      {
        title: 'Armes', icon: '⚔',
        names: proficiencies.filter(p => p.type === 'WEAPON' || p.type === 'WEAPON_GROUP')
          .map(p => p.name).sort((a, b) => a.localeCompare(b, 'fr')),
      },
      ...categories.slice(1).map(category => ({
        title: category.title, icon: category.icon,
        names: proficiencies.filter(p => p.type === category.type)
          .map(p => p.name).sort((a, b) => a.localeCompare(b, 'fr')),
      })),
      {
        title: 'Langues', icon: '✦',
        names: (this.training()?.languages ?? []).map(l => l.name)
          .sort((a, b) => a.localeCompare(b, 'fr')),
      },
    ];
  });
  readonly groups = computed(() => ABILITIES.map(ability => ({
    ability,
    score: this.abilities().find(item => item.ability === ability),
    name: NAMES[ability],
    save: this.saves().find(item => item.ability === ability)!,
    skills: this.skills().filter(item => item.ability === ability).sort(compare),
  })));

  format(value: number): string { return value >= 0 ? `+${value}` : String(value); }

  setOrdering(ordering: Ordering): void {
    this.ordering.set(ordering);
    try {
      if (typeof localStorage !== 'undefined') localStorage.setItem(STORAGE_KEY, ordering);
    } catch { /* Browsers may deny persistent storage. */ }
  }

  private build(definitions: Skill[], type: 'SKILL' | 'SAVING_THROW'): Stat[] {
    return buildStats(definitions, type, this.abilities(), this.training(), this.proficiencyBonus(), this.beastProficiencies(), this.conditionalModifiers());
  }
}
