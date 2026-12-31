import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { afterEach, beforeEach, describe, expect, it } from 'vitest';
import { PublicCharacterDocumentApiService } from './public-character-document-api.service';
import type { CharacterDocumentSummary } from '../models/character-document.model';

const base = '/api/public/characters/token/documents';
const summary: CharacterDocumentSummary = {
  id: 7, title: 'Carnet', type: 'notebook', canEdit: true, canDelete: true,
  isPersonal: true, createdAt: '2026-12-31T12:00:00Z', updatedAt: '2026-12-31T12:00:00Z',
};
const detail = { ...summary, content: '# Notes' };

describe('PublicCharacterDocumentApiService', () => {
  let api: PublicCharacterDocumentApiService;
  let http: HttpTestingController;

  beforeEach(() => {
    TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting()] });
    api = TestBed.inject(PublicCharacterDocumentApiService);
    http = TestBed.inject(HttpTestingController);
  });
  afterEach(() => { http.verify(); TestBed.resetTestingModule(); });

  it('lists summaries without fetching document details', () => {
    api.list('token').subscribe(value => expect(value).toEqual([summary]));
    const req = http.expectOne(base);
    expect(req.request.method).toBe('GET');
    req.flush([summary]);
    http.expectNone(`${base}/7`);
  });

  it('reads document content on demand and encodes the token', () => {
    api.read('a/b', 7).subscribe(value => expect(value).toEqual(detail));
    const req = http.expectOne('/api/public/characters/a%2Fb/documents/7');
    expect(req.request.method).toBe('GET');
    req.flush(detail);
  });

  it('creates a notebook with only permitted fields', () => {
    const payload = { title: 'Carnet', content: '', canEdit: false, type: 'contract' };
    api.create('token', payload).subscribe(value => expect(value).toEqual(detail));
    const req = http.expectOne(base);
    expect(req.request.method).toBe('POST');
    expect(req.request.body).toEqual({ title: 'Carnet', content: '' });
    req.flush(detail, { status: 201, statusText: 'Created' });
  });

  it('patches only supplied editable fields, preserving empty content', () => {
    api.update('token', 7, { content: '' }).subscribe();
    const req = http.expectOne(`${base}/7`);
    expect(req.request.method).toBe('PATCH');
    expect(req.request.body).toEqual({ content: '' });
    req.flush({ ...detail, content: '' });
  });

  it('deletes a notebook', () => {
    api.delete('token', 7).subscribe();
    const req = http.expectOne(`${base}/7`);
    expect(req.request.method).toBe('DELETE');
    req.flush(null, { status: 204, statusText: 'No Content' });
  });

  it.each([403, 404, 422])('propagates HTTP %s without retrying', status => {
    api.update('token', 7, { title: 'Nouveau' }).subscribe({
      next: () => { throw new Error('Expected HTTP error'); },
      error: error => expect(error.status).toBe(status),
    });
    http.expectOne(`${base}/7`).flush({}, { status, statusText: 'Rejected' });
    http.expectNone(`${base}/7`);
  });
});
