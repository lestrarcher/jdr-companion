import { inject, Injectable } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { EffectEntry } from './effect-editor.model';

@Injectable({providedIn: 'root'})
export class TemporaryEffectApi {
  private readonly http = inject(HttpClient);
  library(scope: 'official' | 'custom') {
    return this.http.get<{items: EffectEntry[]; featureNames?: Record<string, string>; canEdit?: boolean}>(`/api/reference/${scope}/temporary-effects/editor`);
  }
  associate(key: string, spellId: number, expectedVersion: number, maximumTargets: number, additionalTargetsPerLevel: number) {
    return this.http.post<EffectEntry>(this.relationUrl(key), {spellId, expectedVersion, maximumTargets, additionalTargetsPerLevel});
  }
  dissociate(entry: EffectEntry, spellId: number) {
    return this.http.delete<EffectEntry>(this.relationUrl(entry.key), {body: {spellId, expectedVersion: entry.version}});
  }
  saveTargeting(entry: EffectEntry, spellId: number, maximumTargets: number, additionalTargetsPerLevel: number) {
    return this.http.patch<EffectEntry>(this.relationUrl(entry.key), {spellId, expectedVersion:entry.version, maximumTargets, additionalTargetsPerLevel});
  }
  private relationUrl(key: string) {
    return `/api/reference/official/temporary-effects/editor/${encodeURIComponent(key)}/spell`;
  }
}
