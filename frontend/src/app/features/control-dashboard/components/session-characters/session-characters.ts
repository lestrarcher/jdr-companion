import {
  Component,
  DestroyRef,
  OnInit,
  computed,
  inject,
  input,
  output,
  signal,
} from '@angular/core';
import { forkJoin, timer } from 'rxjs';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { finalize } from 'rxjs/operators';

import {
  DndReferenceApiService,
  ProgressionReference,
} from '@core/services/dnd-reference-api.service';

import {
  CharacterApiResponse,
  CharacterApiService,
} from '@core/services/character-api.service';

import {
  DashboardCharacterSessionState,
  CharacterSessionStateApiService,
} from '@core/services/character-session-state-api.service';

import {
  MagicItemApiService,
} from '@core/services/magic-item-api.service';

import {
  CharacterMagicItemInventoryResponse,
  CharacterMagicItemResponse,
  MagicItemResponse,
} from '@core/services/public-character-magic-item-api.service';

import {
  RestRequestApiResponse,
} from '@core/services/rest-request-api.service';

import {
  ActiveEffectTermination,
  MaximumHitPointAdjustment,
  SessionCharacterView,
} from './session-character.models';

import { RestRequests } from './rest-requests/rest-requests';
import { ActiveCharacterCard } from './active-character-card/active-character-card';
import { AvailableCharacters } from './available-characters/available-characters';
import { ItemAssignmentModal } from './item-assignment-modal/item-assignment-modal';
import { CharacterStatisticsModal } from './character-statistics-modal/character-statistics-modal';
import { CharacterProgressionModal } from './character-progression-modal/character-progression-modal';
import type { ControlledCreatureSummary, CreatureControl } from '../../../../core/models/controlled-creature.model';
import { CharacterCreaturesModal } from './character-creatures-modal/character-creatures-modal';

export interface RestRequestResolution {
  requestId: number;
  approved: boolean;
}

@Component({
  selector: 'app-session-characters',
  imports: [
    RestRequests,
    ActiveCharacterCard,
    AvailableCharacters,
    ItemAssignmentModal,
    CharacterStatisticsModal,
    CharacterProgressionModal,
    CharacterCreaturesModal,
  ],
  templateUrl: './session-characters.html',
  styleUrl: './session-characters.scss',
})
export class SessionCharacters implements OnInit {
  private readonly destroyRef = inject(DestroyRef);
  protected readonly changingInspirationId = signal<number | null>(null);
  private readonly progressionReferenceApi = inject(DndReferenceApiService);
  private readonly characterApi = inject(CharacterApiService);
  private readonly characterSessionStateApi = inject(
    CharacterSessionStateApiService,
  );
  private readonly magicItemApi = inject(MagicItemApiService);

  private readonly progressionReferences = signal<ProgressionReference[]>([]);
  private progressionRequestRevision = 0;
  private inventoryRequestRevision = 0;
  private catalogRequestRevision = 0;

  readonly campaignId = input.required<number>();
  readonly sessionId = input.required<number>();

  readonly restRequests = input.required<RestRequestApiResponse[]>();
  readonly resolvingRestRequestId = input<number | null>(null);
  readonly restRequestError = input<string | null>(null);
  readonly restRequestResolved = output<RestRequestResolution>();
  readonly restRequestsRefreshRequested = output<void>();
  readonly refreshingRestRequests = input(false);
  readonly sessionLive = input(false);

  protected readonly campaignCharacters = signal<CharacterApiResponse[]>([]);
  protected readonly sessionStates =
    signal<DashboardCharacterSessionState[]>([]);

  protected readonly loading = signal(false);
  protected readonly refreshingCharacters = signal(false);
  protected readonly changingCharacterId = signal<number | null>(null);
  protected readonly changingLevelUpPermissionId = signal<number | null>(null);
  protected readonly changingMaximumHitPointsId = signal<number | null>(null);
  protected readonly endingActiveEffectId = signal<number | null>(null);
  protected readonly characterActionError = signal<string | null>(null);
  protected readonly characterActionFeedback = signal<string | null>(null);

