import { inject, Injectable } from '@angular/core';
import { HttpClient } from '@angular/common/http';
import { ReferenceIcon } from '../../../../shared/components/reference-icon-picker/reference-icon-picker';

export interface IconPage {
  items: ReferenceIcon[]; total: number; page: number; pageSize: number; hasMore: boolean; canUpload: boolean; canManage: boolean;
}
export interface IconUsages {
  item: ReferenceIcon; total: number; hiddenCount: number;
  items: {type: 'spell' | 'feature' | 'feat' | 'effect' | 'action'; name: string; origin: string; inherited: boolean; versions: number[]}[];
}
export const ICON_CATEGORIES = [
  {id:'spell',name:'Sorts'}, {id:'feature',name:'Capacités'}, {id:'action',name:'Actions'}, {id:'condition',name:'États'}, {id:'item',name:'Objets'}, {id:'other',name:'Divers'},
];

@Injectable({providedIn:'root'})
export class IconLibraryApi {
  private readonly http = inject(HttpClient);
  private readonly url = '/api/reference/icons';
  list(q: string, category: string, page: number) { return this.http.get<IconPage>(this.url, {params:{q,category,page}}); }
  usages(id: number) { return this.http.get<IconUsages>(`${this.url}/${id}/usages`); }
  update(id: number, name: string, category: string) { return this.http.patch<{item:ReferenceIcon}>(`${this.url}/${id}`, {name,category}); }
  remove(id: number) { return this.http.delete(`${this.url}/${id}`); }
  upload(file: File, name: string, category: string) {
    const body = new FormData(); body.append('file',file); body.append('name',name); body.append('category',category);
    return this.http.post<{item:ReferenceIcon;duplicate:boolean}>(this.url,body);
  }
}
