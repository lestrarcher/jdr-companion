import { Component, ElementRef, computed, input, output, signal, viewChild } from '@angular/core';
import type { CharacterActiveEffectSummary } from '@core/services/character-session-state-api.service';

@Component({
  selector: 'app-character-active-effects',
  templateUrl: './character-active-effects.html',
  styleUrl: './character-active-effects.scss',
})
export class CharacterActiveEffects {
  readonly effects = input.required<CharacterActiveEffectSummary[]>();
  readonly readonly = input(false);
  readonly error = input<string | null>(null);
  readonly removed = output<number>();
  protected readonly dialog = viewChild.required<ElementRef<HTMLDialogElement>>('dialog');
  protected readonly selectedId = signal<number | null>(null);
  protected readonly selected = computed(() => this.effects().find(effect => effect.id === this.selectedId()) ?? null);
  protected open(id: number): void {
    this.selectedId.set(id);
    this.confirming.set(null);
    this.dialog().nativeElement.showModal();
  }
  protected close(): void {
    this.dialog().nativeElement.close();
    this.selectedId.set(null);
    this.confirming.set(null);
  }
  protected readonly confirming = signal<number | null>(null);
  protected confirm(id: number): void {
    if (this.readonly()) return;
    this.confirming.set(null);
    this.removed.emit(id);
    this.close();
  }
}
