import { TestBed } from '@angular/core/testing';
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { of, Subject, throwError } from 'rxjs';
import { CharacterApiService, CharacterProfile } from '@core/services/character-api.service';
import { CharacterAbilityAdjustments } from './character-ability-adjustments';

describe('Permanent ability adjustments modal', () => {
  const narrative = { id: 1, ability: 'strength', value: 1, source: 'narrative', operation: 'increase', label: 'Récompense', description: null } as const;
  const profile = { id: 7, name: 'Hero', abilities: [{ ability: 'strength', label: 'Force' }, { ability: 'charisma', label: 'Charisme' }],
    abilityAdjustments: [narrative, { ...narrative, id: 2, source: 'ability-score-improvement' }, { ...narrative, id: 3, operation: 'set' }] } as CharacterProfile;
  let api: { saveAbilityAdjustment: ReturnType<typeof vi.fn>; removeAbilityAdjustment: ReturnType<typeof vi.fn> };
  beforeEach(() => {
    HTMLDialogElement.prototype.showModal = vi.fn();
    HTMLDialogElement.prototype.close = vi.fn();
    api = { saveAbilityAdjustment: vi.fn(() => of({ character: profile })), removeAbilityAdjustment: vi.fn(() => of({ character: profile })) };
    TestBed.configureTestingModule({ providers: [{ provide: CharacterApiService, useValue: api }] });
  });
  function fixture() {
    const f = TestBed.createComponent(CharacterAbilityAdjustments);
    f.componentRef.setInput('character', profile);
    f.componentRef.setInput('campaignId', 2);
    f.detectChanges();
    return f;
  }
  it('opens a modal, lists only editable entries, creates, edits and deletes', () => {
    const f = fixture(); const c = f.componentInstance;
    expect(HTMLDialogElement.prototype.showModal).toHaveBeenCalled();
    expect(f.nativeElement.querySelectorAll('li')).toHaveLength(1);
    const updated = vi.fn(); c.updated.subscribe(updated);
    c.draft = { ability: 'charisma', value: -2, label: 'Malédiction', description: null };
    c.save();
    expect(api.saveAbilityAdjustment).toHaveBeenCalledWith(2, 7, null, { ability: 'charisma', value: -2, label: 'Malédiction', description: null });
    c.edit(narrative); c.draft.value = 2; c.save();
    expect(api.saveAbilityAdjustment).toHaveBeenLastCalledWith(2, 7, 1, { ability: 'strength', value: 2, label: 'Récompense', description: null });
    c.remove(narrative);
    expect(api.removeAbilityAdjustment).toHaveBeenCalledWith(2, 7, 1);
    expect(updated).toHaveBeenCalledTimes(3);
  });
  it('rejects zero, blocks repeated requests and closing while saving, retains errors and draft', () => {
    const c = fixture().componentInstance;
    c.draft = { ability: 'strength', value: 0, label: 'Test', description: null }; c.save();
    expect(api.saveAbilityAdjustment).not.toHaveBeenCalled();
    const pending = new Subject<{ character: CharacterProfile }>();
    api.saveAbilityAdjustment.mockReturnValue(pending);
    c.draft.value = -1; c.save(); c.save(); c.close();
    expect(api.saveAbilityAdjustment).toHaveBeenCalledTimes(1);
    expect(HTMLDialogElement.prototype.close).not.toHaveBeenCalled();
    pending.error({ error: { message: 'Refus' } });
    expect(c.error()).toBe('Refus'); expect(c.draft.value).toBe(-1); expect(c.busy()).toBe(false);
    api.removeAbilityAdjustment.mockReturnValue(throwError(() => ({ error: { message: 'Suppression refusée' } })));
    c.remove(narrative); expect(c.error()).toBe('Suppression refusée');
  });
});
