import { DestroyRef, Component, inject, input, output, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { Subject, timer, of, switchMap, catchError } from 'rxjs';
import { HttpClient } from '@angular/common/http';
import { FormsModule } from '@angular/forms';
import { MagicItemApiService, MagicItemSpellGrantPayload, MagicItemSpellGrantResponse, SpellOption } from '../../../../../core/services/magic-item-api.service';
import { ItemConfiguration, itemEndpoint } from '../../item-configuration';
type Draft = MagicItemSpellGrantPayload & {spellName: string; spellLevel: number};
@Component({selector:'app-item-spells', standalone:true, imports:[FormsModule], templateUrl:'./item-spells.html', styleUrl:'./item-spells.scss'})
export class ItemSpells {
  private readonly http = inject(HttpClient);
  private readonly api = inject(MagicItemApiService);
  readonly item = input.required<ItemConfiguration>();
  readonly grants = input.required<MagicItemSpellGrantResponse[]>();
  readonly saved = output<{id:number; spellGrants:MagicItemSpellGrantResponse[]}>();
  protected draft: Draft[] = [];
  protected options = signal<SpellOption[]>([]);
  protected query = '';
  protected busy = signal(false);
  protected error = signal('');
  private readonly searches = new Subject<string>();
  constructor() {
    this.searches.pipe(switchMap(q => q.trim() ? timer(300).pipe(
      switchMap(() => this.api.searchSpells(q)),
      catchError(() => { this.error.set('Recherche impossible.'); return of([] as SpellOption[]); })
    ) : of([] as SpellOption[])), takeUntilDestroyed(inject(DestroyRef))).subscribe(rows => this.options.set(rows.filter(s => s.origin === 'OFFICIAL' || (this.item().campaignId != null && s.origin === 'CUSTOM'))));
  }
  protected labels: Record<string,string> = {possession:'Possession',equipped:'Équipement',attuned:'Harmonisation',charges:'Charges',limited:'Utilisations limitées',dawn:'À l’aube','short-rest':'Repos court','long-rest':'Repos long',manual:'Manuelle'};
  protected begin(dialog:HTMLDialogElement):void { this.draft=this.grants().map(g=>({...g})); this.search(''); this.error.set(''); dialog.showModal(); }
  protected search(q:string):void { this.query=q; this.options.set([]); this.searches.next(q); }
  protected add(s:SpellOption):void { if(this.draft.some(g=>g.spellId===s.id)) return; const g:Draft={spellId:s.id,spellName:s.name,spellLevel:s.level,activation:this.item().requiresAttunement?'attuned':'possession',costMode:this.item().maximumCharges?'charges':'limited',cost:1,castingLevel:s.level,maxCastingLevel:null,usesPerReset:null,resetTrigger:null}; this.mode(g); this.draft.push(g); this.search(''); }
  protected mode(g:Draft):void { if(g.costMode==='charges'){g.usesPerReset=null;g.resetTrigger=null;}else{g.usesPerReset=g.usesPerReset??1;g.resetTrigger=g.resetTrigger??'dawn';g.maxCastingLevel=null;} }
  protected remove(i:number):void {this.draft.splice(i,1);}
  protected save(dialog:HTMLDialogElement):void { if(this.busy()) return; this.busy.set(true);this.error.set(''); const spellGrants=this.draft.map(({spellId,activation,costMode,cost,usesPerReset,resetTrigger,castingLevel,maxCastingLevel,fixedSaveDc})=>({spellId,activation,costMode,cost,usesPerReset,resetTrigger,castingLevel,maxCastingLevel,fixedSaveDc:fixedSaveDc??null})); this.http.put<{id:number;spellGrants:MagicItemSpellGrantResponse[]} | {item:{id:number;spellGrants:MagicItemSpellGrantResponse[]}}>(`${itemEndpoint(this.item())}/spell-grants`,{spellGrants}).subscribe({next:r=>{this.saved.emit('item' in r ? r.item : r);this.busy.set(false);dialog.close();},error:e=>{this.busy.set(false);this.error.set(typeof e.error?.message==='string'?e.error.message:'Enregistrement impossible.');}}); }
}
