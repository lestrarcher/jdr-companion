import { TestBed } from '@angular/core/testing';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { CharacterBuilderEquipment } from './character-builder-equipment';
import { equipmentFixture, trinketFixture } from './equipment-test-fixture';

afterEach(() => TestBed.resetTestingModule());

describe('Character builder equipment step', () => {
  it('renders pack contents and unavailable options and emits only chosen catalogue IDs', async () => {
    const fixture = TestBed.createComponent(CharacterBuilderEquipment);
    const changed = vi.fn();
    fixture.componentInstance.changed.subscribe(changed);
    fixture.componentRef.setInput('preview', equipmentFixture());
    fixture.componentRef.setInput('hasBackground', true);
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();
    const root: HTMLElement = fixture.nativeElement;
    expect(root.querySelector('summary')?.textContent).toContain('Sac');
    expect(root.textContent).toContain('Maîtrise requise.');
    expect(root.querySelector<HTMLInputElement>('.option.unavailable input')?.disabled).toBe(true);
    root.querySelector<HTMLInputElement>('.option input')!.click();
    fixture.detectChanges();
    await fixture.whenStable();
    const slots = root.querySelectorAll<HTMLSelectElement>('.candidate-select select');
    expect(slots.length).toBe(2);
    for (const select of slots) {
      select.value = '1';
      select.dispatchEvent(new Event('change'));
      fixture.detectChanges();
      await fixture.whenStable();
    }
    expect(changed).toHaveBeenLastCalledWith({
      complete: true,
      payload: {
        classConfigurationId: 10, backgroundConfigurationId: 11,
        classChoices: { groups: { weapon: ['two'] }, entries: { 'groups/weapon/two/weapons': [1, 1] } },
        backgroundChoices: { groups: {}, entries: {} }, deferredHandling: 'reject',
      },
    });
    expect(root.querySelector('.summary')?.textContent).toContain('× 5');
  });

  it('allows an explicit manual fallback on an equipment preview error', async () => {
    const fixture = TestBed.createComponent(CharacterBuilderEquipment);
    const changed = vi.fn();
    fixture.componentInstance.changed.subscribe(changed);
    fixture.componentRef.setInput('error', 'Catalogue indisponible.');
    fixture.detectChanges();
    await fixture.whenStable();
    const root: HTMLElement = fixture.nativeElement;
    expect(root.textContent).toContain('Catalogue indisponible.');
    root.querySelector<HTMLInputElement>('.manual-choice input')!.click();
    fixture.detectChanges();
    await fixture.whenStable();
    expect(changed).toHaveBeenLastCalledWith({ complete: true, payload: null });
    expect(root.querySelector('.equipment-layout')).toBeNull();
  });
  it('shows numbered table results and records a reported die roll', async () => {
    const fixture = TestBed.createComponent(CharacterBuilderEquipment);
    const changed = vi.fn();
    fixture.componentInstance.changed.subscribe(changed);
    const preview = equipmentFixture();
    preview.backgroundConfigurations[0].view!.deferredRequirements = [trinketFixture()];
    fixture.componentRef.setInput('preview', preview);
    fixture.componentRef.setInput('hasBackground', true);
    fixture.detectChanges();
    await fixture.whenStable();
    const root: HTMLElement = fixture.nativeElement;
    root.querySelectorAll<HTMLInputElement>('.option input')[1].click();
    fixture.detectChanges();
    const method = root.querySelector<HTMLSelectElement>('.trinket-picker select')!;
    method.value = 'roll';
    method.dispatchEvent(new Event('change'));
    fixture.detectChanges();
    await fixture.whenStable();
    const roll = root.querySelector<HTMLInputElement>('.trinket-picker input[type=number]')!;
    roll.value = '21';
    roll.dispatchEvent(new Event('input'));
    fixture.detectChanges();
    await fixture.whenStable();
    expect(root.querySelector('.trinket-result')?.textContent).toContain('21–100');
    expect(root.querySelector('.summary')?.textContent).toContain('Feuille de verre');
    expect(changed.mock.lastCall?.[0].payload.trinketChoices).toEqual([{ grantId: 31, method: 'roll', rolls: [21] }]);
    expect(changed.mock.lastCall?.[0].complete).toBe(true);
  });
});
