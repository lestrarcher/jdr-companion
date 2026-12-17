import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { afterEach, describe, expect, it } from 'vitest';
import { ItemReference } from './item-reference';
import { ItemRollModifiers } from './components/item-roll-modifiers/item-roll-modifiers';
import type { RollModifierDefinition } from '@core/services/legacy-character-feature-api.service';

afterEach(() => TestBed.resetTestingModule());

describe('Item reference: Bonus tab', () => {
  it.each([true,false])('loads and retains the saved modifiers in the shared editor (official %s)', async official => {
    TestBed.configureTestingModule({providers:[provideHttpClient(), provideHttpClientTesting()]});
    const fixture = TestBed.createComponent(ItemReference);
    fixture.componentRef.setInput('official', official);
    fixture.detectChanges();
    const http = TestBed.inject(HttpTestingController);
    if (!official) http.expectOne('/api/campaigns').flush({campaigns:[{id:2,name:'Fixture'}]});
    const scopes = {skills:[{value:'insight',label:'Intuition'}],abilities:[{value:'wisdom',label:'Sagesse'}]};
    const row = {key:'protection',type:'saving-throw-bonus',scope:'wisdom',value:1} satisfies RollModifierDefinition;
    const item = {id:42,campaignId:official ? null : 2,name:'Cape de protection',description:null,englishName:null,category:'other',
      rarity:'uncommon',priceCopper:null,weightGrams:null,equippable:true,equipmentSlot:'free',handUsage:null,
      requiresAttunement:true,quantityMode:'individual',maximumCharges:null,rechargeType:'none',rechargeFormula:null,rollModifiers:[row]};
    http.expectOne(official ? '/api/dnd/items' : '/api/dnd/custom-items').flush({items:[item],rollModifierScopes:scopes});
    fixture.detectChanges();
    fixture.componentInstance.select(fixture.componentInstance.items()[0]);
    fixture.componentInstance.tab.set('Bonus');
    fixture.detectChanges();
    const editor = fixture.debugElement.query(By.directive(ItemRollModifiers)).componentInstance as ItemRollModifiers;
    expect(editor.modifiers()).toEqual([row]); expect(editor.scopes()).toEqual(scopes);
    editor.saved.emit({id:42,rollModifiers:[]});
    fixture.detectChanges();
    expect(fixture.componentInstance.selected()?.rollModifiers).toEqual([]);
    expect(fixture.componentInstance.items()[0].rollModifiers).toEqual([]);
    fixture.componentInstance.tab.set('Informations'); fixture.detectChanges();
    fixture.componentInstance.tab.set('Bonus'); fixture.detectChanges();
    expect(fixture.nativeElement.textContent).toContain('Aucun modificateur configuré.');
    fixture.destroy(); http.verify();
  });
});
