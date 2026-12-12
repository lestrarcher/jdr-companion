import { Component, DestroyRef, inject, input, OnInit, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { ReferenceFeatureEditorApiService, FeatureTemporaryEffectResponse } from '@core/services/reference-feature-editor-api.service';

@Component({selector: 'app-feature-temporary-effects', standalone: true, imports: [FormsModule], templateUrl: './feature-temporary-effects.html', styleUrl: './feature-temporary-effects.scss'})
export class FeatureTemporaryEffects implements OnInit {
  readonly featureId = input.required<number>();
  readonly featureName = input.required<string>();
  readonly readOnly = input(false);
  private readonly api = inject(ReferenceFeatureEditorApiService);
  private readonly destroyRef = inject(DestroyRef);
  readonly busy = signal(false);
  readonly message = signal('');
  readonly error = signal('');
  readonly loaded = signal(false);
  editable = false;
  version = 0;
  enabled = false;
  name = '';
  duration = '1 minute';
  group = '';
  policy = 'reject';
  shortRest = true;
  longRest = true;
  uses = 'proficiency-bonus';
  classSlug = '';
  unlimitedAtLevel = 20;
  equipment: string[] = [];
  manual = '';
  benefits = '';
  modifiers: Record<string, any>[] = [];
  private original: Record<string, unknown> = {};
  readonly equipmentOptions = [{key:'no-armor',label:'Sans armure'},{key:'no-medium-heavy-armor',label:'Sans armure intermédiaire ou lourde'},{key:'no-shield',label:'Sans bouclier'}];
  readonly types = ['armor-class-formula','armor-class-bonus','walking-speed-bonus','reach-bonus','minimum-size','weapon-damage-bonus','damage-resistance','damage-immunity','damage-vulnerability','restriction','skill-advantage','skill-disadvantage','skill-bonus','ability-check-advantage','ability-check-disadvantage','ability-check-bonus','saving-throw-advantage','saving-throw-disadvantage','saving-throw-bonus'];
  newType = 'armor-class-bonus';
  readonly labels: Record<string,string> = Object.fromEntries(this.types.map((t,i)=>[t,['Formule de CA','Bonus de CA','Bonus de déplacement','Bonus d’allonge','Taille minimale','Bonus de dégâts d’arme','Résistance','Immunité','Vulnérabilité','Restriction','Avantage de compétence','Désavantage de compétence','Bonus de compétence','Avantage de caractéristique','Désavantage de caractéristique','Bonus de caractéristique','Avantage de sauvegarde','Désavantage de sauvegarde','Bonus de sauvegarde'][i]]));
  readonly abilities = ['strength','dexterity','constitution','intelligence','wisdom','charisma'];
  readonly abilityLabels = ['Force','Dextérité','Constitution','Intelligence','Sagesse','Charisme'];
  readonly skills = ['acrobatics','animal-handling','arcana','athletics','deception','history','insight','intimidation','investigation','medicine','nature','perception','performance','persuasion','religion','sleight-of-hand','stealth','survival'];
  readonly skillLabels = ['Acrobaties','Dressage','Arcanes','Athlétisme','Tromperie','Histoire','Intuition','Intimidation','Investigation','Médecine','Nature','Perception','Représentation','Persuasion','Religion','Escamotage','Discrétion','Survie'];
  readonly damages = ['acid','bludgeoning','cold','fire','force','lightning','necrotic','piercing','poison','psychic','radiant','slashing','thunder'];
  readonly damageLabels = ['Acide','Contondant','Froid','Feu','Force','Foudre','Nécrotique','Perforant','Poison','Psychique','Radiant','Tranchant','Tonnerre'];
  scopes(m: Record<string,any>): string[] { const t=m['type']; return t.startsWith('damage-')?this.damages:t.startsWith('skill-')?this.skills:t.startsWith('ability-check-')||t.startsWith('saving-throw-')?this.abilities:t==='minimum-size'?['tiny','small','medium','large','huge','gargantuan']:t==='restriction'?['spellcasting','concentration']:t==='weapon-damage-bonus'?['melee:strength','thrown:strength']:[]; }
  scopeLabel(v:string):string { return this.damageLabels[this.damages.indexOf(v)] ?? this.skillLabels[this.skills.indexOf(v)] ?? this.abilityLabels[this.abilities.indexOf(v)] ?? ({tiny:'TP',small:'P',medium:'M',large:'G',huge:'TG',gargantuan:'Gigantesque',spellcasting:'Incantation',concentration:'Concentration','melee:strength':'Mêlée (Force)','thrown:strength':'Lancer (Force)'} as Record<string,string>)[v] ?? v; }
  dynamic(m:Record<string,any>, enabled:boolean) { if(enabled){delete m['value'];m['ability']='intelligence';m['minimum']=1;}else{delete m['ability'];delete m['minimum'];m['value']=1;} }
  addCondition(m:Record<string,any>) { (m['conditions'] ??= []).push('no-heavy-armor'); }
  toggleScaling(m:Record<string,any>, enabled:boolean) { if(enabled)m['classScaling']={class:'barbarian',steps:[{level:1,value:m['value']??2}]};else delete m['classScaling']; }
  ngOnInit() { this.load(); }
  load() {
    this.busy.set(true); this.error.set(''); this.message.set('');
    this.api.getTemporaryEffect(this.featureId()).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({next: r => {this.apply(r); this.busy.set(false);}, error: e => {this.busy.set(false); this.error.set(e.error?.detail ?? e.error?.message ?? 'Chargement impossible.');}});
  }
  private apply(r: FeatureTemporaryEffectResponse) {
    this.original = r.definition ?? {};
    const d = this.original;
    const a = (d['activation'] ?? {}) as Record<string, unknown>;
    this.version = r.version; this.editable = r.editable; this.enabled = r.enabled;
    this.name = String(d['name'] ?? this.featureName()); this.duration = String(d['durationLabel'] ?? '1 minute');
    this.group = String(d['stackingGroup'] ?? `feature-${this.featureId()}`); this.policy = String(d['stackingPolicy'] ?? 'reject');
    this.shortRest = Boolean(d['endOnShortRest'] ?? true); this.longRest = Boolean(d['endOnLongRest'] ?? true);
    this.uses = String(a['uses'] ?? 'proficiency-bonus'); this.classSlug = String(a['classSlug'] ?? ''); this.unlimitedAtLevel = Number(a['unlimitedAtLevel'] ?? 20);
    this.equipment = [...(d['equipmentConditions'] as string[] ?? [])];
    this.manual = (d['manualEndConditions'] as string[] ?? []).join('\n'); this.benefits = (d['informationalBenefits'] as string[] ?? []).join('\n');
    this.modifiers = (d['modifiers'] as Record<string, unknown>[] ?? []).map(m => structuredClone(m));
    this.loaded.set(true);
  }
  toggleEquipment(key: string, checked: boolean) { this.equipment = checked ? [...this.equipment,key] : this.equipment.filter(k=>k!==key); }
  addModifier() {
    const type = this.newType; const m: Record<string, unknown> = {key:`modifier-${Date.now()}`,type};
    if (type === 'armor-class-formula') m['formula'] = {key:'temporary-armor',label:'Armure temporaire',type:'formula',value:13,dexterity:'full',conditions:['no-armor']};
    else if (type.startsWith('damage-')) m['scope']='fire';
    else if (type==='minimum-size') m['scope']='large';
    else if (type==='restriction') m['scope']='spellcasting';
    else if (type==='weapon-damage-bonus') {m['scope']='melee:strength';m['value']=2;}
    else if (type.startsWith('skill-') || type.startsWith('ability-check-') || type.startsWith('saving-throw-')) {m['scope']=type.startsWith('skill-')?'acrobatics':'strength';if(type.endsWith('-bonus'))m['value']=1;}
    else m['value']=1;
    this.modifiers.push(m);
  }
  save() {
    if (!this.loaded() || this.busy() || !this.editable || this.readOnly()) return;
    this.error.set(''); this.message.set('');
    const modifiers = this.modifiers;
    const lines=(s:string)=>s.split('\n').map(v=>v.trim()).filter(Boolean);
    const activation={type:'bonus_action',uses:this.uses,recharge:'long-rest',...(this.uses==='resource' && this.classSlug.trim()?{classSlug:this.classSlug.trim(),unlimitedAtLevel:this.unlimitedAtLevel}:{})};
    const definition={...this.original,name:this.name,durationLabel:this.duration,stackingGroup:this.group,stackingPolicy:this.policy,endOnShortRest:this.shortRest,endOnLongRest:this.longRest,equipmentConditions:this.equipment,activation,manualEndConditions:lines(this.manual),informationalBenefits:lines(this.benefits),modifiers};
    this.busy.set(true);
    this.api.saveTemporaryEffect(this.featureId(),{expectedVersion:this.version,enabled:this.enabled,definition}).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({next:r=>{this.apply(r);this.busy.set(false);this.message.set('Nouvelle version enregistrée.');},error:e=>{this.busy.set(false);this.error.set(e.error?.detail ?? e.error?.message ?? 'Enregistrement impossible.');}});
  }
}
