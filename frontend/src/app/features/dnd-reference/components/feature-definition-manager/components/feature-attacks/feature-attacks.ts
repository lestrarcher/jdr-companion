import { Component, input, inject } from '@angular/core';
import { FormsModule, ControlContainer } from '@angular/forms';
import type { FeatureDefinitionManager } from '../../feature-definition-manager';

type EditorContext = Pick<FeatureDefinitionManager, 'addNaturalAttack' | 'attackEffects' | 'attackEffectsEdited' | 'damageTypes' | 'form' | 'removeNaturalAttack' | 'setAttackNotes'>;

@Component({
  selector: 'app-feature-attacks',
  standalone: true,
  imports: [FormsModule],
  viewProviders: [{ provide: ControlContainer, useFactory: () => inject(ControlContainer, { skipSelf: true }) }],
  templateUrl: './feature-attacks.html',
  styleUrl: './feature-attacks.scss',
})
export class FeatureAttacks {
  readonly editor = input.required<EditorContext>();
  protected draft: EditorContext['attackEffects'][number] | null = null;
  protected editIndex = -1;
  protected error = '';
  protected get attackEffects() { return this.editor().attackEffects; }
  protected get damageTypes() { return this.editor().damageTypes; }
  protected get form() { return this.editor().form; }
  protected damageLabel(type: string | undefined) { return this.damageTypes.find(item => item[0] === type)?.[1] ?? type ?? ''; }
  protected abilityLabel(ability: string | undefined) { return ability === 'dexterity' ? 'Dextérité' : ability === 'best-strength-dexterity' ? 'Meilleure FOR/DEX' : 'Force'; }
  protected openAttack(dialog: HTMLDialogElement, index = -1): void {
    this.editIndex = index;
    this.error = '';
    let key = 1;
    while (this.attackEffects.some(effect => effect.key === `attack-${key}`)) key++;
    this.draft = index >= 0 ? structuredClone(this.attackEffects[index]) : { key: `attack-${key}`, type: 'natural-attack', name: '', dice: '1d6', damageType: 'piercing', ability: 'strength', proficient: true, additionalDamage: [], notes: [] };
    dialog.showModal();
  }
  protected cancelDraft(): void { this.draft = null; this.error = ''; }
  protected validateDraft(dialog: HTMLDialogElement): void {
    const attack = this.draft;
    if (!attack) return;
    const dice = /^(?:[1-9][0-9]?d(?:4|6|8|10|12|20)|[1-9][0-9]?)$/;
    if (!attack.name?.trim() || attack.name.trim().length > 150 || !dice.test(attack.dice ?? '') || !this.damageTypes.some(item => item[0] === attack.damageType)
      || (attack.profileKey && (!/^[a-z0-9]+(?:-[a-z0-9]+)*$/.test(attack.profileKey) || attack.profileKey.length > 100 || !Number.isInteger(attack.rank ?? 1) || (attack.rank ?? 1) < 1 || (attack.rank ?? 1) > 100))
      || [attack.attackBonus ?? 0, attack.damageBonus ?? 0].some(value => !Number.isInteger(value) || Math.abs(value) > 20)
      || (attack.additionalDamage ?? []).length > 10 || (attack.additionalDamage ?? []).some(extra => !dice.test(extra.dice) || !this.damageTypes.some(item => item[0] === extra.damageType))
      || (attack.notes ?? []).some(note => new TextEncoder().encode(note).length > 2000)) {
      this.error = 'Vérifiez le nom, les dés, le profil, le rang et les bonus.'; return;
    }
    attack.name = attack.name.trim();
    if (!attack.profileKey) { delete attack.profileKey; delete attack.rank; }
    else { attack.rank ??= 1; }
    const updated = [...this.attackEffects];
    if (this.editIndex < 0) updated.push(attack); else updated[this.editIndex] = attack;
    this.editor().attackEffects = updated;
    this.editor().attackEffectsEdited = true;
    dialog.close(); this.cancelDraft();
  }
  protected removeNaturalAttack(index: number) { this.editor().removeNaturalAttack(index); }
  protected setDraftNotes(attack: EditorContext['attackEffects'][number], value: string) { attack.notes = value.split('\n').map(note => note.trim()).filter(Boolean); }
}
