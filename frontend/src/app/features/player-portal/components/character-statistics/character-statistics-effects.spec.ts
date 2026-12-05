import { TestBed } from '@angular/core/testing';
import { afterEach, describe, expect, it } from 'vitest';
import { CharacterStatistics } from './character-statistics';

afterEach(() => { TestBed.resetTestingModule(); localStorage.clear(); });
describe('Temporary effects on statistic rows', () => {
  it.each(['alphabetical', 'ability'] as const)('places check indicators next to the ability name in %s mode', ordering => {
    const f = TestBed.createComponent(CharacterStatistics);
    f.componentRef.setInput('abilities', [{ability: 'strength', modifier: 3, effectiveValue: 16}]);
    f.componentInstance.setOrdering(ordering);
    const advantage = {key: 'checks', type: 'ability-check-advantage', scope: 'strength', source: 'Rage'};
    f.componentRef.setInput('conditionalModifiers', [advantage]); f.detectChanges();
    const label = () => [...f.nativeElement.querySelectorAll(ordering === 'ability' ? 'h3' : '.statistics-ability > span')]
      .find((el: HTMLElement) => el.textContent?.includes('Force')) as HTMLElement;
    expect(label().querySelector('[title="Avantage : Rage"]')).not.toBeNull();
    expect(f.nativeElement.querySelector('.ability-check')).toBeNull();
    f.componentRef.setInput('conditionalModifiers', [advantage,
      {key: 'curse', type: 'ability-check-disadvantage', scope: 'strength', source: 'Entrave'},
    ]); f.detectChanges();
    expect(label().querySelector('.cancelled')?.getAttribute('title')).toContain('Entrave');
    expect(f.nativeElement.querySelector('.ability-check')).toBeNull();
    f.componentRef.setInput('conditionalModifiers', [advantage,
      {key: 'bonus', type: 'ability-check-bonus', scope: 'strength', value: 2, source: 'Bénédiction'},
    ]); f.detectChanges();
    expect(f.nativeElement.querySelector('.ability-check').textContent).toContain('Tests +5');
    expect(f.nativeElement.querySelector('.ability-check').title).toContain('Bénédiction');
    expect(f.nativeElement.querySelector('.ability-check app-roll-indicators')).toBeNull();
    expect(f.componentInstance.saves().find(s => s.ability === 'strength')?.bonus).toBe(3);
  });
  it.each(['alphabetical', 'ability'] as const)('shows concentration for everyone and updates rows in %s mode', ordering => {
    const f = TestBed.createComponent(CharacterStatistics);
    f.componentRef.setInput('abilities', [{ability: 'constitution', modifier: 2}, {ability: 'dexterity', modifier: 2}]);
    f.componentInstance.setOrdering(ordering); f.detectChanges();
    const concentration = () => f.nativeElement.querySelector('.concentration-save') as HTMLElement;
    expect(concentration().textContent).toContain('JdS de concentration');
    expect(concentration().querySelector('strong')?.textContent).toBe('+2');
    expect(concentration().previousElementSibling?.querySelector('strong')?.textContent).toBe('+2');
    f.componentRef.setInput('conditionalModifiers', [
      {key: 'skill', type: 'skill-advantage', scope: 'acrobatics', source: 'Chant de lame'},
      {key: 'concentration', type: 'saving-throw-bonus', scope: 'constitution:concentration', value: 4, source: 'Chant de lame'},
    ]); f.detectChanges();
    expect(concentration().querySelector('strong')?.textContent).toBe('+6');
    expect(concentration().previousElementSibling?.querySelector('strong')?.textContent).toBe('+2');
    const advantage = f.nativeElement.querySelector('[title="Avantage : Chant de lame"]') as HTMLElement;
    const row = advantage.closest('.statistics-entry')!;
    expect(row.textContent).toContain('Acrobaties'); expect(row.querySelector('strong')?.textContent).toBe('+2');
    expect(f.nativeElement.querySelectorAll('.roll-indicator')).toHaveLength(1);
    expect(f.nativeElement.querySelector('.conditional-modifier')).toBeNull();
    f.componentRef.setInput('conditionalModifiers', []); f.detectChanges();
    expect(concentration().querySelector('strong')?.textContent).toBe('+2');
    expect(f.nativeElement.querySelector('.roll-indicator')).toBeNull();
  });

  it('uses the effective Constitution save including proficiency and scopes save indicators', () => {
    const f = TestBed.createComponent(CharacterStatistics);
    f.componentRef.setInput('abilities', [{ability: 'constitution', modifier: 2}]);
    f.componentRef.setInput('proficiencyBonus', 3);
    f.componentRef.setInput('training', {proficiencies: [{id: 1, slug: 'saving-throw-constitution', type: 'SAVING_THROW'}], expertises: [], languages: []});
    f.componentRef.setInput('conditionalModifiers', [
      {key: 'focus', type: 'saving-throw-bonus', scope: 'constitution:concentration', value: 4, source: 'Chant de lame'},
      {key: 'hindrance', type: 'saving-throw-disadvantage', scope: 'constitution', source: 'Malédiction'},
      {key: 'focus-advantage', type: 'saving-throw-advantage', scope: 'constitution:concentration', source: 'Protection'},
      {key: 'skill-hindrance', type: 'skill-disadvantage', scope: 'athletics', source: 'Entrave'},
    ]); f.componentInstance.setOrdering('ability'); f.detectChanges();
    expect(f.componentInstance.constitutionSave().bonus).toBe(5);
    expect(f.componentInstance.concentrationBonus()).toBe(9);
    const concentration = f.nativeElement.querySelector('.concentration-save');
    expect(concentration.querySelectorAll('.roll-indicator')).toHaveLength(1);
    expect(concentration.querySelector('.cancelled').title).toContain('Avantage : Protection ; Désavantage : Malédiction');
    expect(concentration.previousElementSibling.querySelector('[title="Avantage : Protection"]')).toBeNull();
    expect(f.nativeElement.querySelector('[title="Désavantage : Entrave"]').closest('.statistics-entry').textContent).toContain('Athlétisme');
  });

  it('removes recap text in the dashboard and retains concentration without an effect', () => {
    const f = TestBed.createComponent(CharacterStatistics);
    f.componentRef.setInput('abilities', [{ability: 'constitution', modifier: 2}]);
    f.componentRef.setInput('mode', 'summary'); f.detectChanges();
    expect(f.nativeElement.querySelector('.conditional-modifier')).toBeNull();
    expect(f.nativeElement.querySelector('.statistics-summary-saves').textContent).toContain('Concentration +2');
    expect(f.nativeElement.querySelector('.statistics-summary-saves .statistics-entry')).toBeNull();
    f.componentRef.setInput('conditionalModifiers', [
      {key: 'rage', type: 'saving-throw-advantage', scope: 'constitution', source: 'Protection'},
      {key: 'curse', type: 'saving-throw-disadvantage', scope: 'constitution', source: 'Entrave'},
    ]); f.detectChanges();
    expect(f.nativeElement.querySelectorAll('.statistics-summary-saves .cancelled')).toHaveLength(2);
    expect(f.nativeElement.querySelector('.statistics-summary-saves .cancelled').title).toContain('Protection');
    expect(f.nativeElement.querySelector('.statistics-summary-saves .cancelled').title).toContain('Entrave');
  });
});
