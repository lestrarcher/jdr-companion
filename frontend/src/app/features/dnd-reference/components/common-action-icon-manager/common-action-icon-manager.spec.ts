import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { By } from '@angular/platform-browser';
import { afterEach, describe, expect, it } from 'vitest';
import { CommonActionIconManager } from './common-action-icon-manager';
import { ReferenceIconPicker } from '../../../../shared/components/reference-icon-picker/reference-icon-picker';

const entry = {key: 'bonus-dash', name: 'Foncer (action bonus)', group: 'Action bonus', iconId: null, iconName: null, iconUrl: null};
const icon = {id: 42, name: 'Foncer', category: 'action', url: '/api/reference/icons/image/fixture.webp'};

describe('Common actions icon editor', () => {
  afterEach(() => { TestBed.inject(HttpTestingController).verify(); TestBed.resetTestingModule(); });
  function setup(readOnly = false) {
    TestBed.configureTestingModule({providers: [provideHttpClient(), provideHttpClientTesting()]});
    const f = TestBed.createComponent(CommonActionIconManager);
    f.componentRef.setInput('readOnly', readOnly);
    const http = TestBed.inject(HttpTestingController);
    http.expectOne('/api/public/reference/common-action-icons').flush({items: [entry]});
    f.detectChanges();
    const picker = f.debugElement.query(By.directive(ReferenceIconPicker)).componentInstance as ReferenceIconPicker;
    return {f, http, picker};
  }
  it('stores the selected icon and allows reverting to the default', () => {
    const {f, http, picker} = setup();
    expect(picker.category()).toBe('action');
    expect(picker.previewUrl()).toContain('bonus-dash.webp');
    picker.choose(icon);
    http.expectOne('/api/reference/common-action-icons/bonus-dash').flush({item: {...entry, iconId: 42, iconName: icon.name, iconUrl: icon.url}});
    f.detectChanges();
    expect(picker.value()).toBe(42);
    picker.choose(null);
    http.expectOne('/api/reference/common-action-icons/bonus-dash').flush({item: entry});
    f.detectChanges();
    expect(picker.value()).toBeNull();
  });
  it('prevents editing outside the official admin context', () => {
    const {picker, http} = setup(true);
    expect(picker.disabled()).toBe(true);
    picker.choose(icon);
    http.expectNone(request => request.method === 'PATCH');
  });
});
