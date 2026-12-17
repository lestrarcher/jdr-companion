import { Component, computed, inject, input, output, signal } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import type { RollModifierDefinition, RollModifierScopes } from '@core/services/legacy-character-feature-api.service';
import { FeatureModifiers } from '../../../components/feature-definition-manager/components/feature-modifiers/feature-modifiers';
import { itemEndpoint } from '../../item-configuration';

interface ModifierEditor {
  rollModifiers: RollModifierDefinition[];
  rollModifiersEdited: boolean;
  rollModifierScopes: RollModifierScopes;
}
type SavedModifiers = {id: number; rollModifiers: RollModifierDefinition[]};

@Component({
  selector: 'app-item-roll-modifiers', standalone: true, imports: [FeatureModifiers],
  templateUrl: './item-roll-modifiers.html', styleUrl: './item-roll-modifiers.scss',
})
export class ItemRollModifiers {
  private readonly http = inject(HttpClient);
  readonly item = input.required<{id: number; campaignId?: number | null; equippable: boolean}>();
  readonly modifiers = input.required<RollModifierDefinition[]>();
  readonly scopes = input.required<RollModifierScopes>();
  readonly saved = output<SavedModifiers>();
  protected editor: ModifierEditor | null = null;
  protected readonly busy = signal(false);
  protected readonly error = signal('');
  protected readonly message = signal('');

  protected readonly savedEditor = computed<ModifierEditor>(() => ({
    rollModifiers: this.modifiers(), rollModifiersEdited: false, rollModifierScopes: this.scopes(),
  }));

  protected begin(): void {
    this.editor = {
      rollModifiers: structuredClone(this.modifiers()), rollModifiersEdited: false,
      rollModifierScopes: this.scopes(),
    };
    this.message.set(''); this.error.set('');
  }

  protected cancel(): void {
    if (this.busy()) return;
    this.editor = null; this.error.set('');
  }

  protected save(): void {
    if (!this.editor?.rollModifiersEdited || this.busy()) return;
    this.busy.set(true); this.error.set('');
    this.http.put<SavedModifiers>(`${itemEndpoint(this.item())}/roll-modifiers`, {
      rollModifiers: this.editor.rollModifiers,
    }).subscribe({
      next: result => {
        this.editor = null; this.busy.set(false); this.message.set('Bonus enregistrés.');
        this.saved.emit(result);
      },
      error: err => {
        this.busy.set(false);
        this.error.set(typeof err.error?.message === 'string' ? err.error.message : 'Enregistrement impossible.');
      },
    });
  }
}