  protected readonly catalog = signal<MagicItemResponse[]>([]);
  protected readonly catalogLoading = signal(false);
  protected readonly selectedCharacter =
    signal<SessionCharacterView | null>(null);
  protected readonly selectedMagicItemId = signal<number | null>(null);
  protected readonly assigningItem = signal(false);
  protected readonly assignmentFeedback = signal<string | null>(null);

  protected readonly creaturesSelection = signal<{characterId: number; creatureId: number} | null>(null);
  private readonly creatureSummaryEpochs = new Map<number, number>();
  protected readonly creaturesCharacter = computed(() =>
    this.activeCharacters().find(entry => entry.character.id === this.creaturesSelection()?.characterId) ?? null,
  );
  private readonly statisticsCharacterId = signal<number | null>(null);
  protected readonly statisticsError = signal<string | null>(null);
  protected readonly statisticsInventory =
    signal<CharacterMagicItemInventoryResponse | null>(null);
  protected readonly statisticsLoading = signal(false);
  protected readonly removingItem = signal(false);
  protected readonly rechargingDawn = signal(false);
  protected readonly rechargingSessionDawn = signal(false);

  private readonly progressionCharacterId = signal<number | null>(null);
  private readonly selectedProgressionSlug = signal<string | null>(null);

  protected readonly progressionReferenceLoading = signal(false);
  protected readonly progressionReferenceError = signal<string | null>(null);
  protected readonly expandedStageIds =
    signal<ReadonlySet<number>>(new Set());
  protected readonly progressionTab =
    signal<'phases' | 'actions'>('phases');

  protected readonly characters = computed<SessionCharacterView[]>(() => {
    const states = this.sessionStates();

    return this.campaignCharacters().map(character => {
      const sessionState =
        states.find(state => state.character.id === character.id) ?? null;

      return {
        character,
        sessionState,
        participating: sessionState?.participating ?? false,
      };
    });
  });

  protected readonly activeCharacters = computed(() =>
    this.characters().filter(character => character.participating),
  );

  protected readonly sessionCreatures = computed(() => this.activeCharacters().flatMap(owner =>
    (owner.sessionState?.controlledCreatures ?? []).map(creature => ({owner, creature})),
  ));
  protected readonly creatureControlLabels: Record<CreatureControl, string> = {
    player: 'Joueur', gm: 'MJ', independent: 'Indépendante',
  };

  protected creatureHealthPercentage(creature: ControlledCreatureSummary): number {
    return Math.max(0, Math.min(100, 100 * creature.hitPoints.current / Math.max(1, creature.hitPoints.maximum)));
  }

  protected creatureImageFailed(event: Event): void {
    const image = event.target as HTMLImageElement;
    if (!image.src.endsWith('/assets/beast-placeholder.svg')) image.src = '/assets/beast-placeholder.svg';
  }

  protected readonly availableCharacters = computed(() =>
    this.characters().filter(character => !character.participating),
  );

  protected readonly hasCharacters = computed(
    () => this.campaignCharacters().length > 0,
  );

  protected readonly hasActiveCharacters = computed(
    () => this.activeCharacters().length > 0,
  );

  protected readonly statisticsCharacter = computed(() =>
    this.characters().find(
      entry => entry.character.id === this.statisticsCharacterId(),
    ) ?? null,
  );

  protected readonly progressionCharacter = computed(() =>
    this.characters().find(
      entry => entry.character.id === this.progressionCharacterId(),
    ) ?? null,
  );

  protected readonly progressionDetails = computed(() => {
    const session = this.progressionCharacter()?.sessionState;

    return (session?.character.progressions ?? []).map(progression => {
      const reference = this.progressionReferences().find(
        definition => definition.id === progression.definitionId,
      );

      const current =
        session?.state.progressions.find(
          value => value.id === progression.slug,
        )?.currentValue ?? null;

      const stages = [...(reference?.stages ?? [])].sort(
        (a, b) => a.minimumValue - b.minimumValue,
      );

      const stage =
        current === null
          ? null
          : stages.find(candidate =>
              current >= candidate.minimumValue
              && (
                candidate.maximumValue === null
                || current <= candidate.maximumValue
              ),
            ) ?? null;

      return {
        ...progression,
        ...(reference ?? {}),
        current,
        stage,
        stages,
        referenceAvailable: reference !== undefined,
        adjustmentRules: [...(reference?.adjustmentRules ?? [])].sort(
          (a, b) =>
            a.displayOrder - b.displayOrder
            || a.id - b.id,
        ),
      };
    });
  });

