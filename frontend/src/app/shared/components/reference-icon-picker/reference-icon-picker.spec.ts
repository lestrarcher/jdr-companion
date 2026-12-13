import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { ReferenceIconPicker } from './reference-icon-picker';

const icon = {id:7,name:'Protection',category:'spell',url:'/api/reference/icons/image/fixture.png'};
function setup() {
  if (!HTMLDialogElement.prototype.showModal) Object.defineProperty(HTMLDialogElement.prototype, 'showModal', {configurable:true,writable:true,value:function (this: HTMLDialogElement) { this.open = true; }});
  vi.spyOn(HTMLDialogElement.prototype, 'showModal').mockImplementation(function (this: HTMLDialogElement) { this.open = true; });
  if (!HTMLDialogElement.prototype.close) Object.defineProperty(HTMLDialogElement.prototype, 'close', {configurable:true,writable:true,value:function (this: HTMLDialogElement) { this.open = false; }});
  vi.spyOn(HTMLDialogElement.prototype, 'close').mockImplementation(function (this: HTMLDialogElement) { this.open = false; });
  TestBed.configureTestingModule({providers:[provideHttpClient(),provideHttpClientTesting()]});
  const fixture = TestBed.createComponent(ReferenceIconPicker); fixture.detectChanges();
  return {fixture, picker:fixture.componentInstance,http:TestBed.inject(HttpTestingController)};
}
afterEach(()=>{TestBed.inject(HttpTestingController).verify();TestBed.resetTestingModule();vi.restoreAllMocks();});
describe('Shared icon picker',()=>{
  it('searches and filters, ignores stale results, previews before selecting and supports removal',()=>{
    const {fixture,picker,http}=setup(); const selection=vi.fn();picker.selection.subscribe(selection);
    picker.open();const old=http.expectOne(r=>r.url==='/api/reference/icons');
    picker.query='Protection';picker.filter='other';picker.search();
    const current=http.expectOne(r=>r.params.get('q')==='Protection' && r.params.get('category')==='other');
    current.flush({items:[icon],page:1,hasMore:false,canUpload:true});
    old.flush({items:[],page:1,hasMore:false,canUpload:true});expect(picker.items()).toEqual([icon]);
    picker.preview.set(icon);expect(selection).not.toHaveBeenCalled();fixture.detectChanges();
    expect(fixture.nativeElement.querySelector('.preview img').alt).toBe('Protection');
    picker.choose(icon);expect(selection).toHaveBeenLastCalledWith(icon);expect(picker.opened()).toBe(false);
    picker.choose(null);expect(selection).toHaveBeenLastCalledWith(null);
  });
  it('cancels without changing the selection and ignores late responses',()=>{
    const {fixture,picker,http}=setup();const selection=vi.fn();picker.selection.subscribe(selection);
    picker.open();const request=http.expectOne(r=>r.url==='/api/reference/icons');
    expect(fixture.nativeElement.querySelector('dialog').open).toBe(true);
    picker.close();request.flush({items:[icon],page:1,hasMore:false});
    expect(picker.items()).toEqual([]);expect(selection).not.toHaveBeenCalled();
    expect(fixture.nativeElement.querySelector('dialog').open).toBe(false);
  });
  it('honors read-only and allows retry after a failed search',()=>{
    const {fixture,picker,http}=setup();fixture.componentRef.setInput('disabled',true);fixture.detectChanges();picker.open();http.expectNone('/api/reference/icons');
    fixture.componentRef.setInput('disabled',false);fixture.detectChanges();picker.open();http.expectOne(r=>r.url==='/api/reference/icons').flush({}, {status:500,statusText:'Error'});
    expect(picker.message()).toContain('Chargement impossible');expect(picker.loading()).toBe(false);
    picker.search();http.expectOne(r=>r.url==='/api/reference/icons').flush({items:[icon],page:1,hasMore:false});
    expect(picker.items()).toEqual([icon]);expect(picker.message()).toBe('');
  });
  it('resolves the selected name and preserves the inherited label',()=>{
    const {fixture,picker,http}=setup();fixture.componentRef.setInput('value',7);fixture.detectChanges();
    http.expectOne('/api/reference/icons/7/usages').flush({item:icon});expect(picker.displayName()).toBe('Protection');
    fixture.componentRef.setInput('value',null);fixture.componentRef.setInput('iconName','Icône héritée');fixture.detectChanges();
    expect(picker.displayName()).toBe('Icône héritée');
  });
});
