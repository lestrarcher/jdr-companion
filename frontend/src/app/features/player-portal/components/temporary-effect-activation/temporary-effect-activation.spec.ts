import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { TemporaryEffectActivation } from './temporary-effect-activation';
import { PlayerTurn } from '../player-turn/player-turn';
import { CharacterStatistics } from '../character-statistics/character-statistics';
import { CharacterActiveEffects } from '../character-active-effects/character-active-effects';
import { ResourceCounterDialog } from '../resource-counter-dialog/resource-counter-dialog';
import { installNativeDialogStub } from '../../../../../testing/native-dialog';

installNativeDialogStub();
const action = {key: 'bladesong', version: 1, resourceSlug: 'bladesong', current: 2, maximum: 2, unavailableReason: null};
const feature = {id: 1, slug: 'bladesinging-bladesong', name: 'Chant de lame', description: 'Une minute.', activationType: 'bonus_action', visible: true, custom: false, sourceType: 'subclass', sourceId: 1, sourceName: 'Chantelames', unlockLevel: 2, displayOrder: 0, resource: {id: 1, slug: 'bladesong', name: 'Chant de lame'}, temporaryEffect: action};
afterEach(() => TestBed.resetTestingModule());

describe('Generic temporary effect activation', () => {
  it('activates unlimited Rage from an empty resource without decrement controls', () => {
    const f = TestBed.createComponent(ResourceCounterDialog);
    f.componentRef.setInput('resource', {id: 'rage', name: 'Rage', currentValue: 0, maximumValue: 6, resetPeriod: 'long-rest'});
    f.componentRef.setInput('activation', {...action, key: 'rage', resourceSlug: 'rage', current: 0, maximum: 6, unlimited: true});
    f.detectChanges();
    expect(f.nativeElement.textContent).toContain('∞');
    expect(f.nativeElement.textContent).toContain('Utilisations illimitées');
    expect(f.nativeElement.querySelector('[aria-label="Utiliser une charge"]')).toBeNull();
    const emit = vi.spyOn(f.componentInstance.effectActivated, 'emit');
    f.nativeElement.querySelector('app-temporary-effect-activation button').click();
    expect(emit).toHaveBeenCalledExactlyOnceWith('rage');
  });

  it('propagates Rage to Strength saves and Athletics and removes both indicators', () => {
    const f = TestBed.createComponent(CharacterStatistics);
    f.componentRef.setInput('abilities', [{ability: 'strength', modifier: 3}]);
    f.componentRef.setInput('conditionalModifiers', [
      {key: 'checks', type: 'ability-check-advantage', scope: 'strength', source: 'Rage'},
      {key: 'saves', type: 'saving-throw-advantage', scope: 'strength', source: 'Rage'},
    ]); f.detectChanges();
    const rows = Array.from(f.nativeElement.querySelectorAll('.statistics-entry') as NodeListOf<HTMLElement>);
    expect(rows.find(r => r.textContent?.includes('Athlétisme'))?.querySelector('[title="Avantage : Rage"]')).not.toBeNull();
    expect(rows.find(r => r.textContent?.includes('Force'))?.querySelector('[title="Avantage : Rage"]')).not.toBeNull();
    f.componentRef.setInput('conditionalModifiers', []); f.detectChanges();
    expect(f.nativeElement.querySelector('[title="Avantage : Rage"]')).toBeNull();
  });

  it.each(['Utilisations épuisées.', 'Équipement incompatible.', 'Effet déjà actif.'])('shows and enforces %s', reason => {
    const f = TestBed.createComponent(TemporaryEffectActivation);
    f.componentRef.setInput('activation', {...action, unavailableReason: reason}); f.detectChanges();
    const emit = vi.spyOn(f.componentInstance.activated, 'emit');
    expect(f.nativeElement.textContent).toContain(reason);
    expect(f.nativeElement.querySelector('button').disabled).toBe(true);
    f.componentInstance.activate(); expect(emit).not.toHaveBeenCalled();
    f.componentRef.setInput('activation', action); f.componentRef.setInput('readonly', true);
    f.componentInstance.activate(); expect(emit).not.toHaveBeenCalled();
    f.componentRef.setInput('readonly', false); f.componentInstance.activate();
    expect(emit).toHaveBeenCalledExactlyOnceWith('bladesong');
  });

  it('activates from the bonus action detail instead of adjusting a counter', () => {
    TestBed.configureTestingModule({providers: [provideHttpClient(), provideHttpClientTesting()]});
    const f = TestBed.createComponent(PlayerTurn);
    TestBed.inject(HttpTestingController).expectOne('/api/public/reference/common-action-icons').flush({items: []});
    f.componentRef.setInput('abilities', []); f.componentRef.setInput('movement', null);
    f.componentRef.setInput('features', [feature]); f.componentRef.setInput('readonly', false); f.componentRef.setInput('castingDisabled', false);
    f.detectChanges();
    const emit = vi.spyOn(f.componentInstance.effectActivated, 'emit');
    const button = Array.from(f.nativeElement.querySelectorAll('[data-kind="bonus"] .turn-card') as NodeListOf<HTMLButtonElement>).find(b => b.textContent?.includes('Chant de lame'))!;
    button.click(); f.detectChanges();
    expect(f.nativeElement.querySelector('app-resource-counter-dialog')).toBeNull();
    f.nativeElement.querySelector('app-temporary-effect-activation button').click();
    expect(emit).toHaveBeenCalledExactlyOnceWith('bladesong');
  });

  it('uses the same activation in a resource card without a bare charge decrement', () => {
    const f = TestBed.createComponent(ResourceCounterDialog);
    f.componentRef.setInput('resource', {id: 'bladesong', name: 'Chant de lame', currentValue: 2, maximumValue: 2, resetPeriod: 'long-rest'});
    f.componentRef.setInput('activation', action); f.detectChanges();
    const charge = vi.spyOn(f.componentInstance.changed, 'emit');
    const activate = vi.spyOn(f.componentInstance.effectActivated, 'emit');
    f.componentInstance.adjust(-1); expect(charge).not.toHaveBeenCalled();
    expect(f.nativeElement.querySelector('[aria-label="Utiliser une charge"]')).toBeNull();
    f.nativeElement.querySelector('app-temporary-effect-activation button').click();
    expect(activate).toHaveBeenCalledWith('bladesong');
  });

  it('keeps conditional bonuses out of general CON saves and skill totals', () => {
    const f = TestBed.createComponent(CharacterStatistics);
    f.componentRef.setInput('abilities', [{ability: 'constitution', modifier: 2}, {ability: 'dexterity', modifier: 3}]);
    f.componentRef.setInput('conditionalModifiers', [
      {key: 'acrobatics', type: 'skill-advantage', scope: 'acrobatics', source: 'Chant de lame'},
      {key: 'concentration', type: 'saving-throw-bonus', scope: 'constitution:concentration', value: 4, source: 'Chant de lame'},
    ]); f.detectChanges();
    expect(f.componentInstance.saves().find(s => s.ability === 'constitution')?.bonus).toBe(2);
    expect(f.componentInstance.skills().find(s => s.slug === 'acrobatics')?.bonus).toBe(3);
    expect(f.componentInstance.concentrationBonus()).toBe(6);
    expect(f.nativeElement.querySelector('[title="Avantage : Chant de lame"]')).not.toBeNull();
    f.componentRef.setInput('conditionalModifiers', []); f.detectChanges();
    expect(f.nativeElement.querySelector('.conditional-modifier')).toBeNull();
    expect(f.componentInstance.concentrationBonus()).toBe(2);
  });

  it('uses the shared effect detail and confirmation for player and GM', () => {
    const f = TestBed.createComponent(CharacterActiveEffects);
    f.componentRef.setInput('effects', [{id: 42, type: 'bladesong', amount: 0, name: 'Chant de lame', definitionVersion: 1,
      durationLabel: '1 minute', manualEndConditions: ['Terminer si neutralisé.'], benefits: ['CA : +4'], endOnShortRest: true}]);
    f.detectChanges(); const emit = vi.spyOn(f.componentInstance.removed, 'emit');
    f.nativeElement.querySelector('.effect-card').click(); f.detectChanges();
    expect(f.nativeElement.querySelector('dialog').textContent).toContain('Terminer si neutralisé.');
    f.nativeElement.querySelector('.actions button').click(); f.detectChanges();
    expect(emit).not.toHaveBeenCalled();
    const confirm = Array.from(f.nativeElement.querySelectorAll('.actions button') as NodeListOf<HTMLButtonElement>).find(b => b.textContent === 'Confirmer')!;
    confirm.click(); expect(emit).toHaveBeenCalledExactlyOnceWith(42);
    f.componentRef.setInput('effects', []); f.detectChanges();
    expect(f.nativeElement.querySelector('section.effects')).toBeNull();
  });
});
