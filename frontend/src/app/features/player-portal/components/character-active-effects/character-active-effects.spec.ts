import { TestBed } from '@angular/core/testing';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { CharacterActiveEffects } from './character-active-effects';
import { DAMAGE_TYPES } from '../../../../shared/components/damage-affinities/damage-affinities';
import { installNativeDialogStub } from '../../../../../testing/native-dialog';

installNativeDialogStub();
afterEach(() => TestBed.resetTestingModule());
describe('Shared effect details', () => {
  it('shows informational benefits and concentration without numeric contributions in player and GM modes', () => {
    const f = TestBed.createComponent(CharacterActiveEffects);
    f.componentRef.setInput('effects', [{id: 8, type: 'bless', name: 'Bénédiction', definitionVersion: 1, amount: 0,
      durationLabel: 'Jusqu’à 1 minute', concentration: true, sourceCharacter: {id: 2, name: 'Prêtre'},
      contributions: [], informationalBenefits: ['1d4 aux jets d’attaque et de sauvegarde.'], endOnShortRest: true}]);
    for (const compact of [false, true]) {
      f.componentRef.setInput('compact', compact); f.detectChanges();
      f.nativeElement.querySelector('.effect-card').click(); f.detectChanges();
      const dialog = f.nativeElement.querySelector('dialog');
      expect(dialog.textContent).toContain('1d4'); expect(dialog.textContent).toContain('Concentration du lanceur');
      expect(dialog.textContent).toContain('Prêtre'); expect(dialog.textContent).toContain('Jusqu’à 1 minute');
      expect(dialog.textContent).not.toContain('Maximum de PV');
      expect(dialog.querySelector('app-damage-affinities')).toBeNull();
      dialog.querySelector('[aria-label="Fermer"]').click();
    }
  });
  it.each([false, true])('groups actual Rage benefits and resistances (bear: %s)', bear => {
    const types = bear ? Object.keys(DAMAGE_TYPES).filter(t => t !== 'psychic') : ['bludgeoning', 'piercing', 'slashing'];
    const f = TestBed.createComponent(CharacterActiveEffects);
    f.componentRef.setInput('effects', [{id: 1, type: 'rage', name: 'Rage', definitionVersion: 1, durationLabel: '1 minute', amount: 0,
      sourceCharacter: {id: 2, name: 'Barbare'}, endOnShortRest: true, manualEndConditions: ['Perte de connaissance'],
      benefits: ['Must not duplicate structured labels'], contributions: [
        {key: 'checks', type: 'ability-check-advantage', scope: 'strength', label: 'Avantage aux tests de Force'},
        {key: 'spells', type: 'restriction', scope: 'spellcasting', label: 'Impossible de lancer des sorts.'},
        ...types.map(scope => ({key: scope, type: 'damage-resistance', scope, label: 'Opaque label'})),
      ]}]); f.detectChanges();
    f.nativeElement.querySelector('.effect-card').click(); f.detectChanges();
    const dialog = f.nativeElement.querySelector('dialog');
    expect(dialog.querySelectorAll('.detail-section')).toHaveLength(4);
    expect(dialog.querySelectorAll('app-damage-affinities li')).toHaveLength(bear ? 12 : 3);
    expect(dialog.textContent).not.toContain('Opaque label');
    expect(dialog.textContent).not.toContain('Must not duplicate');
    expect(dialog.textContent).toContain('Barbare'); expect(dialog.textContent).toContain('1 minute');
    expect(dialog.textContent).toContain('Fin au repos court ou long');
  });
  it.each(['aid', 'heroes-feast'])('keeps legacy %s compact and opens the common details', type => {
    const f = TestBed.createComponent(CharacterActiveEffects);
    f.componentRef.setInput('compact', true);
    f.componentRef.setInput('effects', [{id: 3, type, name: type === 'aid' ? 'Aide' : 'Festin des héros', amount: 7,
      durationLabel: 'Durée informative', sourceCharacter: {id: 1, name: 'Prêtre'}}]); f.detectChanges();
    const card = f.nativeElement.querySelector('.effects');
    expect(card.textContent).not.toContain('PV'); expect(card.textContent).toContain('Prêtre');
    const removed = vi.spyOn(f.componentInstance.removed, 'emit');
    card.querySelector('.effect-end').click(); expect(removed).toHaveBeenCalledExactlyOnceWith(3);
    card.querySelector('.effect-card').click(); f.detectChanges();
    const dialog = f.nativeElement.querySelector('dialog');
    expect(dialog.textContent).toContain('Maximum de PV : +7');
    expect(dialog.querySelectorAll('.detail-section')).toHaveLength(1);
    expect(dialog.querySelector('app-damage-affinities')).toBeNull();
    f.componentRef.setInput('readonly', true); f.detectChanges();
    expect(card.querySelector('.effect-end').disabled).toBe(true);
  });
});
