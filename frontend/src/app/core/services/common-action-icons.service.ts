import { HttpClient } from '@angular/common/http';
import { computed, inject, Injectable, signal } from '@angular/core';
import { tap } from 'rxjs';

export interface CommonActionIconEntry {
  key: string;
  name: string;
  group: string;
  iconId: number | null;
  iconName: string | null;
  iconUrl: string | null;
}

/** One small, global read, independent from the character profile polling. */
@Injectable({ providedIn: 'root' })
export class CommonActionIconsService {
  private readonly http = inject(HttpClient);
  readonly items = signal<readonly CommonActionIconEntry[]>([]);
  readonly loading = signal(false);
  readonly error = signal('');
  private loaded = false;
  readonly urls = computed<Readonly<Record<string, string>>>(() =>
    Object.fromEntries(this.items().filter(item => item.iconUrl !== null)
      .map(item => [item.key, item.iconUrl!])),
  );

  ensureLoaded(): void {
    if (!this.loaded) this.refresh();
  }

  refresh(): void {
    if (this.loading()) return;
    this.loading.set(true);
    this.error.set('');
    this.http.get<{ items: CommonActionIconEntry[] }>('/api/public/reference/common-action-icons').subscribe({
      next: response => {
        this.items.set(response.items);
        this.loaded = true;
        this.loading.set(false);
      },
      error: () => {
        this.loading.set(false);
        this.error.set('Impossible de charger les icônes des actions communes.');
      },
    });
  }

  save(key: string, iconId: number | null) {
    return this.http.patch<{ item: CommonActionIconEntry }>(
      '/api/reference/common-action-icons/' + encodeURIComponent(key), { iconId },
    ).pipe(tap(({item}) => {
      this.items.update(items => items.map(previous => previous.key === item.key ? item : previous));
    }));
  }
}
