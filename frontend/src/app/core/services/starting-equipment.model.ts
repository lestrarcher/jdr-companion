export interface StartingEquipmentItem {
  itemId: number;
  importKey: string | null;
  name: string;
  quantity: number;
}

export interface StartingEquipmentEntry {
  key: string;
  path: string;
  type: 'item' | 'pack' | 'currency' | 'item-choice' | 'catalogue-choice';
  available: boolean;
  items?: StartingEquipmentItem[];
  pack?: { id: number; name: string; quantity: number };
  amountCopper?: number;
  quantity?: number;
  selectionCount?: number;
  allowDuplicates?: boolean;
  requiresMastery?: boolean;
  candidates?: StartingEquipmentItem[];
}

export interface StartingEquipmentOption {
  key: string;
  label: string;
  available: boolean;
  unavailableReason: string | null;
  entries: StartingEquipmentEntry[];
}

export interface StartingEquipmentGroup {
  key: string;
  label: string;
  selectionCount: number;
  options: StartingEquipmentOption[];
}

export interface StartingTrinketEntry {
  key: string;
  from: number;
  to: number;
  name: string;
  description: string | null;
}

export type StartingTrinketMethod = 'choose' | 'roll' | 'personal';

export type StartingTrinketChoice =
  | { grantId: number; method: 'choose'; keys: string[] }
  | { grantId: number; method: 'roll'; rolls: number[] }
  | { grantId: number; method: 'personal'; name: string; description: string };

export interface StartingEquipmentRequirement {
  key: string;
  kind: string;
  selectionCount: number;
  tableKey?: string;
  tableReady?: boolean;
  grantId?: number | null;
  mode?: 'choose' | 'roll' | 'choose-or-roll' | 'choose-personal-or-roll';
  allowDuplicates?: boolean;
  table?: { name: string; dieSides: number; sourceReference: string | null; entries: StartingTrinketEntry[] };
}

export interface StartingEquipmentView {
  id: number;
  importKey: string;
  sourceType: 'class' | 'background';
  sourceSlug: string;
  entries: StartingEquipmentEntry[];
  groups: StartingEquipmentGroup[];
  deferredRequirements: StartingEquipmentRequirement[];
}

export interface StartingEquipmentConfiguration {
  id: number;
  importKey: string;
  scope: 'official' | 'private' | 'campaign';
  view: StartingEquipmentView | null;
  error: string | null;
}

export interface StartingEquipmentPreview {
  classConfigurations: StartingEquipmentConfiguration[];
  backgroundConfigurations: StartingEquipmentConfiguration[];
}

export interface StartingEquipmentChoices {
  groups?: Record<string, string[]>;
  entries?: Record<string, number[]>;
}

export interface StartingEquipmentPayload {
  classConfigurationId: number;
  backgroundConfigurationId: number | null;
  classChoices: StartingEquipmentChoices;
  backgroundChoices: StartingEquipmentChoices;
  deferredHandling: 'reject' | 'manual';
  trinketChoices?: StartingTrinketChoice[];
}

export interface StartingEquipmentReceipt {
  amountCopper: number;
  items: { itemId: number; quantity: number; ownedItemIds: number[]; requestedItemId?: number }[];
  trinkets?: { grantId: number; name: string; ownedItemId: number }[];
  manualBackground: boolean;
  deferredRequirements: StartingEquipmentRequirement[];
}
