import type { ControlledCreatureCreation, ControlledCreatureEntry, ControlledCreatureOption, CreatureControl, CreatureGroupKind } from '../../../core/models/controlled-creature.model';

export interface CreatureEntryDraft {
  referenceId: number | null;
  quantity: number | null;
  name: string;
  appearance: string;
  personality: string;
  control: CreatureControl;
  useRolled: boolean;
  rolls: string;
}
export interface CreatureCreationDraft {
  name: string;
  kind: CreatureGroupKind;
  sourceLabel: string;
  durationMinutes: number | null;
  entries: CreatureEntryDraft[];
}
export const newEntry = (): CreatureEntryDraft => ({
  referenceId: null, quantity: 1, name: '', appearance: '', personality: '', control: 'player', useRolled: false, rolls: '',
});
export const newDraft = (): CreatureCreationDraft => ({
  name: '', kind: 'summon', sourceLabel: '', durationMinutes: null, entries: [newEntry()],
});
export function integerIn(value: unknown, min: number, max: number): value is number {
  return typeof value === 'number' && Number.isSafeInteger(value) && value >= min && value <= max;
}
export function hitDiceBounds(hitDice: string | null) {
  const match = /^(\d+)d(\d+)(?:([+-])(\d+))?$/.exec(hitDice ?? '');
  if (!match) return null;
  const count = Number(match[1]), faces = Number(match[2]), modifier = Number(match[4] ?? 0) * (match[3] === '-' ? -1 : 1);
  if (!integerIn(count, 1, 100) || !integerIn(faces, 2, 1000) || !integerIn(modifier, -100000, 100000)) return null;
  return {min: count, max: count * faces, modifier};
}
function readRolls(raw: string): number[] | null {
  const trimmed = raw.trim();
  if (!/^\d+(?:[\s,;]+\d+)*$/.test(trimmed)) return null;
  return trimmed.split(/[\s,;]+/).map(Number);
}
export function prepareCreatureCreation(draft: CreatureCreationDraft, options: ControlledCreatureOption[]): Omit<ControlledCreatureCreation,'requestId'> | string {
  const name = draft.name.trim(), sourceLabel = draft.sourceLabel.trim();
  if (!name || name.length > 160 || !sourceLabel || sourceLabel.length > 200) return 'Renseignez le nom et l’origine du groupe.';
  if (draft.durationMinutes !== null && !integerIn(draft.durationMinutes, 1, 1000000)) return 'Durée indicative invalide.';
  if (!draft.entries.length || draft.entries.length > 64) return 'Ajoutez entre 1 et 64 entrées.';
  let total = 0;
  const entries: ControlledCreatureEntry[] = [];
  for (const [index, row] of draft.entries.entries()) {
    const option = options.find(option => option.id === row.referenceId);
    if (!option || !integerIn(row.quantity, 1, 64)) return `Entrée ${index + 1} : référence ou quantité invalide.`;
    total += row.quantity;
    if (total > 64) return 'Un groupe ne peut contenir plus de 64 créatures.';
    const name = row.name.trim(), appearance = row.appearance.trim(), personality = row.personality.trim();
    if (name.length > 160 || appearance.length > 160 || personality.length > 1000) return `Entrée ${index + 1} : texte trop long.`;
    const entry: ControlledCreatureEntry = {referenceId: option.id, quantity: row.quantity, control: row.control,
      ...(name ? {name} : {}), ...(appearance ? {appearance} : {}), ...(personality ? {personality} : {})};
    if (row.useRolled) {
      const bounds = hitDiceBounds(option.hitDice), rolls = readRolls(row.rolls);
      if (!bounds || !rolls || rolls.length !== row.quantity || rolls.some(roll => !integerIn(roll, bounds.min, bounds.max) || roll + bounds.modifier > 100000)) {
        return `Entrée ${index + 1} : un total de dés valide par créature, hors modificateur.`;
      }
      entry.rolledHitPoints = rolls;
    }
    entries.push(entry);
  }
  return {name, kind: draft.kind, sourceLabel, entries, ...(draft.durationMinutes !== null ? {durationMinutes: draft.durationMinutes} : {})};
}
export function newCreatureRequestId(): string {
  // randomUUID is only available in secure contexts. getRandomValues also works in local LAN development.
  const bytes = crypto.getRandomValues(new Uint8Array(16));
  bytes[6] = (bytes[6] & 15) | 64;
  bytes[8] = (bytes[8] & 63) | 128;
  const hex = Array.from(bytes, byte => byte.toString(16).padStart(2, '0')).join('');
  return `${hex.slice(0,8)}-${hex.slice(8,12)}-${hex.slice(12,16)}-${hex.slice(16,20)}-${hex.slice(20)}`;
}
