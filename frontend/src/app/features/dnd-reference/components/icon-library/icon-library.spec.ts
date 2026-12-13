import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { afterEach, describe, expect, it } from 'vitest';
import { IconLibrary } from './icon-library';

const base='/api/reference/icons';
const icon={id:1,name:'Protection',category:'spell',url:'/fixture.png'};
const page={items:[icon],total:1,page:1,pageSize:60,hasMore:false,canUpload:true,canManage:true};
function setup(canManage=true){
  TestBed.configureTestingModule({providers:[provideHttpClient(),provideHttpClientTesting()]});
  const fixture=TestBed.createComponent(IconLibrary);const component=fixture.componentInstance;const http=TestBed.inject(HttpTestingController);
  http.expectOne(r=>r.url===base).flush({...page,canManage});fixture.detectChanges();
  return {fixture,component,http,root:fixture.nativeElement as HTMLElement};
}
afterEach(()=>{TestBed.inject(HttpTestingController).verify();TestBed.resetTestingModule();});
describe('Dedicated icon library',()=>{
  it('searches, filters and paginates with a count, ignoring late responses',()=>{
    const {fixture,component,http,root}=setup();
    component.query='Ward';component.category='other';component.load();const old=http.expectOne(r=>r.params.get('q')==='Ward');
    component.query='Protection';component.load(2);const current=http.expectOne(r=>r.params.get('page')==='2');expect(current.request.params.get('category')).toBe('other');
    current.flush({...page,total:61,page:2});old.flush({...page,items:[],total:0});fixture.detectChanges();
    expect(component.result().total).toBe(61);expect(root.textContent).toContain('61 icône(s)');expect(root.textContent).toContain('Page 2 / 2');
  });
  it('loads uses, saves metadata only, and blocks navigation while a draft is dirty',()=>{
    const {component,http}=setup();component.select(icon);
    http.expectOne(base+'/1/usages').flush({item:icon,items:[],hiddenCount:0,total:0});
    component.name='Nouvelle icône';component.editCategory='item';expect(component.canDiscard()).toBe(false);
    component.save();const req=http.expectOne(base+'/1');expect(req.request.method).toBe('PATCH');expect(req.request.body).toEqual({name:'Nouvelle icône',category:'item'});
    req.flush({item:{...icon,name:'Nouvelle icône',category:'item'}});http.expectOne(r=>r.url===base).flush(page);expect(component.canDiscard()).toBe(true);
  });
  it('imports multiple files sequentially, continues after failure and retries only failed files',()=>{
    const {component,http}=setup();component.openImport();
    const files=[new File(['a'],'one.png'),new File(['b'],'two.png'),new File(['c'],'three.png')];
    component.filesChanged({target:{files,value:'unused'}} as unknown as Event);
    component.batchCategory='condition';component.applyCategory();component.upload();expect(component.canDiscard()).toBe(false);
    const first=http.expectOne(r=>r.method==='POST');expect(first.request.body.get('category')).toBe('condition');first.flush({item:icon,duplicate:false});
    http.expectOne(r=>r.method==='POST').flush({message:'Image invalide.'},{status:422,statusText:'Invalid'});
    http.expectOne(r=>r.method==='POST').flush({item:icon,duplicate:true});http.expectOne(r=>r.url===base).flush(page);
    expect(component.queue().map(r=>r.status)).toEqual(['done','error','duplicate']);expect(component.completed()).toBe(3);
    component.upload();const retry=http.expectOne(r=>r.method==='POST');expect(retry.request.body.get('file').name).toBe('two.png');retry.flush({item:icon,duplicate:false});http.expectOne(r=>r.url===base).flush(page);
    expect(component.queue().map(r=>r.status)).toEqual(['done','done','duplicate']);
  });
  it('supports a single import and rejects an oversized file without an upload request',()=>{
    const {component,http}=setup();component.openImport();
    component.filesChanged({target:{files:[new File([new Uint8Array(2*1024*1024+1)],'large.png')],value:''}} as unknown as Event);
    component.upload();http.expectNone(r=>r.method==='POST');http.expectOne(r=>r.url===base).flush(page);expect(component.queue()[0].status).toBe('error');
    component.closeImport();component.openImport();component.filesChanged({target:{files:[new File(['x'],'single.png')],value:''}} as unknown as Event);
    component.upload();http.expectOne(r=>r.method==='POST').flush({item:icon,duplicate:false});http.expectOne(r=>r.url===base).flush(page);expect(component.queue()[0].status).toBe('done');
  });
  it('ignores stale usages and prevents deletion until unused; handles a concurrent reference',()=>{
    const {component,http}=setup();component.select(icon);const old=http.expectOne(base+'/1/usages');
    const second={...icon,id:2};component.select(second);http.expectOne(base+'/2/usages').flush({item:second,items:[],hiddenCount:1,total:1});
    old.flush({item:icon,items:[],hiddenCount:0,total:0});expect(component.usages()?.total).toBe(1);
    component.confirmingDelete.set(true);component.remove();http.expectNone(r=>r.method==='DELETE');
    component.loadUsages();http.expectOne(base+'/2/usages').flush({item:second,items:[],hiddenCount:0,total:0});component.remove();
    http.expectOne(base+'/2').flush({message:'Cette image est encore référencée.'},{status:409,statusText:'Conflict'});
    http.expectOne(base+'/2/usages').flush({item:second,items:[],hiddenCount:1,total:1});expect(component.error()).toContain('référencée');expect(component.confirmingDelete()).toBe(false);
  });
  it('deletes an unused icon only after explicit confirmation',()=>{
    const {component,http}=setup();component.select(icon);http.expectOne(base+'/1/usages').flush({item:icon,items:[],hiddenCount:0,total:0});
    component.remove();http.expectNone(r=>r.method==='DELETE');component.confirmingDelete.set(true);component.remove();http.expectOne(base+'/1').flush({deleted:true});http.expectOne(r=>r.url===base).flush({...page,items:[],total:0});expect(component.selected()).toBeNull();
  });
  it('allows GM imports and consultation without administrative controls',()=>{
    const {fixture,component,http,root}=setup(false);component.select(icon);http.expectOne(base+'/1/usages').flush({item:icon,items:[],hiddenCount:1,total:1});fixture.detectChanges();
    expect(root.textContent).toContain('créations privées');expect(root.querySelector('input[name=iconName]')).toBeNull();expect(root.textContent).not.toContain('Supprimer l’icône');
    component.save();component.remove();http.expectNone(r=>r.method==='PATCH'||r.method==='DELETE');expect(root.textContent).toContain('Importer des images');
  });
});
