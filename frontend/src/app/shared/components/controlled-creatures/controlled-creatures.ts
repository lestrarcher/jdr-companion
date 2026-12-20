import { DOCUMENT, KeyValuePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { afterNextRender, ChangeDetectionStrategy, Component, computed, DestroyRef, effect, ElementRef, inject, Injector, input, output, signal, untracked } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { Observable, Subscription, timer } from 'rxjs';
import type { ControlledCreature, ControlledCreatureAction, ControlledCreatureGroup, ControlledCreatureOption, ControlledCreatureProfile, ControlledCreatureSpell, ControlledCreatureSummary, CreatureControl, CreatureGroupKind, CreaturePresence, CreatureTextRule } from '../../../core/models/controlled-creature.model';
import { ControlledCreaturesApi, ControlledCreatureScope } from '../../../core/services/controlled-creatures-api.service';
import { CREATURE_TYPES } from '../../../features/dnd-reference/components/beast-feature-manager/creature-types';
import { DamageAffinities, DAMAGE_TYPES } from '../damage-affinities/damage-affinities';
import { creatureStatPresentation, creatureTerm } from './creature-stat-lines';
import { CreatureEntryDraft, hitDiceBounds, integerIn, newCreatureRequestId, newDraft, newEntry, prepareCreatureCreation } from './controlled-creature-draft';

type Selection = {groupId: number; creatureId: number};
type EndConfirmation = {groupId: number; creatureId: number | null; revision: number; label: string};
const KINDS: Record<CreatureGroupKind, string> = {companion: 'Compagnon', familiar: 'Familier', mount: 'Destrier', summon: 'Invocation', controlled: 'Créature contrôlée'};
const PRESENCE: Record<CreaturePresence, string> = {present: 'Présente', absent: 'Absente', ended: 'Terminée'};
const CONTROL: Record<CreatureControl, string> = {player: 'Joueur', gm: 'MJ', independent: 'Indépendante'};
const ABILITIES = [{key: 'str', label: 'FOR'}, {key: 'dex', label: 'DEX'}, {key: 'con', label: 'CON'}, {key: 'int', label: 'INT'}, {key: 'wis', label: 'SAG'}, {key: 'cha', label: 'CHA'}];
const SPEEDS: Record<string, string> = {walk: 'Marche', fly: 'Vol', swim: 'Nage', climb: 'Escalade', burrow: 'Fouissement'};
const SENSES: Record<string, string> = {darkvision:'Vision dans le noir', blindsight:'Vision aveugle', tremorsense:'Perception des vibrations', truesight:'Vision véritable', passive_perception:'Perception passive'};
const REFRESH_MS = 15000;

@Component({
  selector: 'app-controlled-creatures',
  standalone: true,
  imports: [FormsModule, KeyValuePipe, DamageAffinities],
  templateUrl: './controlled-creatures.html',
  styleUrl: './controlled-creatures.scss',
  changeDetection: ChangeDetectionStrategy.OnPush,
})
export class ControlledCreatures {
  readonly characterId = input<number | null>(null);
  readonly token = input<string | null>(null);
  readonly readOnly = input(false);
  readonly allowCreation = input(true);
  readonly initialCreatureId = input<number | null>(null);
  readonly activeGroupsChanged = output<boolean>();
  readonly creatureSummariesChanged = output<ControlledCreatureSummary[]>();
  readonly concentrationMayHaveChanged = output<void>();
  private readonly api = inject(ControlledCreaturesApi);
  private readonly destroyRef = inject(DestroyRef);
  private readonly document = inject(DOCUMENT);
  private readonly host = inject<ElementRef<HTMLElement>>(ElementRef);
  private readonly injector = inject(Injector);
  protected readonly scope = computed<ControlledCreatureScope | null>(() => {
    const id = this.characterId(), token = this.token();
    if (id !== null && token === null && integerIn(id, 1, 2147483647)) return {characterId:id};
    if (id === null && token) return {token};
    return null;
  });
  protected readonly gm = computed(() => this.scope() !== null && 'characterId' in this.scope()!);
  protected readonly groups = signal<ControlledCreatureGroup[]>([]);
  protected readonly loaded = signal(false);
  protected readonly refreshing = signal(false);
  protected readonly busy = signal(false);
  readonly mutationPending = this.busy.asReadonly();
  protected readonly listError = signal('');
  protected readonly commandError = signal('');
  protected readonly notice = signal('');
  protected readonly selection = signal<Selection | null>(null);
  protected readonly selectedGroup = computed(() => this.groups().find(group => group.id === this.selection()?.groupId) ?? null);
  protected readonly selectedCreature = computed(() => this.selectedGroup()?.creatures.find(creature => creature.id === this.selection()?.creatureId) ?? null);
  protected readonly selectedProfile = computed(() => this.selectedGroup()?.profiles.find(profile => profile.id === this.selectedCreature()?.referenceId) ?? null);
  protected readonly blocked = computed(() => this.readOnly() || this.busy() || !this.loaded() || !!this.listError());
  protected readonly visibleGroups = computed(() => this.gm() ? this.groups()
    : this.groups().map(group => ({...group, creatures:group.creatures.filter(creature => this.isPlayerCreature(creature))}))
      .filter(group => group.creatures.length > 0));
  protected readonly visibleCreatureCount = computed(() => this.visibleGroups().reduce((sum, group) =>
    sum + group.creatures.filter(creature => creature.presence !== 'ended').length, 0));
  protected readonly confirmation = signal<EndConfirmation | null>(null);
  protected readonly amount = signal<number | null>(null);
  protected readonly renameValue = signal('');
  protected readonly nextControl = signal<CreatureControl>('player');

  protected readonly creationOpen = signal(false);
  protected readonly options = signal<ControlledCreatureOption[]>([]);
  protected readonly optionsLoaded = signal(false);
  protected readonly optionsLoading = signal(false);
  protected readonly optionsError = signal('');
  protected readonly filterText = signal('');
  protected readonly filterType = signal('');
  protected draft = newDraft();
  private creationAttempt: {fingerprint: string; id: string} | null = null;
  // Do not keep a stale request alive when a dashboard changes selected character.
  private listSubscription?: Subscription;
  private commandSubscription?: Subscription;
  private optionsSubscription?: Subscription;
  private generation = 0;
  private pendingInitialCreatureId: number | null = null;

  protected readonly kinds = KINDS;
  protected readonly presenceLabels = PRESENCE;
  protected readonly controlLabels = CONTROL;
  protected readonly types = CREATURE_TYPES;
  protected readonly abilities = ABILITIES;
  protected readonly speedLabels = SPEEDS;
  protected readonly senseLabels = SENSES;
  protected readonly diceBounds = hitDiceBounds;
  protected readonly statPresentation = computed(() =>
    creatureStatPresentation(this.selectedProfile()?.statBlock ?? {}, DAMAGE_TYPES));
  protected readonly damageLabel = creatureTerm;
  protected isNumericSense(value: unknown): boolean { return typeof value === 'number' || (typeof value === 'string' && /^\d+(?:[.,]\d+)?$/.test(value.trim())); }
  protected sizeLabel(size: string): string {
    return ({tiny:'TP',small:'P',medium:'M',large:'G',huge:'TG',gargantuan:'Gig'} as Record<string,string>)[size.toLowerCase()] ?? size;
  }
  protected castingAbilityLabel(value: string): string {
    return ({STR:'Force',DEX:'Dextérité',CON:'Constitution',INT:'Intelligence',WIS:'Sagesse',CHA:'Charisme',CHOICE:'Au choix'} as Record<string,string>)[value.toUpperCase()] ?? value;
  }
  protected spellUsage(spell: ControlledCreatureSpell): string | null {
    if (spell.usage?.kind === 'at-will') return 'À volonté';
    if (spell.usage?.kind === 'limited') {
      const recharge = spell.usage.recharge === 'long-rest' ? ' / repos long' : spell.usage.recharge === 'short-rest' ? ' / repos court' : '';
      return spell.usage.maximum + ' utilisation' + (spell.usage.maximum === 1 ? '' : 's') + recharge;
    }
    return spell.usage?.kind === 'configured' ? 'Utilisation limitée (voir la capacité)' : null;
  }

  constructor() {
    effect(onCleanup => {
      const scope = this.scope();
      untracked(() => {
        ++this.generation;
        this.groups.set([]); this.loaded.set(false); this.refreshing.set(false); this.busy.set(false);
        this.selection.set(null); this.confirmation.set(null); this.amount.set(null);
        this.listError.set(''); this.commandError.set(''); this.notice.set('');
        this.creationOpen.set(false); this.options.set([]); this.optionsLoaded.set(false); this.optionsLoading.set(false);
        this.optionsError.set(''); this.filterText.set(''); this.filterType.set(''); this.draft = newDraft();
        this.creationAttempt = null;
        this.pendingInitialCreatureId = this.initialCreatureId();
        if (scope) this.reload();
      });
      if (!scope) return;
      const polling = timer(REFRESH_MS, REFRESH_MS).subscribe(() => {
        if (this.document.visibilityState !== 'hidden') this.reload();
      });
      const resume = () => { if (this.document.visibilityState === 'visible') this.reload(); };
      this.document.addEventListener('visibilitychange', resume);
      onCleanup(() => {
        ++this.generation;
        polling.unsubscribe(); this.listSubscription?.unsubscribe();
        this.commandSubscription?.unsubscribe(); this.optionsSubscription?.unsubscribe();
        this.document.removeEventListener('visibilitychange', resume);
      });
    });
  }

  protected reload(): void {
    const scope = this.scope();
    if (!scope || this.busy() || this.refreshing()) return;
    this.refreshing.set(true);
    const generation = this.generation;
    this.listSubscription = this.api.list(scope).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: ({groups}) => {
        if (generation !== this.generation) return;
        this.refreshing.set(false);
        this.loaded.set(true); this.listError.set('');
        this.groups.set(groups.filter(group => !group.endedAt));
        this.reconcileSelection();
        if (this.pendingInitialCreatureId !== null) {
          const id = this.pendingInitialCreatureId;
          this.pendingInitialCreatureId = null;
          for (const group of this.visibleGroups()) {
            const creature = group.creatures.find(item => item.id === id && item.presence !== 'ended');
            if (creature) { this.choose(group, creature, true); break; }
          }
        }
        this.emitSummary();
      },
      error: () => {
        if (generation !== this.generation) return;
        this.refreshing.set(false); this.listError.set('Impossible d’actualiser les créatures. Réessayez.');
        // An authorization error or lost connection must not keep showing old hidden mechanics.
        this.groups.set([]); this.selection.set(null); this.confirmation.set(null);
      },
    });
  }

  private emitSummary(): void {
    this.activeGroupsChanged.emit(this.visibleGroups().length > 0);
    if (!this.gm()) return;
    const summaries: ControlledCreatureSummary[] = [];
    for (const group of this.groups()) {
      for (const creature of group.creatures) {
        if (creature.presence === 'ended' || !creature.hitPoints) continue;
        summaries.push({
          id: creature.id, groupId: group.id, groupName: group.name, name: creature.name,
          control: creature.control, presence: creature.presence, hitPoints: creature.hitPoints,
          imageUrl: group.profiles.find(profile => profile.id === creature.referenceId)?.imageUrl ?? null,
        });
      }
    }
    this.creatureSummariesChanged.emit(summaries);
  }

  private isPlayerCreature(creature: ControlledCreature): boolean {
    return creature.presence !== 'ended' && creature.control === 'player' && creature.referenceId !== null;
  }

  protected choose(group: ControlledCreatureGroup, creature: ControlledCreature, navigateToDetail = false): void {
    if (!this.gm() && !this.isPlayerCreature(creature)) return;
    this.selection.set({groupId:group.id, creatureId:creature.id});
    this.renameValue.set(creature.name); this.nextControl.set(creature.control); this.amount.set(null);
    this.confirmation.set(null);
    if (navigateToDetail && this.document.defaultView?.matchMedia?.('(max-width: 1049px)')?.matches) {
      afterNextRender(() => {
        const panel = this.host.nativeElement.querySelector<HTMLElement>('.detail-card');
        panel?.focus({preventScroll:true});
        panel?.scrollIntoView?.({block:'start',behavior:'smooth'});
      }, {injector:this.injector});
    }
  }
  protected closeSelection(): void {
    this.selection.set(null); this.confirmation.set(null);
  }
  private reconcileSelection(): void {
    const confirmation = this.confirmation();
    if (confirmation && this.groups().find(group => group.id === confirmation.groupId)?.revision !== confirmation.revision) {
      this.confirmation.set(null);
      this.commandError.set('Le groupe a changé. Vérifiez son nouvel état avant de confirmer.');
    }
    const creature = this.selectedCreature();
    if (this.selection() && (!creature || (!this.gm() && !this.isPlayerCreature(creature)))) this.closeSelection();
    else if (creature && !creature.canEdit) {
      this.amount.set(null); this.renameValue.set(creature.name); this.nextControl.set(creature.control);
    }
  }

  protected profileFor(group: ControlledCreatureGroup, creature: ControlledCreature): ControlledCreatureProfile | undefined {
    return group.profiles.find(profile => profile.id === creature.referenceId);
  }
  protected typeLabel(type: string): string {
    return this.types.find(option => option.value === type)?.label ?? type;
  }
  protected hpPercent(creature: ControlledCreature): number {
    return creature.hitPoints ? Math.max(0, Math.min(100, 100 * creature.hitPoints.current / creature.hitPoints.maximum)) : 0;
  }
  protected abilityModifier(value: number | undefined): string {
    if (value === undefined) return '—';
    const modifier = Math.floor((value - 10) / 2);
    return modifier >= 0 ? '+' + modifier : String(modifier);
  }
  protected amountValid(action: 'damage' | 'heal' | 'temporary-hp'): boolean {
    return integerIn(this.amount(), action === 'temporary-hp' ? 0 : 1, 100000);
  }
  protected hpAction(action: 'damage' | 'heal' | 'temporary-hp'): void {
    const amount = this.amount();
    if (integerIn(amount, action === 'temporary-hp' ? 0 : 1, 100000)) this.act({action, amount});
  }
  protected guardianHeal(): void {
    const creature = this.selectedCreature();
    const healing = this.selectedProfile()?.shepherd?.guardianHealing;
    if (healing && creature?.presence === 'present' && creature.hitPoints
      && creature.hitPoints.current > 0 && creature.hitPoints.current < creature.hitPoints.maximum) {
      this.act({action:'heal',amount:healing});
    }
  }
  protected rename(): void {
    const name = this.renameValue().trim();
    if (name && name.length <= 160 && name !== this.selectedCreature()?.name) this.act({action:'rename',name});
  }
  protected setControl(): void {
    if (this.nextControl() !== this.selectedCreature()?.control) this.act({action:'set-control',control:this.nextControl()});
  }
  protected togglePresence(): void {
    const creature = this.selectedCreature();
    if (creature && creature.presence !== 'ended') this.act({action:'set-presence',presence:creature.presence === 'present' ? 'absent' : 'present'});
  }
  private act(command: ControlledCreatureAction): void {
    const scope = this.scope(), group = this.selectedGroup(), creature = this.selectedCreature();
    if (!scope || !group || !creature || this.blocked() || !creature.canEdit) return;
    if ((command.action === 'set-control' && (!this.gm() || !creature.canSetControl))
      || (command.action === 'set-presence' && !creature.canSetPresence)
      || (command.action === 'end' && !creature.canEnd)) return;
    this.run(this.api.act(scope, group.id, creature.id, group.revision, command), 'Créature mise à jour.');
  }

  protected confirmEnd(group: ControlledCreatureGroup, creature: ControlledCreature | null = null): void {
    if (this.blocked() || (creature ? !creature.canEnd : !group.canEnd)) return;
    this.confirmation.set({groupId:group.id, creatureId:creature?.id ?? null, revision:group.revision, label:creature?.name ?? group.name});
  }
  protected finishEnd(): void {
    const confirmation = this.confirmation(), scope = this.scope();
    if (!confirmation || !scope || this.blocked()) return;
    const group = this.groups().find(group => group.id === confirmation.groupId);
    if (!group || group.revision !== confirmation.revision) {
      this.confirmation.set(null); this.commandError.set('Groupe modifié, actualisez la liste.'); return;
    }
    if (confirmation.creatureId === null && group.canEnd) {
      this.run(this.api.end(scope, group.id, group.revision), 'Groupe terminé.');
    } else {
      const creature = group.creatures.find(creature => creature.id === confirmation.creatureId);
      if (creature?.canEnd && creature.canEdit) {
        this.run(this.api.act(scope, group.id, creature.id, group.revision, {action:'end'}), 'Créature terminée.');
      }
    }
  }

  private run(request: Observable<{group: ControlledCreatureGroup; replayed?: boolean}>, message: string, creating = false): void {
    // Cancel a background read before the write; it could otherwise overwrite the mutation response.
    this.listSubscription?.unsubscribe(); this.refreshing.set(false);
    this.busy.set(true); this.commandError.set(''); this.notice.set(''); this.confirmation.set(null);
    const generation = this.generation;
    this.commandSubscription = request.pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: ({group}) => {
        if (generation !== this.generation) return;
        this.busy.set(false);
        const endedConcentration = !!group.endedAt && this.groups().some(previous =>
          previous.id === group.id && previous.concentrationActive === true);
        this.groups.update(groups => {
          const next = groups.filter(item => item.id !== group.id);
          if (!group.endedAt) next.push(group);
          return next.sort((a,b) => a.id - b.id);
        });
        if (creating) {
          this.creationOpen.set(false); this.draft = newDraft(); this.creationAttempt = null;
          if (!group.endedAt && group.creatures[0]) this.choose(group, group.creatures[0]);
        } else {
          const creature = this.selectedCreature();
          if (creature) { this.renameValue.set(creature.name); this.nextControl.set(creature.control); }
          this.amount.set(null);
        }
        this.reconcileSelection();
        this.notice.set(message);
        if (endedConcentration) this.concentrationMayHaveChanged.emit();
        this.emitSummary();
      },
      error: (error: HttpErrorResponse) => {
        if (generation !== this.generation) return;
        this.busy.set(false);
        const reason = error.status === 409
          ? 'Le groupe a été modifié. Vérifiez les données actualisées avant de renouveler l’action.'
          : typeof error.error?.message === 'string' ? error.error.message : 'L’opération n’a pas pu être confirmée.';
        this.commandError.set(reason + (creating && (error.status === 0 || error.status >= 500) ? ' Réessayez sans modifier le formulaire pour éviter un doublon.' : ''));
        this.reload();
      },
    });
  }

  protected openCreation(): void {
    if (!this.allowCreation()) return;
    if (!this.gm() || this.blocked()) return;
    this.creationOpen.set(true); this.commandError.set('');
    if (!this.optionsLoaded()) this.loadOptions();
  }
  protected loadOptions(): void {
    const id = this.characterId();
    if (!this.gm() || id === null || this.optionsLoading() || this.busy()) return;
    this.optionsLoading.set(true); this.optionsError.set('');
    const generation = this.generation;
    this.optionsSubscription = this.api.references(id).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: ({references}) => {
        if (generation !== this.generation) return;
        this.options.set(references); this.optionsLoaded.set(true); this.optionsLoading.set(false);
      },
      error: () => {
        if (generation !== this.generation) return;
        this.optionsError.set('Impossible de charger le bestiaire.'); this.optionsLoading.set(false);
      },
    });
  }
  protected filteredOptions(row: CreatureEntryDraft): ControlledCreatureOption[] {
    const query = this.filterText().toLocaleLowerCase('fr').trim();
    return this.options().filter(option => option.id === row.referenceId ||
      ((!this.filterType() || option.creatureType === this.filterType()) &&
       (!query || `${option.name ?? ''} ${option.slug} ${option.creatureSubtypes.join(' ')}`.toLocaleLowerCase('fr').includes(query))));
  }
  protected referenceFor(row: CreatureEntryDraft): ControlledCreatureOption | undefined {
    return this.options().find(option => option.id === row.referenceId);
  }
  protected selectReference(row: CreatureEntryDraft, id: number | null): void {
    row.referenceId = id; row.useRolled = false; row.rolls = '';
  }
  protected addEntry(): void {
    if (this.draft.entries.length < 64 && !this.busy()) this.draft.entries = [...this.draft.entries,newEntry()];
  }
  protected removeEntry(index: number): void {
    if (!this.busy() && this.draft.entries.length > 1) this.draft.entries = this.draft.entries.filter((_,i) => index !== i);
  }
  protected submitCreation(): void {
    const id = this.characterId();
    if (id === null || !this.gm() || !this.allowCreation() || this.blocked() || !this.optionsLoaded()) return;
    const prepared = prepareCreatureCreation(this.draft, this.options());
    if (typeof prepared === 'string') { this.commandError.set(prepared); return; }
    const fingerprint = JSON.stringify(prepared);
    const previous = this.creationAttempt;
    const attempt = previous && previous.fingerprint === fingerprint ? previous : {fingerprint,id:newCreatureRequestId()};
    this.creationAttempt = attempt;
    this.run(this.api.create(id, {...prepared, requestId:attempt.id}), 'Groupe attribué.', true);
  }

  protected legacyRules(profile: ControlledCreatureProfile, kind: 'actions' | 'traits'): {name: string; description: string}[] {
    const raw = profile.statBlock[kind];
    const existing = new Set((kind === 'actions' ? profile.naturalWeapons : profile.features).map(rule => rule.name.toLocaleLowerCase('fr')));
    if (!Array.isArray(raw)) return [];
    return raw.filter((rule): rule is CreatureTextRule => !!rule && typeof rule === 'object')
      .map(rule => ({name:rule.translatedName || rule.name || '', description:rule.translatedDescription || rule.description || rule.desc || ''}))
      .filter(rule => typeof rule.name === 'string' && typeof rule.description === 'string' && rule.name && !existing.has(rule.name.toLocaleLowerCase('fr')));
  }
  protected imageFailed(event: Event): void {
    const image = event.target as HTMLImageElement;
    if (!image.src.endsWith('/assets/beast-placeholder.svg')) image.src = '/assets/beast-placeholder.svg';
  }
}