  protected readonly selectedProgression = computed(() =>
    this.progressionDetails().find(
      entry => entry.slug === this.selectedProgressionSlug(),
    )
    ?? this.progressionDetails()[0]
    ?? null,
  );

  ngOnInit(): void {
    this.loadCharacters();
    timer(60000, 60000).pipe(takeUntilDestroyed(this.destroyRef)).subscribe(() => {
      if (!this.loading()) this.refreshCharacters(true);
    });
  }

  protected resolveRestRequest(
    requestId: number,
    approved: boolean,
  ): void {
    if (this.resolvingRestRequestId() !== null) {
      return;
    }

    this.restRequestResolved.emit({
      requestId,
      approved,
    });
  }

  protected addToSession(
    character: SessionCharacterView,
  ): void {
    if (this.changingCharacterId() !== null) {
      return;
    }

    this.changingCharacterId.set(character.character.id);
    this.clearCharacterFeedback();

    this.characterSessionStateApi
      .create(
        this.sessionId(),
        character.character.id,
      )
      .pipe(
        finalize(() =>
          this.changingCharacterId.set(null),
        ),
      )
      .subscribe({
        next: state => {
          this.upsertState(state);

          this.characterActionFeedback.set(
            `${character.character.name} participe maintenant à la session.`,
          );
        },

        error: error => {
          this.characterActionError.set(
            this.apiError(
              error,
              `Impossible d’ajouter ${character.character.name} à la session.`,
            ),
          );
        },
      });
  }

  protected removeFromSession(
    character: SessionCharacterView,
  ): void {
    if (this.changingCharacterId() !== null) {
      return;
    }

    this.changingCharacterId.set(character.character.id);
    this.clearCharacterFeedback();

    this.characterSessionStateApi
      .remove(
        this.sessionId(),
        character.character.id,
      )
      .pipe(
        finalize(() =>
          this.changingCharacterId.set(null),
        ),
      )
      .subscribe({
        next: state => {
          this.upsertState(state);

          this.characterActionFeedback.set(
            `${character.character.name} a été retiré de cette session.`,
          );
        },

        error: error => {
          this.characterActionError.set(
            this.apiError(
              error,
              `Impossible de retirer ${character.character.name} de la session.`,
            ),
          );
        },
      });
  }

  protected toggleLevelUpPermission(
    character: SessionCharacterView,
  ): void {
    const state = character.sessionState;

    if (
      !state
      || !character.participating
      || this.changingLevelUpPermissionId() !== null
    ) {
      return;
    }

    const allowed = !state.levelUpAllowed;

    this.changingLevelUpPermissionId.set(
      character.character.id,
    );
    this.clearCharacterFeedback();

    this.characterSessionStateApi
      .setLevelUpPermission(
        this.sessionId(),
        character.character.id,
        allowed,
      )
      .pipe(
        finalize(() =>
          this.changingLevelUpPermissionId.set(null),
        ),
      )
      .subscribe({
        next: updatedState => {
          this.upsertState(updatedState);

          this.characterActionFeedback.set(
            allowed
              ? `La montée de niveau de ${character.character.name} est autorisée.`
              : `L’autorisation de montée de niveau de ${character.character.name} a été retirée.`,
          );
        },

        error: error => {
          this.characterActionError.set(
            this.apiError(
              error,
              `Impossible de modifier l’autorisation de montée de niveau de ${character.character.name}.`,
            ),
          );
        },
      });
  }

