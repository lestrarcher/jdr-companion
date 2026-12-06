import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { SpellCastDialog } from './spell-cast-dialog';
import { installNativeDialogStub } from '../../../../../testing/native-dialog';
import type { PlayerSpell } from '@core/services/character-session-state-api.service';

installNativeDialogStub();
afterEach(() => TestBed.resetTestingModule());
describe('Catalogue-driven informational spell targets', () => {
  it('uses the existing picker with dynamic limits, self selection and no HP roll', () => {
    TestBed.configureTestingModule({providers: [provideHttpClient(), provideHttpClientTesting()]});
    const f = TestBed.createComponent(SpellCastDialog);
    const spell: PlayerSpell = {spellId: 7, key: 'feature:7', name: 'Bénédiction', level: 1, school: 'enchantment', source: 'Capacité', sourceType: 'feature',
      known: true, prepared: true, inSpellbook: false, castingAbility: 'wisdom', spellSaveDc: 13, spellAttackBonus: 5,
      temporaryEffect: {key: 'bless', targeting: {baseLevel: 1, maximumTargets: 3, additionalTargetsPerLevel: 1}},
      castingAvailability: {sourceKey: 'feature:7', policyId: null, status: 'available', reason: null,
        methods: [1,2,3].map(castingLevel => ({kind: 'standard-slot', castingLevel, poolSlug: `spell-slot-${castingLevel}`, cost: 1, status: 'available', reason: null}))}};
    f.componentRef.setInput('spell', spell); f.componentRef.setInput('sources', [spell]); f.componentRef.setInput('accessToken', 'hero'); f.detectChanges();
    const http = TestBed.inject(HttpTestingController);
    http.expectOne('/api/public/characters/hero/action-targets').flush({targets: [1,2,3,4,5].map(id => ({id, name: id === 1 ? 'Moi' : `Allié ${id}`}))}); f.detectChanges();
    const c = f.componentInstance;
    for (const [level, maximum] of [[1,3], [2,4], [3,5]]) {
      c.select(c.options().find(o => o.method.castingLevel === level)!.key); f.detectChanges();
      expect(c.maximumTargets()).toBe(maximum);
      const inputs = f.nativeElement.querySelectorAll('app-spell-target-picker input') as NodeListOf<HTMLInputElement>;
      for (let i = 0; i < maximum; i++) if (!inputs[i].checked) inputs[i].click();
      f.detectChanges(); expect(c.targetIds()).toHaveLength(maximum); expect(c.targetIds()).toContain(1);
      expect(c.canConfirm()).toBe(true);
    }
    c.select(c.options().find(o => o.method.castingLevel === 1)!.key); f.detectChanges();
    expect(c.canConfirm()).toBe(false); expect(f.nativeElement.textContent).toContain('au maximum 3 bénéficiaires');
    c.select(c.options().find(o => o.method.castingLevel === 3)!.key); f.detectChanges();
    const emit = vi.spyOn(c.confirmed, 'emit'); c.confirm();
    expect(emit).toHaveBeenCalledWith(expect.objectContaining({castingLevel: 3, targetCharacterIds: [1,2,3,4,5]}));
    expect(emit.mock.calls[0][0]).not.toHaveProperty('hitPointRoll');
    expect(f.nativeElement.querySelector('#spell-cast-hit-point-roll')).toBeNull();
    http.verify();
  });
});
