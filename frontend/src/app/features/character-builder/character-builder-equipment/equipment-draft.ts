import type {
  StartingEquipmentChoices, StartingEquipmentConfiguration, StartingEquipmentEntry,
  StartingEquipmentItem, StartingEquipmentPayload, StartingEquipmentPreview,
  StartingEquipmentRequirement, StartingEquipmentView, StartingTrinketChoice, StartingTrinketMethod,
} from '@core/services/starting-equipment.model';

export type EquipmentSource = 'class' | 'background';

export interface EquipmentDraft {
  manual: boolean;
  classId: number | null;
  // 0 explicitly means that the background is handled manually.
  backgroundId: number | null;
  classChoices: Required<StartingEquipmentChoices>;
  backgroundChoices: Required<StartingEquipmentChoices>;
  deferredManual: boolean;
  trinketChoices: Record<number, StartingTrinketChoice>;
}

export interface EquipmentDraftResult {
  complete: boolean;
  payload: StartingEquipmentPayload | null;
  items: StartingEquipmentItem[];
  amountCopper: number;
  deferredRequirements: (StartingEquipmentRequirement & { source: EquipmentSource })[];
  limitExceeded: boolean;
  trinkets: { name: string; description: string | null }[];
}

export function emptyChoices(): Required<StartingEquipmentChoices> {
  return { groups: {}, entries: {} };
}

function soleConfiguration(rows: StartingEquipmentConfiguration[]): number | null {
  const available = rows.filter(row => row.view !== null);
  return available.length === 1 ? available[0].id : null;
}

export function initialDraft(preview: StartingEquipmentPreview | null, hasBackground: boolean): EquipmentDraft {
  return {
    manual: false,
    classId: soleConfiguration(preview?.classConfigurations ?? []),
    backgroundId: hasBackground ? soleConfiguration(preview?.backgroundConfigurations ?? []) : 0,
    classChoices: emptyChoices(),
    backgroundChoices: emptyChoices(),
    deferredManual: false,
    trinketChoices: {},
  };
}

export function configurationView(preview: StartingEquipmentPreview | null, source: EquipmentSource, id: number | null): StartingEquipmentView | null {
  return (source === 'class' ? preview?.classConfigurations : preview?.backgroundConfigurations)
    ?.find(row => row.id === id)?.view ?? null;
}

export function trinketMethods(requirement: StartingEquipmentRequirement): StartingTrinketMethod[] {
  const methods: StartingTrinketMethod[] = [];
  if (!requirement.grantId) return methods;
  if (requirement.tableReady && requirement.table?.entries.length) {
    if (requirement.mode === 'choose' || requirement.mode === 'choose-or-roll') methods.push('choose');
    if (requirement.mode && requirement.mode !== 'choose') methods.push('roll');
  }
  if (requirement.mode === 'choose-personal-or-roll') methods.push('personal');
  return methods;
}

export function resolveTrinketChoice(requirement: StartingEquipmentRequirement, choice: StartingTrinketChoice | undefined): { name: string; description: string | null }[] | null {
  if (!choice || choice.grantId !== requirement.grantId || !trinketMethods(requirement).includes(choice.method)) return null;
  if (choice.method === 'personal') {
    const name = choice.name.trim();
    const description = choice.description.trim();
    return name && [...name].length <= 200 && [...description].length <= 10000 ? [{ name, description: description || null }] : null;
  }
  const table = requirement.table!;
  const entries = choice.method === 'choose'
    ? choice.keys.map(key => table.entries.find(entry => entry.key === key))
    : choice.rolls.map(roll => Number.isInteger(roll) ? table.entries.find(entry => roll >= entry.from && roll <= entry.to) : undefined);
  if (entries.length !== requirement.selectionCount || entries.some(entry => !entry)
      || (!requirement.allowDuplicates && new Set(entries.map(entry => entry?.key)).size !== entries.length)) return null;
  return entries.map(entry => ({ name: entry!.name, description: entry!.description }));
}

