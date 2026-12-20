import { isDivineSmite, divineSmiteDice } from './divine-smite';
import { Component, DestroyRef, HostListener, OnChanges, OnInit, SimpleChanges, computed, inject, input, output, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { Location } from '@angular/common';
import { HttpClient, HttpErrorResponse } from '@angular/common/http';
import { Observable, finalize } from 'rxjs';

import { SpellQuickList, spellSchoolIcon } from '../spell-quick-list/spell-quick-list';
import { SpellHistorical } from '../../../character-detail/components/character-spells/spell-historical';
import { SpellCastDialog, SpellCastSelection } from '../spell-cast-dialog/spell-cast-dialog';
import { PlayerSpell } from '@core/services/character-session-state-api.service';
import { CharacterResource } from '@core/models/character.model';
import { PlayerSpellApiService, PlayerSpellChoice, PlayerSpellView } from '@core/services/player-spell-api.service';
import { availableSpellCastMethods, createSpellCastCommand, metamagicReasonLabel, spellHitPointEffect, SpellCastCommand, SpellCastResponse } from '@core/models/spell-cast.model';

@Component({
  selector: 'app-player-spells',
  standalone: true,
  imports: [FormsModule, RouterLink, SpellQuickList, SpellCastDialog, SpellHistorical],
  templateUrl: './player-spells.html',
  styleUrl: './player-spells.scss',
})
export class PlayerSpells implements OnInit, OnChanges {
  readonly otherChoices = computed(() => (this.view()?.choices ?? []).filter(choice => choice.kind !== 'class'));
  historicalSaved(): void { this.refreshRequired = true; this.loadIfNeeded(); this.changed.emit(); }
  readonly spells = input.required<PlayerSpell[]>();
  readonly smiteSpell = input<PlayerSpell | null>(null);
  readonly isDivineSmite = isDivineSmite;
  readonly levelFilter = input<number | null>(null);
  readonly accessToken = input('');
  readonly readonly = input(true);
  readonly revision = input(0);
  readonly resources = input<readonly Pick<CharacterResource, 'id' | 'currentValue'>[]>([]);
  readonly prioritizePreparation = input(false);
  readonly mode = input<'portal' | 'spellbook' | 'details'>('portal');
  readonly detailSpell = input<PlayerSpell | null>(null);
  readonly quickSelection = input<PlayerSpell | null>(null);
  readonly panelVisible = input(true);
  private refreshRequired = true;
  private reading = false;
  private spellFingerprint: string | undefined;
  readonly quickCombat = input(false);
  readonly dialogCombat = signal(false);
  readonly dialogSpell = signal<PlayerSpell | null>(null);
  readonly dialogOpen = signal(false);
  readonly dialogSources = computed(() => this.displayed().filter(spell => spell.spellId === this.dialogSpell()?.spellId)
    .map(spell => this.dialogCombat() && spell.castingAvailability ? { ...spell, castingAvailability: {
      ...spell.castingAvailability, methods: spell.castingAvailability.methods.filter(method => method.kind !== 'ritual'),
    } } : spell));
  openCastDialog(spell: PlayerSpell, combat = false): void {
    if (this.mode() !== 'portal' || !this.accessToken()) return;
    if (!this.pendingCast()) {
      this.dialogCombat.set(combat);
      this.dialogSpell.set(spell); this.castError.set(''); this.castSuccess.set('');
    }
    this.dialogOpen.set(true);
  }
  closeCastDialog(): void { if (!this.castSaving()) this.dialogOpen.set(false); }
  selectQuickSpell(spell: PlayerSpell): void {
    if (this.mode() === 'portal') {
      this.selection.set(spell);
      this.openCastDialog(spell);
    } else {
      this.select(spell);
    }
  }
  confirmDialogSelection(choice: SpellCastSelection): void {
    if (!this.dialogOpen() || this.pendingCast() || this.castSuccess()) return;
    const source = this.dialogSources().find(spell => spell.key === choice.sourceKey);
    if (!source) return;
    if (isDivineSmite(source)) { this.spendDivineSmite(source, choice); return; }
    this.selection.set(source);
    this.castChoice.set(this.castMethodKey({ kind: choice.method, castingLevel: choice.castingLevel }));
    this.confirmCast(choice);
  }
  private spendDivineSmite(source: PlayerSpell, choice: SpellCastSelection): void {
    if (this.readonly() || this.castingBlocked() || this.busy() || this.castSaving() || this.castSuccess() || !this.accessToken()) return;
    const method = availableSpellCastMethods(source).find(m => m.kind === choice.method && m.castingLevel === choice.castingLevel);
    if (!method?.poolSlug) return;
    const dice = divineSmiteDice(method.castingLevel);
    this.castSaving.set(true); this.casting.emit(true); this.castError.set('');
    this.http.post(`/api/public/characters/${encodeURIComponent(this.accessToken())}/divine-smite`, { resourceId: method.poolSlug })
      .pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
        next: () => { this.castSuccess.set(`Emplacement consommé. ${dice}d8 radiants (${dice + 1}d8 contre un fiélon ou mort-vivant).`); this.changed.emit(); this.castSaving.set(false); this.casting.emit(false); },
        error: response => { this.castError.set(response?.error?.message ?? 'Résultat incertain : vérifiez les emplacements avant de réessayer.'); this.changed.emit(); this.castSaving.set(false); this.casting.emit(false); },
      });
  }
  readonly changed = output<void>();
  // Action spéciale virtuelle : ce n'est pas un sort appris ou préparé.
  readonly wildShapeActive = input(false);
  readonly lunarIconUrl = input<string | undefined>(undefined);
  readonly lunarQuickRequest = input(0);
  readonly lunarDialogOpen = signal(false);
  openLunarDialog(): void {
    if (!this.wildShapeActive() || !this.moonDruid() || this.readonly() || this.lunarBusy()) return;
    this.lunarError.set(''); this.lunarSuccess.set(''); this.lunarDialogOpen.set(true);
  }
  closeLunarDialog(): void { if (!this.lunarBusy()) this.lunarDialogOpen.set(false); }
  readonly moonDruid = input(false);
  readonly lunarLevel = signal(1);
  readonly lunarBusy = signal(false);
  readonly lunarError = signal('');
  readonly lunarSuccess = signal('');
  readonly lunarSlots = computed(() => this.resources()
    .filter(resource => /^spell-slot-[1-9]$/.test(resource.id) && (resource.currentValue ?? 0) > 0)
    .map(resource => ({ level: Number(resource.id.substring('spell-slot-'.length)), remaining: resource.currentValue ?? 0 }))
    .sort((a, b) => a.level - b.level));
  lunarSlotAvailable(): boolean { return this.lunarSlots().some(slot => slot.level === this.lunarLevel()); }
  lunarHeal(levelOverride?: number): void {
    if (!this.wildShapeActive() || !this.moonDruid() || this.readonly() || this.lunarBusy() || !this.accessToken()) return;
    const level = Number(levelOverride ?? this.lunarLevel());
    if (!this.lunarSlots().some(slot => slot.level === level)) return;
    this.lunarBusy.set(true); this.lunarError.set(''); this.lunarSuccess.set(''); this.casting.emit(true);
    this.http.post<{ wildShape: { active: { hitPoints: { current: number; maximum: number } } } }>(
      `/api/public/characters/${encodeURIComponent(this.accessToken())}/wild-shape/lunar-heal`, { slotLevel: level },
    ).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: response => {
        this.lunarBusy.set(false); this.casting.emit(false);
        this.lunarSuccess.set(`Emplacement de niveau ${level} consommé. Lancez ${level}d8, puis appliquez le total dans État → Soins.`);
        this.changed.emit();
      },
      error: response => {
        this.lunarBusy.set(false); this.casting.emit(false);
        this.lunarError.set(response?.error?.message ?? 'Guérison lunaire impossible.');
      },
    });
  }
  readonly castingBlocked = input(false);
  readonly castCompleted = output<SpellCastResponse>();
  readonly casting = output<boolean>();
  readonly castSaving = signal(false);
  readonly pendingCast = signal<{ command: SpellCastCommand; name: string; source: string } | null>(null);
  readonly castError = signal('');
  readonly castSuccess = signal('');
  readonly castUncertain = signal(false);
  readonly castChoice = signal('');
  canLeavePreparation(): boolean {
    return !(this.castSaving() || this.castUncertain()) || window.confirm('Le résultat du lancement est incertain. Quitter perdra la commande permettant de vérifier ce lancement. Quitter quand même ?');
  }
  @HostListener('window:beforeunload', ['$event'])
  protectPendingCast(event: BeforeUnloadEvent): void {
    if (this.castSaving() || this.castUncertain()) { event.preventDefault(); event.returnValue = ''; }
  }
  readonly castingSpell = computed(() => this.displayed().find(spell => spell.key && spell.key === this.selectedSpell()?.key));
  readonly castMethods = computed(() => availableSpellCastMethods(this.castingSpell()));
  readonly chosenCastMethod = computed(() => this.castMethods().find(method => this.castMethodKey(method) === this.castChoice()));
  readonly canCast = computed(() => this.mode() === 'portal' && !!this.accessToken() && !this.readonly()
    && !this.castingBlocked() && !this.busy() && !this.castSaving() && !this.pendingCast() && !!this.chosenCastMethod());
  castMethodKey(method: { kind: string; castingLevel: number | null }): string { return `${method.kind}:${method.castingLevel}`; }
  confirmCast(selection?: SpellCastSelection): void {
    const method = this.chosenCastMethod(); const spell = this.castingSpell();
    if (!this.canCast() || !spell?.key || !method || isDivineSmite(spell)) return;
    if (!!spell.details?.hasInvocationRule !== !!selection?.invocation) return;
    const effect = spellHitPointEffect(spell);
    const policy = spell.temporaryEffect?.targeting;
    const selfEffect = spell.temporaryEffect?.target === 'self';
    const hasTargets = !selfEffect && (!!policy || !!effect);
    if (selfEffect && (selection?.targetCharacterIds !== undefined || method.castingLevel < (policy?.baseLevel ?? 1))) return;
    const minimumLevel = policy?.baseLevel ?? (effect === 'mage-armor' ? 1 : effect === 'aid' ? 2 : 6);
    const maximumTargets = policy
      ? policy.maximumTargets + (method.castingLevel - policy.baseLevel) * policy.additionalTargetsPerLevel
      : effect === 'mage-armor' ? 1 : effect === 'aid' ? 3 : 12;
    if (selection?.metamagic && !method.metamagics?.some(option => option.key === selection.metamagic && option.status === 'available')) return;
    if (selection?.metamagics?.some(key => !method.metamagics?.some(option => option.key === key && option.status === 'available'))) return;
    if (method.kind === 'progression' && method.costMode === 'variable') {
      const cost = selection?.progressionCost;
      if (cost === undefined || !Number.isInteger(cost) || cost < 1 || cost > 2147483647) return;
    }
    const targets = selection?.targetCharacterIds;
    const roll = selection?.hitPointRoll;
    if (hasTargets && (!targets || (!policy && targets.length < 1) || targets.length > maximumTargets
      || targets.some(id => !Number.isInteger(id) || id < 1) || new Set(targets).size !== targets.length
      || method.castingLevel < minimumLevel
      || effect === 'feast' && (roll === undefined || !Number.isInteger(roll) || roll < 2 || roll > 20))) return;
    this.pendingCast.set({ command: createSpellCastCommand({ revision: Math.max(this.revision(), this.view()?.revision ?? 0),
      sourceKey: spell.key, method: method.kind, castingLevel: method.castingLevel,
      ...(hasTargets ? { targetCharacterIds: targets } : {}),
      ...(method.kind === 'progression' && method.costMode === 'variable'
        ? { progressionCost: selection?.progressionCost }
        : {}),
      ...(effect === 'feast' ? { hitPointRoll: roll } : {}),
      ...(selection?.metamagic ? { metamagic: selection.metamagic } : {}),
      ...(selection?.metamagics ? { metamagics: selection.metamagics } : {}),
      ...(selection?.invocation ? { invocation: selection.invocation } : {}),
    }), name: spell.name, source: spell.source });
    this.sendCast();
  }
  retryCast(): void { if (this.castUncertain() && !this.castSaving() && !this.castingBlocked()) this.sendCast(); }
  dismissCastRefusal(): void {
    if (this.castSaving() || this.castUncertain()) return;
    this.pendingCast.set(null); this.castError.set(''); this.castChoice.set('');
    this.closeCastDialog();
  }
  refreshAfterCastRefusal(): void {
    if (this.castSaving() || this.castUncertain()) return;
    this.dismissCastRefusal(); this.changed.emit();
  }
  private sendCast(): void {
    const pending = this.pendingCast();
    if (!pending || this.castSaving()) return;
    this.castSaving.set(true); this.casting.emit(true); this.castError.set(''); this.castSuccess.set('');
    this.api.cast(this.accessToken(), pending.command).pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: response => {
        this.castCompleted.emit(response);
        this.view.update(view => view ? { ...view, spells: response.spells, revision: response.revision } : null);
        this.pendingCast.set(null); this.castChoice.set(''); this.castUncertain.set(false);
        this.castSuccess.set(`${pending.name} · ${pending.source} : lancement confirmé${response.replayed ? ' (déjà enregistré)' : ''}.${response.cast?.invocationGroupId ? ' Consultez l’onglet Créatures.' : response.cast?.invocationRenewedCreatureIds ? ' Contrôle renouvelé sur '+response.cast.invocationRenewedCreatureIds.length+' créature(s).' : ''}`);
        this.castSaving.set(false); this.casting.emit(false);
      },
      error: (error: HttpErrorResponse) => {
        const refused = [400, 404, 409, 422].includes(error.status);
        const reason = error.error?.message;

        this.castUncertain.set(!refused);

        this.castError.set(refused
          ? ({
              400: 'Commande invalide.',
              404: 'Accès au personnage indisponible.',
              409: 'Conflit : actualisez la fiche avant une nouvelle tentative.',
              422: 'Ce moyen de lancement n’est plus disponible.'
            }[error.status] ?? 'Lancement refusé.')
          : 'Résultat incertain. Réessayez la même commande pour vérifier le lancement sans le payer deux fois.');

        if (error.status === 422 && typeof reason === 'string' && reason.trim()) {
          const targetMessages: Record<string, string> = {
            invalid_targets: 'La liste des bénéficiaires est invalide.',
            duplicate_targets: 'Un personnage ne peut être sélectionné plusieurs fois.',
            invalid_spell_targets: 'Le nombre de bénéficiaires est invalide pour ce niveau de lancement.',
            invalid_spell_target: 'Un bénéficiaire ne participe pas à cette session ou n’est plus disponible.',
            invalid_effect_casting_level: 'Ce niveau de lancement est insuffisant pour cet effet.',
            invocation_selection_required: 'Choisissez les créatures à invoquer.',
            invocation_gm_selection_required: 'Le choix des créatures appartient au MJ.',
            invalid_invocation_option: 'Cette option d’invocation n’est plus disponible.',
          };
          if (
            reason.startsWith('metamagic_') ||
            reason.startsWith('sorcery_points_') ||
            reason === 'insufficient_sorcery_points'
          ) {
            this.castError.set(metamagicReasonLabel(reason));
          } else if (targetMessages[reason]) {
            this.castError.set(targetMessages[reason]);
          } else if (!/^[a-z0-9_]+$/i.test(reason.trim())) {
            this.castError.set(reason.trim());
          }
        }

        this.castSaving.set(false);
        this.casting.emit(false);
      },
    });
  }
  private readonly http = inject(HttpClient);
  private readonly api = inject(PlayerSpellApiService);
  private readonly destroyRef = inject(DestroyRef);
  private readonly router = inject(Router);
  private readonly route = inject(ActivatedRoute);
  private readonly location = inject(Location);
  private skipPreparationRedirect = false;
  readonly view = signal<PlayerSpellView | null>(null);
  readonly showInactiveItemSpells = signal(false);
  readonly inactiveItemSpellCount = computed(() => {
    const view = this.view();
    const spells = view && view.revision > this.revision() ? view.spells : this.spells();
    return spells.filter(spell => spell.itemGrant?.active === false).length;
  });
  readonly busy = signal(false);
  readonly error = signal('');
  readonly success = signal('');
  readonly preparationAvailable = computed(() => this.view()?.spellPreparationAllowed === true
    && (this.view()?.preparations.length ?? 0) > 0);
  readonly displayed = computed(() => {
    const view = this.view();
    const spells = view && view.revision > this.revision() ? view.spells : this.spells();
    const visible = this.showInactiveItemSpells() ? spells : spells.filter(spell => spell.itemGrant?.active !== false);
    const smite = this.smiteSpell();
    return this.mode() === 'spellbook' ? visible.filter(spell => spell.inSpellbook) : this.mode() === 'portal' && smite ? [...visible, smite] : visible;
  });
  private readonly selection = signal<PlayerSpell | null>(null);
  readonly selectedSpell = computed(() => {
    const selected = this.mode() === 'details' ? this.detailSpell() : this.selection();
    return selected === null ? null : this.displayed().find(spell => this.spellKey(spell) === this.spellKey(selected)) ?? selected;
  });
  readonly hasSpellbook = computed(() => this.displayed().some(spell => spell.inSpellbook)
    || this.view()?.preparations.some(plan => plan.learningStyle === 'spellbook') === true);
  readonly unpreparedRituals = computed(() => this.displayed().filter(spell => !spell.known && spell.prepared !== true
    && spell.castingAvailability?.methods.some(method => method.kind === 'ritual' && method.status === 'available')));
  readonly sections = computed(() => this.mode() === 'spellbook'
    ? [...new Set(this.displayed().map(spell => spell.level))].sort((a, b) => (a ?? 10) - (b ?? 10)).map(level => ({
        key: `level-${level ?? 'unknown'}`, title: level === null ? 'Niveau inconnu' : level === 0 ? 'Tours de magie' : `Niveau ${level}`,
        description: '', spells: this.displayed().filter(spell => spell.level === level),
      }))
    : [
    { key: 'known', title: 'Sorts connus', description: 'Tours de magie et sorts appris ou octroyés.', spells: this.displayed().filter(spell => spell.known) },
    { key: 'prepared', title: 'Sorts préparés', description: 'Votre sélection actuelle et les sorts toujours préparés.', spells: this.displayed().filter(spell => spell.prepared === true) },
    ...(this.unpreparedRituals().length ? [{ key: 'rituals', title: 'Rituels disponibles', description: 'Rituels autorisés sans préparation.', spells: this.unpreparedRituals() }] : []),
    { key: 'other', title: 'Autres sorts du répertoire', description: 'Consulter les autres sources de sorts.',
      spells: this.displayed().filter(spell => !spell.known && spell.prepared !== true && !this.unpreparedRituals().includes(spell)) },
  ]);
  readonly editable = computed(() => !this.readonly() && this.view()?.editable === true && !this.busy() && !this.castSaving() && !this.pendingCast());
  readonly selections: Record<string, number> = {};
  spellKey(spell: PlayerSpell): string { return spell.key ?? `${spell.sourceType}:${spell.source}:${spell.spellId}`; }
  select(spell: PlayerSpell): void {
  this.castChoice.set('');
  const current = this.selection();

  if (current && this.spellKey(current) === this.spellKey(spell)) {
    this.selection.set(null);
  } else {
    this.selection.set(spell);
  }
}
  readonly schoolIcon = spellSchoolIcon;
  readonly schoolLabel = (school: string | null): string => ({
    abjuration: 'Abjuration', conjuration: 'Invocation', divination: 'Divination', enchantment: 'Enchantement',
    evocation: 'Évocation', illusion: 'Illusion', necromancy: 'Nécromancie', transmutation: 'Transmutation',
  } as Record<string, string>)[school ?? ''] ?? 'École non renseignée';
  ngOnInit(): void {
    if (this.prioritizePreparation()) {
      const state = this.location.getState() as { skipSpellPreparationRedirect?: boolean };
      this.skipPreparationRedirect = state?.skipSpellPreparationRedirect === true;
    }
    this.loadIfNeeded();
  }
  ngOnChanges(changes?: SimpleChanges): void {
    if (changes?.['lunarQuickRequest'] && this.lunarQuickRequest() > 0) this.openLunarDialog();
    if (changes?.['quickSelection'] && this.quickSelection()) {
      this.selection.set(this.quickSelection()); this.castChoice.set('');
      this.openCastDialog(this.quickSelection()!, this.quickCombat());
    }
    if (changes?.['spells']) {
      // Profile objects are replaced by polling, even when their contents are identical.
      const fingerprint = JSON.stringify(this.spells());
      const alreadyReceived = this.view() && this.view()!.revision >= this.revision()
        && JSON.stringify(this.view()!.spells) === fingerprint;
      if (this.spellFingerprint !== fingerprint && !alreadyReceived) this.refreshRequired = true;
      this.spellFingerprint = fingerprint;
    }
    if (changes?.['accessToken'] || changes?.['panelVisible'] && this.panelVisible() && !this.reading
      || changes?.['revision'] && this.revision() > (this.view()?.revision ?? -1)) this.refreshRequired = true;
    this.loadIfNeeded();
    if (this.panelVisible() && this.prioritizePreparation() && this.mode() === 'portal' && this.view()?.editable && !this.readonly() && this.preparationAvailable() && !this.skipPreparationRedirect && !this.pendingCast()) {
      void this.router.navigate(['prepare-spells'], { relativeTo: this.route, replaceUrl: true });
    }
  }
  reload(): void {
    // Multiple callers while a read is running share that read. Input changes still
    // mark it dirty in ngOnChanges and cause one catch-up read when it completes.
    if (!this.reading) this.refreshRequired = true;
    this.loadIfNeeded();
  }
  private loadIfNeeded(): void {
    if (!this.refreshRequired || !this.panelVisible() || !this.accessToken() || this.busy() || this.castSaving()) return;
    this.refreshRequired = false;
    this.reading = true;
    const token = this.accessToken();
    this.busy.set(true);
    this.api.get(token).pipe(takeUntilDestroyed(this.destroyRef), finalize(() => {
      this.reading = false;
      this.busy.set(false);
      if (!this.destroyRef.destroyed) this.loadIfNeeded();
    })).subscribe({
      next: view => {
        if (token !== this.accessToken() || view.revision < (this.view()?.revision ?? -1)) return;
        this.view.set(view);
        if (!view.spellPreparationAllowed) this.skipPreparationRedirect = false;
        if (this.panelVisible() && this.prioritizePreparation() && this.mode() === 'portal' && !this.skipPreparationRedirect
          && !this.readonly() && view.editable && this.preparationAvailable() && !this.pendingCast()) {
          void this.router.navigate(['prepare-spells'], { relativeTo: this.route, replaceUrl: true });
        }
      }, error: error => this.failed(error),
    });
  }
  choose(choice: PlayerSpellChoice): void {
    const spellId = Number(this.selections[choice.key]);
    if (!this.editable() || !spellId || !choice.available.some(spell => spell.id === spellId)) return;
    this.save(this.api.choose(this.accessToken(), this.view()!.revision, choice, spellId), 'Sort appris.');
  }
  private save(request: Observable<PlayerSpellView>, message: string): void {
    this.busy.set(true); this.error.set(''); this.success.set('');
    request.pipe(takeUntilDestroyed(this.destroyRef)).subscribe({
      next: view => {
        this.view.set(view); this.busy.set(false); this.success.set(message);
        for (const key of Object.keys(this.selections)) delete this.selections[key];
        this.changed.emit();
        this.loadIfNeeded();
      },
      error: error => { this.busy.set(false); this.failed(error); if (error.status === 409) this.reload(); },
    });
  }
  private failed(error: HttpErrorResponse): void { this.error.set(error.error?.message || error.error?.detail || 'Impossible de charger ou modifier les sorts.'); }
  readonly abilityLabel = (value: string | null): string => ({
    strength: 'Force', dexterity: 'Dextérité', constitution: 'Constitution',
    intelligence: 'Intelligence', wisdom: 'Sagesse', charisma: 'Charisme',
  } as Record<string, string>)[value ?? ''] ?? 'Non définie';
  readonly bonus = (value: number | null): string => value === null ? '—' : `${value >= 0 ? '+' : ''}${value}`;
}