  protected adjustMaximumHitPoints(
    adjustment: MaximumHitPointAdjustment,
  ): void {
    const {
      character,
      amount,
      direction,
    } = adjustment;

    const characterId = character.character.id;

    if (
      amount <= 0
      || this.changingMaximumHitPointsId() !== null
      || !character.participating
    ) {
      return;
    }

    this.changingMaximumHitPointsId.set(characterId);
    this.clearCharacterFeedback();

    this.characterSessionStateApi
      .adjustMaximumHitPoints(
        this.sessionId(),
        characterId,
        amount * direction,
      )
      .pipe(
        finalize(() =>
          this.changingMaximumHitPointsId.set(null),
        ),
      )
      .subscribe({
        next: state => {
          this.upsertState(state);

          this.characterActionFeedback.set(
            direction < 0
              ? `Le maximum de PV de ${character.character.name} a été réduit de ${amount}.`
              : `Le maximum de PV de ${character.character.name} a été augmenté de ${amount}.`,
          );
        },

        error: error => {
          this.characterActionError.set(
            this.apiError(
              error,
              `Impossible de modifier le maximum de PV de ${character.character.name}.`,
            ),
          );
        },
      });
  }

  protected toggleInspiration(character: SessionCharacterView): void {
    const state = character.sessionState;
    if (!state || this.changingInspirationId() !== null) return;
    this.clearCharacterFeedback();
    this.changingInspirationId.set(character.character.id);
    this.characterSessionStateApi.setInspiration(
      this.sessionId(), character.character.id, state.state.inspiration !== true, state.revision,
    ).pipe(takeUntilDestroyed(this.destroyRef), finalize(() => this.changingInspirationId.set(null)))
      .subscribe({
        next: updated => {
          this.upsertState(updated);
          this.characterActionFeedback.set(updated.state.inspiration ? 'Inspiration accordée.' : 'Inspiration retirée.');
        },
        error: error => {
          this.characterActionError.set(error?.status === 409
            ? 'Modification concurrente : actualisation en cours, vérifiez puis recommencez.'
            : this.apiError(error, 'Impossible de modifier l’inspiration.'));
          if (error?.status === 409) this.refreshCharacters(true);
        },
      });
  }

  protected refreshCharacters(background = false): void {
    if (this.refreshingCharacters()) {
      return;
    }

    this.refreshingCharacters.set(true);
    if (!background) this.clearCharacterFeedback();
    const summaryEpochs = new Map(this.creatureSummaryEpochs);

    this.characterSessionStateApi
      .listDashboard(this.sessionId())
      .pipe(
        takeUntilDestroyed(this.destroyRef),
        finalize(() =>
          this.refreshingCharacters.set(false),
        ),
      )
      .subscribe({
        next: states => {
          for (const state of states) {
            const id = state.character.id;
            // Group changes have their own revisions: a read started before the modal's
            // latest successful result must not restore its previous creature summaries.
            if (summaryEpochs.get(id) !== this.creatureSummaryEpochs.get(id)) {
              const {controlledCreatureCount, controlledCreatures, ...rest} = state;
              this.upsertState(rest);
            } else this.upsertState(state);
          }
        },

        error: error => {
          this.characterActionError.set(
            this.apiError(
              error,
              'Impossible d’actualiser les personnages.',
            ),
          );
        },
      });
  }

  protected openCreatures(owner: SessionCharacterView, creature: ControlledCreatureSummary): void {
    if (owner.participating) this.creaturesSelection.set({characterId: owner.character.id, creatureId: creature.id});
  }

  protected closeCreatures(): void {
    this.creaturesSelection.set(null);
  }

  protected updateCreatureSummaries(characterId: number, creatures: ControlledCreatureSummary[]): void {
    // Successful reads and writes from the open panel are authoritative, including HP/name/control changes.
    const previous = this.sessionStates().find(state => state.character.id === characterId)?.controlledCreatures;
    if (JSON.stringify(previous) === JSON.stringify(creatures)) return;
    this.creatureSummaryEpochs.set(characterId,(this.creatureSummaryEpochs.get(characterId) ?? 0) + 1);
    this.sessionStates.update(states => states.map(state => state.character.id === characterId
      ? {...state, controlledCreatureCount: creatures.length, controlledCreatures: creatures}
      : state));
  }

  protected openItemAssignment(
    character: SessionCharacterView,
  ): void {
    this.selectedCharacter.set(character);
    this.selectedMagicItemId.set(null);
    this.assignmentFeedback.set(null);
    this.characterActionError.set(null);

    this.loadCatalog('');
  }

  protected closeItemAssignment(): void {
    if (this.assigningItem()) {
      return;
    }

    this.selectedCharacter.set(null);
    this.selectedMagicItemId.set(null);
    this.assignmentFeedback.set(null);
  }

