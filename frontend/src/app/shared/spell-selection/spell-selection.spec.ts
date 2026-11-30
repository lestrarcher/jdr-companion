import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { SpellSelection } from './spell-selection';

@Component({ imports: [SpellSelection], template: `
  <ng-template #actions let-spell><button class="choose" (click)="toggle(spell.id)">Choisir {{ spell.name }}</button></ng-template>
  <app-spell-selection [spells]="spells" [selectedIds]="selected()" [actions]="actions" />
` })
class Host {
  readonly selected = signal<number[]>([]);
  readonly spells = [
    { id: 1, name: 'Brume', level: 1, school: 'conjuration', description: 'Première ligne.\nDeuxième ligne.', higherLevels: 'Un dé supplémentaire.',
      castingTime: '1 action', range: '18 mètres', duration: '1 minute', verbal: true, somatic: true, material: true,
      materialDescription: 'Une goutte.', ritual: true, concentration: true },
    { id: 2, name: 'Vol', level: 3, school: 'transmutation', description: '<script>inert</script>' },
  ];
  toggle(id: number): void { this.selected.update(ids => ids.includes(id) ? ids.filter(value => value !== id) : [...ids, id]); }
}

describe('Shared spell selection presentation', () => {
  beforeEach(() => {
    TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting()] });
    Object.defineProperty(HTMLElement.prototype, 'scrollIntoView', { configurable: true, value: vi.fn() });
  });
  afterEach(() => { TestBed.inject(HttpTestingController).verify(); });
  it('consults full details separately from selection and keeps choices across filters', async () => {
    const f = TestBed.createComponent(Host); f.detectChanges();
    const element: HTMLElement = f.nativeElement;
    element.querySelector<HTMLButtonElement>('[aria-label="Détails : Brume"]')!.click(); f.detectChanges();
    expect(f.componentInstance.selected()).toEqual([]);
    const detail = element.querySelector('.preparation-details')!.textContent!;
    for (const text of ['Première ligne.', 'Deuxième ligne.', 'Un dé supplémentaire.', '18 mètres', 'V, S, M', 'Une goutte.', 'Rituel', 'Concentration']) expect(detail).toContain(text);
    element.querySelector<HTMLButtonElement>('.return-to-list')!.click(); f.detectChanges();
    element.querySelector<HTMLButtonElement>('.choose')!.click(); f.detectChanges();
    const level = [...element.querySelectorAll<HTMLButtonElement>('.spell-filters button')].find(button => button.textContent!.includes('Niveau 3'))!;
    level.click(); f.detectChanges();
    expect(element.querySelectorAll('.spell-card')).toHaveLength(1);
    expect(f.componentInstance.selected()).toEqual([1]);
    element.querySelector<HTMLButtonElement>('[aria-label="Détails : Vol"]')!.click(); f.detectChanges();
    expect(element.querySelector('.preparation-details')!.textContent).toContain('<script>inert</script>');
    expect(element.querySelector('script')).toBeNull();
    element.querySelector<HTMLButtonElement>('.return-to-list')!.click(); f.detectChanges();
    element.querySelector<HTMLButtonElement>('.spell-filters button')!.click(); f.detectChanges();
    expect(element.querySelector('.is-selected')!.textContent).toContain('Brume');
    element.querySelector<HTMLButtonElement>('.choose')!.click(); f.detectChanges();
    expect(f.componentInstance.selected()).toEqual([]);
    TestBed.inject(HttpTestingController).expectNone(() => true);
  });
  it('keeps an inspected spell visible when search filters exclude its card', () => {
    const f = TestBed.createComponent(Host); f.detectChanges();
    const element: HTMLElement = f.nativeElement;
    element.querySelector<HTMLButtonElement>('[aria-label="Détails : Brume"]')!.click(); f.detectChanges();
    const search = element.querySelector<HTMLInputElement>('input[type=search]')!;
    search.value = 'Vol'; search.dispatchEvent(new Event('input')); f.detectChanges();
    expect(element.querySelectorAll('.spell-card')).toHaveLength(1);
    expect(element.querySelector('.preparation-details')!.textContent).toContain('Brume');
    expect(f.componentInstance.selected()).toEqual([]);
  });
});
