import { Component, DestroyRef, inject, input, output, signal } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { FormsModule } from '@angular/forms';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';

export interface ReferenceIcon { id: number; name: string; category: string; url: string }
export interface EffectVisual {
  iconId: number | null; icon: ReferenceIcon | null; inheritedIcon: ReferenceIcon | null;
  iconUrl: string; iconSource: 'effect' | 'spell' | 'generic';
}

@Component({
  selector: 'app-reference-icon-picker', imports: [FormsModule],
  templateUrl: './reference-icon-picker.html', styleUrl: './reference-icon-picker.scss',
})
export class ReferenceIconPicker {
  private readonly http = inject(HttpClient);
  private readonly destroyRef = inject(DestroyRef);
  readonly value = input<number | null>(null);
  readonly previewUrl = input('/assets/icons/reference-generic.svg');
  readonly disabled = input(false);
  readonly category = input('spell');
  readonly selection = output<ReferenceIcon | null>();
  readonly busyChange = output<boolean>();
  readonly opened = signal(false);
  readonly loading = signal(false);
  readonly uploading = signal(false);
  readonly canUpload = signal(false);
  readonly items = signal<ReferenceIcon[]>([]);
  readonly page = signal(1);
  readonly hasMore = signal(false);
  readonly message = signal('');
  readonly preview = signal<ReferenceIcon | null>(null);
  readonly categories = [{id:'spell',name:'Sorts'},{id:'feature',name:'Capacités'},{id:'condition',name:'États'},{id:'item',name:'Objets'},{id:'other',name:'Divers'}];
  query = ''; filter = ''; uploadName = ''; uploadCategory = 'spell'; file: File | null = null;
  private generation = 0;

  open(): void {
    if (this.disabled()) return;
    this.filter = this.category(); this.uploadCategory = this.category();
    this.opened.set(true); this.search();
  }
  search(page = 1): void {
    const generation = ++this.generation;
    this.loading.set(true); this.message.set(''); this.preview.set(null); this.items.set([]);
    this.http.get<{items: ReferenceIcon[]; page: number; hasMore: boolean; canUpload: boolean}>('/api/reference/icons', {params:{q:this.query,category:this.filter,page}})
      .pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
        next: result => { if (generation !== this.generation) return; this.items.set(result.items); this.page.set(result.page); this.hasMore.set(result.hasMore); this.canUpload.set(result.canUpload); this.loading.set(false); },
        error: () => { if (generation !== this.generation) return; this.loading.set(false); this.message.set('Chargement impossible. Réessayez.'); },
      });
  }
  choose(icon: ReferenceIcon | null): void {
    if (this.disabled() || this.uploading()) return;
    this.selection.emit(icon); this.opened.set(false);
  }
  fileChanged(event: Event): void {
    this.file = (event.target as HTMLInputElement).files?.[0] ?? null;
    if (this.file && !this.uploadName) this.uploadName = this.file.name.replace(/\.[^.]+$/, '').slice(0,150);
  }
  upload(): void {
    if (this.disabled() || this.uploading() || !this.canUpload() || !this.file || !this.uploadName.trim()) return;
    if (this.file.size > 2 * 1024 * 1024) { this.message.set('Image limitée à 2 Mo.'); return; }
    const body = new FormData(); body.append('file',this.file); body.append('name',this.uploadName.trim()); body.append('category',this.uploadCategory);
    this.uploading.set(true); this.busyChange.emit(true); this.message.set('');
    this.http.post<{item:ReferenceIcon;duplicate:boolean}>('/api/reference/icons',body).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: result => {
        ++this.generation; this.loading.set(false);
        this.uploading.set(false); this.busyChange.emit(false);
        this.preview.set(result.item); this.items.update(items=>[result.item,...items.filter(i=>i.id!==result.item.id)]);
        this.message.set(result.duplicate?'Cette image existe déjà : vous pouvez la réutiliser.':'Image importée. Sélectionnez-la pour l’utiliser.');
      },
      error: error => { this.uploading.set(false); this.busyChange.emit(false); this.message.set(error.error?.message ?? 'Import impossible. Réessayez.'); },
    });
  }
}