export function evaluateEquipmentDraft(preview: StartingEquipmentPreview | null, draft: EquipmentDraft, hasBackground: boolean): EquipmentDraftResult {
  const result: EquipmentDraftResult = {
    complete: draft.manual, payload: null, items: [], amountCopper: 0, deferredRequirements: [], limitExceeded: false, trinkets: [],
  };
  if (draft.manual) return result;
  const classView = configurationView(preview, 'class', draft.classId);
  const backgroundView = configurationView(preview, 'background', draft.backgroundId);
  let complete = classView !== null && (!hasBackground || draft.backgroundId === 0 || backgroundView !== null);
  if (!hasBackground && draft.backgroundId !== 0) complete = false;
  const quantities = new Map<number, StartingEquipmentItem>();
  const classChoices = emptyChoices();
  const backgroundChoices = emptyChoices();
  const trinketChoices: StartingTrinketChoice[] = [];

  function add(item: StartingEquipmentItem): void {
    const quantity = (quantities.get(item.itemId)?.quantity ?? 0) + item.quantity;
    if (quantity > 9999) result.limitExceeded = true;
    quantities.set(item.itemId, { ...item, quantity });
  }

  function applyEntry(entry: StartingEquipmentEntry, choices: Required<StartingEquipmentChoices>, accepted: Required<StartingEquipmentChoices>): void {
    if (!entry.available) {
      complete = false;
      return;
    }
    if (entry.candidates !== undefined) {
      const values = choices.entries[entry.path] ?? [];
      const required = entry.selectionCount ?? 0;
      const candidates = new Map(entry.candidates.map(item => [item.itemId, item]));
      const seen = new Set<number>();
      const valid: number[] = [];
      for (const id of values.slice(0, required)) {
        const candidate = candidates.get(id);
        if (!candidate || (!entry.allowDuplicates && seen.has(id))) {
          complete = false;
          continue;
        }
        seen.add(id);
        valid.push(id);
        add(candidate);
      }
      if (required < 1 || values.length !== required || valid.length !== required) complete = false;
      accepted.entries[entry.path] = valid;
    } else if (entry.amountCopper !== undefined) {
      result.amountCopper += entry.amountCopper;
      if (result.amountCopper > 2147483647) result.limitExceeded = true;
    } else {
      for (const item of entry.items ?? []) add(item);
    }
  }

  function apply(view: StartingEquipmentView | null, source: EquipmentSource, choices: Required<StartingEquipmentChoices>, accepted: Required<StartingEquipmentChoices>): void {
    if (!view) return;
    for (const entry of view.entries) applyEntry(entry, choices, accepted);
    for (const group of view.groups) {
      const selected = choices.groups[group.key] ?? [];
      const unique = [...new Set(selected)];
      if (selected.length !== group.selectionCount || unique.length !== selected.length) complete = false;
      const keys: string[] = [];
      for (const key of unique.slice(0, group.selectionCount)) {
        const option = group.options.find(o => o.key === key && o.available);
        if (!option) { complete = false; continue; }
        keys.push(key);
        for (const entry of option.entries) applyEntry(entry, choices, accepted);
      }
      accepted.groups[group.key] = keys;
    }
    for (const requirement of view.deferredRequirements) {
      const choice = requirement.grantId ? draft.trinketChoices[requirement.grantId] : undefined;
      const resolved = resolveTrinketChoice(requirement, choice);
      if (choice && resolved) {
        result.trinkets.push(...resolved);
        trinketChoices.push(choice);
      } else {
        result.deferredRequirements.push({ ...requirement, source });
      }
    }
  }

  apply(classView, 'class', draft.classChoices, classChoices);
  if (hasBackground) apply(backgroundView, 'background', draft.backgroundChoices, backgroundChoices);
  result.items = [...quantities.values()].sort((a, b) => a.name.localeCompare(b.name, 'fr') || a.itemId - b.itemId);
  result.complete = complete && !result.limitExceeded && (!result.deferredRequirements.length || draft.deferredManual);
  if (result.complete && classView) {
    result.payload = {
      classConfigurationId: classView.id,
      backgroundConfigurationId: hasBackground ? backgroundView?.id ?? null : null,
      classChoices,
      backgroundChoices: hasBackground && backgroundView ? backgroundChoices : {},
      deferredHandling: result.deferredRequirements.length ? 'manual' : 'reject',
      ...(trinketChoices.length ? { trinketChoices } : {}),
    };
  }
  return result;
}

export function formatStartingMoney(copper: number): string {
  const parts: string[] = [];
  if (copper >= 100) parts.push(Math.floor(copper / 100) + ' po');
  if (copper % 100 >= 10) parts.push(Math.floor(copper % 100 / 10) + ' pa');
  if (copper % 10 || !parts.length) parts.push(copper % 10 + ' pc');
  return parts.join(' · ');
}
