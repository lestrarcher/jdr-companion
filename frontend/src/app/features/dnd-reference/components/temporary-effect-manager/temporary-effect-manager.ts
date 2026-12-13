import { EffectVisual, ReferenceIcon, ReferenceIconPicker } from '../../../../shared/components/reference-icon-picker/reference-icon-picker';
import { Component, computed, inject, signal, DestroyRef } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { REFERENCE_VIEW_ORIGIN } from '@core/services/reference-editor-context';

import { EffectEntry, EffectDefinition } from './effect-editor.model';
import { TemporaryEffectApi } from './temporary-effect-api.service';
import { EffectGeneral } from './tabs/general';
import { EffectActivation } from './tabs/activation';
import { EffectConditions } from './tabs/conditions';
import { EffectDuration } from './tabs/duration';
import { EffectModifiers } from './tabs/modifiers';
interface AssociationSpell { id:number; name:string; level:number; edition:string; importKey:string|null; castingTime:string; range:string; duration:string; concentration:boolean; targetType:string|null; multipleTargets:boolean; multipleTargetsProgression:string|null; multipleTargetsThreshold:number|null; }
@Component({ selector: 'app-temporary-effect-manager', standalone: true, imports: [ReferenceIconPicker, EffectGeneral, EffectActivation, EffectConditions, EffectDuration, EffectModifiers],
  templateUrl: './temporary-effect-manager.html', styleUrl: './temporary-effect-manager.scss' })
