import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { ReferenceIconPicker } from './reference-icon-picker';

const icon = {id:7,name:'Protection',category:'spell',url:'/api/reference/icons/image/fixture.png'};
function setup() {
  TestBed.configureTestingModule({providers:[provideHttpClient(),provideHttpClientTesting()]});
  const fixture = TestBed.createComponent(ReferenceIconPicker); fixture.detectChanges();
  return {fixture, picker:fixture.componentInstance,http:TestBed.inject(HttpTestingController)};
}
afterEach(()=>{TestBed.inject(HttpTestingController).verify();TestBed.resetTestingModule();});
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
  it('reuses the returned duplicate without changing the selection until confirmed',()=>{
    const {picker,http}=setup();const selection=vi.fn();picker.selection.subscribe(selection);
    picker.open();http.expectOne(r=>r.url==='/api/reference/icons').flush({items:[],page:1,hasMore:false,canUpload:true});
    picker.file=new File(['fixture'],'icon.png',{type:'image/png'});picker.uploadName='Protection';picker.upload();
    const req=http.expectOne(r=>r.method==='POST');expect(req.request.body).toBeInstanceOf(FormData);
    req.flush({item:icon,duplicate:true});expect(picker.preview()).toEqual(icon);expect(picker.message()).toContain('existe déjà');expect(selection).not.toHaveBeenCalled();
  });
  it('honors read-only and upload permissions and displays server validation errors',()=>{
    const {fixture,picker,http}=setup();fixture.componentRef.setInput('disabled',true);fixture.detectChanges();picker.open();http.expectNone('/api/reference/icons');
    fixture.componentRef.setInput('disabled',false);fixture.detectChanges();picker.open();http.expectOne(r=>r.url==='/api/reference/icons').flush({items:[],page:1,hasMore:false,canUpload:false});
    picker.file=new File(['bad'],'icon.png');picker.uploadName='Test';picker.upload();http.expectNone(r=>r.method==='POST');
    picker.canUpload.set(true);picker.upload();http.expectOne(r=>r.method==='POST').flush({message:'Image illisible.'},{status:422,statusText:'Invalid'});
    expect(picker.message()).toBe('Image illisible.');expect(picker.uploading()).toBe(false);
  });
});