  protected assignSelectedItem(selection: {quantity: number; inscribedSpellId?: number; spellIds?: number[]; notes?: string; baseWeaponKey?: string}): void {
    const { quantity, inscribedSpellId } = selection;
    const character = this.selectedCharacter();
    const magicItemId = this.selectedMagicItemId();

    if (
      !character
      || magicItemId === null
      || this.assigningItem()
      || !Number.isInteger(quantity) || quantity < 1 || quantity > 9999
    ) {
      return;
    }

    this.assigningItem.set(true);
    this.assignmentFeedback.set(null);
    this.characterActionError.set(null);

    if (selection.spellIds !== undefined) {
      this.magicItemApi.createCharacterSpellbook(character.character.id, {
        magicItemId, spellIds: selection.spellIds, notes: selection.notes ?? null,
      }).pipe(finalize(() => this.assigningItem.set(false))).subscribe({
        next: () => {
          this.assignmentFeedback.set(`Grimoire créé et donné à ${character.character.name} (${selection.spellIds!.length} sorts).`);
          this.selectedMagicItemId.set(null);
        },
        error: error => this.characterActionError.set(this.apiError(error, 'Impossible de créer ce grimoire.')),
      });
      return;
    }

    this.magicItemApi
      .assignToCharacter(
        character.character.id,
        { magicItemId, quantity, ...(inscribedSpellId !== undefined ? {inscribedSpellId} : {}), ...(selection.baseWeaponKey ? {baseWeaponKey:selection.baseWeaponKey} : {}) },
      )
      .pipe(
        finalize(() =>
          this.assigningItem.set(false),
        ),
      )
      .subscribe({
        next: ownedItem => {
          this.assignmentFeedback.set(
            `${quantity} × ${ownedItem.magicItem.name} donné à ${character.character.name}.`,
          );

          this.selectedMagicItemId.set(null);
        },

        error: error => {
          this.characterActionError.set(
            this.apiError(
              error,
              'Impossible d’attribuer cet objet.',
            ),
          );
        },
      });
  }

  protected openStatistics(
    character: SessionCharacterView,
  ): void {
    this.closeProgression();

    this.statisticsCharacterId.set(
      character.character.id,
    );

    const revision =
      ++this.inventoryRequestRevision;

    this.statisticsError.set(null);
    this.refreshCharacters();
    this.statisticsInventory.set(null);
    this.statisticsLoading.set(true);
    this.characterActionError.set(null);

    this.magicItemApi
      .listCharacterItems(character.character.id)
      .pipe(
        finalize(() => {
          if (
            revision
            === this.inventoryRequestRevision
          ) {
            this.statisticsLoading.set(false);
          }
        }),
      )
      .subscribe({
        next: inventory => {
          if (
            revision
            === this.inventoryRequestRevision
          ) {
            this.statisticsInventory.set(inventory);
          }
        },

        error: error => {
          if (
            revision
            !== this.inventoryRequestRevision
          ) {
            return;
          }

          this.statisticsError.set(
            this.apiError(
              error,
              'Impossible de charger les caractéristiques.',
            ),
          );
        },
      });
  }

  protected removeOwnedItem(request: {item: CharacterMagicItemResponse; quantity: number}): void {
    const character = this.statisticsCharacter();
    const { item, quantity } = request;
    if (!character || this.removingItem() || !Number.isInteger(quantity) || quantity < 1 || quantity > item.quantity) {
      return;
    }
    const revision = this.inventoryRequestRevision;
    this.removingItem.set(true);
    this.statisticsError.set(null);
    this.magicItemApi.removeFromCharacter(character.character.id, item.id, quantity)
      .pipe(finalize(() => this.removingItem.set(false)))
      .subscribe({
        next: () => {
          if (revision === this.inventoryRequestRevision) this.openStatistics(character);
          else this.refreshCharacters();
        },
        error: error => {
          if (revision === this.inventoryRequestRevision) {
            this.statisticsError.set(this.apiError(error, 'Impossible de retirer cet objet.'));
          }
        },
      });
  }

