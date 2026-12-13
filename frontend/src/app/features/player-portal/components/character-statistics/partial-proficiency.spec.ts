import { describe, expect, it } from 'vitest';
import type { CharacterAbilityScore, CharacterTraining, ConditionalModifier } from '@core/services/character-api.service';
import { buildStats } from './skill-bonus';
import { resolveRollModifiers } from './roll-modifiers';
import { calculateInitiative } from './initiative';
import { TestBed } from '@angular/core/testing';
import { CharacterStatistics } from './character-statistics';

const partial = (value: number, scope = 'dexterity', source = 'Touche-à-tout'): ConditionalModifier => ({
  key: 'partial-proficiency', type: 'ability-check-bonus', scope, source, value, proficiencyContribution: true,
});

describe('partial proficiency', () => {
  const abilities = [{ability: 'dexterity', modifier: 3}] as CharacterAbilityScore[];
  const skill = {slug: 'stealth', name: 'Discrétion', ability: 'dexterity' as const};
  it('adds the bonus without granting proficiency and updates when training changes', () => {
    const training = {proficiencies: [{id: 1, type: 'SKILL', slug: 'stealth'}], expertises: []} as unknown as CharacterTraining;
    const calculate = (t: CharacterTraining | null) => buildStats([skill], 'SKILL', abilities, t, 4, null, [partial(2)])[0];
    expect(calculate(null)).toMatchObject({bonus: 5, proficient: false, expertise: false});
    expect(calculate(training)).toMatchObject({bonus: 7, proficient: true, expertise: false});
    training.expertises = [{proficiencyId: 1}] as CharacterTraining['expertises'];
    expect(calculate(training)).toMatchObject({bonus: 11, proficient: true, expertise: true});
    expect(calculate(null).bonus).toBe(5);
  });
  it('keeps beast proficiency and saving throws unchanged', () => {
    expect(buildStats([skill], 'SKILL', abilities, null, 4, {stealth: 6}, [partial(2)])[0].bonus).toBe(6);
    expect(buildStats([{...skill, slug: 'saving-throw-dexterity'}], 'SAVING_THROW', abilities, null, 4, null, [partial(2)])[0].bonus).toBe(3);
  });
  it('adds to ability checks, names the source and never stacks proficiency sources', () => {
    const target = {category: 'ability-check' as const, scopes: ['dexterity']};
    expect(resolveRollModifiers([partial(2)], target).details).toContain('Touche-à-tout : +2');
    expect(resolveRollModifiers([partial(1), partial(2, 'dexterity', 'Autre source')], target).bonus).toBe(2);
    expect(resolveRollModifiers([partial(2)], {...target, proficiencyApplied: true}).bonus).toBe(0);
  });
  it('does not add partial proficiency to an initiative already using proficiency', () => {
    expect(calculateInitiative({dexterity: 3}, 4, [], [], [partial(2, 'initiative')], true)).toBe(3);
    expect(calculateInitiative({dexterity: 3}, 4, [], [], [partial(2, 'initiative'), partial(4, 'initiative', 'Maîtrise')])).toBe(7);
  });
  it('refreshes displayed checks, initiative and source details with the profile', () => {
    const fixture = TestBed.createComponent(CharacterStatistics);
    fixture.componentRef.setInput('abilities', abilities);
    fixture.componentRef.setInput('mode', 'summary');
    fixture.detectChanges();
    expect(fixture.componentInstance.initiative()).toBe(3);
    for (const bonus of [1, 2, 3]) {
      fixture.componentRef.setInput('conditionalModifiers', [partial(bonus), partial(bonus, 'initiative')]);
      fixture.detectChanges();
      expect(fixture.componentInstance.initiative()).toBe(3 + bonus);
      expect(fixture.componentInstance.abilityCheck('dexterity').bonus).toBe(3 + bonus);
      expect(fixture.nativeElement.textContent).toContain(`Tests +${3 + bonus}`);
      expect(fixture.nativeElement.querySelector('.statistics-derived-card[title]').title).toContain(`Touche-à-tout : +${bonus}`);
    }
    fixture.componentRef.setInput('conditionalModifiers', []);
    fixture.detectChanges();
    expect(fixture.componentInstance.initiative()).toBe(3);
    fixture.destroy();
  });
});
