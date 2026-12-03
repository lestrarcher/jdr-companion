import { AfterViewInit, Component, ElementRef, computed, input, output, signal, viewChild } from '@angular/core';
import type { CharacterResource } from '@core/models/character.model';
import { spellSlotGroups } from '../spell-slot-bar/spell-slot-bar';

@Component({selector: 'app-resource-slot-dialog', templateUrl: './resource-slot-dialog.html', styleUrl: '../spell-cast-dialog/spell-cast-dialog.scss'})
export class ResourceSlotDialog implements AfterViewInit {
  readonly resource = input.required<CharacterResource>();
  readonly resources = input.required<readonly CharacterResource[]>();
  readonly blocked = input(false);
  readonly closed = output<void>();
  readonly confirmed = output<{resourceId: string; slotId: string}>();
  readonly dialog = viewChild.required<ElementRef<HTMLDialogElement>>('dialog');
  readonly selected = signal<string | null>(null);
  readonly slots = computed(() => spellSlotGroups(this.resources()).filter(s => !s.pact && s.level !== null));
  readonly chosen = computed(() => this.slots().find(s => s.id === this.selected() && (s.current ?? 0) > 0) ?? this.slots().find(s => (s.current ?? 0) > 0));
  ngAfterViewInit(): void { this.dialog().nativeElement.showModal(); }
  levelLabel(level: number | null): string { return ['','I','II','III','IV','V','VI','VII','VIII','IX'][level ?? 0] ?? '?'; }
  confirm(): void {
    const slot = this.chosen();
    if (this.blocked() || !slot || this.resource().consumptionType !== 'spell-slot') return;
    this.confirmed.emit({resourceId: this.resource().id, slotId: slot.id});
  }
}
