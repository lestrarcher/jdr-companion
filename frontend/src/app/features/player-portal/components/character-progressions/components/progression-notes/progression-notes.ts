import { Component, computed, effect, inject, input, signal, untracked, DestroyRef } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';

@Component({selector: 'app-progression-notes', templateUrl: './progression-notes.html', styleUrl: './progression-notes.scss'})
export class ProgressionNotes {
  readonly notes = input('');
  readonly saveUrl = input.required<string>();
  readonly readonly = input(false);
  private readonly http = inject(HttpClient);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly draft = signal('');
  private readonly baseline = signal('');
  protected readonly saving = signal(false);
  protected readonly error = signal('');
  protected readonly dirty = computed(() => this.draft() !== this.baseline());

  constructor() {
    effect(() => {
      const notes = this.notes();
      untracked(() => {
        if (!this.dirty() && !this.saving()) {
          this.baseline.set(notes);
          this.draft.set(notes);
        }
      });
    });
  }

  protected save(): void {
    if (this.readonly() || this.saving() || !this.dirty()) return;
    const notes = this.draft();
    this.saving.set(true);
    this.error.set('');
    this.http.patch<{playerNotes: string}>(this.saveUrl(), {playerNotes: notes})
      .pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
        next: response => { this.baseline.set(response.playerNotes); this.saving.set(false); },
        error: () => { this.error.set('Impossible d’enregistrer les notes.'); this.saving.set(false); },
      });
  }
}
