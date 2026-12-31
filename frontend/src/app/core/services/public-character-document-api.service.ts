import { HttpClient } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { Observable } from 'rxjs';
import type {
  CharacterDocumentDetail,
  CharacterDocumentSummary,
  CreateNotebookPayload,
  UpdateDocumentPayload,
} from '../models/character-document.model';

@Injectable({ providedIn: 'root' })
export class PublicCharacterDocumentApiService {
  private readonly http = inject(HttpClient);

  private url(accessToken: string): string {
    return `/api/public/characters/${encodeURIComponent(accessToken)}/documents`;
  }

  list(accessToken: string): Observable<CharacterDocumentSummary[]> {
    return this.http.get<CharacterDocumentSummary[]>(this.url(accessToken));
  }

  read(accessToken: string, id: number): Observable<CharacterDocumentDetail> {
    return this.http.get<CharacterDocumentDetail>(`${this.url(accessToken)}/${id}`);
  }

  create(accessToken: string, payload: CreateNotebookPayload): Observable<CharacterDocumentDetail> {
    const { title, content } = payload;
    return this.http.post<CharacterDocumentDetail>(this.url(accessToken), {
      title, ...(content !== undefined ? { content } : {}),
    });
  }

  update(accessToken: string, id: number, payload: UpdateDocumentPayload): Observable<CharacterDocumentDetail> {
    const { title, content } = payload;
    return this.http.patch<CharacterDocumentDetail>(`${this.url(accessToken)}/${id}`, {
      ...(title !== undefined ? { title } : {}),
      ...(content !== undefined ? { content } : {}),
    });
  }

  delete(accessToken: string, id: number): Observable<void> {
    return this.http.delete<void>(`${this.url(accessToken)}/${id}`);
  }
}
