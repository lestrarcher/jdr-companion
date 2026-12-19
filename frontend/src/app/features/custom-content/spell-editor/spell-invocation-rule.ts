import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { Component, computed, DestroyRef, effect, inject, input, output, signal, untracked } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { finalize, Subscription } from 'rxjs';
import type { Spell } from '@core/models/spell.model';
import type { InvocationRuleOption, SpellInvocationConfiguration, SpellInvocationRule } from '@core/models/spell-invocation.model';
import { CREATURE_TYPES } from '../../dnd-reference/components/beast-feature-manager/creature-types';

const FP = ['0','1/8','1/4','1/2',...Array.from({length:30},(_,index)=>String(index+1))];
type OptionDraft = Omit<InvocationRuleOption,'requiredSubtypes'|'referenceSlugs'> & {requiredSubtypesText:string; referenceSlugsText:string};
type RuleDraft = Omit<SpellInvocationRule,'options'> & {options:OptionDraft[]};

const blankOption = (key:string):OptionDraft => ({key,label:'',quantity:1,maximumChallengeRating:null,challengeRatingPerLevel:0,
  creatureTypes:[],requiredSubtypesText:'',referenceSlugsText:''});
const blank = (concentration:boolean):RuleDraft => ({kind:'summon',selectionMode:'player',durationMinutes:null,
  concentrationEnd:concentration?'manual':'none',zeroHp:'manual',quantityTiers:[],options:[blankOption('option-1')]});
const list = (text:string) => text.split(/[\s,;]+/).filter(Boolean);
const serialize = (draft:RuleDraft|null):SpellInvocationRule|null => draft === null ? null : ({
  ...draft,options:draft.options.map(({requiredSubtypesText,referenceSlugsText,...option})=>({
    ...option,requiredSubtypes:list(requiredSubtypesText),referenceSlugs:list(referenceSlugsText),
  })),
});
const toDraft = (rule:SpellInvocationRule|null):RuleDraft|null => rule === null ? null : ({
  ...structuredClone(rule),options:rule.options.map(({requiredSubtypes,referenceSlugs,...option})=>({
    ...structuredClone(option),requiredSubtypesText:requiredSubtypes.join(', '),referenceSlugsText:referenceSlugs.join(', '),
  })),
});

@Component({
  selector:'app-spell-invocation-rule',
  standalone:true,
  imports:[FormsModule],
  templateUrl:'./spell-invocation-rule.html',
  styleUrl:'./spell-invocation-rule.scss',
})
export class SpellInvocationRuleEditor {
  readonly spell = input.required<Spell>();
  readonly scope = input.required<'official'|'custom'>();
  readonly disabled = input(false);
  readonly blocked = input(false);
  readonly unsavedSpell = input(false);
  readonly busyChange = output<boolean>();
  readonly saved = output<boolean>();
  private readonly http = inject(HttpClient);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly configuration = signal<SpellInvocationConfiguration|null>(null);
  protected readonly loading = signal(false);
  protected readonly saving = signal(false);
  protected readonly error = signal('');
  protected readonly message = signal('');
  protected readonly confirmRemove = signal(false);
  protected readonly creatureTypes = CREATURE_TYPES;
  protected readonly challengeRatings = FP;
  protected draft:RuleDraft|null = null;
  private baseline = 'null';
  private loadRequest?:Subscription;
  private generation = 0;
  private readonly identity = computed(()=>this.scope()+':'+this.spell().id);

  constructor() {
    effect(onCleanup=>{
      this.identity();
      untracked(()=>this.load(this.spell().id,this.scope()));
      onCleanup(()=>{++this.generation;this.loadRequest?.unsubscribe();});
    });
  }
  private endpoint(id=this.spell().id,scope=this.scope()) { return `/api/reference/${scope}/spells/${id}/invocation-rule`; }
  private load(id:number,scope:'official'|'custom'):void {
    const generation=++this.generation;
    this.loadRequest?.unsubscribe(); this.loading.set(true); this.configuration.set(null); this.draft=null;
    this.error.set(''); this.message.set(''); this.confirmRemove.set(false); this.baseline='null';
    this.loadRequest=this.http.get<SpellInvocationConfiguration>(this.endpoint(id,scope))
      .pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
        next:value=>{if(generation===this.generation){this.adopt(value);this.loading.set(false);}},
        error:error=>{if(generation===this.generation){this.loading.set(false);this.fail(error);}},
      });
  }
  protected refresh():void {
    if (this.canDiscard()) this.load(this.spell().id,this.scope());
  }
  private adopt(value:SpellInvocationConfiguration):void {
    this.configuration.set(value);
    this.draft=toDraft(value.rule); this.baseline=JSON.stringify(serialize(this.draft));
  }
  protected writable():boolean {
    return !!this.configuration()?.editable && !this.disabled() && !this.blocked() && !this.unsavedSpell() && !this.saving() && !this.loading();
  }
  protected dirty():boolean { return JSON.stringify(serialize(this.draft))!==this.baseline; }
  canDiscard():boolean { return !this.saving() && (!this.dirty() || window.confirm('Abandonner la modification de la règle d’invocation ?')); }
  protected configure():void {
    if (this.writable() && !this.draft) this.draft=blank(this.configuration()!.concentration);
  }
  protected addOption():void {
    if(!this.writable() || !this.draft || this.draft.options.length>=16) return;
    let index=1; while(this.draft.options.some(option=>option.key===`option-${index}`)) ++index;
    this.draft.options.push(blankOption(`option-${index}`));
  }
  protected removeOption(index:number):void {
    if(this.writable() && this.draft && this.draft.options.length>1) this.draft.options.splice(index,1);
  }
  protected setType(option:OptionDraft,type:string,checked:boolean):void {
    if(!this.writable())return;
    option.creatureTypes=checked?[...new Set([...option.creatureTypes,type])]:option.creatureTypes.filter(value=>value!==type);
  }
  protected addTier():void {
    const config=this.configuration();
    if(!this.writable() || !this.draft || !config)return;
    const available=Array.from({length:9-config.baseLevel},(_,index)=>config.baseLevel+index+1)
      .find(level=>!this.draft!.quantityTiers.some(tier=>tier.level===level));
    if(available!==undefined)this.draft.quantityTiers.push({level:available,multiplier:2});
  }
  protected removeTier(index:number):void { if(this.writable()&&this.draft)this.draft.quantityTiers.splice(index,1); }
  protected save(remove=false):void {
    const config=this.configuration();
    if(!config || !this.writable() || (!remove&&!this.dirty()))return;
    this.saving.set(true);this.busyChange.emit(true);this.error.set('');this.message.set('');this.confirmRemove.set(false);
    const generation=this.generation;
    this.http.put<SpellInvocationConfiguration>(this.endpoint(),{expectedFingerprint:config.fingerprint,rule:remove?null:serialize(this.draft)})
      .pipe(takeUntilDestroyed(this.destroyRef),finalize(()=>{this.saving.set(false);this.busyChange.emit(false);}))
      .subscribe({
        next:value=>{if(generation!==this.generation)return;this.adopt(value);this.saved.emit(value.rule!==null);this.message.set(value.rule?'Règle enregistrée.':'Règle retirée.');},
        error:error=>{if(generation===this.generation)this.fail(error);},
      });
  }
  private fail(error:HttpErrorResponse):void {
    this.error.set(error.status===409?'Configuration modifiée ailleurs. Rechargez la règle avant de réessayer.':
      typeof error.error?.message==='string'?error.error.message:'Impossible de récupérer ou d’enregistrer la règle.');
  }
}
