import type { CharacterDocumentType } from './character-document.model';

export interface CampaignDocumentSummary {
  id: number;
  title: string;
  type: CharacterDocumentType;
  createdByCharacterId: number | null;
  createdAt: string;
  updatedAt: string;
  recipientCount: number;
}
export interface DocumentAssignment {
  characterId: number;
  characterName: string;
  canEdit: boolean;
  assignedAt: string;
}
export interface CampaignDocumentDetail extends CampaignDocumentSummary {
  content: string;
  assignments: DocumentAssignment[];
}
export interface CreateCampaignDocumentPayload {
  title: string;
  type: CharacterDocumentType;
  content?: string;
}
