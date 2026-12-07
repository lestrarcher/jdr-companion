import { Component, input } from '@angular/core';
import { FormsModule } from '@angular/forms';
import type { DamageAffinityDefinition } from '@core/services/legacy-character-feature-api.service';
import { DamageAffinities, DAMAGE_TYPES, isDamageType } from '../../../../../../shared/components/damage-affinities/damage-affinities';

@Component({
  selector: 'app-feature-affinities', standalone: true, imports: [FormsModule, DamageAffinities],
  templateUrl: './feature-affinities.html', styleUrl: './feature-affinities.scss',
})
export class FeatureAffinities {
  readonly editor = input.required<{damageAffinities: DamageAffinityDefinition[]; damageAffinitiesEdited: boolean}>();
  readonly types = Object.entries(DAMAGE_TYPES);
  readonly kinds = [{value: 'resistance', label: 'Résistance'}, {value: 'vulnerability', label: 'Vulnérabilité'}, {value: 'immunity', label: 'Immunité'}, {value: 'normal', label: 'Dégâts normaux'}] as const;
  draft: DamageAffinityDefinition | null = null;
  index = -1;
  error = '';
  preview(row: DamageAffinityDefinition) {
    return row.kind !== 'normal' && isDamageType(row.damageType) ? [{type: row.damageType, kind: row.kind}] : [];
  }
  open(dialog: HTMLDialogElement, index = -1): void {
    this.index = index; this.error = '';
    this.draft = index < 0 ? {kind: 'resistance', damageType: 'fire', condition: null} : structuredClone(this.editor().damageAffinities[index]);
    dialog.showModal();
  }
  cancel(dialog: HTMLDialogElement): void { this.draft = null; dialog.close(); }
  remove(index: number): void { this.editor().damageAffinities.splice(index, 1); this.editor().damageAffinitiesEdited = true; }
  save(dialog: HTMLDialogElement): void {
    if (!this.draft) return;
    const row = {...this.draft, condition: this.draft.kind === 'normal' ? null : this.draft.condition?.trim() || null, replacementGroup: this.draft.replacementGroup?.trim() || null, rank: this.draft.rank ?? null};
    if (!isDamageType(row.damageType) || !this.kinds.some(k => k.value === row.kind)) { this.error = 'Affinité invalide.'; return; }
    if (new TextEncoder().encode(row.condition ?? '').length > 1000) { this.error = 'Condition trop longue.'; return; }
    if ((row.replacementGroup && !/^[a-zA-Z0-9_-]{1,100}$/.test(row.replacementGroup)) || (row.replacementGroup === null) !== (row.rank === null) || (row.rank !== null && (!Number.isInteger(row.rank) || row.rank < 1 || row.rank > 10000)) || (row.kind === 'normal' && !row.replacementGroup)) { this.error = 'Renseignez un groupe valide et un rang entier (1 à 10000).'; return; }
    const rows = this.editor().damageAffinities;
    if (rows.some((r, i) => i !== this.index && r.kind === row.kind && r.damageType === row.damageType && (r.condition ?? null) === row.condition && (r.replacementGroup ?? null) === row.replacementGroup && (r.rank ?? null) === row.rank)) { this.error = 'Cette affinité existe déjà.'; return; }
    if (this.index < 0 && rows.length >= 100) { this.error = 'Maximum de 100 affinités.'; return; }
    if (this.index < 0) rows.push(row); else rows[this.index] = row;
    this.editor().damageAffinitiesEdited = true; this.cancel(dialog);
  }
}
