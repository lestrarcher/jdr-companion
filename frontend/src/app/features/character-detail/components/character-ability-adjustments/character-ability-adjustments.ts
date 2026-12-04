import { AfterViewInit, Component, DestroyRef, ElementRef, ViewChild, computed, inject, input, output, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { Observable, finalize } from 'rxjs';
import { AbilityAdjustmentPayload, CharacterAbilityAdjustment, CharacterApiService, CharacterProfile } from '@core/services/character-api.service';

@Component({
  selector: 'app-character-ability-adjustments',
  imports: [FormsModule],
  templateUrl: './character-ability-adjustments.html',
  styleUrl: './character-ability-adjustments.scss',
})
export class CharacterAbilityAdjustments implements AfterViewInit {
  readonly campaignId = input.required<number>();
  readonly character = input.required<CharacterProfile>();
  readonly updated = output<CharacterProfile>();
  readonly closed = output<void>();
  @ViewChild('dialog') private dialog!: ElementRef<HTMLDialogElement>;
  private readonly api = inject(CharacterApiService);
  private readonly destroyRef = inject(DestroyRef);
  readonly busy = signal(false);
  readonly error = signal<string | null>(null);
  readonly adjustments = computed(() => (this.character().abilityAdjustments ?? [])
    .filter(entry => entry.source === 'narrative' && entry.operation === 'increase'));
  editingId: number | null = null;
  draft: AbilityAdjustmentPayload = this.emptyDraft();

  ngAfterViewInit(): void { this.dialog.nativeElement.showModal(); }

  close(event?: Event): void {
    event?.preventDefault();
    if (!this.busy()) { this.dialog.nativeElement.close(); this.closed.emit(); }
  }

  edit(entry: CharacterAbilityAdjustment): void {
    this.editingId = entry.id;
    this.draft = { ability: entry.ability, value: entry.value, label: entry.label, description: entry.description };
    this.error.set(null);
  }

  reset(): void { this.editingId = null; this.draft = this.emptyDraft(); }

  save(): void {
    if (this.busy()) return;
    if (!Number.isInteger(this.draft.value) || this.draft.value === 0 || !this.draft.label.trim()) {
      this.error.set('Saisissez une valeur entière non nulle et un motif.');
      return;
    }
    this.mutate(this.api.saveAbilityAdjustment(this.campaignId(), this.character().id, this.editingId, this.draft));
  }

  remove(entry: CharacterAbilityAdjustment): void {
    if (!this.busy()) this.mutate(this.api.removeAbilityAdjustment(this.campaignId(), this.character().id, entry.id));
  }

  private mutate(request: Observable<{ character: CharacterProfile }>): void {
    this.busy.set(true);
    this.error.set(null);
    request.pipe(takeUntilDestroyed(this.destroyRef), finalize(() => this.busy.set(false))).subscribe({
      next: response => { this.reset(); this.updated.emit(response.character); },
      error: error => this.error.set(error.error?.message ?? 'Impossible de sauvegarder les ajustements.'),
    });
  }

  private emptyDraft(): AbilityAdjustmentPayload {
    return { ability: 'strength', value: 1, label: '', description: null };
  }
}
