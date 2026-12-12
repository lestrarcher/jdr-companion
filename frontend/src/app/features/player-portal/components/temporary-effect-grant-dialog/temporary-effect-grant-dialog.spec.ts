import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { TemporaryEffectGrantDialog } from './temporary-effect-grant-dialog';
import { SpellTargetPicker } from '../spell-target-picker/spell-target-picker';
import { By } from '@angular/platform-browser';
import { installNativeDialogStub } from '../../../../../testing/native-dialog';

installNativeDialogStub();
afterEach(() => { TestBed.inject(HttpTestingController).verify(); TestBed.resetTestingModule(); });
describe('Targeted temporary feature grant', () => {
  it('excludes the source, requires manual checks, emits one recipient and prevents duplicate submission while blocked', () => {
    TestBed.configureTestingModule({providers:[provideHttpClient(), provideHttpClientTesting()]});
    const f = TestBed.createComponent(TemporaryEffectGrantDialog);
    f.componentRef.setInput('accessToken','bard');
    f.componentRef.setInput('activation',{key:'bardic-inspiration',name:'Inspiration bardique',target:'other-character',sourceCharacterId:1,die:'d8',manualChecks:['18 m et audition']});
    f.detectChanges();
    TestBed.inject(HttpTestingController).expectOne(r => r.url.includes('action-targets')).flush({targets:[{id:1,name:'Barde'},{id:2,name:'Ami'},{id:3,name:'Autre'}]});
    f.detectChanges();
    const picker = f.debugElement.query(By.directive(SpellTargetPicker)).componentInstance as SpellTargetPicker;
    expect(picker.targets().map(t => t.id)).toEqual([2,3]);
    picker.toggle(1); expect(picker.selected()).toEqual([]);
    picker.toggle(2); picker.toggle(3); expect(picker.selected()).toEqual([2]);
    const emitted = vi.spyOn(f.componentInstance.confirmed,'emit');
    f.componentInstance.confirm(); expect(emitted).not.toHaveBeenCalled();
    f.componentInstance.checksConfirmed.set(true); f.componentInstance.confirm();
    expect(emitted).toHaveBeenCalledExactlyOnceWith(2);
    f.componentRef.setInput('blocked',true); f.detectChanges(); f.componentInstance.confirm();
    expect(emitted).toHaveBeenCalledTimes(1);
    expect(f.nativeElement.textContent).toContain('d8');
    expect(f.nativeElement.textContent).toContain('18 m et audition');
    expect(f.nativeElement.textContent).not.toContain('vous-même inclus');
  });
});
