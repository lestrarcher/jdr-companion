import { Character } from '@core/models/character.model';

export interface CharacterActionsState {
  prepared: string[];
  preparationPending: boolean;
}

export interface CharacterSessionStatePayload {
  magicalTinkeringNotes?: string;
  inspiration?: boolean;
  exhaustionLevel?: number;
  hitPoints: {
    current: number;
    temporary: number;
    maximumAdjustment?: number;
    effectiveMaximum?: number | null;
  };

  hitDice: Array<{
    id: string;
    current: number;
  }>;

  progressions: Array<{
    playerNotes?: string;
    id: string;
    currentValue: number;
  }>;

  resources: Array<{
    id: string;
    currentValue: number;
    notes?: string;
    storedValues?: number[];
  }>;

  characterActions?: CharacterActionsState;
}

export interface CharacterProfilePayload {
  slug: string;
  name: string;
  type: 'player' | 'npc';
  totalLevel: number;

  hitPoints: {
    maximumValue: number | null;
  };

  classSummary: Array<{
    className: string;
    level: number;
    hitDie: number;
    subclassName: string | null;
  }>;

  progressions: Array<{
    adjustmentRules?: import('@core/models/character.model').PlayerProgressionRule[];
    playerNotes?: string | null;
    definitionId: number;
    slug: string;
    name: string;
    description: string | null;
    minimumValue: number;
    maximumValue: number | null;
    accentColor: string | null;
    gainLabel: string | null;
    spendLabel: string | null;
    bulkAdjustmentEnabled: boolean;
    irreversible?: boolean;
    maximumReached?: number | null;
    stages: Array<{
      id: number;
      label: string;
      description?: string | null;
      minimumValue: number;
      maximumValue: number | null;
      iconUrl: string | null;
      displayOrder: number;
    }>;
  }>;

  resources: Array<{
    iconId?: number | null;
    iconUrl?: string;
    slug: string;
    name: string;
    maximum: number | null;
  consumptionType?: 'counter' | 'unlimited' | 'spell-slot';
  presentationType?: 'reserve' | 'power';
    description?: string | null;
    rechargeType: string;
    hiddenFromTracker?: boolean;
    slotLevel?: number | null;
  }>;

  definition?: {
    portraitUrl?: string | null;
    resources?: Array<{
      id: string;
      name: string;
      shortName?: string;
      category?: string;
      resetPeriod?: string;
      notesEditable?: boolean;
      allowManualIncrease?: boolean;
      maximumValue?: number;
      level?: number;
      displayOrder?: number;
      unlockCondition?: {
        progressionId: string;
        minimumValue: number;
      };
      storedValuesConfig?: {
        requiredCount: number;
        minimumValue: number;
        maximumValue: number;
      };
    }>;
  };
}

export function toCharacterSessionStatePayload(
  character: Character,
): CharacterSessionStatePayload {
  return {
    hitPoints: {
      current: character.hitPoints.current,
      temporary: character.hitPoints.temporary,
    },

    hitDice: character.hitDice.map((pool) => ({
      id: pool.id,
      current: pool.current,
    })),

    progressions: (character.progressions ?? []).map((progression) => ({
      id: progression.id,
      currentValue: progression.currentValue,
    })),

    resources: character.resources.filter(resource => (!resource.consumptionType || resource.consumptionType === 'counter')).map((resource) => ({
      id: resource.id,
      currentValue: resource.currentValue,
      ...(resource.notes !== undefined
        ? { notes: resource.notes }
        : {}),
      ...(resource.storedValues !== undefined
        ? { storedValues: resource.storedValues }
        : {}),
    })),
  };
}

