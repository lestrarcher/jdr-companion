import { describe, expect, it } from 'vitest';
import { TestBed } from '@angular/core/testing';
import type { ConditionalModifier } from '@core/services/character-api.service';
import { resolveRollModifiers } from './roll-modifiers';
import { CharacterStatistics } from './character-statistics';

const modifier = (type: ConditionalModifier['type'], scope: string, value?: number, source = 'Source'): ConditionalModifier => ({key: `${type}-${scope}`, type, scope, source, ...(value === undefined ? {} : {value})});

describe('Source-independent roll modifiers', () => {
  it('cancels armor disadvantage against permanent Stealth advantage and preserves both sources', () => {
    const permanent = {...modifier('skill-advantage', 'stealth', undefined, 'Pas léger'), identity:'feature:7'};
    const armor = {...modifier('skill-disadvantage', 'stealth', undefined, 'Cotte de mailles'), identity:'equipment:12'};
    const target = {category:'skill' as const, scopes:['stealth'], ability:'dexterity'};
    const equipped = resolveRollModifiers([permanent, armor], target);
    expect(equipped.state).toBe('cancelled');
    expect(equipped.indicatorLabel).toContain('Pas léger');
    expect(equipped.indicatorLabel).toContain('Cotte de mailles');
    expect(resolveRollModifiers([armor], target).state).toBe('disadvantage');
    expect(resolveRollModifiers([permanent], target).state).toBe('advantage');
  });
  it('resolves Intuition advantage, Discrétion disadvantage and fixed skill bonuses', () => {
    const modifiers = [modifier('skill-advantage', 'insight'), modifier('skill-disadvantage', 'stealth'), modifier('skill-bonus', 'insight', 3)];
    expect(resolveRollModifiers(modifiers, {category: 'skill', scopes: ['insight'], ability: 'wisdom'})).toMatchObject({state: 'advantage', bonus: 3});
    expect(resolveRollModifiers(modifiers, {category: 'skill', scopes: ['stealth'], ability: 'dexterity'})).toMatchObject({state: 'disadvantage', bonus: 0});
    expect(resolveRollModifiers(modifiers, {category: 'saving-throw', scopes: ['wisdom']})).toMatchObject({state: 'normal', bonus: 0});
  });
  it('inherits Strength checks in Athletics but never in saves', () => {
    const modifiers = [modifier('ability-check-advantage', 'strength'), modifier('ability-check-bonus', 'strength', 2)];
    for (const target of [{category: 'ability-check' as const, scopes: ['strength']}, {category: 'skill' as const, scopes: ['athletics'], ability: 'strength'}]) {
      expect(resolveRollModifiers(modifiers, target)).toMatchObject({state: 'advantage', bonus: 2});
    }
    expect(resolveRollModifiers(modifiers, {category: 'saving-throw', scopes: ['strength']})).toMatchObject({state: 'normal', bonus: 0});
  });
  it('cancels any number of advantages against one disadvantage and retains every source', () => {
    const modifiers = [modifier('saving-throw-advantage', 'constitution', undefined, 'A'), modifier('saving-throw-advantage', 'constitution', undefined, 'B'), modifier('saving-throw-disadvantage', 'constitution:concentration', undefined, 'C')];
    expect(resolveRollModifiers(modifiers, {category: 'saving-throw', scopes: ['constitution']})).toMatchObject({state: 'advantage', bonus: 0});
    const concentration = resolveRollModifiers(modifiers, {category: 'saving-throw', scopes: ['constitution', 'constitution:concentration']});
    expect(concentration.state).toBe('cancelled'); expect(concentration.indicatorLabel).toContain('A, B'); expect(concentration.indicatorLabel).toContain('C');
    expect(resolveRollModifiers([modifier('saving-throw-disadvantage', 'wisdom'), modifier('saving-throw-disadvantage', 'wisdom', undefined, 'B')], {category: 'saving-throw', scopes: ['wisdom']}).state).toBe('disadvantage');
  });
  it('counts shared contributions once and keeps independent sources additive', () => {
    const a = {...modifier('saving-throw-bonus', 'constitution', 2), identity: 'temporary:one'};
    const b = {...a, identity: 'feature:two'};
    const specific = modifier('saving-throw-bonus', 'constitution:concentration', 4);
    expect(resolveRollModifiers([a, {...a}, b, specific], {category: 'saving-throw', scopes: ['constitution', 'constitution:concentration', 'constitution']}).bonus).toBe(8);
  });
  it('applies protection to all six saves and concentration only once, then removes the bonus', () => {
    const fixture = TestBed.createComponent(CharacterStatistics);
    const abilities = ['strength','dexterity','constitution','intelligence','wisdom','charisma'].map(ability => ({ability, modifier:2, effectiveValue:14}));
    fixture.componentRef.setInput('abilities', abilities);
    const cape = abilities.map(a => ({...modifier('saving-throw-bonus', a.ability, 1, 'Cape de protection'), identity:'item:42'}));
    fixture.componentRef.setInput('conditionalModifiers', cape);
    fixture.detectChanges();
    expect(fixture.componentInstance.saves().map(s => s.bonus)).toEqual([3,3,3,3,3,3]);
    expect(fixture.componentInstance.concentrationBonus()).toBe(3);
    expect(fixture.componentInstance.concentrationSources()).toContain('Cape de protection : +1');
    fixture.componentRef.setInput('conditionalModifiers', []);
    fixture.detectChanges();
    expect(fixture.componentInstance.saves().map(s => s.bonus)).toEqual([2,2,2,2,2,2]);
    expect(fixture.componentInstance.concentrationBonus()).toBe(2);
    fixture.destroy(); TestBed.resetTestingModule(); localStorage.clear();
  });
  it.each(['alphabetical', 'ability'] as const)('updates effective totals and sources in %s mode without changing scores', ordering => {
    const f = TestBed.createComponent(CharacterStatistics);
    const abilities = [{ability: 'constitution', modifier: 2, effectiveValue: 14}, {ability: 'strength', modifier: 1, effectiveValue: 12}, {ability: 'wisdom', modifier: 0, effectiveValue: 10}];
    f.componentRef.setInput('abilities', abilities);
    const general = {...modifier('saving-throw-bonus', 'constitution', 2, 'General'), identity: 'test:general'};
    f.componentRef.setInput('conditionalModifiers', [general, general,
      modifier('saving-throw-bonus', 'constitution:concentration', 4, 'Focus'),
      modifier('skill-bonus', 'insight', 3, 'Intuition'), modifier('ability-check-bonus', 'strength', 2, 'Force'),
      modifier('ability-check-advantage', 'strength'), modifier('skill-disadvantage', 'athletics', undefined, 'Fatigue')]);
    f.componentInstance.setOrdering(ordering); f.detectChanges();
    expect(f.componentInstance.constitutionSave().bonus).toBe(4);
    expect(f.componentInstance.concentrationBonus()).toBe(8);
    expect(f.componentInstance.concentrationSources()).toContain('General : +2');
    expect(f.componentInstance.skills().find(s => s.slug === 'insight')?.bonus).toBe(3);
    expect(f.componentInstance.skills().find(s => s.slug === 'athletics')?.bonus).toBe(3);
    expect(f.componentInstance.saves().find(s => s.ability === 'strength')?.bonus).toBe(1);
    expect(f.nativeElement.querySelector('.ability-check').textContent).toContain('Tests +3');
    expect(f.nativeElement.querySelector('.cancelled').title).toContain('Fatigue');
    expect(abilities[1].effectiveValue).toBe(12);
    f.componentRef.setInput('conditionalModifiers', []); f.detectChanges();
    expect(f.componentInstance.constitutionSave().bonus).toBe(2); expect(f.componentInstance.concentrationBonus()).toBe(2);
    expect(f.nativeElement.querySelector('.ability-check')).toBeNull();
    f.destroy(); TestBed.resetTestingModule(); localStorage.clear();
  });
});
