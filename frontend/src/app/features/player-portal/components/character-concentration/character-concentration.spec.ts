import { TestBed } from '@angular/core/testing';
import { describe, expect, it, vi } from 'vitest';
import { CharacterConcentration } from './character-concentration';

describe('Concentration card', () => {
  it('hides empty concentration, shows the spell and emits its exact identity', () => {
    const fixture = TestBed.createComponent(CharacterConcentration);
    fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('section')).toBeNull();
    fixture.componentRef.setInput('concentration', {id:'cast-1', spellId:12, name:'Bénédiction'});
    fixture.detectChanges();
    expect(fixture.nativeElement.textContent).toContain('Concentration active');
    expect(fixture.nativeElement.textContent).toContain('Bénédiction');
    const ended = vi.fn(); fixture.componentInstance.ended.subscribe(ended);
    fixture.nativeElement.querySelector('button').click(); expect(ended).toHaveBeenCalledWith('cast-1');
    fixture.componentRef.setInput('readonly', true); fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('button').disabled).toBe(true);
    fixture.componentRef.setInput('concentration', null); fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('section')).toBeNull();
  });
});
