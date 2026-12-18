import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { afterEach, describe, expect, it } from 'vitest';
import { PlayerTurn } from './player-turn';
import { CharacterWeapons } from '../character-weapons/character-weapons';
import { installNativeDialogStub } from '../../../../../testing/native-dialog';

installNativeDialogStub();
afterEach(() => TestBed.resetTestingModule());
describe('Passive weapon damage presentation', () => {
  it.each([false, true])('shows the same additive damage and critical details in weapons and turn (turn: %s)', turn => {
    TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting()] });
    const f = turn ? TestBed.createComponent(PlayerTurn) : TestBed.createComponent(CharacterWeapons);
    f.componentRef.setInput('weapons', [{id:1,name:'Épée',equipped:true,attackBonus:7,
      damage:'1d8+3 tranchant + 1d8 radiant',complete:true,
      notes:['Châtiment divin amélioré : +1d8 radiant (critique : +2d8 radiant). Sans coût ; cumulable avec les autres dégâts.']}]);
    if (turn) {
      TestBed.inject(HttpTestingController).expectOne('/api/public/reference/common-action-icons').flush({items: []});
      f.componentRef.setInput('abilities', []);
      f.componentRef.setInput('movement', null);
    }
    f.detectChanges();
    if (turn) {
      const buttons = Array.from(f.nativeElement.querySelectorAll('.turn-card')) as HTMLButtonElement[];
      buttons.find(button => button.textContent?.trim() === 'Attaquer')!.click(); f.detectChanges();
    }
    expect(f.nativeElement.querySelector('tbody').textContent).toContain('1d8+3 tranchant + 1d8 radiant');
    f.nativeElement.querySelector('.details-toggle').click(); f.detectChanges();
    expect(f.nativeElement.textContent).toContain('critique : +2d8 radiant');
    TestBed.inject(HttpTestingController).verify();
  });
});
