import { TestBed } from '@angular/core/testing';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { afterEach, describe, expect, it } from 'vitest';
import { CommonActionIconsService } from './common-action-icons.service';

const entry = {key: 'action-dash', name: 'Foncer', group: 'Action', iconId: null, iconName: null, iconUrl: null};
const publicUrl = '/api/public/reference/common-action-icons';

describe('Common action icon settings', () => {
  afterEach(() => {
    TestBed.inject(HttpTestingController).verify();
    TestBed.resetTestingModule();
  });
  function setup() {
    TestBed.configureTestingModule({providers: [provideHttpClient(), provideHttpClientTesting()]});
    return {service: TestBed.inject(CommonActionIconsService), http: TestBed.inject(HttpTestingController)};
  }
  it('reads the shared catalogue once and updates the resolved overrides after editing', () => {
    const {service, http} = setup();
    service.ensureLoaded();
    service.ensureLoaded();
    http.expectOne(publicUrl).flush({items: [entry, {...entry, key: 'bonus-dash'}]});
    service.ensureLoaded();
    http.expectNone(publicUrl);
    service.save('action-dash', 42).subscribe();
    const edit = http.expectOne('/api/reference/common-action-icons/action-dash');
    expect(edit.request.method).toBe('PATCH');
    expect(edit.request.body).toEqual({iconId: 42});
    edit.flush({item: {...entry, iconId: 42, iconName: 'Foncer', iconUrl: '/api/reference/icons/image/fixture.webp'}});
    expect(service.urls()['action-dash']).toBe('/api/reference/icons/image/fixture.webp');
    expect(service.urls()['bonus-dash']).toBeUndefined();
    service.save('action-dash', null).subscribe();
    http.expectOne('/api/reference/common-action-icons/action-dash').flush({item: entry});
    expect(service.urls()['action-dash']).toBeUndefined();
  });
  it('retains the static fallback and allows retry after an unsuccessful public read', () => {
    const {service, http} = setup();
    service.ensureLoaded();
    http.expectOne(publicUrl).flush({}, {status: 500, statusText: 'Error'});
    expect(service.urls()).toEqual({});
    expect(service.error()).not.toBe('');
    service.ensureLoaded();
    http.expectOne(publicUrl).flush({items: [entry]});
    expect(service.error()).toBe('');
  });
});
