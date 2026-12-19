import { HttpClient } from '@angular/common/http';
import { inject, Injectable } from '@angular/core';
import { ControlledCreatureAction, ControlledCreatureCreation, ControlledCreatureGroup, ControlledCreatureOption } from '../models/controlled-creature.model';

export type ControlledCreatureScope = {characterId: number} | {token: string};

@Injectable({providedIn: 'root'})
export class ControlledCreaturesApi {
  private readonly http = inject(HttpClient);

  private url(scope: ControlledCreatureScope): string {
    return 'characterId' in scope
      ? `/api/characters/${scope.characterId}/controlled-creatures`
      : `/api/public/characters/${encodeURIComponent(scope.token)}/controlled-creatures`;
  }
  list(scope: ControlledCreatureScope) {
    return this.http.get<{groups: ControlledCreatureGroup[]}>(this.url(scope));
  }
  references(characterId: number) {
    return this.http.get<{references: ControlledCreatureOption[]}>(this.url({characterId}) + '/references');
  }
  create(characterId: number, creation: ControlledCreatureCreation) {
    return this.http.post<{group: ControlledCreatureGroup; replayed: boolean}>(this.url({characterId}), creation);
  }
  act(scope: ControlledCreatureScope, groupId: number, creatureId: number, revision: number, command: ControlledCreatureAction) {
    return this.http.post<{group: ControlledCreatureGroup}>(`${this.url(scope)}/${groupId}/creatures/${creatureId}/actions`, {...command, revision});
  }
  end(scope: ControlledCreatureScope, groupId: number, revision: number) {
    return this.http.post<{group: ControlledCreatureGroup}>(`${this.url(scope)}/${groupId}/end`, {revision});
  }
}
