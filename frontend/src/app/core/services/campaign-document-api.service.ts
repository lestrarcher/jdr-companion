import { HttpClient } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import type { CampaignDocumentSummary, CampaignDocumentDetail, DocumentAssignment, CreateCampaignDocumentPayload } from '../models/campaign-document.model';

@Injectable({ providedIn: 'root' })
export class CampaignDocumentApiService {
  private readonly http = inject(HttpClient);
  private url(campaignId: number): string { return `/api/campaigns/${campaignId}/documents`; }
  list(campaignId: number) { return this.http.get<CampaignDocumentSummary[]>(this.url(campaignId)); }
  read(campaignId: number, id: number) { return this.http.get<CampaignDocumentDetail>(`${this.url(campaignId)}/${id}`); }
  create(campaignId: number, { title, type, content }: CreateCampaignDocumentPayload) {
    return this.http.post<CampaignDocumentDetail>(this.url(campaignId), { title, type, content });
  }
  update(campaignId: number, id: number, { title, type, content }: Partial<CreateCampaignDocumentPayload>) {
    return this.http.patch<CampaignDocumentDetail>(`${this.url(campaignId)}/${id}`, { title, type, content });
  }
  delete(campaignId: number, id: number) { return this.http.delete<void>(`${this.url(campaignId)}/${id}`); }
  assign(campaignId: number, id: number, characterId: number, canEdit: boolean) {
    return this.http.put<DocumentAssignment>(`${this.url(campaignId)}/${id}/assignments/${characterId}`, { canEdit });
  }
  revoke(campaignId: number, id: number, characterId: number) {
    return this.http.delete<void>(`${this.url(campaignId)}/${id}/assignments/${characterId}`);
  }
}
