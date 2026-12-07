import { Component, inject, input, output, signal } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { FormsModule } from '@angular/forms';
import { ItemDamageAffinity } from '../../../../../core/services/magic-item-api.service';
import { DamageAffinities, DAMAGE_TYPES, isDamageType } from '../../../../../shared/components/damage-affinities/damage-affinities';

@Component({selector: 'app-item-affinities', standalone: true, imports: [FormsModule, DamageAffinities], templateUrl: './item-affinities.html', styleUrl: './item-affinities.scss'})
export class ItemAffinities {
  private readonly http = inject(HttpClient);
  readonly campaignId = input<number | null>(null);
  readonly itemId = input.required<number>();
  readonly affinities = input.required<ItemDamageAffinity[]>();
  readonly saved = output<{id: number; damageAffinities: ItemDamageAffinity[]}>();
  protected readonly types = Object.entries(DAMAGE_TYPES);
  protected readonly activations = {possession: 'Possession', equipped: 'Équipement', attuned: 'Harmonisation'};
  protected rows: ItemDamageAffinity[] | null = null;
  protected draft: ItemDamageAffinity | null = null;
  protected index = -1;
  protected readonly busy = signal(false);
  protected readonly error = signal('');
  protected readonly message = signal('');
  protected preview(row: ItemDamageAffinity) { return isDamageType(row.damageType) ? [{type: row.damageType, kind: row.kind}] : []; }
  protected begin(): void { this.rows = structuredClone(this.affinities()); this.message.set(''); this.error.set(''); }
  protected edit(dialog: HTMLDialogElement, index = -1): void {
    this.index = index;
    this.draft = index < 0 ? {kind: 'resistance', damageType: 'fire', activation: 'equipped', condition: null} : {...this.rows![index]};
    this.error.set(''); dialog.showModal();
  }
  protected accept(dialog: HTMLDialogElement): void {
    if (!this.draft || !this.rows) return;
    const row = {...this.draft, condition: this.draft.condition?.trim() || null};
    if (new TextEncoder().encode(row.condition ?? '').length > 1000) { this.error.set('Condition trop longue.'); return; }
    if (this.rows.some((r,i) => i !== this.index && r.kind === row.kind && r.damageType === row.damageType && r.activation === row.activation && r.condition === row.condition)) { this.error.set('Cette affinité existe déjà.'); return; }
    if (this.index < 0) this.rows.push(row); else this.rows[this.index] = row;
    this.draft = null; this.error.set(''); dialog.close();
  }
  protected cancel(): void { this.rows = null; this.draft = null; this.error.set(''); }
  protected save(): void {
    if (!this.rows || this.busy()) return;
    this.busy.set(true); this.error.set('');
    this.http.put<{id: number; damageAffinities: ItemDamageAffinity[]}>(`${this.campaignId() == null ? `/api/dnd/items/${this.itemId()}` : `/api/campaigns/${this.campaignId()}/magic-items/${this.itemId()}`}/damage-affinities`, {damageAffinities: this.rows}).subscribe({
      next: result => { this.saved.emit(result); this.rows = null; this.busy.set(false); this.message.set('Affinités enregistrées.'); },
      error: err => { this.busy.set(false); this.error.set(typeof err.error?.message === 'string' ? err.error.message : 'Enregistrement impossible.'); },
    });
  }
}
