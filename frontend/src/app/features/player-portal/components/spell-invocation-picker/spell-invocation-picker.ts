import { Component, computed, DestroyRef, effect, inject, input, signal, untracked } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { Subscription } from 'rxjs';
import { PlayerSpellApiService } from '@core/services/player-spell-api.service';
import type { InvocationReference, SpellInvocationCastChoice, SpellInvocationIntent, SpellInvocationPreview } from '@core/models/spell-invocation.model';
import { creatureTerm } from '../../../../shared/components/controlled-creatures/creature-stat-lines';
import { hitDiceBounds } from '../../../../shared/components/controlled-creatures/controlled-creature-draft';

@Component({
  selector:'app-spell-invocation-picker',
  templateUrl:'./spell-invocation-picker.html',
  styleUrl:'./spell-invocation-picker.scss',
})
export class SpellInvocationPicker {
  readonly token = input.required<string>();
  readonly intent = input.required<SpellInvocationIntent>();
  readonly locked = input(false);
  private readonly api = inject(PlayerSpellApiService);
  private readonly destroyRef = inject(DestroyRef);
  private subscription?: Subscription;
  private generation = 0;
  readonly loadedKey = signal('');
  protected readonly preview = signal<SpellInvocationPreview|null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal('');
  protected readonly selectedKey = signal('');
  protected readonly counts = signal<Record<number,number>>({});
  protected readonly rolls = signal<Record<number,string>>({});
  protected readonly filter = signal('');
  protected readonly fpFilter = signal('');
  protected readonly challengeRatings = computed(() => [...new Set((this.option()?.references ?? []).flatMap(ref => ref.challengeRating === null ? [] : [ref.challengeRating]))]);
  protected readonly diceBounds = hitDiceBounds;
  protected readonly damageLabel = creatureTerm;
  private readonly key = computed(()=>JSON.stringify([this.token(),this.intent()]));
  protected readonly option = computed(()=>this.preview()?.options.find(option=>option.key===this.selectedKey()));
  protected readonly total = computed(()=>(this.option()?.references ?? []).reduce((total,ref)=>total+(this.counts()[ref.id] ?? 0)*(ref.selectionCost ?? 1),0));
  protected readonly validQuantity = computed(()=>{
    const option=this.option(), total=this.total();
    if (option?.action === 'skip') return total === 0;
    return !!option && total>0 && (option.quantityMode && option.quantityMode !== 'exact' ? total<=option.quantity : total===option.quantity);
  });
  protected readonly visible = computed(()=>{
    const text=this.filter().trim().toLocaleLowerCase('fr');
    const fp = this.fpFilter();
    return (this.option()?.references ?? []).filter(ref => this.counts()[ref.id] > 0 ||
      ((!fp || ref.challengeRating === fp) && (!text || ref.name.toLocaleLowerCase('fr').includes(text))));
  });

  readonly choice = computed<SpellInvocationCastChoice|null>(()=>{
    const preview=this.preview(), option=this.option();
    if(!preview?.canChoose || !option || this.loadedKey()!==this.key() || !this.validQuantity()) return null;
    if (option.action === 'skip') return {fingerprint:preview.fingerprint,selection:{optionKey:option.key,entries:[]}};
    if (option.action === 'renew') return {fingerprint:preview.fingerprint,selection:{optionKey:option.key,entries:[],
      creatureIds:option.references.filter(ref=>(this.counts()[ref.id] ?? 0)>0).map(ref=>ref.id).sort((a,b)=>a-b)}};
    const entries=[];
    for(const ref of option.references) {
      const quantity=this.counts()[ref.id] ?? 0;
      if(!quantity) continue;
      const raw=(this.rolls()[ref.id] ?? '').trim();
      const bounds=hitDiceBounds(ref.hitDice);
      if(!raw) { entries.push({referenceId:ref.id,quantity});continue; }
      if(!bounds || !/^\d+(?:[\s,;]+\d+)*$/.test(raw)) return null;
      const rolledHitPoints=raw.split(/[\s,;]+/).map(Number);
      if(rolledHitPoints.length!==quantity || rolledHitPoints.some(value=>!Number.isInteger(value)||value<bounds.min||value>bounds.max)) return null;
      entries.push({referenceId:ref.id,quantity,rolledHitPoints});
    }
    return {fingerprint:preview.fingerprint,selection:{optionKey:option.key,entries}};
  });

  constructor() {
    effect(onCleanup=>{
      const key=this.key();
      untracked(()=>this.load(key));
      onCleanup(()=>{++this.generation;this.subscription?.unsubscribe();});
    });
  }

  private load(key:string):void {
    const generation=++this.generation;
    this.subscription?.unsubscribe();this.loading.set(true);this.error.set('');
    this.preview.set(null);this.loadedKey.set('');this.selectedKey.set('');this.counts.set({});this.rolls.set({});this.filter.set('');this.fpFilter.set('');
    this.subscription=this.api.invocationOptions(this.token(),this.intent()).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next:preview=>{
        if(generation!==this.generation)return;
        this.preview.set(preview);this.loadedKey.set(key);this.loading.set(false);
        if(preview.options.length===1) this.selectedKey.set(preview.options[0].key);
      },
      error:()=>{if(generation===this.generation){this.loading.set(false);this.error.set('Impossible de charger les choix d’invocation. Vérifiez le sort, puis réessayez.');}},
    });
  }
  protected optionLabel(option: SpellInvocationPreview['options'][number]): string {
    if (option.action === 'skip') return option.label;
    const type = option.quantityMode === 'budget' ? 'points max.' : option.quantityMode === 'up-to' ? 'créature(s) max.' : 'créature(s)';
    const quantity = option.label + ' · ' + option.quantity + ' ' + type;
    if (option.action === 'renew') return quantity;
    return quantity + ' · ' + (option.profileMode === 'spirit' ? 'Esprit évolutif' : 'FP ' + (option.maximumChallengeRating ?? 'libre'));
  }
  protected imageFailed(event: Event): void {
    const image = event.target as HTMLImageElement;
    if (!image.src.endsWith('/assets/beast-placeholder.svg')) image.src = '/assets/beast-placeholder.svg';
  }
  protected retry():void { if(!this.locked())this.load(this.key()); }
  protected select(key:string):void {
    if(this.locked() || !this.preview()?.options.some(option=>option.key===key))return;
    if(this.selectedKey()===key)return;
    this.selectedKey.set(key);this.counts.set({});this.rolls.set({});this.filter.set('');this.fpFilter.set('');
  }
  protected maximum(ref:InvocationReference):number {
    const available = Math.max(0, Math.floor(((this.option()?.quantity ?? 0)-this.total())/(ref.selectionCost ?? 1))+(this.counts()[ref.id] ?? 0));
    return this.option()?.action === 'renew' ? Math.min(1,available) : available;
  }
  protected changeQuantity(ref:InvocationReference,input:HTMLInputElement):void {
    this.setQuantity(ref,input.value.trim()===''?0:input.valueAsNumber);
    input.value=String(this.counts()[ref.id] ?? 0);
  }
  protected setQuantity(ref:InvocationReference,value:number):void {
    if(this.locked())return;
    if(!Number.isInteger(value)||value<0||value>this.maximum(ref))return;
    this.counts.update(counts=>({...counts,[ref.id]:value}));
    this.rolls.update(rolls=>({...rolls,[ref.id]:''}));
  }
  protected setRoll(ref:InvocationReference,value:string):void {
    if(!this.locked())this.rolls.update(rolls=>({...rolls,[ref.id]:value}));
  }
}
