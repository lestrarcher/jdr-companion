export type CharacterDocumentType = 'book' | 'notebook' | 'note' | 'contract';

export interface CharacterDocumentSummary {
  id: number;
  title: string;
  type: CharacterDocumentType;
  canEdit: boolean;
  canDelete: boolean;
  isPersonal: boolean;
  createdAt: string;
  updatedAt: string;
}

export interface CharacterDocumentDetail extends CharacterDocumentSummary {
  content: string;
}

export interface CreateNotebookPayload {
  title: string;
  content?: string;
}

export type UpdateDocumentPayload = Partial<CreateNotebookPayload>;
