import type { ReferenceOption } from '../reference-picker/reference-picker';

export type SourceType = 'class' | 'background';
export type EntryType = 'item' | 'pack' | 'currency' | 'item-choice' | 'catalogue-choice';
export type TrinketMode = 'roll' | 'choose' | 'choose-or-roll' | 'choose-personal-or-roll';

interface Keyed { key: string; }
interface Quantified { quantity: number; }
interface Choice extends Quantified { selectionCount: number; allowDuplicates: boolean; }
export type EquipmentEntry = Keyed & (
  | ({ type: 'item'; itemId: number | null } & Quantified)
  | ({ type: 'pack'; packId: number | null } & Quantified)
  | { type: 'currency'; amountCopper: number }
  | ({ type: 'item-choice'; candidateIds: number[] } & Choice)
  | ({ type: 'catalogue-choice'; category: string; magical: boolean | null; weaponGroup: string | null; weaponMode: string | null; armorType: string | null } & Choice)
);
export interface EquipmentOption extends Keyed { label: string; entries: EquipmentEntry[]; }
export interface EquipmentGroup extends Keyed { label: string; selectionCount: number; options: EquipmentOption[]; }
export interface TrinketRule extends Keyed { tableId: number | null; mode: TrinketMode; selectionCount: number; allowDuplicates: boolean; }
export interface EquipmentDraft {
  sourceType: SourceType;
  sourceId: number;
  revision: string | null;
  entries: EquipmentEntry[];
  groups: EquipmentGroup[];
  trinkets: TrinketRule[];
}
export interface EquipmentConfiguration extends EquipmentDraft { id: number; importKey: string; }
export interface EquipmentSource extends ReferenceOption { type: SourceType; }
export interface EquipmentItem extends ReferenceOption { category: string; englishName: string | null; importKey: string | null; }
export interface EquipmentPack extends ReferenceOption { items: { itemId: number; quantity: number }[]; }
export interface TrinketTable extends ReferenceOption { dieSides: number; ready: boolean; }
export interface EquipmentEditorCatalogue {
  sources: EquipmentSource[];
  items: EquipmentItem[];
  packs: EquipmentPack[];
  tables: TrinketTable[];
  campaigns: ReferenceOption[];
  configurations: EquipmentConfiguration[];
}

let sequence = 0;
export function newKey(prefix: string): string {
  return `${prefix}-${Date.now().toString(36)}-${(++sequence).toString(36)}`;
}

export function newEntry(type: EntryType = 'item', key = newKey('entry')): EquipmentEntry {
  switch (type) {
    case 'item': return { key, type, itemId: null, quantity: 1 };
    case 'pack': return { key, type, packId: null, quantity: 1 };
    case 'currency': return { key, type, amountCopper: 100 };
    case 'item-choice': return { key, type, candidateIds: [], quantity: 1, selectionCount: 1, allowDuplicates: false };
    case 'catalogue-choice': return { key, type, category: 'weapon', magical: false, weaponGroup: null, weaponMode: null, armorType: null, quantity: 1, selectionCount: 1, allowDuplicates: false };
  }
}
export function newOption(): EquipmentOption { return { key: newKey('option'), label: '', entries: [newEntry()] }; }
export function newGroup(): EquipmentGroup { return { key: newKey('group'), label: '', selectionCount: 1, options: [newOption(), newOption()] }; }
export function newTrinket(): TrinketRule { return { key: newKey('trinket'), tableId: null, mode: 'choose-or-roll', selectionCount: 1, allowDuplicates: false }; }

export function toDraft(type: SourceType, sourceId: number, configuration?: EquipmentConfiguration): EquipmentDraft {
  return {
    sourceType: type, sourceId, revision: configuration?.revision ?? null,
    entries: structuredClone(configuration?.entries ?? []),
    groups: structuredClone(configuration?.groups ?? []),
    trinkets: structuredClone(configuration?.trinkets ?? []),
  };
}
