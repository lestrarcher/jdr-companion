import { Component, computed, DestroyRef, inject, input, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { CommonActionIconEntry, CommonActionIconsService } from '@core/services/common-action-icons.service';
import { ReferenceIcon, ReferenceIconPicker } from '../../../../shared/components/reference-icon-picker/reference-icon-picker';
import { defaultActionArtUrl, fallbackActionArtUrl } from '../../../player-portal/components/action-icon/action-art';

@Component({
  selector: 'app-common-action-icon-manager',
  standalone: true,
  imports: [ReferenceIconPicker],
  templateUrl: './common-action-icon-manager.html',
  styleUrl: './common-action-icon-manager.scss',
})
export class CommonActionIconManager {
  readonly readOnly = input(false);
  protected readonly api = inject(CommonActionIconsService);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly saving = signal<string | null>(null);
  protected readonly message = signal('');
  protected readonly saveError = signal('');
  protected readonly defaultArt = defaultActionArtUrl;
  protected readonly fallbackArt = fallbackActionArtUrl;
  protected readonly groups = computed(() => {
    const groups = new Map<string, CommonActionIconEntry[]>();
    for (const item of this.api.items()) {
      if (!groups.has(item.group)) groups.set(item.group, []);
      groups.get(item.group)!.push(item);
    }
    return Array.from(groups, ([name, items]) => ({ name, items }));
  });
  constructor() { this.api.refresh(); }

  canDiscard(): boolean { return this.saving() === null; }

  protected choose(entry: CommonActionIconEntry, icon: ReferenceIcon | null): void {
    if (this.readOnly() || this.saving() !== null || this.api.loading()) return;
    if ((icon?.id ?? null) === entry.iconId) return;
    this.saving.set(entry.key);
    this.message.set('');
    this.saveError.set('');
    this.api.save(entry.key, icon?.id ?? null).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: () => {
        this.saving.set(null);
        this.message.set(icon ? 'Icône enregistrée.' : 'Icône par défaut restaurée.');
      },
      error: () => {
        this.saving.set(null);
        this.saveError.set('Modification impossible. L’association précédente est conservée.');
      },
    });
  }
}