  protected rechargeSessionDawn(): void {
    if (this.rechargingSessionDawn() || !this.hasActiveCharacters()) return;
    if (!window.confirm(`Déclencher l’aube pour les ${this.activeCharacters().length} personnages actifs de cette session ?`)) return;
    this.rechargingSessionDawn.set(true);
    this.characterActionError.set(null);
    this.magicItemApi.rechargeSessionDawn(this.campaignId(), this.sessionId())
      .pipe(finalize(() => this.rechargingSessionDawn.set(false)))
      .subscribe({
        next: ({recharged}) => {
          this.characterActionFeedback.set(
            `Aube déclenchée pour ${recharged.characters} personnage(s) : ${recharged.items} objet(s) rechargé(s), ${recharged.grants} utilisation(s) réinitialisée(s).`,
          );
          this.refreshCharacters();
          const selected = this.statisticsCharacter();
          if (selected) this.openStatistics(selected);
        },
        error: error => this.characterActionError.set(this.apiError(error, 'Impossible de déclencher l’aube pour la session.')),
      });
  }

  protected rechargeDawn(): void {
    const character = this.statisticsCharacter();
    if (!character || this.rechargingDawn()) return;
    const revision = this.inventoryRequestRevision;
    this.rechargingDawn.set(true);
    this.statisticsError.set(null);
    this.magicItemApi.rechargeDawn(character.character.id)
      .pipe(finalize(() => this.rechargingDawn.set(false)))
      .subscribe({
        next: ({recharged}) => {
          if (revision !== this.inventoryRequestRevision) return;
          this.openStatistics(character);
          this.characterActionFeedback.set(
            `Aube déclenchée : ${recharged.items} objet(s), ${recharged.grants} utilisation(s) réinitialisée(s).`,
          );
        },
        error: error => {
          if (revision === this.inventoryRequestRevision) {
            this.statisticsError.set(this.apiError(error, 'Impossible de déclencher l’aube.'));
          }
        },
      });
  }

  protected closeStatistics(): void {
    ++this.inventoryRequestRevision;

    this.statisticsCharacterId.set(null);
    this.statisticsInventory.set(null);
    this.statisticsLoading.set(false);
    this.statisticsError.set(null);
  }

  protected openProgression(
    character: SessionCharacterView,
  ): void {
    this.closeStatistics();

    this.selectedProgressionSlug.set(null);
    this.progressionTab.set('phases');
    this.expandedStageIds.set(new Set());
    this.progressionCharacterId.set(
      character.character.id,
    );

    this.refreshCharacters();
    this.loadProgressionReferences();
  }

  protected loadProgressionReferences(): void {
    const revision =
      ++this.progressionRequestRevision;

    this.progressionReferences.set([]);
    this.progressionReferenceError.set(null);
    this.progressionReferenceLoading.set(true);

    this.progressionReferenceApi
      .getCampaignProgressions(this.campaignId())
      .pipe(
        finalize(() => {
          if (
            revision
            === this.progressionRequestRevision
          ) {
            this.progressionReferenceLoading.set(false);
          }
        }),
      )
      .subscribe({
        next: response => {
          if (
            revision
            === this.progressionRequestRevision
          ) {
            this.progressionReferences.set(
              response.progressions,
            );
          }
        },

        error: error => {
          if (
            revision
            === this.progressionRequestRevision
          ) {
            this.progressionReferenceError.set(
              this.apiError(
                error,
                'Impossible de charger le référentiel des progressions.',
              ),
            );
          }
        },
      });
  }

  protected closeProgression(): void {
    ++this.progressionRequestRevision;

    this.progressionReferences.set([]);
    this.progressionReferenceLoading.set(false);
    this.progressionReferenceError.set(null);
    this.expandedStageIds.set(new Set());
    this.progressionCharacterId.set(null);
  }

  protected selectProgression(
    slug: string,
  ): void {
    this.selectedProgressionSlug.set(slug);
    this.progressionTab.set('phases');
    this.expandedStageIds.set(new Set());
  }

  protected toggleStage(id: number): void {
    this.expandedStageIds.update(ids => {
      const next = new Set(ids);

      if (next.has(id)) {
        next.delete(id);
      } else {
        next.add(id);
      }

      return next;
    });
  }

