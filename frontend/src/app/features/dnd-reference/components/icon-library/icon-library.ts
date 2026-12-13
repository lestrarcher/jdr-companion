import { Component, computed, DestroyRef, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { catchError, concatMap, from, of, tap } from 'rxjs';
import { ReferenceIcon } from '../../../../shared/components/reference-icon-picker/reference-icon-picker';
import { ICON_CATEGORIES, IconLibraryApi, IconPage, IconUsages } from './icon-library-api.service';

interface ImportRow { file: File; name: string; category: string; status: 'pending'|'uploading'|'done'|'duplicate'|'error'; message: string }

@Component({selector:'app-icon-library', imports:[FormsModule], templateUrl:'./icon-library.html', styleUrl:'./icon-library.scss'})
export class IconLibrary {
  private readonly api = inject(IconLibraryApi);
  private readonly destroyRef = inject(DestroyRef);
  readonly categories = ICON_CATEGORIES;
  readonly result = signal<IconPage>({items:[],total:0,page:1,pageSize:60,hasMore:false,canUpload:false,canManage:false});
  readonly loading = signal(false);
  readonly busy = signal(false);
  readonly message = signal('');
  readonly error = signal('');
  readonly selected = signal<ReferenceIcon|null>(null);
  readonly usages = signal<IconUsages|null>(null);
  readonly usagesLoading = signal(false);
  readonly usagesError = signal('');
  readonly confirmingDelete = signal(false);
  readonly importing = signal(false);
  readonly queue = signal<ImportRow[]>([]);
  readonly completed = computed(()=>this.queue().filter(r=>['done','duplicate','error'].includes(r.status)).length);
  readonly pages = computed(()=>Math.max(1,Math.ceil(this.result().total/this.result().pageSize)));
  query = ''; category = ''; batchCategory = 'spell'; name = ''; editCategory = 'spell';
  private listGeneration = 0;
  private detailGeneration = 0;

  constructor() { this.load(); }
  categoryName(id: string): string { return this.categories.find(c=>c.id===id)?.name ?? id; }
  dirty(): boolean { const item=this.selected();return !!item && (this.name!==item.name || this.editCategory!==item.category); }
  canDiscard(): boolean {
    if(this.busy()) { this.error.set('Attendez la fin de l’opération en cours.');return false; }
    if(this.dirty()) { this.error.set('Enregistrez ou annulez les modifications de l’icône avant de continuer.');return false; }
    if(this.queue().some(r=>r.status==='pending')) { this.error.set('Importez les fichiers en attente ou fermez le panneau d’import avant de continuer.');return false; }
    return true;
  }
  load(page=1): void {
    if(!this.canDiscard()) return;
    const generation=++this.listGeneration;
    ++this.detailGeneration;this.selected.set(null);this.usages.set(null);this.confirmingDelete.set(false);
    this.loading.set(true);this.error.set('');
    this.api.list(this.query.trim(),this.category,page).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: result=>{
        if(generation!==this.listGeneration)return;
        this.result.set(result);this.loading.set(false);
        if(result.page>1 && !result.items.length) this.load(Math.max(1,Math.ceil(result.total/result.pageSize)));
      },
      error:()=>{if(generation!==this.listGeneration)return;this.loading.set(false);this.error.set('Chargement impossible. Réessayez la recherche.');},
    });
  }
  select(item:ReferenceIcon):void {
    if(this.importing()||!this.canDiscard())return;
    this.selected.set(item);this.name=item.name;this.editCategory=item.category;this.confirmingDelete.set(false);this.error.set('');this.message.set('');this.loadUsages();
  }
  loadUsages():void {
    const item=this.selected();if(!item)return;
    const generation=++this.detailGeneration;this.usages.set(null);this.usagesLoading.set(true);this.usagesError.set('');
    this.api.usages(item.id).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next:result=>{if(generation!==this.detailGeneration)return;this.usages.set(result);this.usagesLoading.set(false);},
      error:()=>{if(generation!==this.detailGeneration)return;this.usagesLoading.set(false);this.usagesError.set('Impossible de consulter les utilisations.');},
    });
  }
  cancel():void {const item=this.selected();if(!item||this.busy())return;this.name=item.name;this.editCategory=item.category;this.confirmingDelete.set(false);this.error.set('');}
  save():void {
    const item=this.selected();if(!item||this.busy()||!this.result().canManage||!this.name.trim())return;
    this.busy.set(true);this.error.set('');
    this.api.update(item.id,this.name.trim(),this.editCategory).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next:()=>{this.busy.set(false);this.selected.set(null);this.message.set('Nom et catégorie enregistrés.');this.load(this.result().page);},
      error:e=>{this.busy.set(false);this.error.set(e.error?.message??'Modification impossible.');},
    });
  }
  remove():void {
    const item=this.selected();if(!item||this.busy()||this.dirty()||!this.confirmingDelete()||!this.result().canManage||this.usages()?.total!==0)return;
    this.busy.set(true);this.error.set('');
    this.api.remove(item.id).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next:()=>{this.busy.set(false);this.selected.set(null);this.message.set('Icône supprimée de la bibliothèque.');this.load(this.result().page);},
      error:e=>{this.busy.set(false);this.confirmingDelete.set(false);this.error.set(e.error?.message??'Suppression impossible.');if(e.status===409)this.loadUsages();},
    });
  }
  openImport():void {if(!this.canDiscard()||!this.result().canUpload)return;++this.detailGeneration;this.selected.set(null);this.importing.set(true);this.queue.set([]);this.message.set('');}
  closeImport():void {if(this.busy())return;this.queue.set([]);this.importing.set(false);this.error.set('');}
  filesChanged(event:Event):void {
    if(this.busy())return;
    const input=event.target as HTMLInputElement;
    const rows=Array.from(input.files??[]).map(file=>({file,name:file.name.replace(/\.[^.]+$/,'').slice(0,150),category:this.batchCategory,status:'pending' as const,message:''}));
    this.queue.update(queue=>[...queue,...rows]);input.value='';
  }
  changeRow(index:number,change:Partial<ImportRow>):void {if(!this.busy())this.queue.update(rows=>rows.map((r,i)=>i===index?{...r,...change}:r));}
  applyCategory():void {if(!this.busy())this.queue.update(rows=>rows.map(r=>['pending','error'].includes(r.status)?{...r,category:this.batchCategory}:r));}
  dropRow(index:number):void {if(!this.busy())this.queue.update(rows=>rows.filter((_,i)=>i!==index));}
  hasPending():boolean {return this.queue().some(r=>r.status==='pending'||r.status==='error');}
  upload():void {
    if(this.busy()||!this.result().canUpload)return;
    const indexes=this.queue().map((r,i)=>['pending','error'].includes(r.status)?i:-1).filter(i=>i>=0);
    if(!indexes.length)return;
    this.busy.set(true);this.error.set('');
    from(indexes).pipe(concatMap(index=>{
      const row=this.queue()[index];
      const update=(status:ImportRow['status'],message:string)=>this.queue.update(rows=>rows.map((r,i)=>i===index?{...r,status,message}:r));
      if(!row.name.trim()||row.file.size>2*1024*1024){update('error',!row.name.trim()?'Nom requis.':'Image limitée à 2 Mo.');return of(null);}
      update('uploading','Import en cours…');
      return this.api.upload(row.file,row.name.trim(),row.category).pipe(
        tap(result=>update(result.duplicate?'duplicate':'done',result.duplicate?`Déjà présente : ${result.item.name}`:'Importée')),
        catchError(error=>{update('error',error.error?.message??'Import impossible. Réessayez.');return of(null);}),
      );
    }),takeUntilDestroyed(this.destroyRef)).subscribe({complete:()=>{
      this.busy.set(false);this.message.set('Import terminé. Le résultat de chaque fichier est indiqué ci-dessous.');this.load(1);
    }});
  }
}
