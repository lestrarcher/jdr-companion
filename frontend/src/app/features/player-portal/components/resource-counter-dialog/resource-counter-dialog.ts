import { AfterViewInit, Component, ElementRef, input, output, viewChild } from '@angular/core';
import type { CharacterResource } from '@core/models/character.model';
import type { TemporaryEffectActivation as Activation } from '@core/services/character-api.service';
import { TemporaryEffectActivation } from '../temporary-effect-activation/temporary-effect-activation';

@Component({selector: 'app-resource-counter-dialog', imports: [TemporaryEffectActivation], templateUrl: './resource-counter-dialog.html', styleUrl: './resource-counter-dialog.scss'})
export class ResourceCounterDialog implements AfterViewInit {
  readonly activation = input<Activation | null>(null);
  readonly effectActivated = output<string>();
  readonly resource = input.required<CharacterResource>();
  readonly readonly = input(false);
  readonly closed = output<void>();
  readonly changed = output<number>();
  readonly dialog = viewChild.required<ElementRef<HTMLDialogElement>>('dialog');
  ngAfterViewInit(): void { this.dialog().nativeElement.showModal(); }
  canIncrease(): boolean { const r = this.resource(); return r.resetPeriod === 'manual' || r.allowManualIncrease === true; }
  adjust(change: number): void {
    const r = this.resource();
    if (this.activation() || this.readonly() || (r.consumptionType && r.consumptionType !== 'counter') || (change < 0 && r.currentValue <= 0) || (change > 0 && (!this.canIncrease() || r.currentValue >= r.maximumValue))) return;
    this.changed.emit(change);
  }
}