  private loadCharacters(): void {
    this.loading.set(true);
    this.clearCharacterFeedback();

    forkJoin({
      characters:
        this.characterApi.list(this.campaignId()),
      states:
        this.characterSessionStateApi.listDashboard(
          this.sessionId(),
        ),
    })
      .pipe(
        finalize(() =>
          this.loading.set(false),
        ),
      )
      .subscribe({
        next: result => {
          this.campaignCharacters.set(
            result.characters,
          );

          this.sessionStates.set(
            result.states,
          );
        },

        error: error => {
          this.characterActionError.set(
            this.apiError(
              error,
              'Impossible de charger les personnages.',
            ),
          );
        },
      });
  }

  private upsertState(
    state: DashboardCharacterSessionState,
  ): void {
    this.sessionStates.update(states => {
      const index = states.findIndex(
        candidate => candidate.id === state.id,
      );

      if (index === -1) {
        return [...states, state];
      }

      return states.map(candidate => {
        if (candidate.id !== state.id || state.revision < candidate.revision) return candidate;
        // A full character mutation carries the PLAYER's visibility flag, not the
        // MJ's creature list. Preserve the latter until the next authoritative summary.
        if (state.controlledCreatures !== undefined) return state;
        if (candidate.controlledCreatures !== undefined) return {
          ...state, controlledCreatures: candidate.controlledCreatures,
          controlledCreatureCount: candidate.controlledCreatures.length,
        };
        return state.controlledCreatureCount === undefined && candidate.controlledCreatureCount !== undefined
          ? {...state, controlledCreatureCount: candidate.controlledCreatureCount} : state;
      });
    });
  }

  protected loadCatalog(query: string): void {
    const revision = ++this.catalogRequestRevision;
    this.catalogLoading.set(true);

    this.magicItemApi
      .searchAssignmentCatalog(this.campaignId(), query)
      .pipe(
        finalize(() => { if (revision === this.catalogRequestRevision) this.catalogLoading.set(false); }),
      )
      .subscribe({
        next: result => { if (revision === this.catalogRequestRevision) this.catalog.set(result.items); },

        error: error => {
          if (revision === this.catalogRequestRevision) this.characterActionError.set(
            this.apiError(error, 'Impossible de charger le catalogue des objets.'),
          );
        },
      });
  }

  private clearCharacterFeedback(): void {
    this.characterActionError.set(null);
    this.characterActionFeedback.set(null);
  }

  private apiError(
    error: unknown,
    fallback: string,
  ): string {
    if (
      typeof error === 'object'
      && error !== null
      && 'error' in error
      && typeof error.error === 'object'
      && error.error !== null
      && 'message' in error.error
      && typeof error.error.message === 'string'
    ) {
      return error.error.message;
    }

    return fallback;
  }

  protected readonly endingConcentration = signal(false);
  protected terminateConcentration(event: { character: SessionCharacterView; id: string }): void {
    if (this.endingConcentration()) return;
    this.endingConcentration.set(true);
    this.clearCharacterFeedback();
    this.characterSessionStateApi.endCharacterConcentration(this.sessionId(), event.character.character.id, event.id)
      .pipe(takeUntilDestroyed(this.destroyRef), finalize(() => this.endingConcentration.set(false)))
      .subscribe({
        next: state => { this.upsertState(state); this.refreshCharacters(true); },
        error: error => this.characterActionError.set(this.apiError(error, 'Impossible de terminer la concentration.')),
      });
  }

  protected terminateActiveEffect(
  termination: ActiveEffectTermination,
): void {
  if (this.endingActiveEffectId() !== null) {
    return;
  }

  const {
    character,
    effectId,
  } = termination;

  this.endingActiveEffectId.set(effectId);
  this.clearCharacterFeedback();

  this.characterSessionStateApi
    .endActiveEffect(
      this.sessionId(),
      character.character.id,
      effectId,
    )
    .pipe(
      finalize(() =>
        this.endingActiveEffectId.set(null),
      ),
    )
    .subscribe({
      next: state => {
        this.upsertState(state);

        this.characterActionFeedback.set(
          `L’effet actif de ${character.character.name} a pris fin.`,
        );
      },

      error: error => {
        this.characterActionError.set(
          this.apiError(
            error,
            `Impossible de terminer l’effet de ${character.character.name}.`,
          ),
        );
      },
    });
}
}