export class TemporaryEffectManager {
  private readonly http = inject(HttpClient);
  private readonly effectApi = inject(TemporaryEffectApi);
  private readonly destroyRef = inject(DestroyRef);
  protected readonly scope = inject(REFERENCE_VIEW_ORIGIN) === 'OFFICIAL' ? 'official' : 'custom';
  protected readonly canEdit = signal(false);
  protected readonly featureNames = signal<Record<string,string>>({});
  protected readonly items = signal<EffectEntry[]>([]);
  protected readonly query = signal('');
  protected readonly filter = signal('all');
  protected readonly selectedKey = signal<string | null>(null);
  protected readonly loading = signal(false);
  protected readonly error = signal(false);
  protected readonly filtered = computed(() => this.items().filter(item =>
    (this.filter() === 'all' || item.sourceType === this.filter()) &&
    `${item.definition.name} ${item.sourceName}`.toLocaleLowerCase().includes(this.query().trim().toLocaleLowerCase())));
  protected readonly selected = computed(() => this.items().find(item => item.key === this.selectedKey()) ?? this.items()[0] ?? null);
  protected readonly tab=signal('general');
  protected readonly draft=signal<EffectEntry|null>(null);
  protected readonly dirty=computed(()=>!!this.draft() && JSON.stringify(this.draft())!==JSON.stringify(this.selected()));
  protected readonly descriptionInvalid=computed(()=>(this.draft()?.definition.informationalBenefits ?? []).reduce((n,t)=>n+Array.from(t).length,0)>5000);
  protected readonly saving=signal(false);
  protected readonly message=signal('');
  protected readonly creation=signal<{copy?:EffectEntry}|null>(null);
  protected readonly creationName=signal('');
  protected cancelCreation(){if(!this.saving()){this.creation.set(null);this.message.set('');}}
  protected readonly editable=computed(()=>this.canEdit() && (this.draft()?.sourceType==='feature' || this.scope==='official' && this.draft()?.sourceType==='spell' || this.draft()?.sourceType==='standalone' && !this.draft()?.hasLinkedHistory) && !this.saving() && !this.loading());
  protected readonly spellQuery=signal('');
  protected readonly spellResults=signal<AssociationSpell[]>([]);
  protected readonly associationSpell=signal<AssociationSpell|null>(null);
  protected readonly spellSearching=signal(false);
  protected readonly spellSearched=signal(false);
  protected readonly spellTotal=signal(0);
  protected readonly maximumTargets=signal(1);
  protected readonly additionalTargets=signal(0);
  protected readonly associationAllowed=computed(()=>this.scope==='official' && this.canEdit() && this.draft()?.sourceType==='standalone' && !this.dirty() && !this.saving() && !this.loading());
  protected readonly associationProblem=computed(()=>{
    const spell=this.associationSpell(); if(!spell)return 'Sélectionnez un sort.';
    if(spell.edition!=='2014'||!spell.importKey)return 'Ce sort ne possède pas une référence officielle 2014 compatible.';
    if(spell.targetType!=='creature' && spell.targetType!=='self')return 'Configurez d’abord le ciblage Créature ou Soi-même dans le référentiel des sorts.';
    if(this.items().some(i=>i.sourceType==='spell'&&i.sourceId===spell.id))return 'Ce sort possède déjà un effet associé.';
    const max=this.maximumTargets(), extra=this.additionalTargets();
    if(spell.targetType==='self')return max===1 && extra===0 ? '' : 'Un sort personnel cible uniquement son lanceur.';
    if(!Number.isInteger(max)||!Number.isInteger(extra)||max<1||extra<0||max+(9-spell.level)*extra>12)return 'Nombre de cibles invalide (12 maximum au niveau 9).';
    if(!spell.multipleTargets && max!==1)return 'Ce sort ne cible qu’une créature au niveau de base.';
    if(!spell.multipleTargets && extra>0 && (spell.multipleTargetsProgression!=='slot' || spell.multipleTargetsThreshold===null || spell.multipleTargetsThreshold>spell.level+1))return 'Configurez dans Incantation les cibles multiples par emplacement dès le niveau suivant.';
    return '';
  });
  private searchGeneration=0;
  protected resetAssociation(){this.searchGeneration++;this.spellQuery.set('');this.spellResults.set([]);this.associationSpell.set(null);this.spellSearching.set(false);this.spellSearched.set(false);this.spellTotal.set(0);this.maximumTargets.set(1);this.additionalTargets.set(0);}
  protected searchSpells(){
    if(!this.associationAllowed()||this.spellQuery().trim().length<2)return;
    const generation=++this.searchGeneration;this.spellSearching.set(true);this.spellSearched.set(false);this.spellResults.set([]);this.associationSpell.set(null);this.message.set('');
    this.http.get<{spells:AssociationSpell[];total:number}>('/api/reference/official/spells',{params:{q:this.spellQuery().trim(),pageSize:50}}).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({next:r=>{if(generation!==this.searchGeneration)return;this.spellResults.set(r.spells);this.spellTotal.set(r.total);this.spellSearching.set(false);this.spellSearched.set(true);},error:e=>{if(generation!==this.searchGeneration)return;this.spellSearching.set(false);this.message.set(e.error?.message??'Recherche des sorts impossible.');}});
  }
  protected chooseSpell(spell:AssociationSpell){this.associationSpell.set(spell);this.maximumTargets.set(1);this.additionalTargets.set(0);}
  protected associateSpell(){
    const d=this.draft(),spell=this.associationSpell();if(!d||!spell||!this.associationAllowed()||this.associationProblem())return;
    this.saving.set(true);this.message.set('');
    this.effectApi.associate(d.key,spell.id,d.version,this.maximumTargets(),this.additionalTargets()).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({next:item=>{this.items.update(items=>items.map(i=>i.key===item.key?item:i));this.draft.set(structuredClone(item));this.filter.set('all');this.resetAssociation();this.saving.set(false);this.message.set('Effet associé au sort et activé.');},error:e=>{this.saving.set(false);this.message.set(e.status===409?'La relation a changé. Rechargez la bibliothèque.':e.error?.message??'Association impossible.');}});
  }
  protected rememberFeature(f:{slug:string;name:string}){this.featureNames.update(names=>({...names,[f.slug]:f.name}));}
  protected select(item:EffectEntry){if(this.saving() || (this.dirty() && !window.confirm('Abandonner les modifications non enregistrées ?')))return;this.resetAssociation();this.creation.set(null);this.selectedKey.set(item.key);this.draft.set(structuredClone(item));this.tab.set('general');this.message.set('');}
  protected patch(change:Partial<EffectDefinition>){if(change instanceof Event)return;if(this.editable())this.draft.update(d=>d?{...d,definition:{...d.definition,...change}}:d);}
  protected setEnabled(enabled:boolean){if(this.editable() && this.draft()?.sourceType==='feature')this.draft.update(d=>d?{...d,enabled}:d);}
  protected cancel(){const item=this.selected();if(item)this.draft.set(structuredClone(item));this.message.set('');}
  protected save(){const d=this.draft();if(!d||!this.editable()||!this.dirty()||this.descriptionInvalid())return;this.saving.set(true);this.message.set('');const definition={...d.definition};
    // UI event metadata is not part of the persisted definition.
    delete definition['isTrusted'];
    if(definition.manualEndConditions)definition.manualEndConditions=definition.manualEndConditions.map(v=>v.trim()).filter(Boolean);
    this.http.put<{definition:EffectDefinition;version:number;enabled:boolean}>(d.sourceType==='spell' ? `/api/reference/official/temporary-effects/editor/${d.key}/spell` : d.sourceType==='standalone' ? `/api/reference/${this.scope}/temporary-effects/editor/${d.key}` : `/api/reference/${this.scope}/features/editor/${d.sourceId}/temporary-effect`,{expectedVersion:d.version,...(d.sourceType==='spell'?{}:{enabled:d.enabled}),definition}).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({next:r=>{const updated={...d,...r};this.items.update(items=>items.map(i=>i.key===d.key?updated:i));this.draft.set(structuredClone(updated));this.saving.set(false);this.message.set('Nouvelle version enregistrée.');},error:e=>{this.saving.set(false);this.message.set(e.error?.message??'Enregistrement impossible.');}});
  }
  protected createDraft(copy?:EffectEntry){
    if(this.saving() || this.loading() || (this.dirty() && !window.confirm('Abandonner les modifications non enregistrées ?')))return;
    this.resetAssociation();this.creation.set({copy});this.creationName.set(copy?`${copy.definition.name} (copie)`:'');this.message.set('');
  }
  protected submitCreation(){
    const creation=this.creation();const name=this.creationName().trim();
    if(!creation||!name||this.saving())return;
    const copy=creation.copy;
    this.saving.set(true);this.message.set('');
    const destination=copy?'custom':this.scope;
    this.http.post<EffectEntry>(`/api/reference/${destination}/temporary-effects/editor`,{name:name.trim(),...(copy?{duplicateKey:copy.key,expectedVersion:copy.version}:{})}).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({next:item=>{
      this.saving.set(false);this.creation.set(null);
      if(this.scope===destination){
        this.items.update(items=>[...items,item].sort((a,b)=>a.definition.name.localeCompare(b.definition.name,'fr')));
        this.creation.set(null);this.selectedKey.set(item.key);this.draft.set(structuredClone(item));this.tab.set('general');this.filter.set('all');this.query.set('');
      }
      this.message.set(destination!==this.scope?'Copie créée dans le référentiel personnalisé.':'Brouillon créé.');
    },error:e=>{this.saving.set(false);this.message.set(e.error?.message??'Création impossible.');}});
  }
  protected readonly deletion=signal<EffectEntry|null>(null);
  protected requestDeletion(item:EffectEntry){
    if(!this.canEdit()||item.sourceType!=='standalone'||item.hasLinkedHistory||this.saving()||this.loading()||this.dirty())return;
    this.message.set('');this.deletion.set(item);
  }
  protected cancelDeletion(){if(!this.saving())this.deletion.set(null);}
  protected confirmDeletion(){
    const item=this.deletion();if(!item||this.saving())return;
    this.saving.set(true);this.message.set('');
    this.http.delete(`/api/reference/${this.scope}/temporary-effects/editor/${encodeURIComponent(item.key)}`,{params:{expectedVersion:item.version}}).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({next:()=>{
      this.items.update(items=>items.filter(i=>i.key!==item.key));
      this.selectedKey.set(null);this.draft.set(null);this.deletion.set(null);this.saving.set(false);
      const next=this.filtered()[0]??this.items()[0];if(next)this.select(next);
      this.message.set('Effet supprimé.');
    },error:e=>{this.saving.set(false);this.message.set(e.error?.message??'Suppression impossible.');}});
  }
  protected chooseIcon(icon: ReferenceIcon | null): void {
    const entry = this.draft();
    if (!entry || !this.canEdit() || this.saving() || this.dirty()) return;
    this.saving.set(true); this.message.set('');
    this.http.patch<EffectVisual>(`/api/reference/${this.scope}/temporary-effects/editor/${encodeURIComponent(entry.key)}/icon`, {iconId:icon?.id ?? null, expectedIconId:entry.iconId ?? null, expectedVersion:entry.version})
      .pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
        next: visual => { this.items.update(items=>items.map(i=>i.key===entry.key?{...i,...visual}:i)); this.draft.set({...entry,...visual}); this.saving.set(false); this.message.set('Icône enregistrée. Les mécaniques sont conservées.'); },
        error: error => { this.saving.set(false); this.message.set(error.error?.message ?? 'Enregistrement de l’icône impossible.'); },
      });
  }
  constructor() { this.load(); }
  protected load(): void {
    if(this.saving() || this.loading() || this.dirty())return;
    this.loading.set(true); this.error.set(false);
    this.effectApi.library(this.scope)
      .pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
        next: result => { this.draft.set(null); this.canEdit.set(result.canEdit === true); this.featureNames.set(result.featureNames ?? {}); this.items.set([...result.items].sort((a,b) => a.definition.name.localeCompare(b.definition.name, 'fr'))); this.loading.set(false); const first=this.selected(); if(first)this.select(first); },
        error: () => { this.error.set(true); this.loading.set(false); },
      });
  }
}
