import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { provideRouter } from '@angular/router';
import { afterEach, describe, expect, it } from 'vitest';
import { CharacterSpells } from './character-spells';

describe('MJ spell directory shared detail', () => {
  afterEach(() => TestBed.inject(HttpTestingController).verify());
  it('retains the directory cards, origin and full detail without requests on consultation', () => {
    TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting(), provideRouter([])] });
    const f = TestBed.createComponent(CharacterSpells);
    f.componentRef.setInput('character', { id: 42, totalLevel: 2, resources: [] });
    f.componentRef.setInput('campaignId', 1); f.detectChanges();
    const http = TestBed.inject(HttpTestingController);
    http.expectOne('/api/characters/42/spell-acquisitions').flush({ policies: [] });
    http.expectOne('/api/characters/42/feature-spells/ability-choices').flush({ choices: [] });
    http.expectOne('/api/characters/42/feature-spells').flush({ known: [
      { grantId: 1, spellId: 10, spellName: 'Brume', featureName: 'Capacité' },
    ], pending: [] });
    http.expectOne(r => r.url.endsWith('/batch-details')).flush({ spells: { 10: {
      id: 10, name: 'Brume', level: 1, school: 'conjuration', description: 'Description complète.', higherLevels: 'Aux niveaux supérieurs.',
      castingTime: '1 action', range: '18 mètres', duration: '1 minute', ritual: true, concentration: true, verbal: true,
    } } }); f.detectChanges();
    const card = f.nativeElement.querySelector('.spell-card') as HTMLElement;
    expect(card.textContent).toContain('Invocation'); expect(card.textContent).toContain('Capacité');
    card.click(); f.detectChanges();
    const detail = f.nativeElement.querySelector('#spell-detail').textContent;
    for (const text of ['Brume', 'Capacité', 'Description complète.', 'Aux niveaux supérieurs.', '18 mètres', '1 action', 'Rituel', 'Concentration']) expect(detail).toContain(text);
    http.expectNone(() => true);
  });
});
