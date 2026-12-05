import { Component, input } from '@angular/core';
import { FormsModule } from '@angular/forms';
import type { RollModifierDefinition, RollModifierScopes } from '@core/services/legacy-character-feature-api.service';

type Category = 'skill' | 'ability-check' | 'saving-throw' | 'concentration';
type Operation = 'advantage' | 'disadvantage' | 'bonus';
@Component({
  selector: 'app-feature-modifiers', standalone: true, imports: [FormsModule],
  templateUrl: './feature-modifiers.html', styleUrl: './feature-modifiers.scss',
})
export class FeatureModifiers {
  readonly editor = input.required<{rollModifiers: RollModifierDefinition[]; rollModifiersEdited: boolean; rollModifierScopes: RollModifierScopes}>();
  draft: RollModifierDefinition | null = null;
  category: Category = 'skill';
  operation: Operation = 'advantage';
  dynamic = false;
  index = -1;
  error = '';
  get targets() { return this.category === 'skill' ? this.editor().rollModifierScopes.skills : this.editor().rollModifierScopes.abilities; }
  summary(row: RollModifierDefinition): string {
    const scope = row.scope === 'constitution:concentration' ? 'Concentration'
      : [...this.editor().rollModifierScopes.skills, ...this.editor().rollModifierScopes.abilities].find(s => s.value === row.scope)?.label ?? row.scope;
    const prefix = row.type.startsWith('ability-check-') ? 'Tests de ' : row.type.startsWith('saving-throw-') && row.scope !== 'constitution:concentration' ? 'JdS de ' : '';
    const bonus = row.ability ? `modificateur de ${this.editor().rollModifierScopes.abilities.find(a => a.value === row.ability)?.label ?? row.ability} (minimum ${row.minimum})` : `${(row.value ?? 0) > 0 ? '+' : ''}${row.value}`;
    return `${prefix}${scope} — ${row.type.endsWith('-bonus') ? 'Bonus ' + bonus : row.type.endsWith('-disadvantage') ? 'Désavantage' : 'Avantage'}`;
  }
  open(dialog: HTMLDialogElement, index = -1): void {
    this.index = index; this.error = '';
    let key = 1;
    while (this.editor().rollModifiers.some(m => m.key === `roll-${key}`)) key++;
    this.draft = index < 0 ? {key: `roll-${key}`, type: 'skill-advantage', scope: this.editor().rollModifierScopes.skills[0]?.value ?? ''} : structuredClone(this.editor().rollModifiers[index]);
    this.operation = this.draft.type.endsWith('-bonus') ? 'bonus' : this.draft.type.endsWith('-disadvantage') ? 'disadvantage' : 'advantage';
    this.category = this.draft.scope === 'constitution:concentration' ? 'concentration' : this.draft.type.slice(0, this.draft.type.lastIndexOf('-')) as Category;
    this.dynamic = !!this.draft.ability;
    dialog.showModal();
  }
  changeCategory(): void { if (this.draft) this.draft.scope = this.category === 'concentration' ? 'constitution:concentration' : this.targets[0]?.value ?? ''; }
  cancel(dialog: HTMLDialogElement): void { this.draft = null; dialog.close(); }
  remove(index: number): void { this.editor().rollModifiers.splice(index, 1); this.editor().rollModifiersEdited = true; }
  save(dialog: HTMLDialogElement): void {
    if (!this.draft) return;
    const row: RollModifierDefinition = {key: this.draft.key, type: `${this.category === 'concentration' ? 'saving-throw' : this.category}-${this.operation}`, scope: this.draft.scope};
    if (this.category !== 'concentration' && !this.targets.some(t => t.value === row.scope)) { this.error = 'Sélectionnez une cible.'; return; }
    if (this.operation === 'bonus') {
      if (this.dynamic) {
        if (!this.editor().rollModifierScopes.abilities.some(a => a.value === this.draft?.ability) || !Number.isInteger(this.draft.minimum) || this.draft.minimum! < 0 || this.draft.minimum! > 30) { this.error = 'Choisissez une caractéristique et un minimum entier entre 0 et 30.'; return; }
        row.ability = this.draft.ability; row.minimum = this.draft.minimum;
      } else {
        if (!Number.isInteger(this.draft.value) || !this.draft.value || Math.abs(this.draft.value) > 30) { this.error = 'Le bonus doit être un entier non nul entre −30 et +30.'; return; }
        row.value = this.draft.value;
      }
    }
    if (this.index < 0 && this.editor().rollModifiers.length >= 20) { this.error = 'Maximum de 20 modificateurs.'; return; }
    if (this.index < 0) this.editor().rollModifiers.push(row); else this.editor().rollModifiers[this.index] = row;
    this.editor().rollModifiersEdited = true; this.cancel(dialog);
  }
}
