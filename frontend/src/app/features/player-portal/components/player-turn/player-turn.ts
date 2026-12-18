import { CharacterMagicItemResponse, PublicCharacterMagicItemApiService } from '@core/services/public-character-magic-item-api.service';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { ResourceCounterDialog } from '../resource-counter-dialog/resource-counter-dialog';
import { TemporaryEffectActivation } from '../temporary-effect-activation/temporary-effect-activation';
import { divineSmiteSpell } from '../player-spells/divine-smite';
import { spellSlotGroups } from '../spell-slot-bar/spell-slot-bar';
import { athleticsBonus } from '../character-statistics/skill-bonus';
import { ChangeDetectionStrategy, Component, computed, DestroyRef, inject, input, output, signal } from '@angular/core';
import type { CharacterAbilityScore, CharacterMovement, CharacterFeatureSummary, CharacterFeatSummary, CharacterClassSummary, CharacterTraining } from '@core/services/character-api.service';
import type { PlayerSpell } from '@core/services/character-session-state-api.service';
import { CharacterWeapons } from '../character-weapons/character-weapons';
import type { CharacterWeapon } from '@core/models/character-weapon.model';
import { attackCount, hasThirstingBlade } from './attack-count';
import { SpellQuickList } from '../spell-quick-list/spell-quick-list';
import type { CharacterResource } from '@core/models/character.model';
import { grantedTurnSections, groupTurnFeatures } from './turn-features';
import { groupTurnSpells, warCasterSpells } from './turn-spells';
import { calculateJumps } from './jump';
import { TURN_SECTIONS, MOVEMENT_RULES, TurnRule, GrantedActionSource } from './turn-rules';
import { ActionIcon } from '../action-icon/action-icon';
import { ruleArtUrl, sectionArtUrl, ruleIconKey } from '../action-icon/action-art';
import { CommonActionIconsService } from '@core/services/common-action-icons.service';

