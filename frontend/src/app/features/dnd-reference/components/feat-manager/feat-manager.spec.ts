import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { By } from '@angular/platform-browser';
import { afterEach, describe, expect, it } from 'vitest';
import { FeatManager } from './feat-manager';
import { ReferenceIconPicker } from '../../../../shared/components/reference-icon-picker/reference-icon-picker';

const base = '/api/reference/custom/feats/editor';
const icon = {id: 42, name: 'Robuste', category: 'feature', url: '/api/reference/icons/image/fixture.png'};
const feat = {id: 1, slug: 'fixture-feat', name: 'Fixture', description: null, repeatable: false,
  requiresAbilityChoice: false, chosenAbilityIncrease: 0, allowedAbilities: [], custom: true,
  editable: true, iconId: null, iconUrl: '/assets/icons/reference-generic.svg'};

function setup(editable = true) {
  TestBed.configureTestingModule({providers: [provideHttpClient(), provideHttpClientTesting()]});
  const fixture = TestBed.createComponent(FeatManager);
  const http = TestBed.inject(HttpTestingController);
  http.expectOne(base).flush({feats: [{...feat, editable, custom: editable}], abilities: []});
  fixture.detectChanges();
  (fixture.nativeElement.querySelector('.feature-card') as HTMLButtonElement).click();
  fixture.detectChanges();
  return {fixture, http, picker: fixture.debugElement.query(By.directive(ReferenceIconPicker)).componentInstance as ReferenceIconPicker};
}

afterEach(() => {
  TestBed.inject(HttpTestingController).verify();
  TestBed.resetTestingModule();
});

describe('Feat icon editor', () => {
  it('uses the shared picker and persists both selection and explicit removal', () => {
    const {fixture, http, picker} = setup();
    expect(picker.category()).toBe('feature');
    picker.choose(icon);
    fixture.detectChanges();
    expect(picker.value()).toBe(icon.id);
    expect(picker.previewUrl()).toBe(icon.url);
    (fixture.componentInstance as any).save();
    const update = http.expectOne(base + '/1');
    expect(update.request.method).toBe('PATCH');
    expect(update.request.body.iconId).toBe(icon.id);
    update.flush({item: {...feat, iconId: icon.id, iconName: icon.name, iconUrl: icon.url}});
    fixture.detectChanges();
    picker.choose(null);
    fixture.detectChanges();
    (fixture.componentInstance as any).save();
    const remove = http.expectOne(base + '/1');
    expect(remove.request.body.iconId).toBeNull();
    remove.flush({item: feat});
    fixture.detectChanges();
    expect(picker.value()).toBeNull();
    expect(picker.previewUrl()).toBe(feat.iconUrl);
  });

  it('saves action grants from the feat form', () => {
    const {fixture, http} = setup();
    const configuration = {hideParent:false, grants:[{action:'shove', section:'bonus', cost:0, condition:'Bouclier', effect:'Bousculer avec le bouclier'}]};
    (fixture.componentInstance as any).form.commonActionGrants = configuration;
    (fixture.componentInstance as any).save();
    const update = http.expectOne(base + '/1');
    expect(update.request.body.commonActionGrants).toEqual(configuration);
    update.flush({item: {...feat, commonActionGrants:configuration}});
    expect((fixture.componentInstance as any).form.commonActionGrants).toEqual(configuration);
  });

  it('keeps the picker disabled for official feats in read-only consultation', () => {
    const {fixture, http, picker} = setup(false);
    expect(picker.disabled()).toBe(true);
    picker.choose(icon);
    (fixture.componentInstance as any).save();
    http.expectNone(r => r.method === 'PATCH');
    expect(picker.value()).toBeNull();
  });
});
