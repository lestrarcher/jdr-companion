import { TestBed } from '@angular/core/testing';
import { afterEach, describe, expect, it } from 'vitest';
import { DAMAGE_TYPES, DamageAffinities, DamageType } from './damage-affinities';

afterEach(() => TestBed.resetTestingModule());
describe('Damage affinities presentation', () => {
  it('covers all thirteen local icons and colors with French labels and sources', () => {
    const f = TestBed.createComponent(DamageAffinities);
    const types = Object.keys(DAMAGE_TYPES) as DamageType[];
    f.componentRef.setInput('affinities', types.map(type => ({type, kind: 'resistance', source: 'Protection'}))); f.detectChanges();
    const cards = [...f.nativeElement.querySelectorAll('li')] as HTMLElement[];
    expect(cards).toHaveLength(13);
    expect(new Set(Object.values(DAMAGE_TYPES).map(t => t.icon)).size).toBe(13);
    expect(new Set(Object.values(DAMAGE_TYPES).map(t => t.color)).size).toBe(13);
    for (const card of cards) {
      expect(card.querySelector('.bi-arrow-up.resistance')).not.toBeNull();
      expect(card.title).toContain('Protection'); expect(card.title).toContain('moitié');
      expect(card.getAttribute('aria-label')).toBe(card.title);
    }
    expect(f.nativeElement.textContent).toContain('Nécrotique');
    expect(f.nativeElement.querySelector('img')).toBeNull();
  });
  it('deduplicates identical cards retaining sources without resolving different affinities', () => {
    const f = TestBed.createComponent(DamageAffinities);
    f.componentRef.setInput('affinities', [
      {type: 'fire', kind: 'immunity', source: 'A'}, {type: 'fire', kind: 'immunity', source: 'B', condition: 'Non magique'},
      {type: 'cold', kind: 'vulnerability'}, {type: 'cold', kind: 'resistance'},
    ]); f.detectChanges();
    expect(f.nativeElement.querySelectorAll('li')).toHaveLength(3);
    expect(f.nativeElement.querySelector('.bi-shield-fill').closest('li').title).toContain('A, B (Non magique)');
    expect(f.nativeElement.querySelector('.bi-arrow-down.vulnerability')).not.toBeNull();
    f.componentRef.setInput('affinities', []); f.detectChanges();
    expect(f.nativeElement.querySelector('ul')).toBeNull();
  });
});
