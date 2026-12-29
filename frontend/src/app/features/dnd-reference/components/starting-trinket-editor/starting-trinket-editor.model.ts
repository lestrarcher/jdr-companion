export interface TrinketEntry {
  key: string;
  from: number;
  to: number;
  name: string;
  description: string | null;
}

export interface TrinketTableDraft {
  id: number | null;
  revision: string | null;
  campaignId: number | null;
  name: string;
  dieSides: number;
  sourceReference: string | null;
  entries: TrinketEntry[];
}
export interface TrinketTable extends TrinketTableDraft {
  id: number;
  revision: string;
  importKey: string;
  ready: boolean;
  usageCount: number | null;
}
export interface TrinketCatalogue {
  tables: TrinketTable[];
  campaigns: { id: number; name: string }[];
}

let sequence = 0;
export function newTrinketEntry(from: number): TrinketEntry {
  return { key: `entry-${Date.now().toString(36)}-${(++sequence).toString(36)}`, from, to: from, name: '', description: null };
}

export function toTrinketDraft(table?: TrinketTable): TrinketTableDraft {
  return table ? {
    id: table.id, revision: table.revision, campaignId: table.campaignId,
    name: table.name, dieSides: table.dieSides, sourceReference: table.sourceReference,
    entries: structuredClone(table.entries),
  } : { id: null, revision: null, campaignId: null, name: '', dieSides: 100, sourceReference: null, entries: [] };
}

export function validDie(die: number): boolean {
  return Number.isInteger(die) && die >= 2 && die <= 1000;
}

export function sortedEntries(entries: TrinketEntry[]): TrinketEntry[] {
  return [...entries].sort((a, b) => a.from - b.from || a.to - b.to);
}

export function firstUncovered(draft: TrinketTableDraft): number | null {
  if (!validDie(draft.dieSides)) return null;
  const occupied = new Set<number>();
  for (const entry of draft.entries) {
    if (!Number.isInteger(entry.from) || !Number.isInteger(entry.to)) continue;
    for (let i = Math.max(1, entry.from); i <= Math.min(draft.dieSides, entry.to); i++) occupied.add(i);
  }
  for (let i = 1; i <= draft.dieSides; i++) if (!occupied.has(i)) return i;
  return null;
}

export function tableProblem(draft: TrinketTableDraft, usageCount = 0): string | null {
  if (!draft.name.trim() || [...draft.name.trim()].length > 150) return 'Renseigne un nom de table (150 caractères maximum).';
  if (!validDie(draft.dieSides)) return 'Le dé doit avoir entre 2 et 1 000 faces.';
  if ([...(draft.sourceReference ?? '').trim()].length > 255) return 'La source ne doit pas dépasser 255 caractères.';
  if (draft.entries.length === 0) return usageCount > 0 ? 'Une table utilisée ne peut pas redevenir un brouillon.' : null;
  if (draft.entries.length > 1000) return '1000 entrées maximum.';
  const keys = new Set<string>();
  let next = 1;
  for (const entry of sortedEntries(draft.entries)) {
    if (keys.has(entry.key)) return 'Une entrée est dupliquée.';
    keys.add(entry.key);
    if (!Number.isInteger(entry.from) || !Number.isInteger(entry.to) || entry.from < 1 || entry.to < entry.from || entry.to > draft.dieSides) {
      return 'Les bornes des plages doivent être des entiers compris dans le dé.';
    }
    if (entry.from < next) return `Plages qui se chevauchent au résultat ${entry.from}.`;
    if (entry.from > next) return `Résultat ${next} non couvert.`;
    if (!entry.name.trim() || [...entry.name.trim()].length > 200) return `Renseigne le nom de la babiole ${entry.from} (200 caractères maximum).`;
    if ([...(entry.description ?? '').trim()].length > 10000) return `Description trop longue pour la babiole ${entry.from}.`;
    next = entry.to + 1;
  }
  return next === draft.dieSides + 1 ? null : `Résultat ${next} non couvert.`;
}

function normalize(text: string): string {
  return text.toLocaleLowerCase('fr').normalize('NFD').replace(/[\u0300-\u036f]/g, '');
}

export function filterTrinkets(draft: TrinketTableDraft, query: string): TrinketEntry[] {
  const entries = sortedEntries(draft.entries);
  const search = query.trim();
  if (!search) return entries;
  if (/^\d+$/.test(search)) {
    const roll = search === '00' && draft.dieSides === 100 ? 100 : Number(search);
    return entries.filter(entry => entry.from <= roll && entry.to >= roll);
  }
  const normalized = normalize(search);
  return entries.filter(entry => normalize(entry.name + ' ' + (entry.description ?? '')).includes(normalized));
}