export function characterProfileToCharacter(
  profile: CharacterProfilePayload,
  state: CharacterSessionStatePayload,
): Character {
  const definition = profile.definition ?? {};
  const legacyResources = definition.resources ?? [];

  const className = profile.classSummary
    .map((entry) => {
      const subclass = entry.subclassName
        ? ` — ${entry.subclassName}`
        : '';

      return `${entry.className} ${entry.level}${subclass}`;
    })
    .join(' / ');

  // Un seul pool par type de dé, même en cas de multiclassage
  // (par exemple Artificier 4 / Roublard 1 => d8 : 5).
  const hitDiceMaximums = new Map<string, number>();
  for (const entry of profile.classSummary) {
    const id = `d${entry.hitDie}`;
    hitDiceMaximums.set(id, (hitDiceMaximums.get(id) ?? 0) + entry.level);
  }

  const hitDice: Character['hitDice'] = Array.from(
    hitDiceMaximums,
    ([id, maximum]) => {
      const storedPool = state.hitDice.find((candidate) => candidate.id === id);
      return {
        id,
        die: id as Character['hitDice'][number]['die'],
        current: storedPool?.current ?? maximum,
        maximum,
      };
    },
  );

  const progressions = profile.progressions.map(
    (progression) => {
      const storedProgression =
        state.progressions.find(
          (candidate) =>
            candidate.id === progression.slug,
        );

      return {
        id: progression.slug,
        definitionId: progression.definitionId,
        name: progression.name,
        description: progression.description,
        irreversible: progression.irreversible,
        maximumReached: progression.maximumReached,
        playerNotes: progression.playerNotes ?? '',
        adjustmentRules: progression.adjustmentRules ?? [],
        stages: [...progression.stages].sort((a, b) => a.minimumValue - b.minimumValue || a.displayOrder - b.displayOrder),
        minimumValue:
          progression.minimumValue,
        maximumValue:
          progression.maximumValue ??
          undefined,
        currentValue:
          storedProgression?.currentValue ??
          progression.minimumValue,

        accentColor:
          progression.accentColor ??
          undefined,

        states: progression.stages
          .filter(
            (stage) => stage.iconUrl !== null,
          )
          .sort(
            (first, second) =>
              first.displayOrder -
              second.displayOrder,
          )
          .map((stage) => ({
            label: stage.label,
            minimumValue:
              stage.minimumValue,
            maximumValue:
              stage.maximumValue ??
              undefined,
            iconUrl: stage.iconUrl!,
          })),

        bulkAdjustment:
          progression.bulkAdjustmentEnabled &&
          progression.gainLabel &&
          progression.spendLabel
            ? {
                gainLabel:
                  progression.gainLabel,
                spendLabel:
                  progression.spendLabel,
              }
            : undefined,
        };
    },
  );

  const resources = profile.resources.map((resource, index) => {
    const legacyResource = legacyResources.find(
      (candidate) => candidate.id === resource.slug,
    );

    const storedResource = state.resources.find(
      (candidate) => candidate.id === resource.slug,
    );

    return {
      id: resource.slug,
      iconId: resource.iconId,
      iconUrl: resource.iconUrl,
      consumptionType: resource.consumptionType ?? 'counter',
      presentationType: resource.presentationType ?? 'reserve',
      description: resource.description,
      hiddenFromTracker: resource.hiddenFromTracker === true,
      name: resource.name,
      shortName: legacyResource?.shortName,
      category:
        (legacyResource?.category ??
          'class-feature') as Character['resources'][number]['category'],
      resetPeriod:
        (legacyResource?.resetPeriod ??
          resource.rechargeType) as Character['resources'][number]['resetPeriod'],
      notes: storedResource?.notes,
      notesEditable: legacyResource?.notesEditable,
      allowManualIncrease:
        legacyResource?.allowManualIncrease,
      currentValue:
        storedResource?.currentValue ??
        resource.maximum ?? 0,
      maximumValue: resource.maximum ?? 0,
      ...(/^(spell-slot-[1-9]|warlock-pact-slots)$/.test(resource.slug) ? {
        slotPool: {
          level: resource.slug === 'warlock-pact-slots' ? resource.slotLevel ?? null : Number(resource.slug.slice(-1)),
          counterKnown: state.resources.filter(row => row.id === resource.slug).length === 1
            && Number.isInteger(storedResource?.currentValue)
            && storedResource!.currentValue >= 0 && storedResource!.currentValue <= (resource.maximum ?? 0),
        },
      } : {}),
      level: legacyResource?.level,
      displayOrder:
        legacyResource?.displayOrder ?? index,
      unlockCondition:
        legacyResource?.unlockCondition,
      storedValues:
        storedResource?.storedValues,
      storedValuesConfig:
        legacyResource?.storedValuesConfig,
    };
  });

  return {
    id: `character-${profile.slug}`,
    name: profile.name,
    type: profile.type === 'player' ? 'pc' : 'npc',

    className,
    level: profile.totalLevel,

    portraitUrl: definition.portraitUrl ?? undefined,

    hitPoints: {
      maximum:
        state.hitPoints.effectiveMaximum ??
        profile.hitPoints.maximumValue ??
        0,
      current: state.hitPoints.current,
      temporary: state.hitPoints.temporary,
    },

    hitDice,
    progressions,
    resources,
  };
}

export function applyCharacterSessionState(
  character: Character,
  state: CharacterSessionStatePayload,
): Character {
  return {
    ...character,

    hitPoints: {
      ...character.hitPoints,
      maximum:
        state.hitPoints.effectiveMaximum ??
        character.hitPoints.maximum,
      current: state.hitPoints.current,
      temporary: state.hitPoints.temporary,
    },

    hitDice: character.hitDice.map((pool) => {
      const storedPool = state.hitDice.find(
        (candidate) => candidate.id === pool.id,
      );

      return {
        ...pool,
        current: storedPool?.current ?? pool.current,
      };
    }),

    progressions: (character.progressions ?? []).map(
      (progression) => {
        const storedProgression = state.progressions.find(
          (candidate) => candidate.id === progression.id,
        );

        return {
          ...progression,
          currentValue:
            storedProgression?.currentValue ??
            progression.currentValue,
        };
      },
    ),

    resources: character.resources.map((resource) => {
      const storedResource = state.resources.find(
        (candidate) => candidate.id === resource.id,
      );

      if (!storedResource) {
        return resource;
      }

      return {
        ...resource,
        currentValue: storedResource.currentValue,

        notes:
          storedResource.notes !== undefined
            ? storedResource.notes
            : resource.notes,

        storedValues:
          storedResource.storedValues !== undefined
            ? [...storedResource.storedValues]
            : resource.storedValues,
      };
    }),
  };
}
