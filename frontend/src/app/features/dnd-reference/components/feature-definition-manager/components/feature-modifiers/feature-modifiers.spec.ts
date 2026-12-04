import { TestBed } from '@angular/core/testing';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { FeatureModifiers } from './feature-modifiers';
import type { RollModifierDefinition } from '@core/services/legacy-character-feature-api.service';
import { resolveRollModifiers } from '@features/player-portal/components/character-statistics/roll-modifiers';

afterEach(() => TestBed.resetTestingModule());
function setup() {
  const fixture = TestBed.createComponent(FeatureModifiers);
  const editor = {rollModifiers: [] as RollModifierDefinition[], rollModifiersEdited: false,
    rollModifierScopes: {skills: [{value:'insight', label:'Intuition'}, {value:'perception', label:'Perception'}], abilities:[{value:'intelligence', label:'Intelligence'}]}};
  fixture.componentRef.setInput('editor', editor); fixture.detectChanges();
  const dialog = {showModal: vi.fn(), close: vi.fn()} as unknown as HTMLDialogElement;
  return {fixture, editor, dialog, component: fixture.componentInstance};
}
describe('Feature roll modifiers editor', () => {
  it('creates, edits, cancels and deletes draft cards without changing saved definitions', async () => {
    const {fixture, component, editor} = setup();
    const dialog = fixture.nativeElement.querySelector('dialog');
    dialog.showModal = vi.fn(); dialog.close = vi.fn();
    const click = async (label: string) => {
      const buttons = Array.from(fixture.nativeElement.querySelectorAll('button')) as HTMLButtonElement[];
      buttons.find(button => button.textContent?.trim() === label)!.click();
      await fixture.whenStable(); fixture.detectChanges();
    };
    await click('Ajouter'); await click('Valider');
    expect(editor.rollModifiersEdited).toBe(true);
    expect(fixture.nativeElement.textContent).toContain('Intuition — Avantage');
    await click('Modifier'); component.operation = 'bonus'; component.draft!.value = -2; await click('Annuler');
    expect(editor.rollModifiers[0].type).toBe('skill-advantage');
    await click('Modifier'); component.operation = 'bonus'; component.draft!.scope = 'perception'; component.draft!.value = 2; await click('Valider');
    expect(fixture.nativeElement.textContent).toContain('Perception — Bonus +2');
    expect(editor.rollModifiers).toEqual([{key:'roll-1',type:'skill-bonus',scope:'perception',value:2}]);
    await click('Supprimer'); expect(editor.rollModifiers).toEqual([]);
  });
  it('validates signed nonzero bonuses and preserves dynamic definitions', () => {
    const {component, editor, dialog} = setup();
    component.open(dialog); component.operation = 'bonus';
    for (const value of [0, 1.5, 31, -31]) { component.draft!.value = value; component.save(dialog); expect(editor.rollModifiers).toHaveLength(0); }
    component.draft!.value = -3; component.save(dialog); expect(editor.rollModifiers[0].value).toBe(-3);
    component.open(dialog); component.category = 'concentration'; component.changeCategory(); component.operation = 'bonus'; component.dynamic = true;
    component.draft!.ability = 'intelligence'; component.draft!.minimum = 1; component.save(dialog);
    expect(editor.rollModifiers[1]).toEqual({key:'roll-2',type:'saving-throw-bonus',scope:'constitution:concentration',ability:'intelligence',minimum:1});
    component.open(dialog, 1); component.save(dialog); expect(editor.rollModifiers[1].ability).toBe('intelligence');
  });
  it('cancels permanent and temporary sources through the existing resolver', () => {
    const permanent = {key:'insight', type:'skill-advantage' as const, scope:'insight', identity:'feature:7', source:'Intuition aiguisée'};
    const result = resolveRollModifiers([permanent, permanent, {key:'hindrance', type:'skill-disadvantage', scope:'insight', identity:'temporary:hindrance', source:'Trouble'}], {category:'skill', scopes:['insight'], ability:'wisdom'});
    expect(result.state).toBe('cancelled'); expect(result.contributions).toHaveLength(2);
    expect(result.indicatorLabel).toContain('Intuition aiguisée'); expect(result.indicatorLabel).toContain('Trouble');
  });
});