@Component({
  selector: 'app-player-turn',
  standalone: true,
  imports: [SpellQuickList, CharacterWeapons, ResourceCounterDialog, TemporaryEffectActivation, ActionIcon],
  templateUrl: './player-turn.html',
  styleUrl: './player-turn.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class PlayerTurn {
  readonly conditionalModifiers = input<import('@core/services/character-api.service').ConditionalModifier[]>([]);
  readonly effectActivated = output<string>();
  readonly classSummary = input<CharacterClassSummary[]>([]);
  private classLevel(...names: string[]): number {
    return this.classSummary().filter(c => names.includes((c.classSlug || c.className).toLowerCase())).reduce((total, c) => total + c.level, 0);
  }
  readonly smiteEntries = computed(() => [divineSmiteSpell(spellSlotGroups(this.resources()), this.features().find(f => f.slug === 'divine-smite')?.iconUrl)]);
  readonly divineSmite = computed(() => this.classLevel('paladin') >= 2);
  readonly sneakAttackDice = computed(() => Math.ceil(this.classLevel('rogue', 'roublard') / 2));
  readonly weapons = input<CharacterWeapon[]>([]);
  readonly accessToken = input('');
  readonly readonly = input(true);
  readonly chargesChanged = output<void>();
  readonly resourceChanged = output<{resourceId: string; change: number}>();
  private readonly potionApi = inject(PublicCharacterMagicItemApiService);
  private readonly destroyRef = inject(DestroyRef);
  readonly potions = signal<CharacterMagicItemResponse[]>([]);
  readonly potionsLoading = signal(false);
  readonly potionBusy = signal(false);
  readonly potionPending = signal<number | null>(null);
  readonly potionError = signal('');
  readonly potionSuccess = signal('');
  private potionRequest = 0;
  private potionToken = '';
  private sortPotions(items: CharacterMagicItemResponse[]): CharacterMagicItemResponse[] {
    return items.filter(item => item.magicItem.category === 'potion' && item.quantity > 0)
      .sort((a,b) => a.magicItem.name.localeCompare(b.magicItem.name, 'fr') || a.id-b.id);
  }
  loadPotions(): void {
    if (this.potionBusy()) return;
    const token = this.accessToken();
    const request = ++this.potionRequest;
    this.potionToken = token;
    this.potionPending.set(null);
    this.potions.set([]);
    this.potionError.set('');
    this.potionSuccess.set('');
    if (!token) {
      this.potionsLoading.set(false);
      this.potionError.set('Inventaire indisponible.');
      return;
    }
    this.potionsLoading.set(true);
    this.potionApi.list(token).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: response => {
        if (request !== this.potionRequest || token !== this.accessToken()) return;
        this.potions.set(this.sortPotions(response.ownedItems));
        this.potionsLoading.set(false);
      },
      error: () => {
        if (request !== this.potionRequest || token !== this.accessToken()) return;
        this.potionError.set('Impossible de charger les potions.');
        this.potionsLoading.set(false);
      },
    });
  }
  canConsumePotion(): boolean {
    return !this.readonly() && !this.potionsLoading()
      && !this.potionBusy() && !!this.accessToken() && this.potionToken === this.accessToken();
  }
  askPotion(id: number): void {
    if (!this.canConsumePotion() || this.selectedRule()?.id !== 'drink-potion' || !this.potions().some(item => item.id === id)) return;
    this.potionPending.set(id);
    this.potionError.set('');
    this.potionSuccess.set('');
  }
  confirmPotion(): void {
    if (!this.canConsumePotion() || this.selectedRule()?.id !== 'drink-potion') return;
    const potion = this.potions().find(item => item.id === this.potionPending());
    if (!potion || potion.quantity < 1 || potion.magicItem.category !== 'potion') return;
    const token = this.accessToken();
    this.potionBusy.set(true);
    this.potionPending.set(null);
    this.potionError.set('');
    // Reuse the inventory's existing consumption endpoint. Only an explicit confirmation mutates it.
    this.potionApi.consume(token, potion.id).subscribe({
      next: response => {
        if (this.destroyRef.destroyed) return;
        if (token !== this.accessToken()) { this.potionBusy.set(false); return; }
        this.potions.set(this.sortPotions(response.ownedItems));
        this.potionBusy.set(false);
        this.potionSuccess.set('1 × ' + potion.magicItem.name + ' consommé.');
        this.chargesChanged.emit();
      },
      error: () => {
        if (this.destroyRef.destroyed) return;
        this.potionBusy.set(false);
        if (token !== this.accessToken()) return;
        // An unsuccessful or interrupted response may leave local quantities stale.
        this.potions.set([]);
        this.potionError.set('Consommation non confirmée. Actualisez l’inventaire avant de réessayer.');
      },
    });
  }
  readonly selectedResourceFeatureId = signal<number | null>(null);
  readonly selectedResource = computed(() => {
    const feature = this.features().find(f => f.id === this.selectedResourceFeatureId());
    const resource = feature && this.resourceFor(feature);
    return resource && feature ? {...resource, name: feature.name, description: feature.description || resource.description} : null;
  });
  readonly slotAvailable = computed(() => spellSlotGroups(this.resources()).some(s => !s.pact && s.level !== null && (s.current ?? 0) > 0));
  readonly slotRequested = output<CharacterResource>();
  readonly attackCount = computed(() => attackCount(this.classSummary(), this.features()));
  readonly pactAttack = computed(() => hasThirstingBlade(this.features()));
  readonly abilities = input.required<CharacterAbilityScore[]>();
  readonly movement = input.required<CharacterMovement | null>();
  readonly features = input<CharacterFeatureSummary[]>([]);
  readonly feats = input<CharacterFeatSummary[]>([]);
  readonly resources = input<readonly CharacterResource[]>([]);
  readonly moonDruid = input(false);
  readonly warCaster = input(false);
  readonly opportunitySpells = computed(() => this.warCaster() && !this.wildShapeActive() ? warCasterSpells(this.spells()) : []);
  readonly featuresBySection = computed(() => {
    const groups = groupTurnFeatures(this.features());
    if (this.moonDruid()) {
      const wild = groups['action'].filter(f => /^(wild.shape|forme.sauvage)$/i.test(f.slug) || /^(forme sauvage|wild shape)$/i.test(f.name));
      groups['bonus'] = [...groups['bonus'], ...wild];
    }
    return groups;
  });
  resourceFor(feature: CharacterFeatureSummary): CharacterResource | undefined {
    return this.resources().find(resource => resource.id === feature.resource?.slug);
  }
  readonly spells = input<PlayerSpell[]>([]);
  readonly castingDisabled = input(true);
  readonly wildShapeActive = input(false);
  readonly lunarIconUrl = input<string | undefined>(undefined);
  readonly lunarHealing = input(false);
  readonly lunarDisabled = input(true);
  readonly lunarSelected = output<void>();
  readonly revertRule: TurnRule = { id: 'revert', name: 'Reprendre sa forme normale', description: 'Vous pouvez mettre fin volontairement à votre forme sauvage en utilisant une action bonus.' };
  readonly spellSelected = output<PlayerSpell>();
  readonly spellsBySection = computed<Record<string, PlayerSpell[]>>(() => ({
    action: groupTurnSpells(this.spells(), 'action'),
    bonus: groupTurnSpells(this.spells(), 'bonus'),
    reaction: groupTurnSpells(this.spells(), 'reaction'),
  }));
  private readonly commonIcons = inject(CommonActionIconsService);
  readonly commonActionIconUrls = this.commonIcons.urls;
  constructor() { this.commonIcons.ensureLoaded(); }
  readonly sections = computed(() => grantedTurnSections(this.features(), this.feats()));
  readonly movementRules = MOVEMENT_RULES;
  readonly jumps = computed(() => {
    const strength = this.abilities().find(a => a.ability === 'strength');
    return calculateJumps(strength?.effectiveValue, strength?.modifier);
  });
  readonly speeds = computed(() => {
    const movement = this.movement();
    if (!movement) return [];
    const labels: Record<string, string> = { swim: 'Nage', climb: 'Escalade', fly: 'Vol', burrow: 'Fouissement' };
    return [
      ...(movement.walkingSpeed == null ? [] : [{ mode: 'walk', label: 'Marche', speed: movement.walkingSpeed }]),
      ...Object.entries(movement.movementSpeeds ?? {}).filter(([mode, speed]) => mode !== 'walk' && Number.isFinite(speed) && speed >= 0).map(([mode, speed]) => ({ mode, label: labels[mode] ?? mode, speed })),
    ];
  });
  readonly selected = signal<{ rule?: TurnRule; featureId?: number; kind: string } | null>(null);
  readonly selectedRule = computed(() => {
    const selected = this.selected();
    const rule = selected?.rule;
    if (!rule) return null;
    return this.sections().find(s => s.id === selected.kind)?.rules.find(r => r.id === rule.id)
      ?? (rule.grants?.length ? null : rule);
  });
  grantResource(source: GrantedActionSource): CharacterResource | undefined {
    return this.resources().find(r => r.id === source.resource?.slug);
  }
  canSpendGrant(source: GrantedActionSource): boolean {
    const r = this.grantResource(source);
    return !this.readonly() && source.cost > 0 && !!r && !r.storedValuesConfig
      && (!r.consumptionType || r.consumptionType === 'counter') && r.currentValue >= source.cost;
  }
  spendGrant(key: string, dialog: HTMLDialogElement): void {
    const source = this.selectedRule()?.grants?.find(option => option.key === key);
    if (!source || !this.canSpendGrant(source)) return;
    const resource = this.grantResource(source);
    if (!resource) return;
    this.selected.set(null);
    dialog.close();
    this.resourceChanged.emit({resourceId: resource.id, change: -source.cost});
  }
  readonly selectedFeature = computed(() => this.features().find(f => f.id === this.selected()?.featureId));
  readonly training = input<CharacterTraining | null>(null);
  readonly proficiencyBonus = input(0);
  readonly beastProficiencies = input<unknown>(null);
  readonly athletics = computed(() => athleticsBonus(this.abilities(), this.training(), this.proficiencyBonus(), this.beastProficiencies(), this.conditionalModifiers()));
  readonly athleticsLabel = computed(() => {
    const bonus = this.athletics();
    return bonus === null ? 'Non renseigné' : (bonus >= 0 ? '+' : '') + bonus;
  });
  readonly attackOptions = TURN_SECTIONS[0].rules.filter(r => r.id === 'grapple' || r.id === 'shove');
  readonly attackRows = computed(() => [...this.weapons(), ...this.attackOptions.map(option => ({
    id: `turn-${option.id}`, name: option.id === 'grapple' ? 'Agripper' : 'Bousculer',
    equipped: false, attackBonus: this.athletics(), damage: option.id === 'grapple' ? 'Agrippé' : 'À terre ou repoussé de 1,5 m',
    notes: [option.description], complete: this.athletics() !== null,
  }))]);
  readonly jumpRule: TurnRule = { id: 'jump', name: 'Sauter', description: 'Distances maximales théoriques. Un élan de 3 m est nécessaire pour un saut avec élan. Chaque mètre sauté consomme du déplacement. Foncer augmente le déplacement disponible, pas la distance maximale de saut. Le MJ peut demander un test d’Athlétisme. Les bonus spécifiques ne sont pas encore intégrés.' };
  readonly ruleArtUrl = ruleArtUrl;
  readonly sectionArtUrl = sectionArtUrl;
  sectionIconOverride(id: string): string | undefined { return this.commonActionIconUrls()['section-' + id]; }
  ruleIconOverride(id: string, kind: string): string | undefined {
    const urls = this.commonActionIconUrls();
    const key = ruleIconKey(kind, id);
    if (this.commonIcons.items().some(item => item.key === key)) return urls[key];
    return urls[ruleIconKey('action', id)] ?? urls[ruleIconKey('attack', id)];
  }
  ruleIcon(id: string): string {
    return ({ attack: 'bi-crosshair', shove: 'bi-hand-index', 'drink-potion': 'bi-droplet-half', 'sleight-of-hand': 'bi-hand-index', 'thieves-tools': 'bi-key', dash: 'bi-lightning-charge', disengage: 'bi-arrow-left-right', dodge: 'bi-shield', help: 'bi-people', hide: 'bi-eye-slash', ready: 'bi-hourglass', search: 'bi-search', object: 'bi-bag', 'two-weapons': 'bi-crosshair', speak: 'bi-chat-dots', jump: 'bi-arrow-up-right', difficult: 'bi-signpost', 'climb-swim': 'bi-water', crawl: 'bi-arrow-right', stand: 'bi-arrow-up', drag: 'bi-person', split: 'bi-signpost-split', opportunity: 'bi-crosshair', 'ready-trigger': 'bi-hourglass', 'bonus-rule': 'bi-info-circle', revert: 'bi-arrow-return-left' } as Record<string,string>)[id] ?? 'bi-stars';
  }
  openRule(rule: TurnRule, kind: string, dialog: HTMLDialogElement): void {
    this.selected.set({ rule, kind });
    if (rule.id === 'drink-potion') this.loadPotions();
    dialog.showModal();
  }
  openFeature(feature: CharacterFeatureSummary, kind: string, dialog: HTMLDialogElement): void {
    if (feature.temporaryEffect) {
      this.selected.set({ featureId: feature.id, kind }); dialog.showModal(); return;
    }
    const resource = this.resourceFor(feature);
    if (resource?.consumptionType === 'spell-slot') {
      this.slotRequested.emit({...resource, description: feature.description || resource.description});
      return;
    }
    // Special resources retain their existing dedicated handling rather than spending a generic charge.
    if (resource && !resource.storedValuesConfig && !/^(wild.shape|forme.sauvage)$/i.test(feature.slug) && !/forme sauvage|wild shape/i.test(resource.name) && resource.id !== 'magical-tinkering') {
      this.selectedResourceFeatureId.set(feature.id);
      return;
    }
    this.selected.set({ featureId: feature.id, kind }); dialog.showModal();
  }
  format(value: number): string { return value.toLocaleString('fr-FR', { maximumFractionDigits: 2 }) + ' m'; }
}
