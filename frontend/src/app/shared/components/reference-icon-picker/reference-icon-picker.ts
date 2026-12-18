import { Component, computed, DestroyRef, effect, ElementRef, inject, input, output, signal, viewChild } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { FormsModule } from '@angular/forms';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';

export interface ReferenceIcon { id: number; name: string; category: string; url: string }
export interface EffectVisual {
  iconId: number | null; icon: ReferenceIcon | null; inheritedIcon: ReferenceIcon | null;
  iconUrl: string; iconSource: 'effect' | 'spell' | 'feature' | 'generic';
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
  readonly previewFallbackUrl = input('/assets/icons/reference-generic.svg');
  private readonly failedPreviews = signal<ReadonlySet<string>>(new Set());
  readonly visiblePreviewUrl = computed(() =>
    [this.previewUrl(), this.previewFallbackUrl(), '/assets/icons/reference-generic.svg']
      .find(url => !this.failedPreviews().has(url)) || '/assets/icons/reference-generic.svg',
  );
  previewFailed(): void {
    const failed = this.visiblePreviewUrl();
    this.failedPreviews.update(urls => urls.has(failed) ? urls : new Set([...urls, failed]));
  }
  readonly disabled = input(false);
  readonly compact = input(false);
  readonly category = input('spell');
  readonly selection = output<ReferenceIcon | null>();
  private readonly dialog = viewChild<ElementRef<HTMLDialogElement>>('dialog');
  readonly iconName = input('');
  private readonly resolvedName = signal('');
  private readonly names = new Map<number,string>();
  readonly displayName = computed(()=>this.iconName() || this.resolvedName() || (this.value() === null ? 'Icône générique' : 'Icône sélectionnée'));
  readonly opened = signal(false);
  readonly loading = signal(false);


  readonly items = signal<ReferenceIcon[]>([]);
  readonly page = signal(1);
  readonly hasMore = signal(false);
  readonly message = signal('');
  readonly preview = signal<ReferenceIcon | null>(null);
  readonly categories = [{id:'spell',name:'Sorts'},{id:'feature',name:'Capacités'},{id:'action',name:'Actions'},{id:'condition',name:'États'},{id:'item',name:'Objets'},{id:'other',name:'Divers'}];
  query = ''; filter = '';
  private generation = 0;

  constructor() {
    effect(onCleanup=>{
      const id=this.value(); const supplied=this.iconName();
      this.resolvedName.set('');
      if(id===null || supplied)return;
      if(this.names.has(id)){this.resolvedName.set(this.names.get(id)!);return;}
      // Reuse the existing detail response for the image name.
      const request=this.http.get<{item:ReferenceIcon}>(`/api/reference/icons/${id}/usages`).subscribe({
        next:result=>{this.names.set(id,result.item.name);this.resolvedName.set(result.item.name);},
        error:()=>this.resolvedName.set('Icône sélectionnée'),
      });
      onCleanup(()=>request.unsubscribe());
    });
  }
  close(): void {
    ++this.generation;
    this.opened.set(false);
    this.loading.set(false);
    const dialog = this.dialog()?.nativeElement;
    if (dialog?.open) dialog.close();
  }
  open(): void {
    if (this.disabled()) return;
    this.query = '';
    this.filter = this.category();
    this.opened.set(true); this.dialog()?.nativeElement.showModal(); this.search();
  }
  search(page = 1): void {
    const generation = ++this.generation;
    this.loading.set(true); this.message.set(''); this.preview.set(null); this.items.set([]);
    this.http.get<{items: ReferenceIcon[]; page: number; hasMore: boolean}>('/api/reference/icons', {params:{q:this.query,category:this.filter,page}})
      .pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
        next: result => { if (generation !== this.generation) return; this.items.set(result.items); this.page.set(result.page); this.hasMore.set(result.hasMore); this.loading.set(false); },
        error: () => { if (generation !== this.generation) return; this.loading.set(false); this.message.set('Chargement impossible. Réessayez.'); },
      });
  }
  choose(icon: ReferenceIcon | null): void {
    if(this.disabled())return;
    if(icon){this.names.set(icon.id,icon.name);this.resolvedName.set(icon.name);}
    this.close();this.selection.emit(icon);
  }
}