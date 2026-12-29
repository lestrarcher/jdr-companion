import type { CommonActionGrantConfiguration } from '@core/models/common-action-grant.model';
import { FeatureTemporaryEffects } from './components/feature-temporary-effects/feature-temporary-effects';
import { FeatureAffinities } from './components/feature-affinities/feature-affinities';
import { FeatureModifiers } from './components/feature-modifiers/feature-modifiers';
import { FeatureDetails } from './components/feature-details/feature-details';
import { FeatureAttacks } from './components/feature-attacks/feature-attacks';
import { FeatureSpells } from './components/feature-spells/feature-spells';
import { FeatureProficiencies } from './components/feature-proficiencies/feature-proficiencies';
import { FeatureDirectAssignments } from './components/feature-direct-assignments/feature-direct-assignments';
import { FeatureChoices } from './components/feature-choices/feature-choices';
import { FeatureProficiencyEditorApiService, ProficiencyDefinition, FeatureProficiencyRule } from '@core/services/feature-proficiency-editor-api.service';
import { CampaignApiService, CampaignApiResponse } from '@core/services/campaign-api.service';
import { CharacterApiService, CharacterApiResponse } from '@core/services/character-api.service';
import { CharacterFeatureAssignmentApiService, FeatureAssignment } from '@core/services/character-feature-assignment-api.service';
import { REFERENCE_VIEW_ORIGIN, REFERENCE_READ_ONLY, matchesReferenceOrigin } from '@core/services/reference-editor-context';
import { ReferenceFeatureEditorApiService, FeatureAttackEffect, FeatureSpellGrant, FeatureSpellGrantPayload } from '@core/services/reference-feature-editor-api.service';
import { ReferenceCatalogueEditorApiService } from '@core/services/reference-catalogue-editor-api.service';
import { Component, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { forkJoin, of, Subscription, switchMap } from 'rxjs';
import { FeatureChoiceEditorApiService, CustomChoiceRow } from '@core/services/feature-choice-editor-api.service';
import {
  CharacterFeatureApiService,
  CharacterFeatureDefinition,
  EnumChoice,
  FeatureActivationType,
  SaveFeaturePayload,
  TrackableResourceDefinition,
} from '../../../../core/services/legacy-character-feature-api.service';

interface FeatureForm {
  commonActionGrants: CommonActionGrantConfiguration | null;
  iconId: number | null;
  iconUrl: string;
  slug: string;
  name: string;
  description: string;
  activationType: FeatureActivationType;
  resourceDefinitionId: number | null;
  visible: boolean;
  custom: boolean;
}

@Component({
  selector: 'app-feature-definition-manager',
  standalone: true,
  imports: [FeatureTemporaryEffects, FormsModule, FeatureAffinities, FeatureModifiers, FeatureDetails, FeatureAttacks, FeatureSpells, FeatureProficiencies, FeatureDirectAssignments, FeatureChoices],
  providers: [ReferenceFeatureEditorApiService, ReferenceCatalogueEditorApiService],
  templateUrl: './feature-definition-manager.html',
  styleUrl: './feature-definition-manager.scss',
})
export class FeatureDefinitionManager {
  protected readonly editorContext = this;
  public readonly contextReadOnly = inject(REFERENCE_READ_ONLY);
  protected readonly viewOrigin = inject(REFERENCE_VIEW_ORIGIN);

  private readonly api = inject(ReferenceFeatureEditorApiService);
  private readonly choicesApi = inject(FeatureChoiceEditorApiService);
  private readonly proficiencyApi = inject(FeatureProficiencyEditorApiService);
  protected readonly proficiencyDefinitions = signal<ProficiencyDefinition[]>([]);
  public readonly proficiencyRules = signal<FeatureProficiencyRule[]>([]);
  public readonly proficiencyBusy = signal(false);
  public readonly proficiencyMessage = signal('');
  public proficiencyFeatureId: number | null = null;
  public proficiencyRuleId: number | null = null;
  public proficiencyLabel = '';
  public proficiencyCount = 1;
  public proficiencyOptionIds: number[] = [];
  public readonly proficiencyType = signal('SKILL');
  private proficiencyLoad?: Subscription;
  public readonly proficiencyTypes = computed(() => [...new Set(this.proficiencyDefinitions().map(d => d.type))]);
  public readonly filteredProficiencies = computed(() => this.proficiencyDefinitions().filter(d => d.type === this.proficiencyType()));

  protected editProficiencies(featureId: number): void {
    this.proficiencyLoad?.unsubscribe();
    this.proficiencyFeatureId = featureId;
    this.proficiencyRuleId = null;
    this.proficiencyLabel = '';
    this.proficiencyCount = 1;
    this.proficiencyOptionIds = [];
    this.proficiencyMessage.set('');
    this.proficiencyBusy.set(true);
    this.proficiencyLoad = forkJoin({definitions: this.proficiencyDefinitions().length ? of(this.proficiencyDefinitions()) : this.proficiencyApi.definitions(), rules: this.proficiencyApi.rules(featureId)}).subscribe({
      next: ({definitions, rules}) => {
        if (this.proficiencyFeatureId !== featureId) return;
        this.proficiencyDefinitions.set(definitions);
        this.proficiencyRules.set(rules);
        this.proficiencyType.set(definitions.find(d => d.type === 'SKILL')?.type ?? definitions[0]?.type ?? 'SKILL');
        this.proficiencyBusy.set(false);
      },
      error: e => { if (this.proficiencyFeatureId !== featureId) return; this.proficiencyBusy.set(false); this.proficiencyMessage.set(e.error?.detail ?? 'Impossible de charger les maîtrises.'); },
    });
  }

  public loadProficiencyRule(id: number | null): void {
    const rule = this.proficiencyRules().find(r => r.id === id);
    this.proficiencyRuleId = rule?.id ?? null;
    this.proficiencyLabel = rule?.label ?? '';
    this.proficiencyCount = rule?.choiceCount ?? 1;
    this.proficiencyOptionIds = rule?.options.map(o => Number(o.id)) ?? [];
    if (rule?.options[0]) this.proficiencyType.set(rule.options[0].type);
    this.proficiencyMessage.set('');
  }

  public setProficiencyType(type: string): void { this.proficiencyType.set(type); }

  public toggleProficiency(id: number, checked: boolean): void {
    this.proficiencyOptionIds = checked
      ? [...new Set([...this.proficiencyOptionIds, id])]
      : this.proficiencyOptionIds.filter(value => value !== id);
  }

  public saveProficiency(onSaved?: () => void): void {
    const featureId = this.proficiencyFeatureId;
    if (featureId === null || this.contextReadOnly || !this.proficiencyLabel.trim() || !this.proficiencyOptionIds.length || this.proficiencyCount < 0 || this.proficiencyCount > this.proficiencyOptionIds.length || this.proficiencyBusy()) return;
    this.proficiencyBusy.set(true);
    this.proficiencyApi.save(featureId, {
      ...(this.proficiencyRuleId === null ? {} : {id: this.proficiencyRuleId}),
      label: this.proficiencyLabel.trim(), choiceCount: Number(this.proficiencyCount), optionIds: this.proficiencyOptionIds,
    }).pipe(switchMap(() => this.proficiencyApi.rules(featureId))).subscribe({
      next: rules => {
        if (this.proficiencyFeatureId !== featureId) return;
        this.proficiencyRules.set(rules);
        this.loadProficiencyRule(null);
        this.proficiencyBusy.set(false);
        this.proficiencyMessage.set('Règle de maîtrise enregistrée.');
        onSaved?.();
      },
      error: e => { if (this.proficiencyFeatureId !== featureId) return; this.proficiencyBusy.set(false); this.proficiencyMessage.set(e.error?.detail ?? e.error?.message ?? 'Enregistrement ou actualisation impossible.'); },
    });
  }

  public deleteProficiency(): void {
    const featureId = this.proficiencyFeatureId;
    const ruleId = this.proficiencyRuleId;
    if (featureId === null || ruleId === null || this.contextReadOnly || this.proficiencyBusy()) return;
    this.proficiencyBusy.set(true);
    this.proficiencyMessage.set('');
    this.proficiencyApi.delete(featureId, ruleId).subscribe({
      next: () => {
        if (this.proficiencyFeatureId !== featureId) return;
        this.proficiencyRules.update(rules => rules.filter(rule => rule.id !== ruleId));
        this.loadProficiencyRule(null);
        this.proficiencyBusy.set(false);
        this.proficiencyMessage.set('Règle supprimée.');
      },
      error: e => { if (this.proficiencyFeatureId !== featureId) return; this.proficiencyBusy.set(false); this.proficiencyMessage.set(e.error?.detail ?? e.error?.message ?? 'Suppression impossible.'); },
    });
  }

  protected readonly activeEditorTab = signal<'general' | 'attacks' | 'spells' | 'proficiencies' | 'assignments' | 'choices' | 'modifiers' | 'affinities' | 'temporary-effects'>('general');
  public readonly choicesOpened = signal(false);
  protected readonly choiceRows = signal<CustomChoiceRow[]>([]);
  public readonly choiceRules = signal<{ id: number; sourceName: string; unlockLevel: number }[]>([]);
  public readonly choiceBusy = signal(false);
  public readonly choiceError = signal<string | null>(null);
  public readonly choiceSuccess = signal<string | null>(null);
  public choiceRuleId: number | null = null;
  public choiceName = '';
  public choiceCount = 1;
  public choiceUniqueness: 'group' | 'character' | 'none' = 'group';
  public choiceReplacement: 'none' | 'class-level' | 'grant-level' = 'none';
  public choiceOptionIds: number[] = [];
  public choiceAddId: number | null = null;
  public newChoiceName = '';
  public newChoiceDescription = '';
  public newChoiceActivation: FeatureActivationType = 'passive';
  public readonly creatingChoiceOption = signal(false);

  public createChoiceOption(): void {
    const name = this.newChoiceName.trim();
    if (!name || this.selectedFeatureId() === null || this.contextReadOnly || this.creatingChoiceOption()) return;
    const slug = `choice-${this.selectedFeatureId()}-${name.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '').replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '')}-${Date.now().toString(36)}`;
    this.creatingChoiceOption.set(true);
    this.choiceError.set(null);
    this.api.createFeature({
      slug, name, description: this.newChoiceDescription.trim() || null,
      activationType: this.newChoiceActivation, resourceDefinitionId: null,
      visible: true, custom: true,
    }).subscribe({
      next: ({ feature }) => {
        this.replaceFeature(feature);
        this.choiceOptionIds = [...this.choiceOptionIds, feature.id];
        this.newChoiceName = '';
        this.newChoiceDescription = '';
        this.newChoiceActivation = 'passive';
        this.creatingChoiceOption.set(false);
        this.choiceSuccess.set('Option créée et ajoutée à la sélection. Enregistre les choix pour confirmer son rattachement.');
      },
      error: error => {
        this.creatingChoiceOption.set(false);
        this.choiceError.set(error.error?.detail ?? error.error?.message ?? 'Création de la sous-capacité impossible.');
      },
    });
  }


  protected openChoices(): void {
    const id = this.selectedFeatureId();
    if (id === null || this.contextReadOnly) return;
    this.activeEditorTab.set('choices');
    if (this.choicesOpened() && !this.choiceSuccess()) return;
    this.choicesOpened.set(true);
    this.choiceBusy.set(true);
    this.choiceError.set(null);
    forkJoin({ choices: this.choicesApi.get(id), rules: this.api.getRules() }).subscribe({
      next: ({ choices, rules }) => {
        if (this.selectedFeatureId() !== id) return;
        this.choiceRows.set(choices.choices);
        this.choiceRules.set(rules.rules.filter(r => r.feature.id === id && (r.origin === 'CUSTOM' || r.origin === 'OFFICIAL') && (r.sourceType === 'class' || r.sourceType === 'subclass' || r.sourceType === 'race' || r.sourceType === 'background' || r.sourceType === 'feat')).map(r => ({ id: r.id, sourceName: r.sourceName, unlockLevel: r.unlockLevel })));
        this.choiceBusy.set(false);
        this.loadChoiceRow(this.choiceRows()[0] ?? null);
      },
      error: e => { this.choiceBusy.set(false); this.choiceError.set(e.error?.detail ?? 'Impossible de charger les choix.'); },
    });
  }

  protected choiceRowForRule(ruleId: number): CustomChoiceRow | null { return this.choiceRows().find(row => row.rule_id === ruleId) ?? null; }

  public changeChoiceRule(ruleId: number): void { this.loadChoiceRow(this.choiceRowForRule(ruleId)); this.choiceRuleId = ruleId; }

  protected loadChoiceRow(row: CustomChoiceRow | null): void {
    this.choiceRuleId = row?.rule_id ?? this.choiceRules()[0]?.id ?? null;
    this.choiceName = row?.name ?? this.selectedFeature()?.name ?? '';
    this.choiceCount = row?.choice_count ?? 1;
    this.choiceUniqueness = row?.uniqueness ?? 'group';
    this.choiceReplacement = row?.replacement ?? 'none';
    this.choiceOptionIds = row?.options.map(o => o.featureId) ?? [];
    this.choiceAddId = null;
  }

  public choiceOptionName(id: number): string { return this.features().find(f => f.id === id)?.name ?? `Capacité #${id}`; }

  public removeChoiceOption(id: number): void { this.choiceOptionIds = this.choiceOptionIds.filter(value => value !== id); }

  public addChoiceOption(): void {
    if (this.choiceAddId === null || this.choiceAddId === this.selectedFeatureId() || this.choiceOptionIds.includes(this.choiceAddId)) return;
    this.choiceOptionIds = [...this.choiceOptionIds, this.choiceAddId];
    this.choiceAddId = null;
  }

  public saveChoices(): void {
    const id = this.selectedFeatureId();
    if (id === null || this.choiceRuleId === null || this.choiceBusy() || this.contextReadOnly) return;
    this.choiceBusy.set(true); this.choiceError.set(null); this.choiceSuccess.set(null);
    this.choicesApi.save(id, {
      ruleId: this.choiceRuleId, name: this.choiceName, choiceCount: Number(this.choiceCount),
      uniqueness: this.choiceUniqueness, replacement: this.choiceReplacement, options: this.choiceOptionIds,
    }).subscribe({
      next: () => { this.choiceBusy.set(false); this.choiceSuccess.set('Choix enregistrés.'); this.openChoices(); },
      error: e => { this.choiceBusy.set(false); this.choiceError.set(e.error?.detail ?? e.error?.message ?? 'Enregistrement impossible.'); },
    });
  }

  private readonly campaignApi = inject(CampaignApiService);
  private readonly characterApi = inject(CharacterApiService);
  private readonly assignmentApi = inject(CharacterFeatureAssignmentApiService);
  public readonly assignmentCampaigns = signal<CampaignApiResponse[]>([]);
  public readonly assignmentCharacters = signal<CharacterApiResponse[]>([]);
  public readonly featureAssignments = signal<FeatureAssignment[]>([]);
  public readonly assignmentBusy = signal(false);
  public readonly assignmentMessage = signal<string | null>(null);
  public assignmentCampaignId: number | null = null;
  public assignmentCharacterId: number | null = null;

  protected loadAssignmentCampaigns(): void {
    this.campaignApi.list().subscribe({
      next: campaigns => {
        this.assignmentCampaigns.set(campaigns);
        if (campaigns.length && this.assignmentCampaignId === null) {
          this.assignmentCampaignId = campaigns[0].id;
          this.loadAssignmentCharacters();
        }
      },
      error: () => this.assignmentMessage.set('Impossible de charger les campagnes.'),
    });
  }

  public loadAssignmentCharacters(): void {
    this.assignmentCharacterId = null;
    this.assignmentCharacters.set([]);
    if (this.assignmentCampaignId === null) return;
    this.characterApi.list(this.assignmentCampaignId).subscribe({
      next: characters => this.assignmentCharacters.set(characters),
      error: () => this.assignmentMessage.set('Impossible de charger les personnages.'),
    });
  }

  protected loadFeatureAssignments(featureId: number): void {
    this.featureAssignments.set([]);
    this.assignmentMessage.set(null);
    this.assignmentApi.list(featureId).subscribe({
      next: response => { if (this.selectedFeatureId() === featureId) this.featureAssignments.set(response.assignments); },
      error: () => this.assignmentMessage.set('Impossible de charger les attributions.'),
    });
  }

  public assignFeatureToCharacter(): void {
    const featureId = this.selectedFeatureId();
    const characterId = this.assignmentCharacterId;
    if (featureId === null || characterId === null || this.assignmentBusy()) return;
    this.assignmentBusy.set(true);
    this.assignmentApi.assign(featureId, characterId).subscribe({
      next: () => { this.assignmentBusy.set(false); this.assignmentMessage.set('Capacité attribuée.'); this.loadFeatureAssignments(featureId); },
      error: error => { this.assignmentBusy.set(false); this.assignmentMessage.set(error.error?.message ?? 'Attribution impossible.'); },
    });
  }

  public removeFeatureFromCharacter(characterId: number): void {
    const featureId = this.selectedFeatureId();
    if (featureId === null || this.assignmentBusy()) return;
    this.assignmentBusy.set(true);
    this.assignmentApi.remove(featureId, characterId).subscribe({
      next: () => { this.assignmentBusy.set(false); this.assignmentMessage.set('Attribution retirée.'); this.loadFeatureAssignments(featureId); },
      error: error => { this.assignmentBusy.set(false); this.assignmentMessage.set(error.error?.message ?? 'Retrait impossible.'); },
    });
  }


  public readonly features = signal<CharacterFeatureDefinition[]>([]);
  public readonly resources = signal<TrackableResourceDefinition[]>([]);
  public readonly activationTypes =
    signal<EnumChoice<FeatureActivationType>[]>([]);

  public readonly selectedFeatureId = signal<number | null>(null);
  protected readonly search = signal('');
  protected readonly activationFilter =
    signal<FeatureActivationType | 'all'>('all');
  protected readonly loading = signal(true);
  public readonly submitting = signal(false);
  protected readonly error = signal<string | null>(null);
  protected readonly success = signal<string | null>(null);

  public readonly grantClasses = signal<{ id: number; name: string }[]>([]);
  public readonly grantSpells = signal<{ id: number; name: string; level: number }[]>([]);
  public grantCastingAbility = '';
  public readonly abilityLabels: Record<string,string> = { INT:'Intelligence', WIS:'Sagesse', CHA:'Charisme', STR:'Force', DEX:'Dextérité', CON:'Constitution', CHOICE:'Au choix du personnage' };
  public readonly spellGrants = signal<FeatureSpellGrant[]>([]);
  public readonly spellGrantLoading = signal(false);
  public readonly spellGrantEditing = signal(false);
  public readonly spellGrantError = signal<string | null>(null);
  public readonly choiceAllowed = signal(false);
  public grantMode: 'fixed' | 'choice' = 'fixed';
  public grantSpellId: number | null = null;
  public grantSpellLevel = 0;
  public grantClassId: number | null = null;
  public grantSchools: string[] = [];
  public grantExplicit = false;
  public grantAllowedSpellIds: number[] = [];
  public get isCantripGrant(): boolean {
    return (this.grantMode === 'fixed' ? this.grantSpells().find(spell => spell.id === Number(this.grantSpellId))?.level : Number(this.grantSpellLevel)) === 0;
  }
  public grantUnlockLevel = 1;
  public editingGrantId: number | null = null;
  private editedGrant: FeatureSpellGrant | null = null;
  public configureCasting = false;
  public freeCasting = false;
  public freeUses = 1;
  public freeMaximumType: 'fixed' | 'proficiency-bonus' | 'ability-modifier' = 'fixed';
  public freeScalingAbility = 'wisdom';
  public freeMinimumMaximum = 0;
  public freeRecharge: 'short-rest' | 'long-rest' = 'long-rest';
  public freeLevel: number | null = null;
  public standardCasting = true;
  public progressionCasting = false;
  public progressionCostMode: 'fixed' | 'variable' = 'variable';
  public progressionCost = 1;
  public progressionLevel: number | null = null;
  public progressionOverdraft = false;
  public progressionInputLabel = 'Résultat des dés de dégâts';

  public startSpellGrant(): void {
    this.editedGrant = null;
    this.grantMode = 'fixed'; this.grantSpellId = null; this.grantUnlockLevel = 1;
    this.grantSpellLevel = 0; this.grantClassId = null; this.grantSchools = []; this.grantExplicit = false; this.grantAllowedSpellIds = [];
    this.editingGrantId = null; this.configureCasting = true;
    this.freeCasting = false; this.freeUses = 1; this.freeMaximumType = 'fixed'; this.freeScalingAbility = 'wisdom'; this.freeMinimumMaximum = 0; this.freeRecharge = 'long-rest';
    this.progressionCasting = false; this.progressionCostMode = 'variable'; this.progressionCost = 1;
    this.progressionLevel = null; this.progressionOverdraft = false; this.progressionInputLabel = 'Résultat des dés de dégâts';
    this.freeLevel = null; this.standardCasting = true; this.grantCastingAbility = '';
    this.spellGrantEditing.set(true);
  }

  public editSpellGrant(grant: FeatureSpellGrant): void {
    this.editedGrant = grant;
    this.editingGrantId = grant.id; this.grantMode = grant.mode;
    this.grantSpellId = grant.spellId; this.grantSpellLevel = grant.spellLevel ?? 0;
    this.grantClassId = grant.classId; this.grantSchools = [...(grant.schools ?? [])];
    this.grantAllowedSpellIds = [...(grant.spellIds ?? [])]; this.grantExplicit = this.grantAllowedSpellIds.length > 0;
    this.grantUnlockLevel = grant.unlockLevel; this.grantCastingAbility = grant.castingAbility ?? '';
    const free = grant.castingRules?.methods.find(method => method.kind === 'resource');
    const progression = grant.castingRules?.methods.find(method => method.kind === 'progression');
    this.progressionCasting = !!progression;
    this.progressionCostMode = progression?.costMode ?? 'variable';
    this.progressionCost = progression?.cost ?? 1;
    this.progressionLevel = progression?.castingLevel ?? null;
    this.progressionOverdraft = progression?.allowOverdraft ?? false;
    this.progressionInputLabel = progression?.inputLabel ?? 'Résultat des dés de dégâts';
    this.configureCasting = Array.isArray(grant.castingRules?.methods) && grant.castingRules.methods.length > 0;
    this.freeCasting = !!free; this.freeUses = grant.freeUses ?? 1;
    this.freeMaximumType = grant.freeMaximumType ?? 'fixed';
    this.freeScalingAbility = grant.freeScalingAbility ?? 'wisdom';
    this.freeMinimumMaximum = grant.freeMinimumMaximum ?? 0;
    this.freeRecharge = grant.rechargeType === 'short-rest' ? 'short-rest' : 'long-rest';
    this.freeLevel = free?.kind === 'resource' ? free.castingLevel : null;
    this.standardCasting = grant.castingRules?.methods.some(method => method.kind === 'standard-slot') ?? true;
    this.spellGrantEditing.set(true);
  }

  public enableSpellGrant(grant: FeatureSpellGrant): void {
    const id = this.selectedFeatureId();
    if (id === null || this.readOnly() || this.spellGrantLoading()) return;
    this.spellGrantLoading.set(true);
    this.api.configureFeatureSpellGrant(id, grant.id, { enabled: true }).subscribe({
      next: response => { this.spellGrants.set(response.grants); this.spellGrantLoading.set(false); },
      error: error => { this.spellGrantError.set(error.error?.detail ?? 'Réactivation impossible.'); this.spellGrantLoading.set(false); },
    });
  }

  protected loadSpellGrants(featureId: number): void {
    this.choiceAllowed.set(false);
    this.spellGrantLoading.set(true);
    this.spellGrantError.set(null);
    this.api.getFeatureSpellGrantOptions(featureId).subscribe({
      next: options => { if (this.selectedFeatureId() === featureId) { this.choiceAllowed.set(options.choiceAllowed); this.grantClasses.set(options.classes); this.grantSpells.set(options.spells); } },
      error: () => this.spellGrantError.set('Impossible de charger les listes de sorts et de classes.'),
    });
    this.api.getFeatureSpellGrants(featureId).subscribe({
      next: response => { if (this.selectedFeatureId() === featureId) this.spellGrants.set(response.grants); this.spellGrantLoading.set(false); },
      error: () => { this.spellGrantError.set('Impossible de charger les sorts octroyés.'); this.spellGrantLoading.set(false); },
    });
  }

  public addSpellGrant(): void {
    const featureId = this.selectedFeatureId();
    if (featureId === null || this.readOnly() || this.spellGrantLoading()) return;
    if (this.grantMode === 'choice' && !this.choiceAllowed()) {
      this.spellGrantError.set('Une progression ne peut accorder que des sorts fixes.'); return;
    }
    if (this.grantMode === 'choice' && this.grantExplicit && (!this.grantAllowedSpellIds.length || this.grantAllowedSpellIds.some(id => !this.grantSpells().some(spell => spell.id === id && spell.level === Number(this.grantSpellLevel))))) {
      this.spellGrantError.set('Sélectionne au moins un sort du niveau indiqué.'); return;
    }
    const payload: FeatureSpellGrantPayload = this.grantMode === 'fixed'
      ? { mode: 'fixed', spellId: Number(this.grantSpellId), unlockLevel: Number(this.grantUnlockLevel), castingAbility: this.grantCastingAbility || null }
      : { mode: 'choice', spellLevel: Number(this.grantSpellLevel), classId: !this.grantExplicit && this.grantClassId ? Number(this.grantClassId) : null, schools: this.grantExplicit ? [] : [...this.grantSchools], spellIds: this.grantExplicit ? [...this.grantAllowedSpellIds] : [], unlockLevel: Number(this.grantUnlockLevel), castingAbility: this.grantCastingAbility || null };
    if (!Number.isInteger(payload.unlockLevel) || payload.unlockLevel < 1 || payload.unlockLevel > 20 || (payload.mode === 'fixed' && (!payload.spellId || payload.spellId < 1))) {
      this.spellGrantError.set('Vérifie le sort et le niveau de déblocage.'); return;
    }
    this.spellGrantLoading.set(true); this.spellGrantError.set(null);
    const casting = this.isCantripGrant && !this.freeCasting && !this.progressionCasting ? {
      atWill: true, freeUses: 0, rechargeType: this.freeRecharge, castingLevel: 0, standardSlot: false,
    } : (this.configureCasting || this.isCantripGrant) ? {
      freeUses: this.freeCasting && this.freeMaximumType === 'fixed' ? Number(this.freeUses) : 0, rechargeType: this.freeRecharge,
      ...(this.freeCasting && this.freeMaximumType !== 'fixed' ? { freeMaximumType: this.freeMaximumType,
        ...(this.freeMaximumType === 'ability-modifier' ? { freeScalingAbility: this.freeScalingAbility, freeMinimumMaximum: Number(this.freeMinimumMaximum) } : {}) } : {}),
      castingLevel: this.isCantripGrant ? 0 : this.freeLevel === null ? (this.grantMode === 'fixed' ? this.grantSpells().find(spell => spell.id === this.grantSpellId)?.level ?? 0 : this.grantSpellLevel) : Number(this.freeLevel),
      standardSlot: !this.isCantripGrant && this.standardCasting,
      ...(this.progressionCasting ? { progression: {
        kind: 'progression' as const, costMode: this.progressionCostMode,
        ...(this.progressionCostMode === 'fixed' ? { cost: Number(this.progressionCost) } : {}),
        castingLevel: this.isCantripGrant ? 0 : this.progressionLevel ?? (this.grantSpells().find(spell => spell.id === Number(this.grantSpellId))?.level ?? this.grantSpellLevel),
        allowOverdraft: this.progressionOverdraft, inputLabel: this.progressionInputLabel.trim() || 'Coût',
      } } : this.editedGrant?.castingRules?.methods.some(method => method.kind === 'progression') ? { progression: null } : {}),
    } : undefined;
    const request = this.editingGrantId === null
      ? this.api.addFeatureSpellGrant(featureId, { ...payload, ...(casting ? { casting } : {}) })
      : this.api.configureFeatureSpellGrant(featureId, this.editingGrantId, { ...Object.fromEntries(Object.entries(payload).filter(([key]) => key !== 'mode')), ...(casting ? { casting } : {}) });
    request.subscribe({
      next: response => { this.spellGrants.set(response.grants); this.spellGrantEditing.set(false); this.spellGrantLoading.set(false); },
      error: error => { this.spellGrantError.set(error.error?.detail ?? 'Impossible d’ajouter ce sort.'); this.spellGrantLoading.set(false); },
    });
  }

  public removeSpellGrant(grantId: number): void {
    const featureId = this.selectedFeatureId();
    if (featureId === null || this.readOnly() || this.spellGrantLoading() || !window.confirm('Retirer ce sort de la capacité ?')) return;
    this.spellGrantLoading.set(true); this.spellGrantError.set(null);
    this.api.deleteFeatureSpellGrant(featureId, grantId).subscribe({
      next: response => { this.spellGrants.set(response.grants); this.spellGrantLoading.set(false); },
      error: () => { this.spellGrantError.set('Impossible de retirer ce sort.'); this.spellGrantLoading.set(false); },
    });
  }

  public damageAffinities: import('@core/services/legacy-character-feature-api.service').DamageAffinityDefinition[] = [];
  public damageAffinitiesEdited = false;
  public rollModifiers: import('@core/services/legacy-character-feature-api.service').RollModifierDefinition[] = [];
  public rollModifierScopes: import('@core/services/legacy-character-feature-api.service').RollModifierScopes = { skills: [], abilities: [] };
  public rollModifiersEdited = false;
  public attackEffects: FeatureAttackEffect[] = [];
  public attackEffectsEdited = false;
  public readonly damageTypes = Object.entries({ acid: 'Acide', bludgeoning: 'Contondants', cold: 'Froid', fire: 'Feu', force: 'Force', lightning: 'Foudre', necrotic: 'Nécrotiques', piercing: 'Perforants', poison: 'Poison', psychic: 'Psychiques', radiant: 'Radiants', slashing: 'Tranchants', thunder: 'Tonnerre' });
  public addNaturalAttack(): void {
    let index = 1;
    while (this.attackEffects.some(effect => effect.key === `attack-${index}`)) index++;
    this.attackEffects.push({ key: `attack-${index}`, type: 'natural-attack', name: '', dice: '1d6', damageType: 'piercing', ability: 'strength', proficient: true, additionalDamage: [], notes: [] });
    this.attackEffectsEdited = true;
  }
  public removeNaturalAttack(index: number): void { this.attackEffects.splice(index, 1); this.attackEffectsEdited = true; }
  public setAttackNotes(effect: FeatureAttackEffect, value: string): void { effect.notes = value.split('\n').map(note => note.trim()).filter(Boolean); this.attackEffectsEdited = true; }
  public form: FeatureForm = this.emptyForm();

  public readonly selectedFeature = computed(() => {
    const selectedId = this.selectedFeatureId();
    return this.features().find(feature => feature.id === selectedId) ?? null;
  });

  protected readonly filteredFeatures = computed(() => {
    const search = this.normalizeSearch(this.search());
    const activationFilter = this.activationFilter();

    return this.features().filter(item => matchesReferenceOrigin(item, this.viewOrigin)).filter(feature => {
      if (
        activationFilter !== 'all' &&
        feature.activationType !== activationFilter
      ) {
        return false;
      }

      return !search || this.normalizeSearch(
        `${feature.name} ${feature.slug} ${feature.description ?? ''}`,
      ).includes(search);
    });
  });

  public constructor() {
    this.loadData();
    this.loadAssignmentCampaigns();
  }

  protected selectFeature(feature: CharacterFeatureDefinition): void {
    this.activeEditorTab.set('general');
    this.choicesOpened.set(false);
    this.proficiencyFeatureId = null;
    this.selectedFeatureId.set(feature.id);
    this.editProficiencies(feature.id);
    this.loadFeatureAssignments(feature.id);
    this.spellGrants.set([]); this.spellGrantEditing.set(false); this.loadSpellGrants(feature.id);
    this.damageAffinities = structuredClone(feature.damageAffinities ?? []);
    this.damageAffinitiesEdited = false;
    this.rollModifiers = structuredClone(feature.rollModifiers ?? []);
    this.rollModifiersEdited = false;
    this.attackEffects = structuredClone((feature as CharacterFeatureDefinition & { attackEffects?: FeatureAttackEffect[] }).attackEffects ?? []);
    this.attackEffectsEdited = false;
    this.form = {
      commonActionGrants: structuredClone(feature.commonActionGrants ?? null),
      iconId: feature.iconId ?? null,
      iconUrl: feature.iconUrl ?? '/assets/icons/reference-generic.svg',
      slug: feature.slug,
      name: feature.name,
      description: feature.description ?? '',
      activationType: feature.activationType,
      resourceDefinitionId: feature.resourceDefinition?.id ?? null,
      visible: feature.visible,
      custom: feature.custom,
    };
    this.clearMessages();
  }

  protected deletePersonal(): void {
    const item = this.selectedFeature();
    if (!item || !item.custom || this.readOnly() || this.submitting() || !window.confirm('Supprimer cette création personnelle ?')) return;
    this.submitting.set(true);
    this.api.deletePersonalFeature(item.id).subscribe({
      next: () => { this.features.update(items => items.filter(existing => existing.id !== item.id)); this.startCreation(); this.submitting.set(false); },
      error: error => { this.error.set(error.error?.message ?? 'Suppression impossible : référence utilisée ou inaccessible.'); this.submitting.set(false); },
    });
  }
  protected startCreation(): void {
    this.activeEditorTab.set('general');
    this.choicesOpened.set(false);
    this.selectedFeatureId.set(null);
    this.featureAssignments.set([]);
    this.spellGrants.set([]); this.spellGrantEditing.set(false);
    this.damageAffinities = [];
    this.damageAffinitiesEdited = false;
    this.rollModifiers = [];
    this.rollModifiersEdited = false;
    this.attackEffects = [];
    this.attackEffectsEdited = false;
    this.form = this.emptyForm();
    this.clearMessages();
  }

  public readonly readOnly = computed(() => this.contextReadOnly || this.selectedFeatureId() !== null && this.selectedFeature()?.editable !== true);
  protected save(): void {
    if (this.readOnly() || this.submitting()) return;
    if (this.submitting()) {
      return;
    }

    if (!this.form.name.trim() || !this.form.slug.trim()) {
      this.error.set('Le nom et le slug sont obligatoires.');
      return;
    }

    const payload: SaveFeaturePayload & { attackEffects?: FeatureAttackEffect[] } = {
      ...(this.damageAffinitiesEdited ? { damageAffinities: structuredClone(this.damageAffinities) } : {}),
      ...(this.rollModifiersEdited ? { rollModifiers: structuredClone(this.rollModifiers) } : {}),
      ...(this.attackEffectsEdited ? { attackEffects: this.attackEffects.map(effect => {
        const copy = { ...effect };
        if (!copy.profileKey) { delete copy.profileKey; delete copy.rank; }
        return copy;
      }) } : {}),
      commonActionGrants: this.form.commonActionGrants,
      slug: this.form.slug.trim(),
      iconId: this.form.iconId,
      name: this.form.name.trim(),
      description: this.form.description.trim() || null,
      activationType: this.form.activationType,
      resourceDefinitionId: this.form.resourceDefinitionId
        ? Number(this.form.resourceDefinitionId)
        : null,
      visible: this.form.visible,
      custom: this.form.custom,
    };

    const selectedId = this.selectedFeatureId();
    const request = selectedId === null
      ? this.api.createFeature(payload)
      : this.api.updateFeature(selectedId, payload);

    this.submitting.set(true);
    this.clearMessages();

    request.subscribe({
      next: response => {
        this.replaceFeature(response.feature);
        this.selectFeature(response.feature);
        this.success.set(
          selectedId === null
            ? `${response.feature.name} a bien été créée.`
            : `${response.feature.name} a bien été mise à jour.`,
        );
        this.submitting.set(false);
      },
      error: error => {
        this.error.set(
          error.error?.error ??
          error.error?.message ??
          'Impossible d’enregistrer cette capacité.',
        );
        this.submitting.set(false);
      },
    });
  }

  public generateSlug(): void {
    this.form.slug = this.slugify(this.form.name);
  }

  protected updateSearch(value: string): void {
    this.search.set(value);
  }

  protected updateActivationFilter(
    value: FeatureActivationType | 'all',
  ): void {
    this.activationFilter.set(value);
  }

  public activationLabel(feature: CharacterFeatureDefinition): string {
    return feature.activationLabel ??
      this.activationTypes().find(
        activation => activation.value === feature.activationType,
      )?.label ??
      feature.activationType;
  }

  protected trackFeature(
    _: number,
    feature: CharacterFeatureDefinition,
  ): number {
    return feature.id;
  }

  private loadData(): void {
    this.loading.set(true);
    this.error.set(null);

    forkJoin({
      features: this.api.getFeatures(),
      resources: this.api.getResources(),
    }).subscribe({
      next: result => {
        this.features.set(this.sortFeatures(result.features.features));
        this.activationTypes.set(result.features.activationTypes);
        this.rollModifierScopes = result.features.rollModifierScopes ?? { skills: [], abilities: [] };
        this.resources.set(
          [...result.resources.resources].sort((first, second) =>
            first.name.localeCompare(second.name, 'fr'),
          ),
        );
        this.loading.set(false);
      },
      error: error => {
        this.error.set(
          error.error?.error ??
          error.error?.message ??
          'Impossible de charger les capacités.',
        );
        this.loading.set(false);
      },
    });
  }

  private replaceFeature(savedFeature: CharacterFeatureDefinition): void {
    const exists = this.features().some(feature => feature.id === savedFeature.id);

    const updatedFeatures = exists
      ? this.features().map(feature =>
          feature.id === savedFeature.id ? savedFeature : feature,
        )
      : [...this.features(), savedFeature];

    this.features.set(this.sortFeatures(updatedFeatures));
  }

  private sortFeatures(
    features: CharacterFeatureDefinition[],
  ): CharacterFeatureDefinition[] {
    return [...features].sort((first, second) =>
      first.name.localeCompare(second.name, 'fr'),
    );
  }

  private emptyForm(): FeatureForm {
    return {
      commonActionGrants: null,
      iconId: null,
      iconUrl: '/assets/icons/reference-generic.svg',
      slug: '',
      name: '',
      description: '',
      activationType: 'passive',
      resourceDefinitionId: null,
      visible: true,
      custom: this.api.scope !== 'official',
    };
  }

  private slugify(value: string): string {
    return value
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '')
      .toLocaleLowerCase('fr')
      .replace(/[^a-z0-9]+/g, '-')
      .replace(/^-+|-+$/g, '');
  }

  private normalizeSearch(value: string): string {
    return value
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '')
      .toLocaleLowerCase('fr')
      .trim();
  }

  private clearMessages(): void {
    this.error.set(null);
    this.success.set(null);
  }
}
