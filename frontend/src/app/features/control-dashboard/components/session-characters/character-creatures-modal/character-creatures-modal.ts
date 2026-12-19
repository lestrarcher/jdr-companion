import { AfterViewInit, Component, computed, ElementRef, input, output, viewChild } from '@angular/core';
import type { ControlledCreatureSummary } from '../../../../../core/models/controlled-creature.model';
import { ControlledCreatures } from '../../../../../shared/components/controlled-creatures/controlled-creatures';

@Component({
  selector: 'app-character-creatures-modal',
  imports: [ControlledCreatures],
  templateUrl: './character-creatures-modal.html',
  styleUrl: './character-creatures-modal.scss',
})
export class CharacterCreaturesModal implements AfterViewInit {
  readonly characterId = input.required<number>();
  readonly characterName = input.required<string>();
  readonly creatureId = input.required<number>();
  readonly closed = output<void>();
  readonly summariesChanged = output<ControlledCreatureSummary[]>();
  readonly concentrationMayHaveChanged = output<void>();
  private readonly dialog = viewChild.required<ElementRef<HTMLDialogElement>>('dialog');
  private readonly panel = viewChild(ControlledCreatures);
  protected readonly closingBlocked = computed(() => this.panel()?.mutationPending() ?? false);

  ngAfterViewInit(): void { this.dialog().nativeElement.showModal(); }
  protected close(): void {
    if (!this.closingBlocked()) this.dialog().nativeElement.close();
  }
  protected cancel(event: Event): void {
    if (this.closingBlocked()) event.preventDefault();
  }
}
