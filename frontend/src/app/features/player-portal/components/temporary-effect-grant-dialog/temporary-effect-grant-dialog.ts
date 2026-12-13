import { AfterViewInit, Component, ElementRef, input, output, signal, viewChild } from '@angular/core';
import type { TemporaryEffectActivation } from '@core/services/character-api.service';
import { SpellTargetPicker } from '../spell-target-picker/spell-target-picker';

@Component({
  selector: 'app-temporary-effect-grant-dialog',
  imports: [SpellTargetPicker],
  styleUrl: '../spell-cast-dialog/spell-cast-dialog.scss',
  template: `
    <dialog #dialog aria-labelledby="grant-title" (cancel)="$event.preventDefault(); close()">
      <header><h2 id="grant-title">{{ activation().name ?? 'Attribuer un effet' }} {{ activation().die }}</h2></header>
      <app-spell-target-picker [accessToken]="accessToken()" [maximum]="1" [locked]="blocked()"
        [excludedCharacterId]="activation().target === 'other-character' ? activation().sourceCharacterId ?? null : null"
        (changed)="selected.set($event[0] ?? null)" />
      @for (check of activation().manualChecks ?? []; track check) { <p>{{ check }}</p> }
      @if (activation().manualChecks?.length) {
        <label><input type="checkbox" [checked]="checksConfirmed()" [disabled]="blocked()"
          (change)="checksConfirmed.set($any($event.target).checked)" /> Je confirme ces conditions.</label>
      }
      <p>Cette attribution dépense une utilisation de la capacité.</p>
      @if (error()) { <p role="alert">{{ error() }}</p> }
      <footer><button type="button" [disabled]="blocked()" (click)="close()">Annuler</button>
        <button type="button" [disabled]="blocked() || selected() === null || (!!activation().manualChecks?.length && !checksConfirmed())"
          (click)="confirm()">Attribuer</button></footer>
    </dialog>`,
})
export class TemporaryEffectGrantDialog implements AfterViewInit {
  readonly activation = input.required<TemporaryEffectActivation>();
  readonly accessToken = input.required<string>();
  readonly blocked = input(false);
  readonly error = input<string | null>(null);
  readonly closed = output<void>();
  readonly confirmed = output<number>();
  readonly selected = signal<number | null>(null);
  readonly checksConfirmed = signal(false);
  readonly dialog = viewChild.required<ElementRef<HTMLDialogElement>>('dialog');
  ngAfterViewInit(): void { this.dialog().nativeElement.showModal(); }
  close(): void { if (!this.blocked()) this.closed.emit(); }
  confirm(): void {
    const target = this.selected();
    if (this.blocked() || target === null || (this.activation().manualChecks?.length && !this.checksConfirmed())) return;
    this.confirmed.emit(target);
  }
}
