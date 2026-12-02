import { Component, computed, input, output } from '@angular/core';
import { CharacterResource } from '@core/models/character.model';
import { PlayerSpell } from '@core/services/character-session-state-api.service';
import { SpellQuickList } from '../../../spell-quick-list/spell-quick-list';
import type { ProgressionResourceChange } from '../../character-progressions';

@Component({ selector: 'app-progression-actions', imports: [SpellQuickList], templateUrl: './progression-actions.html', styleUrl: './progression-actions.scss' })
export class ProgressionActions {
  readonly readonly = input(false);
  readonly castingBlocked = input(false);
  readonly powers = input.required<readonly CharacterResource[]>();
  readonly reserves = input.required<readonly CharacterResource[]>();
  readonly spellEntries = input.required<readonly PlayerSpell[]>();
  readonly mutableSpellEntries = computed(() => [...this.spellEntries()]);
  readonly availableSlots = input.required<readonly CharacterResource[]>();
  readonly spellRequested = output<PlayerSpell>();
  readonly resourceChanged = output<ProgressionResourceChange>();
  readonly slotRequested = output<{resourceId: string; slotId: string}>();
  protected useSlot(resource: CharacterResource, slotId: string, dialog: HTMLDialogElement): void {
    if (this.readonly() || this.castingBlocked()) return;
    this.slotRequested.emit({resourceId: resource.id, slotId});
    dialog.close();
  }

  protected openAbility(dialog: HTMLDialogElement): void {
    dialog.showModal();
  }

  protected useAbility(resource: CharacterResource, dialog: HTMLDialogElement): void {
    if (this.readonly() || (resource.consumptionType && resource.consumptionType !== 'counter') || resource.currentValue <= 0) return;
    this.consumeLinkedResource(resource);
    dialog.close();
  }

  protected consumeLinkedResource(
    resource: CharacterResource,
  ): void {
    if (this.readonly()) return;
    if ((resource.consumptionType && resource.consumptionType !== 'counter') || resource.currentValue <= 0) {
      return;
    }

    this.resourceChanged.emit({
      resourceId: resource.id,
      change: -1,
    });
  }
}
